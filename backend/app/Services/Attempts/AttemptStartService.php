<?php

namespace App\Services\Attempts;

use App\DTO\Attempts\StartAttemptDTO;
use App\Exceptions\Api\ApiProblemException;
use App\Models\Attempt;
use App\Services\Analytics\EventRecorder;
use App\Services\Analytics\MbtiLandingAttribution;
use App\Services\Analytics\MeasurementAttributionDimensions;
use App\Services\Assessment\Jung\JungBank;
use App\Services\BigFive\BigFiveFormCatalog;
use App\Services\Commerce\ComplimentaryReportAccess;
use App\Services\Commerce\MainstreamReportPurchase;
use App\Services\Content\BigFivePackLoader;
use App\Services\Content\ClinicalComboPackLoader;
use App\Services\Content\ContentPacksIndex;
use App\Services\Content\EnneagramPackLoader;
use App\Services\Content\Eq60PackLoader;
use App\Services\Content\RiasecPackLoader;
use App\Services\Content\Sds20PackLoader;
use App\Services\Enneagram\EnneagramFormCatalog;
use App\Services\Eq\Eq60FormCatalog;
use App\Services\Iq\IqOwnerOriginal30BankService;
use App\Services\Mbti\MbtiFormCatalog;
use App\Services\Observability\BigFiveTelemetry;
use App\Services\Observability\ClinicalComboTelemetry;
use App\Services\Observability\Sds20Telemetry;
use App\Services\Riasec\RiasecFormCatalog;
use App\Services\Scale\ScaleCodeInputGuard;
use App\Services\Scale\ScaleCodeResponseProjector;
use App\Services\Scale\ScaleIdentityRuntimePolicy;
use App\Services\Scale\ScaleIdentityWriteProjector;
use App\Services\Scale\ScaleRegistry;
use App\Services\Scale\ScaleRolloutGate;
use App\Support\OrgContext;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class AttemptStartService
{
    private const START_REUSE_LOCK_TTL_SECONDS = 5;

    private const START_REUSE_LOCK_WAIT_SECONDS = 2;

    public function __construct(
        private ScaleRegistry $registry,
        private ContentPacksIndex $packsIndex,
        private BigFivePackLoader $bigFivePackLoader,
        private ClinicalComboPackLoader $clinicalPackLoader,
        private Sds20PackLoader $sds20PackLoader,
        private Eq60PackLoader $eq60PackLoader,
        private AttemptRateLimitService $attemptRateLimitService,
        private AttemptProgressService $progressService,
    ) {}

    public function start(OrgContext $ctx, StartAttemptDTO $dto, ?string $purchaseGuest = null): array
    {
        $orgId = $ctx->orgId() ?? 0;

        $requestedScaleCode = strtoupper(trim((string) $dto->scaleCode));
        if ($requestedScaleCode === '') {
            throw new ApiProblemException(400, 'VALIDATION_FAILED', 'scale_code is required.');
        }
        $this->inputGuard()->assertAccepted($requestedScaleCode);

        $row = $this->registry->getByCode($requestedScaleCode, $orgId);
        if (! $row) {
            throw new ApiProblemException(404, 'NOT_FOUND', 'scale not found.');
        }
        $scaleCode = strtoupper(trim((string) ($row['code'] ?? $requestedScaleCode)));
        $writeProjector = $this->identityWriteProjector();
        $projectedIdentity = $writeProjector->projectFromCodes($scaleCode);
        $projectedFromRequestedCode = $writeProjector->projectFromCodes(
            $requestedScaleCode,
            $projectedIdentity['scale_code_v2'] ?? null,
            $projectedIdentity['scale_uid'] ?? null
        );
        $scaleCodeV2 = strtoupper(trim((string) (
            $projectedFromRequestedCode['scale_code_v2']
                ?? $projectedIdentity['scale_code_v2']
                ?? $scaleCode
        )));
        if ($scaleCodeV2 === '') {
            $scaleCodeV2 = $scaleCode;
        }
        $scaleUid = $projectedFromRequestedCode['scale_uid'] ?? $projectedIdentity['scale_uid'] ?? null;

        $region = (string) ($dto->region ?? $row['default_region'] ?? config('content_packs.default_region', ''));
        $locale = (string) ($dto->locale ?? $row['default_locale'] ?? config('content_packs.default_locale', ''));

        $anonId = trim((string) ($dto->anonId ?? $ctx->anonId() ?? ''));
        if ($anonId === '') {
            $anonId = 'anon_'.Str::uuid();
        }
        $resumeToken = trim((string) ($dto->resumeToken ?? ''));
        $tokenBoundAnonId = trim((string) ($ctx->anonId() ?? ''));
        $hasAnonSessionProof = $ctx->userId() === null
            && $tokenBoundAnonId !== ''
            && hash_equals($tokenBoundAnonId, $anonId);

        ScaleRolloutGate::assertEnabled($scaleCode, $row, $region, $anonId);

        if ($dto->release !== null) {
            app(AttemptReleaseService::class)->requireCompiledSource($scaleCode);
        }
        $packId = (string) ($row['default_pack_id'] ?? '');
        $dirVersion = (string) ($row['default_dir_version'] ?? '');
        $registryPackId = $packId;
        $registryDirVersion = $dirVersion;
        $resolvedFormCode = null;
        $resolvedNormVersion = null;
        $resolvedScoringSpecVersion = null;
        $resolvedQualityVersion = null;
        $resolvedQuestionCount = null;
        $resolvedMeasurementContractVersion = null;
        $resolvedScoreSpaceVersion = null;
        $resolvedCompareCompatibilityGroup = null;
        $contentPackageVersion = '';

        if (strtoupper($scaleCode) === 'MBTI') {
            try {
                $resolvedForm = $this->mbtiFormCatalog()->resolve($dto->formCode, $packId);
            } catch (ApiProblemException $e) {
                if ($e->errorCode() === 'CONTENT_PACK_ERROR') {
                    Log::error('QUESTIONS_INDEX_FIND_FAILED', [
                        'pack_id' => $registryPackId,
                        'dir_version' => $registryDirVersion,
                        'questions_path' => '',
                        'exception_message' => $e->getMessage(),
                        'json_error' => json_last_error_msg(),
                    ]);
                }

                throw $e;
            }
            $packId = (string) ($resolvedForm['pack_id'] ?? $packId);
            $dirVersion = (string) ($resolvedForm['dir_version'] ?? $dirVersion);
            $contentPackageVersion = (string) ($resolvedForm['content_package_version'] ?? '');
            $resolvedFormCode = (string) ($resolvedForm['form_code'] ?? 'mbti_144');
            $resolvedNormVersion = trim((string) ($resolvedForm['norm_version'] ?? ''));
            $resolvedScoringSpecVersion = trim((string) ($resolvedForm['scoring_spec_version'] ?? ''));
            $resolvedQualityVersion = trim((string) ($resolvedForm['quality_version'] ?? ''));
            $resolvedQuestionCount = (int) ($resolvedForm['question_count'] ?? 0);
        } elseif (strtoupper($scaleCode) === 'BIG5_OCEAN') {
            $resolvedForm = $this->bigFiveFormCatalog()->resolveActive($dto->formCode, $packId);
            $packId = (string) ($resolvedForm['pack_id'] ?? $packId);
            $dirVersion = (string) ($resolvedForm['dir_version'] ?? $dirVersion);
            $contentPackageVersion = (string) ($resolvedForm['content_package_version'] ?? '');
            $resolvedFormCode = (string) ($resolvedForm['form_code'] ?? 'big5_90');
            $resolvedNormVersion = trim((string) ($resolvedForm['norm_version'] ?? ''));
            $resolvedScoringSpecVersion = trim((string) ($resolvedForm['scoring_spec_version'] ?? ''));
            $resolvedQualityVersion = trim((string) ($resolvedForm['quality_version'] ?? ''));
            $resolvedQuestionCount = (int) ($resolvedForm['question_count'] ?? 0);
        } elseif (strtoupper($scaleCode) === 'ENNEAGRAM') {
            $resolvedForm = $this->enneagramFormCatalog()->resolveActive($dto->formCode, $packId);
            $packId = (string) ($resolvedForm['pack_id'] ?? $packId);
            $dirVersion = (string) ($resolvedForm['dir_version'] ?? $dirVersion);
            $contentPackageVersion = (string) ($resolvedForm['content_package_version'] ?? '');
            $resolvedFormCode = (string) ($resolvedForm['form_code'] ?? 'enneagram_likert_105');
            $resolvedNormVersion = trim((string) ($resolvedForm['norm_version'] ?? ''));
            $resolvedScoringSpecVersion = trim((string) ($resolvedForm['scoring_spec_version'] ?? ''));
            $resolvedQualityVersion = trim((string) ($resolvedForm['quality_version'] ?? ''));
            $resolvedQuestionCount = (int) ($resolvedForm['question_count'] ?? 0);
        } elseif (JungBank::supports($scaleCode)) {
            try {
                $bank = new JungBank($scaleCode);
            } catch (\RuntimeException|\JsonException|\ErrorException|\InvalidArgumentException $error) {
                if ($dto->release === null) {
                    throw $error;
                }
                throw new ApiProblemException(409, 'ASSESSMENT_RELEASE_UNAVAILABLE', 'Version source unavailable.');
            }
            $resolvedFormCode = $bank->data['formCode'];
            if ($dto->formCode !== null && $dto->formCode !== '' && $dto->formCode !== $resolvedFormCode) {
                throw new ApiProblemException(422, 'INVALID_FORM', 'Invalid Jung form.');
            }
            if ($dto->release === null && ! in_array($locale, ['zh-CN', 'en'], true)) {
                throw new ApiProblemException(422, 'INVALID_LOCALE', 'Unsupported Jung locale.');
            }
            $resolvedQuestionCount = count($bank->data['items']);
            $resolvedScoringSpecVersion = $bank->data['scoringVersion'];
            $contentPackageVersion = $bank->data['itemBankVersion'];
        } elseif (strtoupper($scaleCode) === 'RIASEC') {
            $resolvedForm = $this->riasecFormCatalog()->resolve($dto->formCode, $packId);
            if (config('content_packs.riasec_forms.forms.'.$resolvedForm['form_code'].'.accepts_new_attempts', true) === false) {
                throw new ApiProblemException(410, 'FORM_RETIRED', 'This assessment form no longer accepts new attempts.');
            }
            $packId = (string) ($resolvedForm['pack_id'] ?? $packId);
            $dirVersion = (string) ($resolvedForm['dir_version'] ?? $dirVersion);
            $contentPackageVersion = (string) ($resolvedForm['content_package_version'] ?? '');
            $resolvedFormCode = (string) ($resolvedForm['form_code'] ?? 'riasec_60');
            $resolvedNormVersion = trim((string) ($resolvedForm['norm_version'] ?? ''));
            $resolvedScoringSpecVersion = trim((string) ($resolvedForm['scoring_spec_version'] ?? ''));
            $resolvedQualityVersion = trim((string) ($resolvedForm['quality_version'] ?? ''));
            $resolvedQuestionCount = (int) ($resolvedForm['question_count'] ?? 0);
            $resolvedMeasurementContractVersion = trim((string) ($resolvedForm['measurement_contract_version'] ?? ''));
            $resolvedScoreSpaceVersion = trim((string) ($resolvedForm['score_space_version'] ?? ''));
            $resolvedCompareCompatibilityGroup = trim((string) ($resolvedForm['compare_compatibility_group'] ?? ''));
        } elseif ($this->isEq60Scale($scaleCode)) {
            $resolvedForm = $this->eq60FormCatalog()->resolve($dto->formCode, $packId);
            $packId = (string) ($resolvedForm['pack_id'] ?? $packId);
            $dirVersion = (string) ($resolvedForm['dir_version'] ?? $dirVersion);
            $contentPackageVersion = (string) ($resolvedForm['content_package_version'] ?? '');
            $resolvedFormCode = (string) ($resolvedForm['form_code'] ?? '');
            $resolvedNormVersion = trim((string) ($resolvedForm['norm_version'] ?? ''));
            $resolvedScoringSpecVersion = trim((string) ($resolvedForm['scoring_spec_version'] ?? ''));
            $resolvedQualityVersion = trim((string) ($resolvedForm['quality_version'] ?? ''));
            $resolvedQuestionCount = (int) ($resolvedForm['question_count'] ?? 0);
        } elseif (strtoupper($scaleCode) === IqOwnerOriginal30BankService::LEGACY_SCALE_CODE
            || strtoupper($scaleCode) === IqOwnerOriginal30BankService::SCALE_CODE
        ) {
            $requestedBankId = is_array($dto->meta ?? null) ? (string) ($dto->meta['bank_id'] ?? '') : '';
            $iqForm = strtoupper(trim((string) ($dto->formCode ?: $requestedBankId)));
            $iqDefault = (string) config('content_packs.iq_forms.default_form_code');
            if ($iqDefault === IqOwnerOriginal30BankService::MIXED52_FORM_CODE) {
                if (in_array($iqForm, [IqOwnerOriginal30BankService::FORM_CODE, IqOwnerOriginal30BankService::MERGED_FORM_CODE], true)) {
                    throw new ApiProblemException(410, 'FORM_RETIRED', 'This assessment form no longer accepts new attempts.');
                }
                $iqForm = $iqForm ?: $iqDefault;
                if ($iqForm !== $iqDefault) {
                    throw new ApiProblemException(422, 'INVALID_FORM', 'Invalid IQ form.');
                }
            }
            $iqBank = $this->iqOwnerOriginal30Bank()->forRequest($iqForm);
            if ($iqBank->isOwnerOriginalRequest($iqForm)) {
                $dirVersion = IqOwnerOriginal30BankService::DIR_VERSION;
                $resolvedFormCode = $iqBank->formCode();
                $resolvedQuestionCount = $iqBank->questionCount();
            }
        }

        if ($packId === '' || $dirVersion === '') {
            throw new ApiProblemException(500, 'CONTENT_PACK_ERROR', 'scale pack not configured.');
        }

        $questionCount = (in_array($resolvedFormCode, [IqOwnerOriginal30BankService::MERGED_FORM_CODE, IqOwnerOriginal30BankService::MIXED52_FORM_CODE], true) || JungBank::supports($scaleCode) ? $resolvedQuestionCount : null) ?? $this->resolveQuestionCount(
            $scaleCode,
            $packId,
            $dirVersion,
            is_int($resolvedQuestionCount) ? $resolvedQuestionCount : null
        );
        if ($contentPackageVersion === '') {
            $contentPackageVersion = $this->resolveContentPackageVersion($packId, $dirVersion);
        }
        $answersSummaryMeta = $dto->meta;

        if (strtoupper($scaleCode) === 'CLINICAL_COMBO_68') {
            $consentDoc = $this->clinicalPackLoader->loadConsent($locale, $dirVersion);
            $consentVersionExpected = trim((string) ($consentDoc['version'] ?? ''));
            $consentHashExpected = trim((string) ($consentDoc['hash'] ?? ''));

            $consentVersion = trim((string) ($dto->consentVersion ?? $consentVersionExpected));
            $consentHash = trim((string) ($dto->consentHash ?? $consentHashExpected));
            $consentAccepted = (bool) ($dto->consentAccepted ?? false);
            $consentLocale = $this->clinicalPackLoader->normalizeLocale((string) ($dto->consentLocale ?? ($consentDoc['locale_resolved'] ?? $locale)));

            if ((bool) config('fap.features.clinical_consent_enforce', false)) {
                if ($consentAccepted !== true || $consentVersion === '' || $consentHash === '') {
                    throw new ApiProblemException(422, 'CONSENT_REQUIRED', 'consent is required for CLINICAL_COMBO_68.');
                }
                if (
                    $consentVersionExpected !== '' && $consentVersion !== $consentVersionExpected
                    || $consentHashExpected !== '' && $consentHash !== $consentHashExpected
                ) {
                    throw new ApiProblemException(422, 'CONSENT_MISMATCH', 'consent version/hash mismatch.');
                }
            }

            $answersMeta = is_array($answersSummaryMeta) ? $answersSummaryMeta : [];
            $answersMeta['consent'] = [
                'accepted' => $consentAccepted,
                'version' => $consentVersion,
                'hash' => $consentHash,
                'locale' => $consentLocale,
            ];
            $answersSummaryMeta = $answersMeta;
        }

        if (strtoupper($scaleCode) === 'SDS_20') {
            $normalizedLocale = $this->sds20PackLoader->normalizeLocale($locale);
            $landing = $this->sds20PackLoader->loadLanding($normalizedLocale, $dirVersion);

            $consentVersionExpected = trim((string) data_get($landing, 'consent.version', ''));
            $consentHashExpected = trim((string) data_get($landing, 'consent.hash', ''));
            $consentVersion = trim((string) ($dto->consentVersion ?? $consentVersionExpected));
            $consentHash = trim((string) ($dto->consentHash ?? $consentHashExpected));
            $consentAccepted = (bool) ($dto->consentAccepted ?? false);
            if ($consentAccepted !== true || $consentVersion === '' || $consentHash === '') {
                throw new ApiProblemException(422, 'CONSENT_REQUIRED_SDS20', 'consent is required for SDS_20.');
            }
            if ($consentVersion !== $consentVersionExpected || $consentHash !== $consentHashExpected) {
                throw new ApiProblemException(422, 'CONSENT_MISMATCH_SDS20', 'consent version/hash mismatch for SDS_20.');
            }

            $disclaimerVersion = trim((string) data_get($landing, 'disclaimer.version', ''));
            if ($disclaimerVersion === '') {
                $disclaimerVersion = 'SDS_20_'.$dirVersion;
            }
            $disclaimerHash = trim((string) data_get($landing, 'disclaimer.hash', ''));
            $disclaimerText = trim((string) data_get($landing, 'disclaimer.text', ''));
            if ($disclaimerHash === '') {
                $disclaimerHash = hash('sha256', $disclaimerVersion.'|'.$disclaimerText);
            }

            $answersMeta = is_array($answersSummaryMeta) ? $answersSummaryMeta : [];
            $answersMeta['consent'] = [
                'accepted' => true,
                'version' => $consentVersion,
                'hash' => $consentHash,
                'locale' => $normalizedLocale,
            ];
            $answersMeta['disclaimer_version_accepted'] = $disclaimerVersion;
            $answersMeta['disclaimer_hash'] = $disclaimerHash;
            $answersMeta['disclaimer_locale'] = $normalizedLocale;
            $answersSummaryMeta = $answersMeta;
            $locale = $normalizedLocale;
        }

        if (strtoupper($scaleCode) === 'BIG5_OCEAN' && $dto->release === null) {
            $legalCompiled = $this->bigFivePackLoader->readCompiledJson('legal.compiled.json', $dirVersion);
            $legal = is_array($legalCompiled['legal'] ?? null) ? $legalCompiled['legal'] : [];
            $policyCompiled = $this->bigFivePackLoader->readCompiledJson('policy.compiled.json', $dirVersion);
            $policy = is_array($policyCompiled['policy'] ?? null) ? $policyCompiled['policy'] : [];
            $disclaimerVersion = trim((string) ($legal['disclaimer_version'] ?? ''));
            $disclaimerHash = trim((string) ($legal['hash'] ?? ''));
            $normalizedLocale = str_starts_with(strtolower($locale), 'zh') ? 'zh-CN' : 'en';
            $disclaimerTexts = is_array($legal['texts'] ?? null) ? $legal['texts'] : [];
            $disclaimerText = trim((string) ($disclaimerTexts[$normalizedLocale] ?? ''));
            if ($disclaimerText === '') {
                $policyDisclaimerTexts = is_array($policy['disclaimer'] ?? null) ? $policy['disclaimer'] : [];
                $disclaimerText = trim((string) ($policyDisclaimerTexts[$normalizedLocale] ?? ''));
            }

            if ($disclaimerVersion === '') {
                $disclaimerVersion = 'BIG5_OCEAN_'.$dirVersion;
            }
            if ($disclaimerHash === '') {
                $disclaimerHash = hash('sha256', $disclaimerVersion.'|'.$disclaimerText);
            }

            $answersMeta = is_array($answersSummaryMeta) ? $answersSummaryMeta : [];
            $answersMeta['disclaimer_version_accepted'] = $disclaimerVersion;
            $answersMeta['disclaimer_hash'] = $disclaimerHash;
            $answersMeta['disclaimer_locale'] = $normalizedLocale;
            $answersSummaryMeta = $answersMeta;
        }

        $answersMeta = is_array($answersSummaryMeta) ? $answersSummaryMeta : [];
        if (in_array($resolvedFormCode ?? null, [IqOwnerOriginal30BankService::FORM_CODE, IqOwnerOriginal30BankService::MERGED_FORM_CODE, IqOwnerOriginal30BankService::MIXED52_FORM_CODE], true)) {
            $answersMeta = array_merge(
                $answersMeta,
                $this->iqOwnerOriginal30Bank()->forRequest($resolvedFormCode)->startMetadata($packId, $dirVersion)
            );
        }
        if ($resolvedFormCode !== null && $resolvedFormCode !== '') {
            $answersMeta['form_code'] = $resolvedFormCode;
        }
        if ($resolvedQualityVersion !== null && $resolvedQualityVersion !== '') {
            $answersMeta['quality_version'] = $resolvedQualityVersion;
        }
        if ($resolvedMeasurementContractVersion !== null && $resolvedMeasurementContractVersion !== '') {
            $answersMeta['measurement_contract_version'] = $resolvedMeasurementContractVersion;
        }
        if ($resolvedScoreSpaceVersion !== null && $resolvedScoreSpaceVersion !== '') {
            $answersMeta['score_space_version'] = $resolvedScoreSpaceVersion;
        }
        if ($resolvedCompareCompatibilityGroup !== null && $resolvedCompareCompatibilityGroup !== '') {
            $answersMeta['compare_compatibility_group'] = $resolvedCompareCompatibilityGroup;
            $answersMeta['cross_form_comparable'] = false;
            $answersMeta['raw_score_delta_allowed'] = false;
        }
        $manifestHash = $this->resolveScaleManifestHash($scaleCode, $dirVersion);
        if ($manifestHash !== '') {
            $answersMeta['pack_release_manifest_hash'] = $manifestHash;
        }
        if (! array_key_exists('engine_version', $answersMeta)) {
            $answersMeta['engine_version'] = $this->resolveScaleEngineVersion($scaleCode);
        }
        // Server-owned enrollment: historical free reports retain their existing access.
        unset($answersMeta['riasec60_commerce'], $answersMeta['riasec60_guest_owner']);
        if ($dto->release !== null && $resolvedFormCode === IqOwnerOriginal30BankService::MIXED52_FORM_CODE) {
            $resolvedScoringSpecVersion = IqOwnerOriginal30BankService::MIXED52_SCORING_VERSION;
        }
        if ($dto->release !== null && $scaleCode === 'EQ_60') {
            $resolvedNormVersion = app(AttemptReleaseService::class)->eqNorms($locale, $region, $dirVersion)['norms']['version'];
        }
        if ($dto->release !== null && JungBank::supports($scaleCode)) {
            // Scoring returns the pack directory version. The bank revision is covered by the release digest.
            $contentPackageVersion = $dirVersion;
        }
        $pin = app(AttemptReleaseService::class)->resolve([
            'scale_code' => $scaleCode,
            'locale' => $locale,
            'form_code' => $resolvedFormCode,
            'pack_id' => $packId,
            'dir_version' => $dirVersion,
            'content_package_version' => $contentPackageVersion !== '' ? $contentPackageVersion : null,
            'scoring_spec_version' => $resolvedScoringSpecVersion !== '' ? $resolvedScoringSpecVersion : null,
            'norm_version' => $resolvedNormVersion !== '' ? $resolvedNormVersion : null,
            ...($scaleCode === 'EQ_60' && $dto->release !== null ? ['region' => $region] : []),
        ], $dto->release);
        if ($pin !== null && $scaleCode === 'BIG5_OCEAN') {
            $catalog = config('content_packs.assessment_releases', []);
            $notice = $catalog[$scaleCode][$locale][$resolvedFormCode]['versions'][$pin['id']]['disclaimer'] ?? [];
            $noticeVersion = $notice['version'] ?? null;
            $text = $notice['text'] ?? null;
            if (($notice['locale'] ?? null) !== $locale || ! is_string($noticeVersion) || trim($noticeVersion) === '' ||
                ! is_string($text) || trim($text) === '') {
                throw new ApiProblemException(409, 'ASSESSMENT_RELEASE_UNAVAILABLE', 'Missing localized notice.');
            }
            $hash = hash('sha256', $noticeVersion.'|'.$text);
            if ($dto->consentAccepted !== true || $dto->consentLocale !== $locale ||
                $dto->consentVersion !== $noticeVersion || $dto->consentHash !== $hash) {
                throw new ApiProblemException(409, 'CONSENT_MISMATCH', 'Review the current notice.');
            }
            $answersMeta['disclaimer_version_accepted'] = $noticeVersion;
            $answersMeta['disclaimer_hash'] = $hash;
            $answersMeta['disclaimer_locale'] = $locale;
        }
        $riasecPurchase = $pin === null && $scaleCode === 'RIASEC' && $questionCount === 60;
        $webPurchase = $pin === null && MainstreamReportPurchase::supportsForm($scaleCode, $resolvedFormCode, $questionCount);
        if ($scaleCode === 'JUNG_COGNITIVE_FUNCTIONS') {
            abort_unless($resolvedFormCode === 'jung_cognitive_functions_64' && $questionCount === 64, 422, 'Invalid cognitive form.');
        }
        $reportEnrollment = $orgId === 0 && ($riasecPurchase || $webPurchase) && (config('payments.career94.enabled')
            || (ComplimentaryReportAccess::supportsScale($scaleCode)
                && app(ComplimentaryReportAccess::class)->allowsAccount($orgId, $ctx->userId())));
        if ($reportEnrollment && $riasecPurchase) {
            abort_unless($ctx->userId() !== null || $purchaseGuest !== null, 422, 'A private browser purchase credential is required.');
            $answersMeta['riasec60_commerce'] = 'v1';
            $answersMeta['riasec60_guest_owner'] = $purchaseGuest;
        }
        unset($answersMeta['web_report_commerce'], $answersMeta['web_report_guest_owner']);
        if ($reportEnrollment && $webPurchase) {
            abort_unless($ctx->userId() !== null || $purchaseGuest !== null, 422, 'A private browser purchase credential is required.');
            $answersMeta['web_report_commerce'] = 'v1';
            $answersMeta['web_report_guest_owner'] = $purchaseGuest;
        }
        $answersSummaryMeta = $answersMeta;

        $clientPlatform = (string) ($dto->clientPlatform ?? 'unknown');
        $clientVersion = (string) ($dto->clientVersion ?? '');
        $channel = (string) ($dto->channel ?? '');
        $referrer = (string) ($dto->referrer ?? '');

        $attemptPayload = [
            'org_id' => $orgId,
            'anon_id' => $anonId,
            'user_id' => $ctx->userId(),
            'scale_code' => $scaleCode,
            'scale_version' => 'v0.3',
            'region' => $region,
            'locale' => $locale,
            'question_count' => $questionCount,
            'client_platform' => $clientPlatform,
            'client_version' => $clientVersion !== '' ? $clientVersion : null,
            'channel' => $channel !== '' ? $channel : null,
            'referrer' => $referrer !== '' ? $referrer : null,
            'started_at' => now(),
            'pack_id' => $packId,
            'dir_version' => $dirVersion,
            'content_package_version' => $contentPackageVersion !== '' ? $contentPackageVersion : null,
            'scoring_spec_version' => $resolvedScoringSpecVersion !== '' ? $resolvedScoringSpecVersion : null,
            'norm_version' => $resolvedNormVersion !== '' ? $resolvedNormVersion : null,
            'answers_summary_json' => [
                'stage' => 'start',
                'created_at_ms' => (int) round(microtime(true) * 1000),
                'meta' => $answersSummaryMeta,
            ],
        ];
        if ($pin !== null) {
            $attemptPayload['answers_summary_json']['assessment_release'] = $pin;
        }
        if ($this->runtimePolicy()->shouldWriteScaleIdentityColumns()) {
            $attemptPayload['scale_code_v2'] = $scaleCodeV2;
            $attemptPayload['scale_uid'] = $scaleUid;
        }

        // Ensure UUID exists before insert
        if (empty($attemptPayload['id'])) {
            $attemptPayload['id'] = (string) Str::uuid();
        }

        // ensure required DB defaults exist
        if (! array_key_exists('duration_ms', $attemptPayload)) {
            $attemptPayload['duration_ms'] = 0;
        }

        $writeConnectionName = Attempt::onWriteConnection()->getModel()->getConnectionName();
        $persisted = $this->persistStartedAttempt(
            orgId: $orgId,
            scaleCode: $scaleCode,
            actorUserId: $ctx->userId(),
            anonId: $anonId,
            resumeToken: $resumeToken,
            hasAnonSessionProof: $hasAnonSessionProof,
            packId: $packId,
            dirVersion: $dirVersion,
            contentPackageVersion: $contentPackageVersion,
            resolvedFormCode: $resolvedFormCode,
            attemptPayload: $attemptPayload,
            writeConnectionName: $writeConnectionName
        );

        /** @var Attempt $attempt */
        $attempt = $persisted['attempt'];
        $draft = is_array($persisted['draft'] ?? null) ? $persisted['draft'] : [];
        $reused = (bool) ($persisted['reused'] ?? false);

        if (! $reused) {
            $safeDimensions = app(MeasurementAttributionDimensions::class)->fromAttempt($attempt);
            if (strtoupper($scaleCode) === 'MBTI'
                && ($answersMeta['entry_surface'] ?? null) === 'mbti_test_landing'
                && ($answersMeta['mbti_landing_analytics_consent'] ?? null) === true) {
                $landingPath = MbtiLandingAttribution::path($answersMeta['landing_path'] ?? null);
                if ($landingPath !== null) {
                    $safeDimensions['landing_path'] = $landingPath;
                }
            }
            $this->eventRecorder()->record('test_start', $ctx->userId(), $safeDimensions, [
                'org_id' => $orgId,
                'anon_id' => $anonId,
                'attempt_id' => (string) $attempt->id,
                'scale_code' => $scaleCode,
                'scale_code_v2' => $scaleCodeV2,
                'scale_uid' => $scaleUid,
                'pack_id' => $packId,
                'dir_version' => $dirVersion,
                'form_code' => $resolvedFormCode,
                'norm_version' => $resolvedNormVersion !== '' ? $resolvedNormVersion : null,
                'channel' => $channel !== '' ? $channel : null,
            ]);

            if (strtoupper($scaleCode) === 'BIG5_OCEAN') {
                $this->bigFiveTelemetry()->recordAttemptStarted(
                    $orgId,
                    $ctx->userId(),
                    $anonId,
                    (string) $attempt->id,
                    $locale,
                    $region,
                    $packId,
                    $dirVersion
                );
            } elseif (strtoupper($scaleCode) === 'CLINICAL_COMBO_68') {
                app(ClinicalComboTelemetry::class)->attemptStarted($attempt, [
                    'variant' => 'free',
                    'locked' => true,
                ]);
            } elseif (strtoupper($scaleCode) === 'SDS_20') {
                app(Sds20Telemetry::class)->attemptStarted($attempt, [
                    'variant' => 'free',
                    'locked' => true,
                ]);
            }
        } else {
            Log::info('ATTEMPT_START_REUSED', [
                'org_id' => $orgId,
                'anon_id' => $anonId,
                'user_id' => $ctx->userId(),
                'attempt_id' => (string) $attempt->id,
                'scale_code' => $scaleCode,
                'pack_id' => $packId,
                'dir_version' => $dirVersion,
                'form_code' => $resolvedFormCode,
            ]);
        }

        $responseCodes = $this->responseProjector()->project($scaleCode, $scaleCodeV2, $scaleUid);

        return $this->buildStartResponse(
            orgId: $orgId,
            anonId: $anonId,
            attempt: $attempt,
            draft: $draft,
            responseCodes: $responseCodes,
            requestedScaleCode: $requestedScaleCode,
            resolvedFormCode: $resolvedFormCode
        );
    }

    /**
     * @param  array<string,mixed>  $attemptPayload
     * @return array{attempt:Attempt,draft:array<string,mixed>,reused:bool}
     */
    private function persistStartedAttempt(
        int $orgId,
        string $scaleCode,
        ?int $actorUserId,
        string $anonId,
        string $resumeToken,
        bool $hasAnonSessionProof,
        string $packId,
        string $dirVersion,
        string $contentPackageVersion,
        ?string $resolvedFormCode,
        array $attemptPayload,
        ?string $writeConnectionName,
    ): array {
        $runner = function () use (
            $orgId,
            $scaleCode,
            $actorUserId,
            $anonId,
            $resumeToken,
            $hasAnonSessionProof,
            $packId,
            $dirVersion,
            $contentPackageVersion,
            $resolvedFormCode,
            $attemptPayload,
            $writeConnectionName
        ): array {
            if ($this->supportsLightweightAttemptReuse($scaleCode)) {
                $reused = $this->findReusableAttempt(
                    orgId: $orgId,
                    scaleCode: $scaleCode,
                    actorUserId: $actorUserId,
                    anonId: $anonId,
                    resumeToken: $resumeToken,
                    hasAnonSessionProof: $hasAnonSessionProof,
                    packId: $packId,
                    dirVersion: $dirVersion,
                    contentPackageVersion: $contentPackageVersion,
                    resolvedFormCode: $resolvedFormCode,
                    release: $attemptPayload['answers_summary_json']['assessment_release'] ?? null,
                    locale: $attemptPayload['locale'],
                    scoringVersion: $attemptPayload['scoring_spec_version'],
                    normVersion: $attemptPayload['norm_version'],
                    writeConnectionName: $writeConnectionName
                );
                if ($reused !== null) {
                    return [
                        'attempt' => $reused['attempt'],
                        'draft' => $reused['draft'],
                        'reused' => true,
                    ];
                }
            }

            // A verified existing attempt was returned above. A first answer can also
            // be saved locally before the client receives an attempt ID. Its count
            // only selects the legacy bank and never grants access to an old record.
            if (strtoupper($scaleCode) === 'MBTI' && $resolvedFormCode === 'mbti_93') {
                $count = $attemptPayload['answers_summary_json']['meta']['mbti_legacy_answered_count'] ?? null;
                if (! is_int($count) || $count < 1 || $count > 93) {
                    throw new ApiProblemException(409, 'MBTI_FORM_RETIRED', 'Start the 36-item quick form or resume your saved draft.');
                }
                unset($attemptPayload['answers_summary_json']['meta']['mbti_legacy_answered_count']);
            }

            if (strtoupper($scaleCode) === 'BIG5_OCEAN') {
                $retakePolicy = $this->resolveBigFiveRetakePolicy($dirVersion);
                $this->attemptRateLimitService->assertRetakeAllowed(
                    $orgId,
                    $scaleCode,
                    $actorUserId !== null ? (string) $actorUserId : null,
                    $anonId,
                    (int) ($retakePolicy['cooldown_hours'] ?? 24),
                    (int) ($retakePolicy['max_attempts_per_30_days'] ?? 3),
                    $resolvedFormCode
                );
            }

            return DB::connection($writeConnectionName)->transaction(function () use ($attemptPayload, $writeConnectionName): array {
                $attempt = new Attempt;
                $attempt->setConnection($writeConnectionName);
                $attempt->forceFill($attemptPayload);
                $attempt->saveOrFail();

                $draft = $this->progressService->createDraftForAttempt($attempt);

                if (! empty($draft['expires_at'])) {
                    $attempt->resume_expires_at = $draft['expires_at'];
                    $attempt->save();
                }

                return [
                    'attempt' => $attempt,
                    'draft' => $draft,
                    'reused' => false,
                ];
            });
        };

        if (! $this->supportsLightweightAttemptReuse($scaleCode)) {
            return $runner();
        }

        return $this->withStartReuseLock(
            $orgId,
            $actorUserId,
            $anonId,
            $scaleCode,
            $packId,
            $dirVersion,
            $contentPackageVersion,
            $resolvedFormCode,
            $runner
        );
    }

    /**
     * @return array{attempt:Attempt,draft:array<string,mixed>}|null
     */
    private function findReusableAttempt(
        int $orgId,
        string $scaleCode,
        ?int $actorUserId,
        string $anonId,
        string $resumeToken,
        bool $hasAnonSessionProof,
        string $packId,
        string $dirVersion,
        string $contentPackageVersion,
        ?string $resolvedFormCode,
        ?array $release,
        string $locale,
        ?string $scoringVersion,
        ?string $normVersion,
        ?string $writeConnectionName,
    ): ?array {
        $hasActorSessionProof = $actorUserId !== null || $hasAnonSessionProof;
        if (! $hasActorSessionProof && $resumeToken === '') {
            return null;
        }

        $now = now();
        $query = Attempt::on($writeConnectionName)
            ->where('org_id', $orgId)
            ->where('scale_code', $scaleCode)
            ->where('locale', $locale)
            ->where('scoring_spec_version', $scoringVersion)
            ->where('norm_version', $normVersion)
            ->where('pack_id', $packId)
            ->where('dir_version', $dirVersion)
            ->whereNull('submitted_at')
            ->whereNotNull('resume_expires_at')
            ->where('resume_expires_at', '>', $now)
            ->whereExists(function ($drafts) use ($now) {
                $drafts->select(DB::raw(1))
                    ->from('attempt_drafts')
                    ->whereColumn('attempt_drafts.attempt_id', 'attempts.id')
                    ->whereNotNull('attempt_drafts.expires_at')
                    ->where('attempt_drafts.expires_at', '>', $now);
            })
            ->orderByDesc('started_at')
            ->limit(8);

        if ($actorUserId !== null) {
            $query->where('user_id', $actorUserId);
        } else {
            $query->whereNull('user_id')->where('anon_id', $anonId);
        }

        if ($contentPackageVersion !== '') {
            $query->where('content_package_version', $contentPackageVersion);
        } else {
            $query->whereNull('content_package_version');
        }

        /** @var Collection<int,Attempt> $candidates */
        $candidates = $query->get()->filter(function (Attempt $attempt) use ($resolvedFormCode, $release): bool {
            $stored = data_get($attempt->answers_summary_json, 'assessment_release');

            return ($stored['id'] ?? null) === ($release['id'] ?? null)
                && ($stored['digest'] ?? null) === ($release['digest'] ?? null)
                && $this->normalizeFormCode(data_get($attempt->answers_summary_json, 'meta.form_code'))
                === $this->normalizeFormCode($resolvedFormCode);
        })->values();
        foreach ($candidates as $attempt) {
            $draft = $this->progressService->reissueDraftForAttemptWithProof(
                $attempt,
                $resumeToken !== '' ? $resumeToken : null,
                $actorUserId,
                $hasActorSessionProof
            );
            if ($draft === null) {
                continue;
            }

            return [
                'attempt' => $attempt,
                'draft' => $draft,
            ];
        }

        return null;
    }

    private function supportsLightweightAttemptReuse(string $scaleCode): bool
    {
        return in_array(strtoupper($scaleCode), ['MBTI', 'BIG5_OCEAN'], true);
    }

    private function normalizeFormCode(?string $formCode): string
    {
        return strtolower(trim((string) $formCode));
    }

    /**
     * @param  callable():array{attempt:Attempt,draft:array<string,mixed>,reused:bool}  $callback
     * @return array{attempt:Attempt,draft:array<string,mixed>,reused:bool}
     */
    private function withStartReuseLock(
        int $orgId,
        ?int $actorUserId,
        string $anonId,
        string $scaleCode,
        string $packId,
        string $dirVersion,
        string $contentPackageVersion,
        ?string $resolvedFormCode,
        callable $callback,
    ): array {
        $actorKey = $actorUserId !== null ? 'user:'.$actorUserId : 'anon:'.$anonId;
        $fingerprint = implode('|', [
            $orgId,
            $actorKey,
            strtoupper($scaleCode),
            $this->normalizeFormCode($resolvedFormCode),
            $packId,
            $dirVersion,
            $contentPackageVersion,
        ]);
        $lockKey = 'attempt_start:'.sha1($fingerprint);

        try {
            return Cache::lock($lockKey, self::START_REUSE_LOCK_TTL_SECONDS)
                ->block(self::START_REUSE_LOCK_WAIT_SECONDS, $callback);
        } catch (LockTimeoutException $e) {
            Log::warning('ATTEMPT_START_REUSE_LOCK_TIMEOUT', [
                'org_id' => $orgId,
                'actor_key' => $actorKey,
                'scale_code' => $scaleCode,
                'form_code' => $resolvedFormCode,
                'pack_id' => $packId,
                'dir_version' => $dirVersion,
            ]);

            return $callback();
        }
    }

    /**
     * @param  array<string,string|null>  $responseCodes
     * @param  array<string,mixed>  $draft
     * @return array<string,mixed>
     */
    private function buildStartResponse(
        int $orgId,
        string $anonId,
        Attempt $attempt,
        array $draft,
        array $responseCodes,
        string $requestedScaleCode,
        ?string $resolvedFormCode,
    ): array {
        $pin = data_get($attempt->answers_summary_json, 'assessment_release');
        $resumeExpiresAt = $draft['expires_at'] ?? null;
        if ($resumeExpiresAt instanceof \DateTimeInterface) {
            $resumeExpiresAt = $resumeExpiresAt->format(\DateTimeInterface::ATOM);
        }

        $response = [
            'ok' => true,
            'org_id' => $orgId,
            'anon_id' => $anonId,

            'attempt_id' => (string) $attempt->id,
            'scale_code' => $responseCodes['scale_code'],
            'scale_code_legacy' => $responseCodes['scale_code_legacy'],
            'scale_code_v2' => $responseCodes['scale_code_v2'],
            'scale_uid' => $responseCodes['scale_uid'],
            'requested_scale_code' => $requestedScaleCode,
            'resolved_from_alias' => $requestedScaleCode !== (string) ($attempt->scale_code ?? ''),
            'pack_id' => (string) ($attempt->pack_id ?? ''),
            'dir_version' => (string) ($attempt->dir_version ?? ''),
            'content_package_version' => (string) ($attempt->content_package_version ?? ''),
            'form_code' => $this->normalizeFormCode(data_get($attempt->answers_summary_json, 'meta.form_code')) !== ''
                ? data_get($attempt->answers_summary_json, 'meta.form_code')
                : $resolvedFormCode,
            'scoring_spec_version' => ($attempt->scoring_spec_version ?? null) !== '' ? $attempt->scoring_spec_version : null,
            'norm_version' => ($attempt->norm_version ?? null) !== '' ? $attempt->norm_version : null,
            'region' => (string) ($attempt->region ?? ''),
            'locale' => (string) ($attempt->locale ?? ''),
            'question_count' => (int) ($attempt->question_count ?? 0),
            'resume_token' => (string) ($draft['token'] ?? ''),
            'resume_expires_at' => $resumeExpiresAt,
            ...($pin !== null ? ['release' => $pin['id']] : []),
        ];

        foreach ([
            'measurement_contract_version',
            'score_space_version',
            'compare_compatibility_group',
            'cross_form_comparable',
            'raw_score_delta_allowed',
        ] as $metaKey) {
            if (data_get($attempt->answers_summary_json, 'meta.'.$metaKey) !== null) {
                $response[$metaKey] = data_get($attempt->answers_summary_json, 'meta.'.$metaKey);
            }
        }

        return $response;
    }

    private function eventRecorder(): EventRecorder
    {
        return app(EventRecorder::class);
    }

    private function bigFiveTelemetry(): BigFiveTelemetry
    {
        return app(BigFiveTelemetry::class);
    }

    private function runtimePolicy(): ScaleIdentityRuntimePolicy
    {
        return app(ScaleIdentityRuntimePolicy::class);
    }

    private function responseProjector(): ScaleCodeResponseProjector
    {
        return app(ScaleCodeResponseProjector::class);
    }

    private function mbtiFormCatalog(): MbtiFormCatalog
    {
        return app(MbtiFormCatalog::class);
    }

    private function bigFiveFormCatalog(): BigFiveFormCatalog
    {
        return app(BigFiveFormCatalog::class);
    }

    private function enneagramFormCatalog(): EnneagramFormCatalog
    {
        return app(EnneagramFormCatalog::class);
    }

    private function riasecFormCatalog(): RiasecFormCatalog
    {
        return app(RiasecFormCatalog::class);
    }

    private function eq60FormCatalog(): Eq60FormCatalog
    {
        return app(Eq60FormCatalog::class);
    }

    private function isEq60Scale(string $scaleCode): bool
    {
        return in_array(strtoupper(trim($scaleCode)), ['EQ_60', 'EQ_EMOTIONAL_INTELLIGENCE'], true);
    }

    private function identityWriteProjector(): ScaleIdentityWriteProjector
    {
        return app(ScaleIdentityWriteProjector::class);
    }

    private function inputGuard(): ScaleCodeInputGuard
    {
        return app(ScaleCodeInputGuard::class);
    }

    private function iqOwnerOriginal30Bank(): IqOwnerOriginal30BankService
    {
        return app(IqOwnerOriginal30BankService::class);
    }

    private function resolveQuestionCount(string $scaleCode, string $packId, string $dirVersion, ?int $expectedCount = null): int
    {
        if (strtoupper($scaleCode) === 'BIG5_OCEAN') {
            $expected = is_int($expectedCount) && $expectedCount > 0 ? $expectedCount : 0;
            $questionIndex = $this->bigFivePackLoader->readQuestionIndexPreferred($dirVersion, $expected);
            if (is_array($questionIndex)) {
                $count = count($questionIndex);
                if ($expected > 0 && $count !== $expected) {
                    $this->logAndThrowContentPackError('BIG5_COMPILED_QUESTION_COUNT_MISMATCH', $packId, $dirVersion, 'questions.min.compiled.json');
                }

                return $count;
            }

            $compiled = $this->bigFivePackLoader->readCompiledJson('questions.compiled.json', $dirVersion);
            if (! is_array($compiled)) {
                $this->logAndThrowContentPackError('BIG5_COMPILED_QUESTIONS_MISSING', $packId, $dirVersion, 'questions.compiled.json');
            }
            $doc = is_array($compiled['questions_doc'] ?? null) ? $compiled['questions_doc'] : [];
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : null;
            if (! is_array($items)) {
                $this->logAndThrowContentPackError('BIG5_COMPILED_QUESTIONS_INVALID', $packId, $dirVersion, 'questions.compiled.json');
            }
            if ($expected > 0 && count($items) !== $expected) {
                $this->logAndThrowContentPackError('BIG5_COMPILED_QUESTION_COUNT_MISMATCH', $packId, $dirVersion, 'questions.compiled.json');
            }

            return count($items);
        }

        if (strtoupper($scaleCode) === 'CLINICAL_COMBO_68') {
            $doc = $this->clinicalPackLoader->loadQuestionsDoc('zh-CN', $dirVersion);
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            if ($items === []) {
                $this->logAndThrowContentPackError('CLINICAL_COMPILED_QUESTIONS_MISSING', $packId, $dirVersion, 'questions_zh.csv');
            }

            return count($items);
        }

        if (strtoupper($scaleCode) === 'SDS_20') {
            $count = $this->sds20PackLoader->getQuestionCount($dirVersion);
            if ($count <= 0) {
                $this->logAndThrowContentPackError('SDS20_QUESTIONS_MISSING', $packId, $dirVersion, 'questions_sds20_bilingual.csv');
            }

            return $count;
        }

        if ($this->isEq60Scale($scaleCode)) {
            $count = $this->eq60PackLoader->getQuestionCount($dirVersion);
            if ($count <= 0) {
                $this->logAndThrowContentPackError('EQ60_QUESTIONS_MISSING', $packId, $dirVersion, 'questions_eq60_bilingual.csv');
            }

            return $count;
        }

        if (strtoupper($scaleCode) === 'ENNEAGRAM') {
            $count = $this->enneagramPackLoader()->getQuestionCount($dirVersion);
            if ($count <= 0) {
                $this->logAndThrowContentPackError('ENNEAGRAM_QUESTIONS_MISSING', $packId, $dirVersion, 'questions.compiled.json');
            }
            if (is_int($expectedCount) && $expectedCount > 0 && $count !== $expectedCount) {
                $this->logAndThrowContentPackError('ENNEAGRAM_QUESTION_COUNT_MISMATCH', $packId, $dirVersion, 'questions.compiled.json');
            }

            return $count;
        }

        if (strtoupper($scaleCode) === 'RIASEC') {
            $count = $this->riasecPackLoader()->getQuestionCount($dirVersion);
            if ($count <= 0) {
                $this->logAndThrowContentPackError('RIASEC_QUESTIONS_MISSING', $packId, $dirVersion, 'questions.compiled.json');
            }
            if (is_int($expectedCount) && $expectedCount > 0 && $count !== $expectedCount) {
                $this->logAndThrowContentPackError('RIASEC_QUESTION_COUNT_MISMATCH', $packId, $dirVersion, 'questions.compiled.json');
            }

            return $count;
        }

        $questionsPath = '';

        $found = $this->packsIndex->find($packId, $dirVersion);
        if (! ($found['ok'] ?? false)) {
            $this->logAndThrowContentPackError(
                'QUESTIONS_INDEX_FIND_FAILED',
                $packId,
                $dirVersion,
                $questionsPath
            );
        }

        $item = $found['item'] ?? [];
        $questionsPath = (string) ($item['questions_path'] ?? '');
        if ($questionsPath === '' || ! File::exists($questionsPath)) {
            $this->logAndThrowContentPackError(
                'QUESTIONS_FILE_MISSING',
                $packId,
                $dirVersion,
                $questionsPath
            );
        }

        try {
            $raw = File::get($questionsPath);
        } catch (\Throwable $e) {
            $this->logAndThrowContentPackError(
                'QUESTIONS_FILE_READ_FAILED',
                $packId,
                $dirVersion,
                $questionsPath,
                $e
            );
        }

        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            $this->logAndThrowContentPackError(
                'QUESTIONS_JSON_DECODE_FAILED',
                $packId,
                $dirVersion,
                $questionsPath
            );
        }

        $items = $decoded['items'] ?? null;
        if (! is_array($items)) {
            $this->logAndThrowContentPackError(
                'QUESTIONS_JSON_INVALID_SHAPE',
                $packId,
                $dirVersion,
                $questionsPath
            );
        }

        return count($items);
    }

    private function resolveScaleManifestHash(string $scaleCode, string $dirVersion): string
    {
        return match (strtoupper($scaleCode)) {
            'BIG5_OCEAN' => $this->bigFivePackLoader->resolveManifestHash($dirVersion),
            'CLINICAL_COMBO_68' => $this->clinicalPackLoader->resolveManifestHash($dirVersion),
            'SDS_20' => $this->sds20PackLoader->resolveManifestHash($dirVersion),
            'EQ_60', 'EQ_EMOTIONAL_INTELLIGENCE' => $this->eq60PackLoader->resolveManifestHash($dirVersion),
            'ENNEAGRAM' => $this->enneagramPackLoader()->resolveManifestHash($dirVersion),
            'RIASEC' => $this->riasecPackLoader()->resolveManifestHash($dirVersion),
            JungBank::ARCHETYPES, JungBank::FUNCTIONS => (new JungBank($scaleCode))->hash,
            default => '',
        };
    }

    private function resolveScaleEngineVersion(string $scaleCode): string
    {
        return match (strtoupper($scaleCode)) {
            'BIG5_OCEAN' => 'v3',
            'CLINICAL_COMBO_68' => 'v1.0_2026',
            'SDS_20' => 'v2.0_Factor_Logic',
            'EQ_60', 'EQ_EMOTIONAL_INTELLIGENCE' => 'v1.0_normed_validity',
            'ENNEAGRAM' => 'enneagram_v1.0.0',
            'RIASEC' => 'riasec_v1.0.0',
            default => '',
        };
    }

    private function enneagramPackLoader(): EnneagramPackLoader
    {
        return app(EnneagramPackLoader::class);
    }

    private function riasecPackLoader(): RiasecPackLoader
    {
        return app(RiasecPackLoader::class);
    }

    private function logAndThrowContentPackError(
        string $reason,
        string $packId,
        string $dirVersion,
        string $questionsPath,
        ?\Throwable $e = null
    ): never {
        Log::error($reason, [
            'pack_id' => $packId,
            'dir_version' => $dirVersion,
            'questions_path' => $questionsPath,
            'exception_message' => $e?->getMessage() ?? $reason,
            'json_error' => json_last_error_msg(),
        ]);

        throw new \RuntimeException('CONTENT_PACK_ERROR', 0, $e);
    }

    private function resolveContentPackageVersion(string $packId, string $dirVersion): string
    {
        if (strtoupper($packId) === 'CLINICAL_COMBO_68') {
            return $dirVersion;
        }

        if (strtoupper($packId) === 'SDS_20') {
            return $dirVersion;
        }

        if (strtoupper($packId) === 'EQ_60') {
            return $dirVersion;
        }

        $found = $this->packsIndex->find($packId, $dirVersion);
        if (! ($found['ok'] ?? false)) {
            return '';
        }

        $item = $found['item'] ?? [];

        return (string) ($item['content_package_version'] ?? '');
    }

    /**
     * @return array{cooldown_hours:int,max_attempts_per_30_days:int}
     */
    private function resolveBigFiveRetakePolicy(string $dirVersion): array
    {
        $cooldownHours = 0;
        $maxAttempts = 0;
        $enforcePackPolicy = (bool) config('fap.big5_retake.enforce_pack_policy', false);
        $retake = [];

        if ($enforcePackPolicy) {
            $cooldownHours = 24;
            $maxAttempts = 3;

            $compiled = $this->bigFivePackLoader->readCompiledJson('policy.compiled.json', $dirVersion);
            $policy = is_array($compiled['policy'] ?? null) ? $compiled['policy'] : [];
            $retake = is_array($policy['retake'] ?? null) ? $policy['retake'] : [];

            $contentPathMode = strtolower(trim((string) config('scale_identity.content_path_mode', 'legacy')));
            $preferRawInV2Mode = in_array($contentPathMode, ['dual_prefer_new', 'v2'], true);
            if ($retake === [] || $preferRawInV2Mode) {
                $raw = $this->bigFivePackLoader->readJson(
                    $this->bigFivePackLoader->rawPath('policy.json', $dirVersion)
                );
                if (is_array($raw)) {
                    $rawRetake = is_array($raw['retake'] ?? null) ? $raw['retake'] : [];
                    if ($rawRetake !== []) {
                        $retake = $rawRetake;
                    }
                }
            }
        }

        if (is_numeric($retake['cooldown_hours'] ?? null)) {
            $cooldownHours = max(0, (int) $retake['cooldown_hours']);
        }
        if (is_numeric($retake['max_attempts_per_30_days'] ?? null)) {
            $maxAttempts = max(0, (int) $retake['max_attempts_per_30_days']);
        }

        $configuredCooldown = config('fap.big5_retake.cooldown_hours');
        if (is_numeric($configuredCooldown)) {
            $cooldownHours = max(0, (int) $configuredCooldown);
        }

        $configuredMaxAttempts = config('fap.big5_retake.max_attempts_per_30_days');
        if (is_numeric($configuredMaxAttempts)) {
            $maxAttempts = max(0, (int) $configuredMaxAttempts);
        }

        return [
            'cooldown_hours' => $cooldownHours,
            'max_attempts_per_30_days' => $maxAttempts,
        ];
    }
}
