<?php

declare(strict_types=1);

namespace App\Services\Legacy;

use App\DTO\Legacy\LegacyRequestContext;
use App\Jobs\GenerateReportJob;
use App\Models\Attempt;
use App\Models\ReportJob;
use App\Models\ReportSnapshot;
use App\Models\Result;
use App\Services\Commerce\EntitlementManager;
use App\Services\Storage\ArtifactStore;
use App\Support\OrgContext;
use App\Support\WritesEvents;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Legacy-only compatibility service.
 *
 * Current `/api/v0.3/attempts/{id}/report` requests are served by the
 * current report composer / gate pipeline, not by this service.
 */
class LegacyReportService
{
    use WritesEvents;

    public function __construct(
        private OrgContext $orgContext,
        private readonly ArtifactStore $artifactStore,
    ) {}

    public function ownedAttemptOrFail(string $attemptId, LegacyRequestContext $context): Attempt
    {
        $query = Attempt::query()
            ->where('id', $attemptId)
            ->where('org_id', $this->resolveScopedOrgId($context));

        $userId = $this->resolveUserId($context);
        if ($userId !== '') {
            return (clone $query)
                ->where('user_id', $userId)
                ->firstOrFail();
        }

        $anonId = $this->resolveAnonId($context);
        if ($anonId !== '') {
            return (clone $query)
                ->where('anon_id', $anonId)
                ->firstOrFail();
        }

        throw (new ModelNotFoundException)->setModel(Attempt::class, [$attemptId]);
    }

    private function resolveScopedOrgId(LegacyRequestContext $context): int
    {
        return $context->scopedOrgId();
    }

    public function getResultPayload(Attempt $attempt): array
    {
        $attemptId = (string) $attempt->id;
        $attemptResult = is_array($attempt->result_json ?? null) ? $attempt->result_json : [];

        $result = Result::query()
            ->where('org_id', (int) ($attempt->org_id ?? 0))
            ->where('attempt_id', $attemptId)
            ->first();

        if (empty($attemptResult) && ! $result) {
            throw (new ModelNotFoundException)->setModel(Result::class, [$attemptId]);
        }

        $scaleCode = (string) (
            ($attemptResult['scale_code'] ?? null)
            ?? ($result?->scale_code ?? 'MBTI')
        );

        $scaleVersion = (string) (
            ($attemptResult['scale_version'] ?? null)
            ?? ($result?->scale_version ?? 'v0.2')
        );

        $typeCode = (string) (
            ($attemptResult['type_code'] ?? null)
            ?? ($attempt->type_code ?? null)
            ?? ($result?->type_code ?? '')
        );

        $scoresJson = (
            ($attemptResult['scores'] ?? null)
            ?? ($attemptResult['scores_json'] ?? null)
            ?? ($result?->scores_json ?? [])
        );

        $scoresPct = (
            ($attemptResult['scores_pct'] ?? null)
            ?? ($result?->scores_pct ?? [])
        );

        $axisStates = (
            ($attemptResult['axis_states'] ?? null)
            ?? ($result?->axis_states ?? [])
        );

        $facetScores = (
            ($attemptResult['facet_scores'] ?? null)
            ?? ($attemptResult['facetScores'] ?? null)
            ?? []
        );

        $pci = (
            ($attemptResult['pci'] ?? null)
            ?? []
        );

        $engineVersion = (string) (
            ($attemptResult['engine_version'] ?? null)
            ?? ($attemptResult['scoring_engine_version'] ?? null)
            ?? ($result?->report_engine_version ?? '')
        );

        $profileVersion = (string) (
            ($attemptResult['profile_version'] ?? null)
            ?? ($result?->profile_version ?? null)
            ?? config('fap.profile_version', 'mbti32-v2.5')
        );

        $contentPackageVersion = (string) (
            ($attemptResult['content_package_version'] ?? null)
            ?? ($result?->content_package_version ?? null)
            ?? $this->defaultDirVersion()
        );

        $computedAt = (
            ($attemptResult['computed_at'] ?? null)
            ?? ($result?->computed_at ? $result->computed_at->toIso8601String() : null)
        );

        $dims = ['EI', 'SN', 'TF', 'JP', 'AT'];

        if (! is_array($scoresJson)) {
            $scoresJson = [];
        }
        if (! is_array($scoresPct)) {
            $scoresPct = [];
        }
        if (! is_array($axisStates)) {
            $axisStates = [];
        }
        if (! is_array($facetScores)) {
            $facetScores = [];
        }
        if (! is_array($pci)) {
            $pci = [];
        }

        foreach ($dims as $dim) {
            if (! array_key_exists($dim, $scoresJson)) {
                $scoresJson[$dim] = ['a' => 0, 'b' => 0, 'neutral' => 0, 'sum' => 0, 'total' => 0];
            }
            if (! array_key_exists($dim, $scoresPct)) {
                $scoresPct[$dim] = 50;
            }
            if (! array_key_exists($dim, $axisStates)) {
                $axisStates[$dim] = 'moderate';
            }
        }

        return [
            'ok' => true,
            'attempt_id' => $attemptId,
            'scale_code' => $scaleCode,
            'scale_version' => $scaleVersion,
            'type_code' => $typeCode,
            'scores' => $scoresJson,
            'scores_pct' => $scoresPct,
            'axis_states' => $axisStates,
            'facet_scores' => $facetScores,
            'pci' => $pci,
            'engine_version' => $engineVersion,
            'profile_version' => $profileVersion,
            'content_package_version' => $contentPackageVersion,
            'computed_at' => $computedAt,
        ];
    }

