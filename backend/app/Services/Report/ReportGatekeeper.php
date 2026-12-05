<?php

namespace App\Services\Report;

use App\DTO\Commerce\PurchaseActor;
use App\DTO\ResolvedPack;
use App\Jobs\GenerateReportSnapshotJob;
use App\Models\Attempt;
use App\Models\Result;
use App\Repositories\Report\ReportAccessActor;
use App\Repositories\Report\ReportSubjectRepository;
use App\Services\Assessment\DiscReport;
use App\Services\Assessment\Jung\JungBank;
use App\Services\Commerce\BigFiveReportUnlockRolloutGate;
use App\Services\Commerce\FreemiumLocalePolicy;
use App\Services\Content\ContentPack;
use App\Services\Content\ContentStore;
use App\Services\ContentPackResolver;
use App\Services\Report\Resolvers\AccessResolver;
use App\Services\Report\Resolvers\CrisisPolicyResolver;
use App\Services\Report\Resolvers\OfferResolver;
use App\Services\Scale\ScaleRegistry;
use App\Services\Scale\ScaleRolloutGate;
use App\Support\OrgContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ReportGatekeeper
{
    use ReportGatekeeperTeaserTrait;

    private const PUBLIC_REPORT_READ_SCALES = ['MBTI', 'BIG5_OCEAN', 'IQ_RAVEN', 'EQ_60', 'ENNEAGRAM', 'RIASEC'];

    private const SNAPSHOT_RETRY_AFTER_SECONDS = 3;

    public function __construct(
        private ScaleRegistry $registry,
        private ReportSnapshotStore $snapshotStore,
        private ReportComposerRegistry $composerRegistry,
        private AccessResolver $accessResolver,
        private OfferResolver $offerResolver,
        private CrisisPolicyResolver $crisisPolicyResolver,
        private ReportSubjectRepository $subjects,
        private OrgContext $orgContext,
    ) {}

    private function freemiumLocalePolicy(): FreemiumLocalePolicy
    {
        return app(FreemiumLocalePolicy::class);
    }

    private function bigFiveReportUnlockRollout(): BigFiveReportUnlockRolloutGate
    {
        return app(BigFiveReportUnlockRolloutGate::class);
    }

    public function ensureAccess(
        int $orgId,
        string $attemptId,
        ?string $userId,
        ?string $anonId,
        ?string $role = null,
        ?PurchaseActor $purchaseActor = null,
    ): array {
        $attemptId = trim($attemptId);
        if ($attemptId === '') {
            return $this->badRequest('ATTEMPT_REQUIRED', 'attempt_id is required.');
        }

        $subject = $this->resolveSubject($orgId, $attemptId, $userId, $anonId, $role, false);
        if (! ($subject['ok'] ?? false)) {
            return $subject;
        }

        /** @var Attempt $attempt */
        $attempt = $subject['attempt'];
        /** @var Result $result */
        $result = $subject['result'];
        $effectiveOrgId = (int) ($subject['org_id'] ?? $orgId);
        $purchaseActor ??= new PurchaseActor($orgId);

        $webPurchase = app(\App\Services\Commerce\MainstreamReportPurchase::class);
        if ($webPurchase->managed($attempt)) {
            $owner = $webPurchase->ownerForReport($purchaseActor, $attempt);

            return $this->resolvePurchasedReportAccess($attempt, $owner, $purchaseActor->userId);
        }

        $riasecPurchase = app(\App\Services\Commerce\RiasecReportPurchase::class);
        if ($riasecPurchase->managed($attempt)) {
            $owner = $riasecPurchase->ownerForActor($purchaseActor, $attempt);

            return $this->resolvePurchasedReportAccess($attempt, $owner, $purchaseActor->userId);
        }

        $scaleCode = strtoupper((string) ($attempt->scale_code ?? ''));
        if ($scaleCode === '') {
            return $this->badRequest('SCALE_REQUIRED', 'scale_code missing on attempt.');
        }

        $registry = $this->registry->getByCode($scaleCode, $effectiveOrgId);
        if (! $registry) {
            return $this->notFound('SCALE_NOT_FOUND', 'scale not found.');
        }

        $commercial = $this->offerResolver->normalizeCommercial($registry['commercial_json'] ?? null);
        $paywallMode = ScaleRolloutGate::paywallMode($registry);
        $forceFreeOnly = $this->shouldForceFreeOnly($scaleCode, $paywallMode, $attempt);
        $localePolicy = $this->freemiumLocalePolicy()->resolve(
            $scaleCode,
            (string) ($attempt->locale ?? config('content_packs.default_locale', 'zh-CN'))
        );
        $accessState = $this->accessResolver->resolveAccess(
            $scaleCode,
            $effectiveOrgId,
            $userId,
            $anonId,
            $attemptId,
            $commercial,
            $forceFreeOnly
        );
        $freeFullReportMode = $this->accessResolver->freeFullReportModeEnabled($scaleCode);
        $freeOnlyGrantsFull = $forceFreeOnly && $this->accessResolver->freeOnlyGrantsFullAccess($scaleCode);
        $localeGrantsFullFree = $this->freemiumLocalePolicy()->grantsFullFree($localePolicy);
        $hasEntitlementFullAccess = (bool) ($accessState['has_entitlement_full_access'] ?? false);
        $hasAccess = (bool) ($accessState['has_full_access'] ?? false) || $localeGrantsFullFree;

        return [
            'ok' => true,
            'locked' => ! $hasAccess,
            'access_source' => $this->resolveAccessSource($freeFullReportMode, $freeOnlyGrantsFull, $localeGrantsFullFree, $hasEntitlementFullAccess),
            'free_full_report_mode' => $freeFullReportMode,
            'paywall_suppressed' => $freeFullReportMode || $freeOnlyGrantsFull || $localeGrantsFullFree,
        ];
    }

    private function resolvePurchasedReportAccess(Attempt $attempt, string $owner, ?string $authenticatedUser): array
    {
        $commerce = app(\App\Services\Commerce\CareerAssessmentPurchase::class);
        $complimentary = $commerce->hasComplimentaryReportAccess($attempt, $owner, $authenticatedUser);
        $unlocked = $complimentary || $commerce->hasAccess((string) $attempt->id, $owner);

        return ['ok' => true, 'locked' => ! $unlocked, 'access_source' => $complimentary ? 'complimentary_account' : 'payment',
            'free_full_report_mode' => false, 'paywall_suppressed' => false];
    }

    public function resolve(
        int $orgId,
        string $attemptId,
        ?string $userId,
        ?string $anonId,
        ?string $role = null,
        bool $forceSystemAccess = false,
        bool $forceRefresh = false,
        ?string $reportLocale = null,
        ?PurchaseActor $purchaseActor = null,
    ): array {
        $attemptId = trim($attemptId);
        if ($attemptId === '') {
            return $this->badRequest('ATTEMPT_REQUIRED', 'attempt_id is required.');
        }

        $trustedOwner = $orgId === 0 && $purchaseActor?->trustedReadAttemptId === $attemptId
            ? $purchaseActor->trustedReadOwner
            : null;
        if ($trustedOwner !== null) {
            $guest = str_starts_with($trustedOwner, 'guest:');
            $userId = $guest ? null : $trustedOwner;
            $anonId = $guest ? substr($trustedOwner, 6) : null;
        }
        $subject = $this->resolveSubject($orgId, $attemptId, $userId, $anonId, $role, $forceSystemAccess);
        if (! ($subject['ok'] ?? false)) {
            return $subject;
        }

        /** @var Attempt $attempt */
        $attempt = $subject['attempt'];
        /** @var Result $result */
        $result = $subject['result'];
        $effectiveOrgId = (int) ($subject['org_id'] ?? $orgId);
        $purchaseActor ??= new PurchaseActor($orgId);

        $webPurchase = app(\App\Services\Commerce\MainstreamReportPurchase::class);
        $managedWebPurchase = $webPurchase->managed($attempt);
        $webAccessSource = 'payment';
        if (! $forceSystemAccess && $managedWebPurchase) {
            $owner = $webPurchase->ownerForReport($purchaseActor, $attempt);
            $webAccess = $this->resolvePurchasedReportAccess($attempt, $owner, $purchaseActor->userId);
            abort_if($webAccess['locked'], 403, 'Payment is required.');
            $webAccessSource = $webAccess['access_source'];
        }

        $riasecPurchase = app(\App\Services\Commerce\RiasecReportPurchase::class);
        if (! $forceSystemAccess && $riasecPurchase->managed($attempt)) {
            $owner = $trustedOwner ?? $riasecPurchase->ownerForActor($purchaseActor, $attempt);
            abort_unless(app(\App\Services\Commerce\CareerAssessmentPurchase::class)->hasReportAccess($attempt, $owner, $purchaseActor->userId), 403, 'Payment is required.');
        }

        $scaleCode = strtoupper((string) ($attempt->scale_code ?? ''));
        if ($scaleCode === '') {
            return $this->badRequest('SCALE_REQUIRED', 'scale_code missing on attempt.');
        }
        if ($scaleCode === 'DISC_BEHAVIOR' && $managedWebPurchase) {
            return app(DiscReport::class)->report($attempt, $result);
        }
        $requestedReportLocale = $this->normalizeReportLocale($reportLocale);
        $attemptReportLocale = $this->normalizeReportLocale((string) ($attempt->locale ?? config('content_packs.default_locale', 'zh-CN')));
        $localeSpecificLiveRender = $scaleCode === ReportAccess::SCALE_EQ_60
            && $requestedReportLocale !== null
            && $requestedReportLocale !== $attemptReportLocale;
        $scaleCodeV2 = strtoupper(trim((string) ($attempt->scale_code_v2 ?? $result->scale_code_v2 ?? '')));
        $isMbtiContract = $this->isMbtiReportContractEnabled($scaleCode, $scaleCodeV2);

        $registry = $this->registry->getByCode($scaleCode, $effectiveOrgId);
        if (! $registry) {
            return $this->notFound('SCALE_NOT_FOUND', 'scale not found.');
        }

        $viewPolicy = $this->offerResolver->normalizeViewPolicy($registry['view_policy_json'] ?? null);
        $commercial = $this->offerResolver->normalizeCommercial($registry['commercial_json'] ?? null);
        $commercialSpec = $isMbtiContract ? $this->loadCommercialSpecForAttempt($attempt, $result) : [];
        $paywallMode = ScaleRolloutGate::paywallMode($registry);
        $forceFreeOnly = $this->shouldForceFreeOnly($scaleCode, $paywallMode, $attempt);
        $localePolicy = $this->freemiumLocalePolicy()->resolve(
            $scaleCode,
            (string) ($attempt->locale ?? config('content_packs.default_locale', 'zh-CN'))
        );
        $paywall = $this->offerResolver->buildPaywall(
            $viewPolicy,
            $commercial,
            $commercialSpec,
            $scaleCode,
            $effectiveOrgId,
            $forceFreeOnly,
            (string) ($attempt->locale ?? config('content_packs.default_locale', 'zh-CN'))
        );
        $viewPolicy = $paywall['view_policy'] ?? $viewPolicy;
        if ($scaleCode === ReportAccess::SCALE_EQ_60) {
            $viewPolicy = $this->eq60AllFreeViewPolicy($viewPolicy);
            $paywall = $this->eq60AllFreePaywall($paywall, $viewPolicy);
        }

        $accessState = $this->accessResolver->resolveAccess(
            $scaleCode,
            $effectiveOrgId,
            $userId,
            $anonId,
            $attemptId,
            $commercial,
            $forceFreeOnly
        );
        $freeFullReportMode = $this->accessResolver->freeFullReportModeEnabled($scaleCode);
        $freeOnlyGrantsFull = $forceFreeOnly && $this->accessResolver->freeOnlyGrantsFullAccess($scaleCode);
        $localeGrantsFullFree = $this->freemiumLocalePolicy()->grantsFullFree($localePolicy);
        $hasEntitlementFullAccess = (bool) ($accessState['has_entitlement_full_access'] ?? false);
        $accessSource = $this->resolveAccessSource($freeFullReportMode, $freeOnlyGrantsFull, $localeGrantsFullFree, $hasEntitlementFullAccess);
        $paywallSuppressed = $freeFullReportMode || $freeOnlyGrantsFull || $localeGrantsFullFree;
        $hasFullAccess = (bool) ($accessState['has_full_access'] ?? false) || $localeGrantsFullFree;
        if ($paywallSuppressed) {
            [$paywall, $viewPolicy] = $this->suppressPaywall($paywall, $viewPolicy);
        }

        $modulesOffered = $this->offerResolver->collectModulesFromOffers((array) ($paywall['offers'] ?? []));
        if ($modulesOffered === []) {
            $modulesOffered = ReportAccess::allDefaultModulesOffered($scaleCode);
        }

        $modulesState = $this->accessResolver->resolveModules(
            $scaleCode,
            $effectiveOrgId,
            $attemptId,
            $hasFullAccess,
            $forceFreeOnly,
            $modulesOffered,
            $this->canUseAttemptScopedPaidModules($userId, $anonId, $role),
            $userId,
            $anonId
        );
        $modulesAllowed = (array) ($modulesState['modules_allowed'] ?? []);
        $modulesPreview = (array) ($modulesState['modules_preview'] ?? []);
        $hasFullAccess = (bool) ($modulesState['has_full_access'] ?? $hasFullAccess);
        $hasPaidModuleAccess = (bool) ($modulesState['has_paid_module_access'] ?? false);

        $scoreContract = $this->extractScoreContract($result);
        $normsPayload = is_array($scoreContract['norms'] ?? null) ? $scoreContract['norms'] : [];
        $qualityPayload = is_array($scoreContract['quality'] ?? null) ? $scoreContract['quality'] : [];
        $crisisState = $this->crisisPolicyResolver->apply(
            $scaleCode,
            $qualityPayload,
            $paywall,
            $modulesAllowed,
            $modulesOffered,
            $modulesPreview,
            $hasFullAccess,
            $hasPaidModuleAccess
        );
        $paywall = (array) ($crisisState['paywall'] ?? $paywall);
        $modulesAllowed = (array) ($crisisState['modules_allowed'] ?? $modulesAllowed);
        $modulesOffered = (array) ($crisisState['modules_offered'] ?? $modulesOffered);
        $modulesPreview = (array) ($crisisState['modules_preview'] ?? $modulesPreview);
        $hasFullAccess = (bool) ($crisisState['has_full_access'] ?? $hasFullAccess);
        $hasPaidModuleAccess = (bool) ($crisisState['has_paid_module_access'] ?? $hasPaidModuleAccess);
        if ($freeFullReportMode) {
            [$paywall, $viewPolicy] = $this->suppressPaywall($paywall, $viewPolicy);
            $modulesAllowed = $this->fullRuntimeModulesForScale($scaleCode);
            $modulesOffered = ReportAccess::allDefaultModulesOffered($scaleCode);
            $modulesPreview = [];
            $hasFullAccess = true;
            $hasPaidModuleAccess = true;
        }
        if ($scaleCode === ReportAccess::SCALE_EQ_60) {
            $viewPolicy = $this->eq60AllFreeViewPolicy($viewPolicy);
            $paywall = $this->eq60AllFreePaywall($paywall, $viewPolicy);
            $modulesAllowed = ReportAccess::eq60AllRuntimeModules();
            $modulesOffered = ReportAccess::allDefaultModulesOffered($scaleCode);
            $modulesPreview = [];
            $hasFullAccess = true;
            $hasPaidModuleAccess = true;
        }
        if ($managedWebPurchase) {
            $hasFullAccess = true;
            $hasPaidModuleAccess = true;
            $modulesAllowed = $this->fullRuntimeModulesForScale($scaleCode);
            $modulesPreview = [];
            $accessSource = $webAccessSource;
            $freeFullReportMode = false;
            $paywallSuppressed = false;
        }
        $unlockStage = $hasFullAccess
            ? ReportAccess::UNLOCK_STAGE_FULL
            : ($hasPaidModuleAccess ? ReportAccess::UNLOCK_STAGE_PARTIAL : ReportAccess::UNLOCK_STAGE_LOCKED);
        $renderVariant = match ($unlockStage) {
            ReportAccess::UNLOCK_STAGE_PARTIAL => ReportAccess::VARIANT_PARTIAL,
            ReportAccess::UNLOCK_STAGE_FULL => ReportAccess::VARIANT_FULL,
            default => ReportAccess::VARIANT_FREE,
        };
        $variant = match ($unlockStage) {
            ReportAccess::UNLOCK_STAGE_PARTIAL => ReportAccess::VARIANT_PARTIAL,
            ReportAccess::UNLOCK_STAGE_FULL => ReportAccess::VARIANT_FULL,
            default => ReportAccess::VARIANT_FREE,
        };
        $reportAccessLevel = match ($unlockStage) {
            ReportAccess::UNLOCK_STAGE_PARTIAL => ReportAccess::REPORT_ACCESS_PARTIAL,
            ReportAccess::UNLOCK_STAGE_FULL => ReportAccess::REPORT_ACCESS_FULL,
            default => ReportAccess::REPORT_ACCESS_FREE,
        };
        $locked = $unlockStage === ReportAccess::UNLOCK_STAGE_LOCKED;

        $isJung = JungBank::supports($scaleCode);
        $shouldUseSnapshot = ! $isJung && ($scaleCode === ReportAccess::SCALE_RIASEC
            ? $hasFullAccess
            : $hasFullAccess && $this->offerResolver->modulesCoverOffered($modulesAllowed, $modulesOffered));
        $requiresSnapshotBoundReport = $scaleCode === ReportAccess::SCALE_RIASEC
            && $unlockStage !== ReportAccess::UNLOCK_STAGE_PARTIAL
            && $shouldUseSnapshot;
        $snapshotStrictMode = ! $isJung && (($scaleCode === ReportAccess::SCALE_EQ_60 && app()->environment('production'))
            || $scaleCode === ReportAccess::SCALE_ENNEAGRAM
            || (! in_array($scaleCode, [ReportAccess::SCALE_EQ_60, ReportAccess::SCALE_RIASEC], true) && $this->strictSnapshotModeEnabled()));
        $shouldReadFromSnapshot = $unlockStage !== ReportAccess::UNLOCK_STAGE_PARTIAL
            && ($snapshotStrictMode || $shouldUseSnapshot);
        $allowLiveBuildFallbackForSnapshot = $scaleCode === ReportAccess::SCALE_EQ_60
            && ! app()->environment('production');
        if ($requiresSnapshotBoundReport) {
            $snapshotResult = $this->snapshotStore->createSnapshotForAttempt([
                'org_id' => $effectiveOrgId,
                'attempt_id' => $attemptId,
                'trigger_source' => 'report_api_sync',
                'order_no' => null,
                'user_id' => $userId,
                'anon_id' => $anonId,
                'org_role' => $role,
            ]);

            if (! ($snapshotResult['ok'] ?? false)) {
                return $this->responsePayload(
                    $locked,
                    $reportAccessLevel,
                    $variant,
                    $viewPolicy,
                    [],
                    $paywall,
                    [
                        'generating' => false,
                        'snapshot_error' => true,
                        'retry_after_seconds' => self::SNAPSHOT_RETRY_AFTER_SECONDS,
                        'snapshot_status' => 'failed',
                    ],
                    $modulesAllowed,
                    $modulesOffered,
                    $modulesPreview,
                    $normsPayload,
                    $qualityPayload,
                    $isMbtiContract,
                    accessSource: $accessSource,
                    freeFullReportMode: $freeFullReportMode,
                    paywallSuppressed: $paywallSuppressed
                );
            }
        }

        if ($shouldReadFromSnapshot && ($snapshotStrictMode || ! $forceRefresh || $requiresSnapshotBoundReport)) {
            $snapshotRow = DB::table('report_snapshots')
                ->where('org_id', $effectiveOrgId)
                ->where('attempt_id', $attemptId)
                ->first();

            if ($snapshotStrictMode && ($snapshotRow === null || $forceRefresh) && ! $allowLiveBuildFallbackForSnapshot) {
                if ($scaleCode === ReportAccess::SCALE_EQ_60 && ! $this->eq60AttemptMatchesActiveRelease($attempt, $result)) {
                    return $this->serviceUnavailable(
                        'EQ_60_HISTORICAL_RELEASE_UNAVAILABLE',
                        'historical EQ_60 content release is unavailable.'
                    );
                }
                $this->enqueueSnapshotBuild($effectiveOrgId, $attempt, $result, $forceRefresh);

                return $this->responsePayload(
                    $locked,
                    $reportAccessLevel,
                    $variant,
                    $viewPolicy,
                    [],
                    $paywall,
                    [
                        'generating' => true,
                        'snapshot_error' => false,
                        'retry_after_seconds' => self::SNAPSHOT_RETRY_AFTER_SECONDS,
                        'snapshot_status' => 'pending',
                    ],
                    $modulesAllowed,
                    $modulesOffered,
                    $modulesPreview,
                    $normsPayload,
                    $qualityPayload,
                    $isMbtiContract,
                    accessSource: $accessSource,
                    freeFullReportMode: $freeFullReportMode,
                    paywallSuppressed: $paywallSuppressed
                );
            }

            if ($snapshotRow) {
                $snapshotStatus = strtolower(trim((string) ($snapshotRow->status ?? '')));
                if (in_array($snapshotStatus, ['pending', 'running'], true)) {
                    if ($allowLiveBuildFallbackForSnapshot) {
                        $snapshotRow = null;
                    } else {
                        return $this->responsePayload(
                            $locked,
                            $reportAccessLevel,
                            $variant,
                            $viewPolicy,
                            [],
                            $paywall,
                            [
                                'generating' => true,
                                'snapshot_error' => false,
                                'retry_after_seconds' => self::SNAPSHOT_RETRY_AFTER_SECONDS,
                                'snapshot_status' => $snapshotStatus,
                            ],
                            $modulesAllowed,
                            $modulesOffered,
                            $modulesPreview,
                            $normsPayload,
                            $qualityPayload,
                            $isMbtiContract,
                            accessSource: $accessSource,
                            freeFullReportMode: $freeFullReportMode,
                            paywallSuppressed: $paywallSuppressed
                        );
                    }
                }

                if ($snapshotRow && $snapshotStatus === 'failed') {
                    if ($allowLiveBuildFallbackForSnapshot) {
                        $snapshotRow = null;
                    } else {
                        return $this->serviceUnavailable(
                            'REPORT_SNAPSHOT_FAILED',
                            'report snapshot generation failed.'
                        );
                    }
                }

                if ($snapshotRow && $snapshotStatus !== 'ready') {
                    if ($allowLiveBuildFallbackForSnapshot) {
                        $snapshotRow = null;
                    } else {
                        Log::warning('[REPORT] snapshot_status_unknown', [
                            'org_id' => $effectiveOrgId,
                            'attempt_id' => $attemptId,
                            'status' => $snapshotStatus !== '' ? $snapshotStatus : null,
                            'strict_mode' => $snapshotStrictMode,
                            'variant' => $variant,
                            'source' => 'report_gatekeeper',
                        ]);

                        return $this->responsePayload(
                            $locked,
                            $reportAccessLevel,
                            $variant,
                            $viewPolicy,
                            [],
                            $paywall,
                            [
                                'generating' => false,
                                'snapshot_error' => true,
                                'retry_after_seconds' => self::SNAPSHOT_RETRY_AFTER_SECONDS,
                                'snapshot_status' => $snapshotStatus !== '' ? $snapshotStatus : null,
                                'snapshot_status_unknown' => true,
                            ],
                            $modulesAllowed,
                            $modulesOffered,
                            $modulesPreview,
                            $normsPayload,
                            $qualityPayload,
                            $isMbtiContract,
                            accessSource: $accessSource,
                            freeFullReportMode: $freeFullReportMode,
                            paywallSuppressed: $paywallSuppressed
                        );
                    }
                }

                if ($snapshotRow) {
                    $report = $this->snapshotReportForVariant($snapshotRow, $renderVariant);
                    $snapshotLocaleMismatch = false;
                    if ($localeSpecificLiveRender && $this->reportLocale($report) !== $requestedReportLocale) {
                        $report = [];
                        $snapshotLocaleMismatch = true;
                    }

                    if ($report !== []) {
                        return $this->responsePayload(
                            $locked,
                            $reportAccessLevel,
                            $variant,
                            $viewPolicy,
                            $report,
                            $paywall,
                            [],
                            $modulesAllowed,
                            $modulesOffered,
                            $modulesPreview,
                            $normsPayload,
                            $qualityPayload,
                            $isMbtiContract,
                            accessSource: $accessSource,
                            freeFullReportMode: $freeFullReportMode,
                            paywallSuppressed: $paywallSuppressed
                        );
                    }

                    if ($snapshotStrictMode && ! $snapshotLocaleMismatch) {
                        $this->enqueueSnapshotBuild($effectiveOrgId, $attempt, $result);

                        return $this->responsePayload(
                            $locked,
                            $reportAccessLevel,
                            $variant,
                            $viewPolicy,
                            [],
                            $paywall,
                            [
                                'generating' => true,
                                'snapshot_error' => false,
                                'retry_after_seconds' => self::SNAPSHOT_RETRY_AFTER_SECONDS,
                                'snapshot_status' => 'pending',
                            ],
                            $modulesAllowed,
                            $modulesOffered,
                            $modulesPreview,
                            $normsPayload,
                            $qualityPayload,
                            $isMbtiContract,
                            accessSource: $accessSource,
                            freeFullReportMode: $freeFullReportMode,
                            paywallSuppressed: $paywallSuppressed
                        );
                    }
                }
            }
        }

        if ($snapshotStrictMode && ! $allowLiveBuildFallbackForSnapshot && $unlockStage !== ReportAccess::UNLOCK_STAGE_PARTIAL) {
            return $this->responsePayload(
                $locked,
                $reportAccessLevel,
                $variant,
                $viewPolicy,
                [],
                $paywall,
                [
                    'generating' => true,
                    'snapshot_error' => false,
                    'retry_after_seconds' => self::SNAPSHOT_RETRY_AFTER_SECONDS,
                    'snapshot_status' => 'pending',
                ],
                $modulesAllowed,
                $modulesOffered,
                $modulesPreview,
                $normsPayload,
                $qualityPayload,
                $isMbtiContract,
                accessSource: $accessSource,
                freeFullReportMode: $freeFullReportMode,
                paywallSuppressed: $paywallSuppressed
            );
        }

        $built = $this->buildReportVariant(
            $scaleCode,
            $attempt,
            $result,
            $renderVariant,
            $modulesAllowed,
            $modulesPreview,
            $requestedReportLocale
        );
        if (! ($built['ok'] ?? false)) {
            return $built;
        }

        $report = $built['report'] ?? [];
        if (! is_array($report)) {
            return $this->serverError('REPORT_FAILED', 'report generation failed.');
        }

        // Non-MBTI reports are still built by GenericReportBuilder. Re-apply teaser
        // masking when locked to avoid exposing full payload to unpaid users.
        if ($locked && ! in_array(strtoupper($scaleCode), ['MBTI', 'BIG5_OCEAN', 'CLINICAL_COMBO_68', 'SDS_20', 'EQ_60', 'ENNEAGRAM', 'RIASEC'], true)) {
            $report = $this->applyTeaser($report, $viewPolicy);
        }

        if ($shouldUseSnapshot && $renderVariant === ReportAccess::VARIANT_FULL && ! $localeSpecificLiveRender) {
            $reportFreeBuilt = $this->buildReportVariant(
                $scaleCode,
                $attempt,
                $result,
                ReportAccess::VARIANT_FREE,
                ReportAccess::defaultModulesAllowedForLocked($scaleCode),
                $modulesPreview,
                $requestedReportLocale
            );
            $reportFree = is_array($reportFreeBuilt['report'] ?? null) ? $reportFreeBuilt['report'] : [];
            $this->upsertSnapshotVariants($effectiveOrgId, $attempt, $result, $reportFree, $report);
        }

        return $this->responsePayload(
            $locked,
            $reportAccessLevel,
            $variant,
            $viewPolicy,
            $report,
            $paywall,
            [],
            $modulesAllowed,
            $modulesOffered,
            $modulesPreview,
            $normsPayload,
            $qualityPayload,
            $isMbtiContract,
            accessSource: $accessSource,
            freeFullReportMode: $freeFullReportMode,
            paywallSuppressed: $paywallSuppressed
        );
    }

    private function resolveSubject(
        int $orgId,
        string $attemptId,
        ?string $userId,
        ?string $anonId,
        ?string $role,
        bool $forceSystemAccess
    ): array {
        $actor = ReportAccessActor::from($userId, $anonId, $role);

        if ($this->shouldUseSystemAccess($role, $forceSystemAccess)) {
            $attempt = $this->subjects->findAttemptForSystem(max(0, $orgId), $attemptId);
            if (! $attempt instanceof Attempt) {
                return $this->notFound('ATTEMPT_NOT_FOUND', 'attempt not found.');
            }

            $effectiveOrgId = (int) ($attempt->org_id ?? 0);
            $result = $this->subjects->findResultForRealm($effectiveOrgId, $attemptId);
            if (! $result instanceof Result) {
                return $this->notFound('RESULT_NOT_FOUND', 'result not found.');
            }

            return [
                'ok' => true,
                'attempt' => $attempt,
                'result' => $result,
                'org_id' => $effectiveOrgId,
            ];
        }

        $attempt = $this->subjects->findAttemptForCurrentContext($attemptId, $actor);
        if (! $attempt instanceof Attempt) {
            return $this->notFound('ATTEMPT_NOT_FOUND', 'attempt not found.');
        }

        $effectiveOrgId = (int) ($attempt->org_id ?? 0);
        $result = $this->subjects->findResultForRealm($effectiveOrgId, $attemptId);
        if (! $result instanceof Result) {
            return $this->notFound('RESULT_NOT_FOUND', 'result not found.');
        }

        return [
            'ok' => true,
            'attempt' => $attempt,
            'result' => $result,
            'org_id' => $effectiveOrgId,
        ];
    }

    private function shouldUseSystemAccess(?string $role, bool $forceSystemAccess): bool
    {
        if ($forceSystemAccess) {
            return true;
        }

        $normalizedRole = strtolower(trim((string) $role));

        return $normalizedRole === 'system';
    }

    private function shouldForceFreeOnly(string $scaleCode, string $paywallMode, Attempt $attempt): bool
    {
        $scaleCode = strtoupper(trim($scaleCode));
        $freeByPaywallMode = in_array($paywallMode, [ScaleRolloutGate::PAYWALL_FREE_ONLY, ScaleRolloutGate::PAYWALL_OFF], true);

        if ($scaleCode === ReportAccess::SCALE_BIG5_OCEAN) {
            return $freeByPaywallMode || ! $this->bigFiveReportUnlockRollout()->allows($attempt);
        }

        if (in_array($scaleCode, [ReportAccess::SCALE_EQ_60, ReportAccess::SCALE_RIASEC], true)) {
            return true;
        }

        return $freeByPaywallMode;
    }

    /**
     * @param  array<string,mixed>  $viewPolicy
     * @return array<string,mixed>
     */
    private function eq60AllFreeViewPolicy(array $viewPolicy): array
    {
        $viewPolicy['free_sections'] = ReportAccess::eq60FreeSectionKeys();
        $viewPolicy['blur_others'] = false;
        $viewPolicy['teaser_percent'] = 0.0;
        $viewPolicy['upgrade_sku'] = null;

        return $viewPolicy;
    }

    /**
     * @param  array<string,mixed>  $paywall
     * @param  array<string,mixed>  $viewPolicy
     * @return array<string,mixed>
     */
    private function eq60AllFreePaywall(array $paywall, array $viewPolicy): array
    {
        $paywall['offers'] = [];
        $paywall['upgrade_sku'] = null;
        $paywall['upgrade_sku_effective'] = null;
        $paywall['view_policy'] = $viewPolicy;

        return $paywall;
    }

    /**
     * @return array{0:array<string,mixed>,1:array<string,mixed>}
     */
    private function suppressPaywall(array $paywall, array $viewPolicy): array
    {
        $viewPolicy['blur_others'] = false;
        $viewPolicy['teaser_percent'] = 0.0;
        $viewPolicy['upgrade_sku'] = null;

        return [
            $this->eq60AllFreePaywall($paywall, $viewPolicy),
            $viewPolicy,
        ];
    }

    private function canUseAttemptScopedPaidModules(?string $userId, ?string $anonId, ?string $role): bool
    {
        if (trim((string) $userId) !== '' || trim((string) $anonId) !== '') {
            return true;
        }

        return strtolower(trim((string) $role)) === 'system';
    }

    private function upsertSnapshotVariants(
        int $orgId,
        Attempt $attempt,
        Result $result,
        array $reportFree,
        array $reportFull
    ): void {
        try {
            $scaleCode = strtoupper((string) ($attempt->scale_code ?? $result->scale_code ?? 'MBTI'));
            $reportFullJson = json_encode($reportFull, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $reportFreeJson = json_encode($reportFree, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($reportFullJson === false || $reportFreeJson === false) {
                return;
            }

            $attemptId = (string) ($attempt->id ?? '');
            if ($attemptId === '') {
                return;
            }

            $now = now();
            $row = [
                'org_id' => $orgId,
                'attempt_id' => $attemptId,
                'order_no' => null,
                'scale_code' => $scaleCode,
                'pack_id' => (string) ($attempt->pack_id ?? $result->pack_id ?? ''),
                'dir_version' => (string) ($attempt->dir_version ?? $result->dir_version ?? ''),
                'scoring_spec_version' => $attempt->scoring_spec_version ?? $result->scoring_spec_version ?? null,
                'report_engine_version' => 'v1.2',
                'snapshot_version' => 'v1',
                'report_json' => $reportFullJson,
                'report_free_json' => $reportFreeJson,
                'report_full_json' => $reportFullJson,
                'status' => 'ready',
                'last_error' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            DB::table('report_snapshots')->insertOrIgnore($row);

            $updates = $row;
            unset($updates['created_at']);
            DB::table('report_snapshots')
                ->where('org_id', $orgId)
                ->where('attempt_id', $attemptId)
                ->update($updates);
        } catch (\Throwable $e) {
            Log::warning('[REPORT] snapshot_variant_upsert_failed', [
                'org_id' => $orgId,
                'attempt_id' => (string) ($attempt->id ?? ''),
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function buildReportVariant(
        string $scaleCode,
        Attempt $attempt,
        Result $result,
        string $variant,
        array $modulesAllowed = [],
        array $modulesPreview = [],
        ?string $reportLocale = null
    ): array {
        try {
            $composed = $this->composerRegistry->composeVariant(
                $scaleCode,
                $attempt,
                $result,
                $variant,
                [
                    'org_id' => (int) ($attempt->org_id ?? 0),
                    'variant' => $variant,
                    'report_access_level' => match (ReportAccess::normalizeVariant($variant)) {
                        ReportAccess::VARIANT_PARTIAL => ReportAccess::REPORT_ACCESS_PARTIAL,
                        ReportAccess::VARIANT_FULL => ReportAccess::REPORT_ACCESS_FULL,
                        default => ReportAccess::REPORT_ACCESS_FREE,
                    },
                    'modules_allowed' => $modulesAllowed,
                    'modules_preview' => $modulesPreview,
                    ...($reportLocale !== null ? ['locale' => $reportLocale] : []),
                ]
            );
            if (! ($composed['ok'] ?? false)) {
                return [
                    'ok' => false,
                    'error' => (string) ($composed['error'] ?? 'REPORT_FAILED'),
                    'message' => (string) ($composed['message'] ?? 'report generation failed.'),
                    'status' => (int) ($composed['status'] ?? 500),
                ];
            }

            $report = $composed['report'] ?? null;

            return is_array($report)
                ? ['ok' => true, 'report' => $report]
                : [
                    'ok' => false,
                    'error' => 'REPORT_FAILED',
                    'message' => 'report generation failed.',
                    'status' => 500,
                ];
        } catch (\Throwable $e) {
            Log::error('[KEY] report_gatekeeper_build_failed', [
                'org_id' => (int) ($attempt->org_id ?? 0),
                'attempt_id' => (string) ($attempt->id ?? ''),
                'scale_code' => $scaleCode,
                'exception' => $e,
            ]);

            throw $e;
        }
    }

    private function decodeReportJson(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);

            return is_array($decoded) ? $decoded : [];
        }

        return [];
    }

    private function normalizeReportLocale(?string $locale): ?string
    {
        $locale = strtolower(trim((string) $locale));
        if ($locale === '') {
            return null;
        }

        return str_starts_with($locale, 'zh') ? 'zh-CN' : 'en';
    }

    /**
     * @param  array<string,mixed>  $report
     */
    private function reportLocale(array $report): ?string
    {
        return $this->normalizeReportLocale((string) ($report['locale'] ?? ''));
    }

    private function snapshotReportForVariant(object $snapshotRow, string $variant): array
    {
        if (ReportAccess::normalizeVariant($variant) === ReportAccess::VARIANT_FREE) {
            return $this->markLegacyPrivateResultSnapshot(
                $this->decodeReportJson($snapshotRow->report_free_json ?? null),
                $snapshotRow,
            );
        }

        $report = $this->decodeReportJson($snapshotRow->report_full_json ?? null);
        if ($report !== []) {
            return $this->markLegacyPrivateResultSnapshot($report, $snapshotRow);
        }

        return $this->markLegacyPrivateResultSnapshot(
            $this->decodeReportJson($snapshotRow->report_json ?? null),
            $snapshotRow,
        );
    }

    /** @param array<string,mixed> $report @return array<string,mixed> */
    private function markLegacyPrivateResultSnapshot(array $report, object $snapshotRow): array
    {
        $scaleCode = strtoupper(trim((string) ($snapshotRow->scale_code ?? '')));
        if ($report === []) {
            return $report;
        }

        if ($scaleCode === 'BIG5_OCEAN' && ! is_array(data_get($report, '_meta.big5_private_result_authority'))) {
            data_set($report, '_meta.big5_private_result_authority', [
                'schema_version' => 'fap.big5.private_result_authority.v1',
                'mode' => 'immutable_legacy_snapshot',
                'locale' => (string) ($report['locale'] ?? ''),
                'source_hash' => '',
                'compiled_hash' => '',
            ]);
        }
        if ($scaleCode === 'RIASEC' && ! is_array(data_get($report, '_meta.riasec_private_result_authority'))) {
            data_set($report, '_meta.riasec_private_result_authority', [
                'schema_version' => 'fap.riasec.private_result_authority.v1',
                'authority_id' => '',
                'mode' => 'immutable_legacy_snapshot',
                'locale' => (string) ($report['locale'] ?? ''),
                'source_hash' => '',
                'compiled_hash' => '',
            ]);
        }
        if ($scaleCode === 'ENNEAGRAM' && ! is_array(data_get($report, '_meta.enneagram_private_result_authority'))) {
            data_set($report, '_meta.enneagram_private_result_authority', [
                'schema_version' => 'fap.enneagram.private_result_authority.v1',
                'authority_id' => '',
                'mode' => 'immutable_legacy_snapshot',
                'locale' => (string) ($report['locale'] ?? ''),
                'release_id' => '',
                'source_hash' => '',
                'compiled_hash' => '',
            ]);
        }
        if ($scaleCode === 'EQ_60' && ! is_array(data_get($report, '_meta.eq60_private_result_authority'))) {
            data_set($report, '_meta.eq60_private_result_authority', [
                'schema_version' => 'fap.eq60.private_result_authority.v1',
                'authority_id' => '',
                'mode' => 'immutable_legacy_snapshot',
                'locale' => (string) ($report['locale'] ?? ''),
                'release_id' => '',
                'source_hash' => '',
                'compiled_hash' => '',
            ]);
        }

        return $report;
    }

    /** @param array<string,mixed> $report @return array<string,mixed> */
    private function markLegacyBigFiveSnapshot(array $report, object $snapshotRow): array
    {
        return $this->markLegacyPrivateResultSnapshot($report, $snapshotRow);
    }

    private function strictSnapshotModeEnabled(): bool
    {
        return (bool) config('fap.features.report_snapshot_strict_v2', false)
            || (bool) config('fap.features.submit_async_v2', false);
    }

    private function resolveAccessSource(
        bool $freeFullReportMode,
        bool $freeOnlyGrantsFull,
        bool $localeGrantsFullFree,
        bool $hasEntitlementFullAccess
    ): string {
        if ($freeFullReportMode) {
            return 'free_full_report_mode';
        }

        if ($freeOnlyGrantsFull) {
            return 'scale_free_only';
        }

        if ($localeGrantsFullFree) {
            return 'freemium_locale_policy';
        }

        return $hasEntitlementFullAccess ? 'payment' : 'none';
    }

    /**
     * @return list<string>
     */
    private function fullRuntimeModulesForScale(string $scaleCode): array
    {
        return $scaleCode === ReportAccess::SCALE_EQ_60
            ? ReportAccess::eq60AllRuntimeModules()
            : ReportAccess::normalizeModules(array_merge(
                ReportAccess::defaultModulesAllowedForLocked($scaleCode),
                ReportAccess::allDefaultModulesOffered($scaleCode)
            ));
    }

    private function enqueueSnapshotBuild(
        int $orgId,
        Attempt $attempt,
        Result $result,
        bool $forceRefresh = false
    ): void {
        $attemptId = trim((string) ($attempt->id ?? ''));
        if ($attemptId === '') {
            return;
        }

        try {
            $queued = $this->snapshotStore->seedPendingSnapshot($orgId, $attemptId, null, [
                'scale_code' => strtoupper(trim((string) ($attempt->scale_code ?? $result->scale_code ?? ''))),
                'scale_code_v2' => strtoupper(trim((string) ($attempt->scale_code_v2 ?? $result->scale_code_v2 ?? ''))),
                'scale_uid' => trim((string) ($attempt->scale_uid ?? $result->scale_uid ?? '')),
                'pack_id' => (string) ($attempt->pack_id ?? $result->pack_id ?? ''),
                'dir_version' => (string) ($attempt->dir_version ?? $result->dir_version ?? ''),
                'scoring_spec_version' => (string) ($attempt->scoring_spec_version ?? $result->scoring_spec_version ?? ''),
            ], $forceRefresh);

            if (! $queued) {
                return;
            }

            GenerateReportSnapshotJob::dispatch(
                $orgId,
                $attemptId,
                'report_api',
                null
            )->afterCommit();
        } catch (\Throwable $e) {
            Log::warning('[REPORT] snapshot_queue_failed', [
                'org_id' => $orgId,
                'attempt_id' => $attemptId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function eq60AttemptMatchesActiveRelease(Attempt $attempt, Result $result): bool
    {
        $attemptHash = strtolower(trim((string) (
            data_get($attempt->calculation_snapshot_json, 'eq_60.content_manifest_hash')
            ?? data_get($result->result_json, 'normed_json.version_snapshot.content_manifest_hash')
            ?? data_get($result->result_json, 'version_snapshot.content_manifest_hash')
            ?? data_get($attempt->answers_summary_json, 'pack_release_manifest_hash')
            ?? ''
        )));
        if (preg_match('/\A[0-9a-f]{64}\z/', $attemptHash) !== 1) {
            return false;
        }

        try {
            $authority = app(\App\Services\Content\Eq60PackLoader::class)->authority(
                (string) ($attempt->dir_version ?? 'v1'),
                (string) ($attempt->locale ?? 'zh-CN'),
            );
        } catch (\Throwable) {
            return false;
        }

        return hash_equals($attemptHash, strtolower(trim((string) ($authority['compiled_hash'] ?? ''))));
    }

    private function responsePayload(
        bool $locked,
        string $accessLevel,
        string $variant,
        array $viewPolicy,
        array $report,
        array $paywall = [],
        array $meta = [],
        array $modulesAllowed = [],
        array $modulesOffered = [],
        array $modulesPreview = [],
        array $norms = [],
        array $quality = [],
        bool $isMbtiContract = false,
        ?string $unlockStage = null,
        ?string $unlockSource = null,
        string $accessSource = 'none',
        bool $freeFullReportMode = false,
        bool $paywallSuppressed = false
    ): array {
        $generating = (bool) ($meta['generating'] ?? false);
        $snapshotError = (bool) ($meta['snapshot_error'] ?? false);
        $retryAfterSeconds = isset($meta['retry_after_seconds']) ? (int) $meta['retry_after_seconds'] : null;
        if ($report !== []) {
            if ($isMbtiContract) {
                $report['recommended_reads'] = is_array($report['recommended_reads'] ?? null)
                    ? array_values($report['recommended_reads'])
                    : [];
            } else {
                unset($report['recommended_reads']);

                if (is_array($report['layers'] ?? null)) {
                    unset($report['layers']['identity']);
                }
            }
        }

        $normalizedAccessLevel = ReportAccess::normalizeReportAccessLevel($accessLevel);
        $normalizedUnlockStage = ReportAccess::normalizeUnlockStage(
            $unlockStage
                ?? match ($normalizedAccessLevel) {
                    ReportAccess::REPORT_ACCESS_PARTIAL => ReportAccess::UNLOCK_STAGE_PARTIAL,
                    ReportAccess::REPORT_ACCESS_FULL => ReportAccess::UNLOCK_STAGE_FULL,
                    default => ReportAccess::UNLOCK_STAGE_LOCKED,
                }
        );
        $payload = [
            'ok' => true,
            'generating' => $generating,
            'snapshot_error' => $snapshotError,
            'retry_after_seconds' => $retryAfterSeconds,
            'locked' => $locked,
            'access_level' => $normalizedAccessLevel,
            'variant' => ReportAccess::normalizeVariant($variant),
            'unlock_stage' => $normalizedUnlockStage,
            'unlock_source' => ReportAccess::normalizeUnlockSource($unlockSource ?? ReportAccess::UNLOCK_SOURCE_NONE),
            'access_source' => trim($accessSource) !== '' ? $accessSource : 'none',
            'free_full_report_mode' => $freeFullReportMode,
            'paywall_suppressed' => $paywallSuppressed,
            'upgrade_sku' => $paywall['upgrade_sku'] ?? ($viewPolicy['upgrade_sku'] ?? null),
            'upgrade_sku_effective' => $paywall['upgrade_sku_effective'] ?? ($viewPolicy['upgrade_sku'] ?? null),
            'offers' => $paywall['offers'] ?? [],
            'modules_allowed' => ReportAccess::normalizeModules($modulesAllowed),
            'modules_offered' => ReportAccess::normalizeModules($modulesOffered),
            'modules_preview' => ReportAccess::normalizeModules($modulesPreview),
            'view_policy' => $viewPolicy,
            'meta' => $meta,
            'norms' => $norms,
            'quality' => $quality,
            'report' => $report,
        ];

        if (isset($paywall[FreemiumLocalePolicy::PAYLOAD_KEY]) && is_array($paywall[FreemiumLocalePolicy::PAYLOAD_KEY])) {
            $payload[FreemiumLocalePolicy::PAYLOAD_KEY] = $paywall[FreemiumLocalePolicy::PAYLOAD_KEY];
        }

        if ($isMbtiContract) {
            $payload['cta'] = $this->offerResolver->buildCtaPayload($paywall, $locked);
        }

        return $payload;
    }

    private function loadCommercialSpecForAttempt(Attempt $attempt, Result $result): array
    {
        try {
            $scaleCode = strtoupper(trim((string) ($attempt->scale_code ?? $result->scale_code ?? '')));
            $scaleCodeV2 = strtoupper(trim((string) ($attempt->scale_code_v2 ?? $result->scale_code_v2 ?? '')));
            $region = trim((string) ($attempt->region ?? config('content_packs.default_region', '')));
            $locale = trim((string) ($attempt->locale ?? config('content_packs.default_locale', '')));
            $version = trim((string) ($attempt->content_package_version ?? $result->content_package_version ?? ''));
            $dirVersion = trim((string) ($attempt->dir_version ?? $result->dir_version ?? ''));

            if (! $this->isMbtiReportContractEnabled($scaleCode, $scaleCodeV2)) {
                return [];
            }

            if ($scaleCode === '' || $region === '' || $locale === '' || $version === '') {
                return [];
            }

            /** @var ContentPackResolver $resolver */
            $resolver = app(ContentPackResolver::class);
            $resolved = $resolver->resolve($scaleCode, $region, $locale, $version, $dirVersion !== '' ? $dirVersion : null);
            $store = new ContentStore($this->resolvedPackToContentPackChain($resolved), [], $dirVersion);

            return $store->loadCommercialSpec();
        } catch (\Throwable $e) {
            Log::warning('[REPORT] commercial_spec_load_failed', [
                'attempt_id' => (string) ($attempt->id ?? ''),
                'scale_code' => (string) ($attempt->scale_code ?? ''),
                'error' => $e->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * @return array<int, ContentPack>
     */
    private function resolvedPackToContentPackChain(ResolvedPack $resolved): array
    {
        $makePack = static function (array $manifest, string $baseDir): ContentPack {
            return new ContentPack(
                packId: (string) ($manifest['pack_id'] ?? ''),
                scaleCode: (string) ($manifest['scale_code'] ?? ''),
                region: (string) ($manifest['region'] ?? ''),
                locale: (string) ($manifest['locale'] ?? ''),
                version: (string) ($manifest['content_package_version'] ?? ''),
                basePath: $baseDir,
                manifest: $manifest,
            );
        };

        $chain = [
            $makePack(is_array($resolved->manifest ?? null) ? $resolved->manifest : [], (string) ($resolved->baseDir ?? '')),
        ];

        foreach ($resolved->fallbackChain ?? [] as $fallback) {
            if (! is_array($fallback)) {
                continue;
            }

            $manifest = is_array($fallback['manifest'] ?? null) ? $fallback['manifest'] : [];
            $baseDir = (string) ($fallback['base_dir'] ?? '');
            if ($manifest === [] || $baseDir === '') {
                continue;
            }

            $chain[] = $makePack($manifest, $baseDir);
        }

        return $chain;
    }

    private function isMbtiReportContractEnabled(?string $scaleCode, ?string $scaleCodeV2 = null): bool
    {
        $normalizedScaleCode = strtoupper(trim((string) $scaleCode));
        $normalizedScaleCodeV2 = strtoupper(trim((string) $scaleCodeV2));

        return $normalizedScaleCode === 'MBTI'
            || $normalizedScaleCodeV2 === 'MBTI_PERSONALITY_TEST_16_TYPES';
    }

    /**
     * @return array{norms:array<string,mixed>,quality:array<string,mixed>}
     */
    private function extractScoreContract(Result $result): array
    {
        $payload = is_array($result->result_json ?? null) ? $result->result_json : [];
        $topLevelQuality = is_array($payload['quality'] ?? null) ? $payload['quality'] : [];
        $candidates = [
            $payload['normed_json'] ?? null,
            $payload['breakdown_json']['score_result'] ?? null,
            $payload['axis_scores_json']['score_result'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if (! is_array($candidate)) {
                continue;
            }

            $norms = is_array($candidate['norms'] ?? null) ? $candidate['norms'] : [];
            $quality = is_array($candidate['quality'] ?? null) ? $candidate['quality'] : [];
            if ($norms === [] && $quality === [] && $topLevelQuality === []) {
                continue;
            }

            return [
                'norms' => $norms,
                'quality' => $topLevelQuality !== [] ? $topLevelQuality : $quality,
            ];
        }

        return [
            'norms' => [],
            'quality' => $topLevelQuality,
        ];
    }

    private function badRequest(string $code, string $message): array
    {
        return [
            'ok' => false,
            'error' => $code,
            'message' => $message,
        ];
    }

    private function notFound(string $code, string $message): array
    {
        return [
            'ok' => false,
            'error' => $code,
            'message' => $message,
        ];
    }

    private function serverError(string $code, string $message): array
    {
        return [
            'ok' => false,
            'error' => $code,
            'message' => $message,
            'status' => 500,
        ];
    }

    private function serviceUnavailable(string $code, string $message): array
    {
        return [
            'ok' => false,
            'error' => $code,
            'message' => $message,
            'status' => 503,
        ];
    }
}