    public function recordResultViewEvents(LegacyRequestContext $context, Attempt $attempt, array $payload): void
    {
        $shareId = $context->shareId();

        $funnel = $this->readFunnelMetaFromContext($context, $attempt);
        $eventRequest = $context->toEventRequest();

        $resultViewMeta = $this->mergeEventMeta([
            'type_code' => (string) ($payload['type_code'] ?? ''),
            'engine_version' => 'v1.2',
            'content_package_version' => (string) ($payload['content_package_version'] ?? ''),
            'share_id' => $shareId,
        ], $funnel);

        $this->logEvent('result_view', $eventRequest, [
            'anon_id' => $attempt->anon_id,
            'scale_code' => (string) ($payload['scale_code'] ?? $attempt->scale_code ?? ''),
            'scale_version' => (string) ($payload['scale_version'] ?? $attempt->scale_version ?? ''),
            'attempt_id' => (string) $attempt->id,
            'channel' => $funnel['channel'] ?? null,
            'client_platform' => $funnel['client_platform'] ?? null,
            'client_version' => $funnel['version'] ?? null,
            'region' => $attempt->region ?? 'CN_MAINLAND',
            'locale' => $attempt->locale ?? 'zh-CN',
            'share_id' => $shareId,
            'meta_json' => $resultViewMeta,
        ]);

        if ($shareId !== null) {
            $shareViewMeta = $this->mergeEventMeta([
                'share_id' => $shareId,
                'page' => 'result_page',
            ], $funnel);

            $this->logEvent('share_view', $eventRequest, [
                'anon_id' => $attempt->anon_id,
                'scale_code' => (string) ($payload['scale_code'] ?? $attempt->scale_code ?? ''),
                'scale_version' => (string) ($payload['scale_version'] ?? $attempt->scale_version ?? ''),
                'attempt_id' => (string) $attempt->id,
                'channel' => $funnel['channel'] ?? null,
                'client_platform' => $funnel['client_platform'] ?? null,
                'client_version' => $funnel['version'] ?? null,
                'region' => $attempt->region ?? 'CN_MAINLAND',
                'locale' => $attempt->locale ?? 'zh-CN',
                'share_id' => $shareId,
                'meta_json' => $shareViewMeta,
            ]);
        }
    }

    /**
     * Build a legacy-compatible report payload for isolated compatibility paths.
     */
    public function getReportPayload(Attempt $attempt, LegacyRequestContext $context): array
    {
        $attemptId = (string) $attempt->id;

        $result = Result::query()
            ->where('org_id', (int) ($attempt->org_id ?? 0))
            ->where('attempt_id', $attemptId)
            ->first();

        if (! $result) {
            throw (new ModelNotFoundException)->setModel(Result::class, [$attemptId]);
        }

        $userId = $this->resolveUserId($context);
        $anonId = $this->resolveAnonId($context);
        $benefitCode = $this->resolveReportBenefitCode($attempt, $context);

        $hasFullAccess = app(EntitlementManager::class)->hasFullAccess(
            (int) ($attempt->org_id ?? 0),
            $userId !== '' ? $userId : null,
            $anonId !== '' ? $anonId : null,
            $attemptId,
            $benefitCode
        );

        if (! $hasFullAccess) {
            return [
                'status' => 402,
                'body' => [
                    'ok' => false,
                    'error' => 'PAYMENT_REQUIRED',
                    'message' => 'report locked',
                ],
            ];
        }

        $shareId = $context->shareId() ?? '';
        $includePsychometrics = $context->includeContains('psychometrics');
        $refresh = $context->queryFlag('refresh');

        $contentPackageVersion = (string) ($result->content_package_version ?? $this->defaultDirVersion());
        $eventAnonId = trim((string) ($attempt->anon_id ?? $anonId));
        if ($eventAnonId === '') {
            $eventAnonId = null;
        }

        if ($this->legacyDrainEnabled()) {
            return $this->getDrainedReportPayload($attempt, $result, $context, $hasFullAccess, $contentPackageVersion, $shareId, $refresh, $eventAnonId);
        }

        $reportJob = $this->ensureReportJob($attemptId, $refresh);
        if ($refresh || $reportJob->wasRecentlyCreated) {
            $this->dispatchReportJob($reportJob);
        }

        if ($reportJob->status === 'failed') {
            return [
                'status' => 500,
                'body' => [
                    'ok' => false,
                    'status' => 'failed',
                    'error' => 'REPORT_FAILED',
                    'message' => $reportJob->last_error ?? 'Report generation failed',
                    'job_id' => $reportJob->id,
                ],
            ];
        }

        $status = (string) ($reportJob->status ?? 'queued');
        if (! in_array($status, ['success', 'queued', 'running', 'failed'], true)) {
            $status = 'queued';
        }

        if (in_array($status, ['queued', 'running'], true)) {
            $deadline = microtime(true) + 3.0;
            $latest = $reportJob;

            while (microtime(true) < $deadline) {
                usleep(100000);
                $latest = ReportJob::query()->where('attempt_id', $attemptId)->first();
                if (! $latest) {
                    break;
                }

                $status = (string) ($latest->status ?? 'queued');
                if ($status === 'success' || $status === 'failed') {
                    break;
                }
            }

            if ($status === 'failed') {
                return [
                    'status' => 500,
                    'body' => [
                        'ok' => false,
                        'status' => 'failed',
                        'error' => 'REPORT_FAILED',
                        'message' => $latest?->last_error ?? 'Report generation failed',
                        'job_id' => $latest?->id,
                    ],
                ];
            }

            if ($status !== 'success') {
                return [
                    'status' => 202,
                    'body' => [
                        'ok' => true,
                        'status' => $status,
                        'job_id' => $latest?->id ?? $reportJob->id,
                    ],
                ];
            }

            $reportJob = $latest ?? $reportJob;
        }

        $reportPayload = is_array($reportJob->report_json ?? null)
            ? $reportJob->report_json
            : null;

        if (! is_array($reportPayload)) {
            $scaleCode = (string) (
                $result?->scale_code
                ?? $attempt->scale_code
                ?? data_get($attempt->result_json, 'scale_code', 'MBTI')
            );

            try {
                $reportPayload = $this->artifactStore->getReportJson($scaleCode, $attemptId);
            } catch (Throwable $e) {
                Log::error('LEGACY_REPORT_CACHE_READ_FAILED', [
                    'attempt_id' => $attemptId,
                    'request_id' => $this->requestId($context),
                    'path' => $this->artifactStore->reportCanonicalPath($scaleCode, $attemptId),
                    'message' => $e->getMessage(),
                ]);

                throw $e;
            }
        }

        if (! is_array($reportPayload)) {
            return [
                'status' => 500,
                'body' => [
                    'ok' => false,
                    'status' => 'failed',
                    'error' => 'REPORT_MISSING',
                    'message' => 'Report payload is missing',
                    'job_id' => $reportJob->id,
                ],
            ];
        }

        if (! array_key_exists('tags', $reportPayload) || ! is_array($reportPayload['tags'])) {
            $reportPayload['tags'] = [];
        }

        $funnel = $this->readFunnelMetaFromContext($context, $attempt);
        $eventRequest = $context->toEventRequest();
        $reportViewMeta = $this->mergeEventMeta([
            'type_code' => (string) ($result->type_code ?? ''),
            'engine_version' => 'v1.2',
            'content_package_version' => $contentPackageVersion,
            'share_id' => ($shareId !== '' ? $shareId : null),
            'refresh' => $refresh,
            'cache' => ! $refresh,
        ], $funnel);

        $this->logEvent('report_view', $eventRequest, [
            'anon_id' => $eventAnonId,
            'scale_code' => (string) ($result->scale_code ?? ''),
            'scale_version' => (string) ($result->scale_version ?? ''),
            'attempt_id' => $attemptId,
            'channel' => $funnel['channel'] ?? null,
            'client_platform' => $funnel['client_platform'] ?? null,
            'client_version' => $funnel['version'] ?? null,
            'region' => $attempt->region ?? 'CN_MAINLAND',
            'locale' => $attempt->locale ?? 'zh-CN',
            'share_id' => ($shareId !== '' ? $shareId : null),
            'meta_json' => $reportViewMeta,
        ]);

        if ($shareId !== '') {
            $shareViewMeta = $this->mergeEventMeta([
                'share_id' => $shareId,
                'page' => 'report_page',
            ], $funnel);

            $this->logEvent('share_view', $eventRequest, [
                'anon_id' => $eventAnonId,
                'scale_code' => (string) ($result->scale_code ?? ''),
                'scale_version' => (string) ($result->scale_version ?? ''),
                'attempt_id' => $attemptId,
                'channel' => $funnel['channel'] ?? null,
                'client_platform' => $funnel['client_platform'] ?? null,
                'client_version' => $funnel['version'] ?? null,
                'region' => $attempt->region ?? 'CN_MAINLAND',
                'locale' => $attempt->locale ?? 'zh-CN',
                'share_id' => $shareId,
                'meta_json' => $shareViewMeta,
            ]);
        }

        if ($includePsychometrics) {
            // This include is legacy-only compatibility data. Prefer current result quality and
            // keep attempts.calculation_snapshot_json only as a fallback source for older payloads.
            $reportPayload['psychometrics'] = $this->buildLegacyPsychometricsInclude($attempt, $result);
        }

        return [
            'status' => 200,
            'body' => [
                'ok' => true,
                'attempt_id' => $attemptId,
                'type_code' => (string) ($reportPayload['profile']['type_code'] ?? $result->type_code),
                'report' => $reportPayload,
            ],
        ];
    }

    private function resolveUserId(LegacyRequestContext $context): string
    {
        return trim((string) ($context->resolvedUserId() ?? ''));
    }

    /**
     * @return array<string,mixed>|null
     */
    private function buildLegacyPsychometricsInclude(Attempt $attempt, Result $result): ?array
    {
        $snapshot = $attempt->calculation_snapshot_json;
        if (is_string($snapshot)) {
            $decoded = json_decode($snapshot, true);
            $snapshot = is_array($decoded) ? $decoded : null;
        }
        if (! is_array($snapshot)) {
            $snapshot = [];
        }

        unset($snapshot['iq52_shadow']);

        $resultPayload = is_array($result->result_json ?? null) ? $result->result_json : [];
        $quality = $resultPayload['quality'] ?? null;
        if (! is_array($quality)) {
            $quality = data_get($resultPayload, 'normed_json.quality');
        }
        if (! is_array($quality)) {
            $quality = $snapshot['quality'] ?? null;
        }

        if (is_array($quality)) {
            $snapshot['quality'] = $quality;
        }

        $scaleCode = strtoupper(trim((string) ($attempt->scale_code ?? $result->scale_code ?? '')));
        if ($scaleCode === 'MBTI') {
            $legacyVersion = trim((string) ($snapshot['version'] ?? ''));
            $minimal = [];
            if ($legacyVersion !== '') {
                $minimal['version'] = $legacyVersion;
            }
            if (is_array($quality)) {
                $minimal['quality'] = $quality;
            }

            return $minimal !== [] ? $minimal : null;
        }

        return $snapshot !== [] ? $snapshot : null;
    }

    private function resolveAnonId(LegacyRequestContext $context): string
    {
        $anonId = trim((string) ($context->resolvedAnonId() ?? ''));
        if ($anonId !== '') {
            return $anonId;
        }

        return trim((string) ($this->orgContext->anonId() ?? ''));
    }

    private function resolveReportBenefitCode(Attempt $attempt, LegacyRequestContext $context): string
    {
        if (! \App\Support\SchemaBaseline::hasTable('scales_registry')) {
            return '';
        }

        $scaleCode = trim((string) ($attempt->scale_code ?? ''));
        if ($scaleCode === '') {
            return '';
        }

        try {
            $row = DB::table('scales_registry')
                ->where('org_id', (int) ($attempt->org_id ?? 0))
                ->where('code', $scaleCode)
                ->first();
        } catch (Throwable $e) {
            Log::error('LEGACY_REPORT_BENEFIT_RESOLVE_FAILED', [
                'attempt_id' => (string) $attempt->id,
                'request_id' => $this->requestId($context),
                'message' => $e->getMessage(),
            ]);

            throw $e;
        }

        if (! $row) {
            return '';
        }

        $commercial = $row->commercial_json ?? null;
        if (is_string($commercial)) {
            $decoded = json_decode($commercial, true);
            $commercial = is_array($decoded) ? $decoded : null;
        }
        if (! is_array($commercial)) {
            return '';
        }

        $benefitCode = strtoupper(trim((string) ($commercial['report_benefit_code'] ?? '')));
        if ($benefitCode === '') {
            $benefitCode = strtoupper(trim((string) ($commercial['credit_benefit_code'] ?? '')));
        }

        return $benefitCode;
    }

    private function ensureReportJob(string $attemptId, bool $reset = false): ReportJob
    {
        $job = ReportJob::query()->where('attempt_id', $attemptId)->first();

        if (! $job) {
            $orgId = (int) (Attempt::query()->where('id', $attemptId)->value('org_id') ?? 0);

            return ReportJob::create([
                'id' => (string) Str::uuid(),
                'org_id' => $orgId,
                'attempt_id' => $attemptId,
                'status' => 'queued',
                'tries' => 0,
                'available_at' => now(),
            ]);
        }

        if (empty($job->org_id)) {
            $orgId = (int) (Attempt::query()->where('id', $attemptId)->value('org_id') ?? 0);
            if ($orgId > 0) {
                $job->org_id = $orgId;
                $job->save();
            }
        }

        if ($reset) {
            $job->status = 'queued';
            $job->available_at = now();
            $job->started_at = null;
            $job->finished_at = null;
            $job->failed_at = null;
            $job->last_error = null;
            $job->last_error_trace = null;
            $job->report_json = null;
            $job->save();
        }

        return $job;
    }

    private function dispatchReportJob(ReportJob $job): void
    {
        GenerateReportJob::dispatch($job->attempt_id, $job->id)->onQueue('reports');
    }

    private function legacyDrainEnabled(): bool
    {
        return (bool) config('storage_rollout.legacy_drain_enabled', false);
    }

    private function drainedJobId(string $attemptId): string
    {
        return 'legacy-drained-'.$attemptId;
    }

    private function getDrainedReportPayload(
        Attempt $attempt,
        Result $result,
        LegacyRequestContext $context,
        bool $hasFullAccess,
        string $contentPackageVersion,
        string $shareId,
        bool $refresh,
        ?string $eventAnonId,
    ): array {
        $attemptId = (string) $attempt->id;
        if (! $hasFullAccess) {
            return [
                'status' => 402,
                'body' => [
                    'ok' => false,
                    'error' => 'PAYMENT_REQUIRED',
                    'message' => 'report locked',
                ],
            ];
        }

        $reportPayload = $this->artifactStore->getReportJson((string) ($result->scale_code ?? $attempt->scale_code ?? 'MBTI'), $attemptId);
        $snapshot = ReportSnapshot::query()
            ->where('attempt_id', $attemptId)
            ->first();
        if (! is_array($reportPayload)) {
            $snapshotPayload = is_array($snapshot?->report_full_json ?? null)
                ? $snapshot?->report_full_json
                : (is_array($snapshot?->report_json ?? null) ? $snapshot?->report_json : null);
            if (is_array($snapshotPayload)) {
                $reportPayload = $snapshotPayload;
            }
        }

        if (! is_array($reportPayload)) {
            $snapshotStatus = strtolower(trim((string) ($snapshot?->status ?? 'queued')));
            if (in_array($snapshotStatus, ['failed', 'error'], true)) {
                return [
                    'status' => 500,
                    'body' => [
                        'ok' => false,
                        'status' => 'failed',
                        'error' => 'REPORT_FAILED',
                        'message' => (string) ($snapshot?->last_error ?? 'Report generation failed'),
                        'job_id' => $this->drainedJobId($attemptId),
                    ],
                ];
            }

            return [
                'status' => 202,
                'body' => [
                    'ok' => true,
                    'status' => 'queued',
                    'job_id' => $this->drainedJobId($attemptId),
                ],
            ];
        }

        if (! array_key_exists('tags', $reportPayload) || ! is_array($reportPayload['tags'])) {
            $reportPayload['tags'] = [];
        }

        $funnel = $this->readFunnelMetaFromContext($context, $attempt);
        $eventRequest = $context->toEventRequest();
        $reportViewMeta = $this->mergeEventMeta([
            'type_code' => (string) ($result->type_code ?? ''),
            'engine_version' => 'v1.2',
            'content_package_version' => $contentPackageVersion,
            'share_id' => ($shareId !== '' ? $shareId : null),
            'refresh' => $refresh,
            'cache' => ! $refresh,
            'legacy_drain_enabled' => true,
        ], $funnel);

        $this->logEvent('report_view', $eventRequest, [
            'anon_id' => $eventAnonId,
            'scale_code' => (string) ($result->scale_code ?? ''),
            'scale_version' => (string) ($result->scale_version ?? ''),
            'attempt_id' => $attemptId,
            'channel' => $funnel['channel'] ?? null,
            'client_platform' => $funnel['client_platform'] ?? null,
            'client_version' => $funnel['version'] ?? null,
            'region' => $attempt->region ?? 'CN_MAINLAND',
            'locale' => $attempt->locale ?? 'zh-CN',
            'share_id' => ($shareId !== '' ? $shareId : null),
            'meta_json' => $reportViewMeta,
        ]);

        if ($shareId !== '') {
            $shareViewMeta = $this->mergeEventMeta([
                'share_id' => $shareId,
                'page' => 'report_page',
            ], $funnel);

            $this->logEvent('share_view', $eventRequest, [
                'anon_id' => $eventAnonId,
                'scale_code' => (string) ($result->scale_code ?? ''),
                'scale_version' => (string) ($result->scale_version ?? ''),
                'attempt_id' => $attemptId,
                'channel' => $funnel['channel'] ?? null,
                'client_platform' => $funnel['client_platform'] ?? null,
                'client_version' => $funnel['version'] ?? null,
                'region' => $attempt->region ?? 'CN_MAINLAND',
                'locale' => $attempt->locale ?? 'zh-CN',
                'share_id' => ($shareId !== '' ? $shareId : null),
                'meta_json' => $shareViewMeta,
            ]);
        }

        return [
            'status' => 200,
            'body' => $reportPayload,
        ];
    }

    private function readFunnelMetaFromContext(LegacyRequestContext $context, ?Attempt $attempt = null): array
    {
        $experiment = trim((string) ($context->headerValue('X-Experiment') ?? ''));
        $version = trim((string) ($context->headerValue('X-App-Version') ?? ''));
        $channel = trim((string) ($context->headerValue('X-Channel') ?? ($attempt?->channel ?? '')));
        $clientPlatform = trim((string) ($context->headerValue('X-Client-Platform') ?? ''));
        $entryPage = trim((string) ($context->headerValue('X-Entry-Page') ?? ''));

        return [
            'experiment' => ($experiment !== '' ? $experiment : null),
            'version' => ($version !== '' ? $version : null),
            'channel' => ($channel !== '' ? $channel : null),
            'client_platform' => ($clientPlatform !== '' ? $clientPlatform : null),
            'entry_page' => ($entryPage !== '' ? $entryPage : null),
        ];
    }

    private function mergeEventMeta(array $base, array $funnel): array
    {
        return array_merge($base, $funnel);
    }

    private function defaultDirVersion(): string
    {
        return (string) config(
            'content_packs.default_dir_version',
            config('content.default_versions.default', 'MBTI-CN-v0.3')
        );
    }

    private function requestId(LegacyRequestContext $context): string
    {
        return $context->resolvedRequestId();
    }
}
