<?php

namespace App\Http\Controllers\API\V0_3;

use App\DTO\Commerce\PurchaseActor;
use App\Exceptions\Api\ApiProblemException;
use App\Http\Controllers\API\V0_3\Concerns\ResolvesAttemptOwnership;
use App\Http\Controllers\Controller;
use App\Http\Requests\PurchaseRequestActor;
use App\Models\Attempt;
use App\Models\AttemptEmailBinding;
use App\Models\AttemptInviteUnlock;
use App\Models\Result;
use App\Models\UnifiedAccessProjection;
use App\Repositories\Report\ReportAccessActor;
use App\Repositories\Report\ReportSubjectRepository;
use App\Services\Access\AttemptUnlockProjectionRepairService;
use App\Services\Analytics\EventRecorder;
use App\Services\Analytics\ResultVisibilityObservation;
use App\Services\Assessment\LocalizedForm;
use App\Services\Attempts\AttemptSubmissionService;
use App\Services\Attempts\InviteUnlock\InviteUnlockDiagnostics;
use App\Services\Attempts\ResultProcessingTimingService;
use App\Services\BigFive\BigFivePublicFormSummaryBuilder;
use App\Services\BigFive\BigFiveReadingCopyProjection;
use App\Services\BigFive\ReportEngine\Bridge\BigFiveLiveRuntimeBridge;
use App\Services\Cms\PersonalityDesktopCloneContentService;
use App\Services\Commerce\CareerAssessmentPurchase;
use App\Services\Commerce\MainstreamReportPurchase;
use App\Services\Commerce\MbtiAccessHubBuilder;
use App\Services\Commerce\OrderManager;
use App\Services\Commerce\ReportUnlockOptionResolver;
use App\Services\Commerce\RiasecReportPurchase;
use App\Services\Content\EnneagramPackLoader;
use App\Services\Enneagram\EnneagramObservationStateService;
use App\Services\Enneagram\EnneagramPublicFormSummaryBuilder;
use App\Services\Enneagram\EnneagramPublicProjectionService;
use App\Services\Enneagram\EnneagramReadingCopyProjection;
use App\Services\Eq\Eq60ReadingCopyProjection;
use App\Services\Eq\Eq60ResultPageProjection;
use App\Services\Eq\EqAgentContextBuilder;
use App\Services\Eq\EqAgentRuntimeResponder;
use App\Services\Eq\EqJourneyStateService;
use App\Services\Iq\IqResultPayloadRedactor;
use App\Services\Mbti\MbtiActionJourneyContractService;
use App\Services\Mbti\MbtiAdaptiveSelectionService;
use App\Services\Mbti\MbtiBigFiveSynthesisService;
use App\Services\Mbti\MbtiIntraTypeProfileService;
use App\Services\Mbti\MbtiLongitudinalMemoryService;
use App\Services\Mbti\MbtiPrivacyConsentContractService;
use App\Services\Mbti\MbtiPublicFormSummaryBuilder;
use App\Services\Mbti\MbtiPublicProjectionService;
use App\Services\Mbti\MbtiPublicSummaryV1Builder;
use App\Services\Mbti\MbtiReadModelContractService;
use App\Services\Mbti\MbtiResultPersonalizationService;
use App\Services\Mbti\MbtiUserStateOrchestrationService;
use App\Services\Mbti\MbtiWorkingLifeConsolidationService;
use App\Services\Observability\ClinicalComboTelemetry;
use App\Services\Observability\Sds20Telemetry;
use App\Services\Report\BigFiveReportComposer;
use App\Services\Report\InviteUnlockSummaryBuilder;
use App\Services\Report\MbtiPreviewContractBuilder;
use App\Services\Report\Pdf\CompleteAssessmentPdf;
use App\Services\Report\Pdf\IqReportPdfProjection;
use App\Services\Report\Pdf\ReportPdfDocumentService;
use App\Services\Report\Pdf\ResultPagePdfExportException;
use App\Services\Report\Pdf\ResultPagePdfTokenService;
use App\Services\Report\ReportAccess;
use App\Services\Report\ReportGatekeeper;
use App\Services\Report\Resolvers\AccessResolver;
use App\Services\Report\TaiwanResultCopy;
use App\Services\Results\ResultEmailReadAccessService;
use App\Services\Riasec\RiasecPublicFormSummaryBuilder;
use App\Services\Riasec\RiasecPublicProjectionService;
use App\Services\Scale\ScaleCodeResponseProjector;
use App\Support\Logging\SensitiveDiagnosticRedactor;
use App\Support\Mbti\MbtiReportAccessPolicy;
use App\Support\OrgContext;
use App\Support\SchemaBaseline;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Ramsey\Uuid\Uuid;

class AttemptReadController extends Controller
{
    use ResolvesAttemptOwnership;

    private const PUBLIC_RESULT_READ_SCALES = ['MBTI', 'BIG5_OCEAN', 'IQ_RAVEN', 'EQ_60', 'ENNEAGRAM', 'RIASEC'];

    private const SENSITIVE_RESULT_READ_SCALES = ['SDS_20', 'CLINICAL_COMBO_68'];

    private const PRIVATE_NO_STORE_HEADERS = [
        'Cache-Control' => 'private, no-store',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ];

    public function __construct(
        private AttemptSubmissionService $attemptSubmissionService,
        private ResultProcessingTimingService $resultProcessingTimingService,
        private ReportGatekeeper $reportGatekeeper,
        private ReportPdfDocumentService $reportPdfDocumentService,
        private ResultPagePdfTokenService $resultPagePdfTokenService,
        private BigFiveReportComposer $bigFiveReportComposer,
        private BigFivePublicFormSummaryBuilder $bigFivePublicFormSummaryBuilder,
        private EnneagramPublicProjectionService $enneagramPublicProjectionService,
        private EnneagramPublicFormSummaryBuilder $enneagramPublicFormSummaryBuilder,
        private EnneagramObservationStateService $enneagramObservationStateService,
        private EqAgentContextBuilder $eqAgentContextBuilder,
        private EqAgentRuntimeResponder $eqAgentRuntimeResponder,
        private EqJourneyStateService $eqJourneyStateService,
        private RiasecPublicProjectionService $riasecPublicProjectionService,
        private RiasecPublicFormSummaryBuilder $riasecPublicFormSummaryBuilder,
        private MbtiPrivacyConsentContractService $mbtiPrivacyConsentContractService,
        private MbtiPublicProjectionService $mbtiPublicProjectionService,
        private MbtiPublicFormSummaryBuilder $mbtiPublicFormSummaryBuilder,
        private MbtiPublicSummaryV1Builder $mbtiPublicSummaryV1Builder,
        private MbtiUserStateOrchestrationService $mbtiUserStateOrchestrationService,
        private MbtiActionJourneyContractService $mbtiActionJourneyContractService,
        private MbtiAdaptiveSelectionService $mbtiAdaptiveSelectionService,
        private MbtiIntraTypeProfileService $mbtiIntraTypeProfileService,
        private MbtiReadModelContractService $mbtiReadModelContractService,
        private MbtiWorkingLifeConsolidationService $mbtiWorkingLifeConsolidationService,
        private MbtiAccessHubBuilder $mbtiAccessHubBuilder,
        private ReportUnlockOptionResolver $reportUnlockOptions,
        private MbtiPreviewContractBuilder $mbtiPreviewContractBuilder,
        private InviteUnlockSummaryBuilder $inviteUnlockSummaryBuilder,
        private EventRecorder $eventRecorder,
        private ScaleCodeResponseProjector $responseProjector,
        private ReportSubjectRepository $reportSubjects,
        private AttemptUnlockProjectionRepairService $projectionRepair,
    ) {}

    /**
     * GET /api/v0.3/attempts/{id}
     */
    public function show(Request $request, string $id): JsonResponse
    {
        return $this->result($request, $id);
    }

    /** @return array<string,mixed> */
    private function decodeArray(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }
        if (! is_string($value) || trim($value) === '') {
            return [];
        }
        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * GET /api/v0.3/attempts/{attempt_id}/submission
     */
    public function submission(Request $request, string $attemptId): JsonResponse
    {
        $attempt = $this->resolveAttemptForSubmissionRead($request, $attemptId);
        $payload = $this->latestSubmissionPayload($request, $attemptId, $attempt);

        $status = (int) ($payload['http_status'] ?? 200);
        unset($payload['http_status']);

        return $this->privateNoStoreJson($payload, $status);
    }

    /**
     * GET /api/v0.3/attempts/{id}/result
     */
    public function result(Request $request, string $id): JsonResponse
    {
        $orgId = $this->currentOrgContext()->orgId();
        $submissionPayload = $this->latestReadableSubmission($request, $id);
        if (($submissionPayload['ok'] ?? false) === true) {
            $submissionState = strtolower(trim((string) data_get($submissionPayload, 'submission.state', 'pending')));
            if (in_array($submissionState, ['pending', 'running'], true)) {
                return $this->pendingSubmissionResponse($id, $submissionPayload, includeReport: false);
            }

            if ($submissionState === 'failed') {
                return $this->failedSubmissionResponse($id, $submissionPayload, includeReport: false);
            }
        }

        $result = Result::query()->where('org_id', $orgId)->where('attempt_id', $id)->first();
        if (! $result instanceof Result) {
            if (($submissionPayload['ok'] ?? false) === true) {
                $submissionState = strtolower(trim((string) data_get($submissionPayload, 'submission.state', 'pending')));
                if ($submissionState === 'succeeded') {
                    return $this->missingResultAfterSubmissionResponse($id, $submissionPayload, includeReport: false);
                }
            }

            throw new ApiProblemException(404, 'RESULT_NOT_FOUND', 'result not found.');
        }

        $responseCodes = $this->resolveResponseScaleCodes($result);
        $scaleCode = $this->resolveNormalizedScaleCode($responseCodes);
        $attempt = $this->resolveAttemptForResultRead($request, $orgId, $id, $scaleCode);
        if (app(RiasecReportPurchase::class)->managed($attempt)) {
            return $this->privateNoStoreJson(TaiwanResultCopy::attach($attempt, app(RiasecReportPurchase::class)->present($request, $attempt)));
        }
        $this->enforceEmailBindingForRead($request, $orgId, $attempt, $scaleCode);
        if ($attempt instanceof Attempt && $this->localizedAttempt($attempt)) {
            return $this->privateNoStoreJson(LocalizedForm::freeResult($request, $attempt));
        }
        $attemptId = $this->resolveAttemptId($result, $attempt, $id);
        $emailTokenActor = $this->resultEmailReadAccess()->tokenActorForRequest($request, $orgId, $attemptId);
        $readUserId = $emailTokenActor['user_id'] ?? $this->resolveUserId($request);
        $readAnonId = $emailTokenActor['anon_id'] ?? $this->resolveAnonId($request);
        $packId = $this->preferredStringField($result, $attempt, 'pack_id');
        $dirVersion = $this->preferredStringField($result, $attempt, 'dir_version');
        $contentPackageVersion = $this->preferredStringField($result, $attempt, 'content_package_version');
        $scoringSpecVersion = $this->preferredStringField($result, $attempt, 'scoring_spec_version');
        $reportEngineVersion = $this->preferredStringField($result, null, 'report_engine_version', 'v1.2');
        $mbtiFormSummary = $scaleCode === 'MBTI'
            ? $this->resolveMbtiFormSummary($request, $attempt, $result)
            : null;
        $big5FormSummary = $scaleCode === 'BIG5_OCEAN'
            ? $this->resolveBigFiveFormSummary($request, $attempt, $result)
            : null;
        $enneagramFormSummary = $scaleCode === 'ENNEAGRAM'
            ? $this->resolveEnneagramFormSummary($request, $attempt, $result)
            : null;
        $riasecFormSummary = $scaleCode === 'RIASEC'
            ? $this->riasecPublicFormSummaryBuilder->build($attempt, $result)
            : null;

        if ($scaleCode === 'CLINICAL_COMBO_68') {
            $gate = $this->reportGatekeeper->resolve(
                $orgId,
                $id,
                $this->resolveUserId($request),
                $this->resolveAnonId($request),
                $this->currentOrgContext()->role(),
                false,
                false,
                purchaseActor: PurchaseRequestActor::from($request, $attempt),
            );

            if (! ($gate['ok'] ?? false)) {
                $status = (int) ($gate['status'] ?? 0);
                if ($status <= 0) {
                    $error = strtoupper((string) data_get($gate, 'error_code', data_get($gate, 'error', 'REPORT_FAILED')));
                    $status = match ($error) {
                        'ATTEMPT_REQUIRED', 'SCALE_REQUIRED' => 400,
                        'ATTEMPT_NOT_FOUND', 'RESULT_NOT_FOUND', 'SCALE_NOT_FOUND' => 404,
                        default => 500,
                    };
                }

                abort($status, (string) ($gate['message'] ?? 'report generation failed.'));
            }

            $report = is_array($gate['report'] ?? null) ? $gate['report'] : [];
            $safeResult = [
                'scale_code' => $responseCodes['scale_code'],
                'scale_code_legacy' => $responseCodes['scale_code_legacy'],
                'scale_code_v2' => $responseCodes['scale_code_v2'],
                'scale_uid' => $responseCodes['scale_uid'],
                'quality' => is_array($gate['quality'] ?? null) ? $gate['quality'] : [],
                'scores' => is_array($report['scores'] ?? null) ? $report['scores'] : [],
                'report_tags' => is_array($report['report_tags'] ?? null) ? $report['report_tags'] : [],
                'sections' => is_array($report['sections'] ?? null) ? $report['sections'] : [],
            ];

            $request->merge(['attempt_id' => $attemptId]);
            $this->eventRecorder->recordFromRequest($request, 'result_view', $this->resolveUserId($request), [
                'scale_code' => $scaleCode,
                'pack_id' => $packId,
                'dir_version' => $dirVersion,
                'type_code' => (string) ($result->type_code ?? ''),
                'attempt_id' => $attemptId,
                'locked' => (bool) ($gate['locked'] ?? true),
                ...$this->mbtiFormEventMeta($mbtiFormSummary),
                ...$this->big5FormEventMeta($big5FormSummary),
            ]);

            $responsePayload = [
                'ok' => true,
                'attempt_id' => $attemptId,
                'type_code' => '',
                'scores' => $safeResult['scores'],
                'scores_pct' => [],
                'result' => $safeResult,
                'report' => $gate,
                'meta' => [
                    'scale_code' => $responseCodes['scale_code'],
                    'scale_code_legacy' => $responseCodes['scale_code_legacy'],
                    'scale_code_v2' => $responseCodes['scale_code_v2'],
                    'scale_uid' => $responseCodes['scale_uid'],
                    'pack_id' => $packId,
                    'dir_version' => $dirVersion,
                    'content_package_version' => $contentPackageVersion,
                    'scoring_spec_version' => $scoringSpecVersion,
                    'report_engine_version' => $reportEngineVersion,
                ],
            ];
            if (is_array($mbtiFormSummary)) {
                $responsePayload['mbti_form_v1'] = $mbtiFormSummary;
            }

            return $this->privateNoStoreJson($this->withProcessingTiming($responsePayload, $orgId, $id));
        }

        $payload = $result->result_json;
        if (! is_array($payload)) {
            $payload = [];
        }
        $payload['scale_code'] = $responseCodes['scale_code'];
        $payload['scale_code_legacy'] = $responseCodes['scale_code_legacy'];
        $payload['scale_code_v2'] = $responseCodes['scale_code_v2'];
        $payload['scale_uid'] = $responseCodes['scale_uid'];

        $compatTypeCode = (string) (($payload['type_code'] ?? null) ?? ($result->type_code ?? ''));

        $compatScores = $result->scores_json;
        if (! is_array($compatScores)) {
            $compatScores = $payload['scores_json'] ?? $payload['scores'] ?? [];
        }
        if (! is_array($compatScores)) {
            $compatScores = [];
        }

        $compatScoresPct = $result->scores_pct;
        if (! is_array($compatScoresPct)) {
            $compatScoresPct = $payload['scores_pct'] ?? ($payload['axis_scores_json']['scores_pct'] ?? null);
        }
        if (! is_array($compatScoresPct)) {
            $compatScoresPct = [];
        }
        if (IqResultPayloadRedactor::isIqScale($responseCodes['scale_code_legacy'], $responseCodes['scale_code_v2'])) {
            $payload = IqResultPayloadRedactor::redactAnswerKeys($payload);
            $compatScores = IqResultPayloadRedactor::redactAnswerKeys($compatScores);
            $compatScoresPct = IqResultPayloadRedactor::redactAnswerKeys($compatScoresPct);
        }

        $hasBigFiveProjectionFullAccess = $scaleCode === 'BIG5_OCEAN'
            && $attempt instanceof Attempt
            && $this->hasBigFiveFullAccess($request, $orgId, $attempt, $readUserId, $readAnonId);
        $big5Report = $scaleCode === 'BIG5_OCEAN' && $attempt instanceof Attempt
            ? $this->bigFiveReportComposer->composeVariant(
                $attempt,
                $result,
                $hasBigFiveProjectionFullAccess ? ReportAccess::VARIANT_FULL : ReportAccess::VARIANT_FREE,
            )
            : [];
        $big5Projection = is_array(data_get($big5Report, 'report._meta.big5_public_projection_v1'))
            ? data_get($big5Report, 'report._meta.big5_public_projection_v1')
            : [];
        $enneagramProjection = $scaleCode === 'ENNEAGRAM'
            ? $this->enneagramPublicProjectionService->buildFromResult(
                $result,
                (string) ($attempt?->locale ?? config('content_packs.default_locale', 'zh-CN'))
            )
            : [];
        $enneagramProjectionV2 = $scaleCode === 'ENNEAGRAM'
            ? $this->enneagramPublicProjectionService->buildV2FromResult(
                $result,
                (string) ($attempt?->locale ?? config('content_packs.default_locale', 'zh-CN'))
            )
            : [];
        $riasecProjection = $scaleCode === 'RIASEC'
            ? $this->riasecPublicProjectionService->buildFromResult(
                $result,
                (string) ($attempt?->locale ?? config('content_packs.default_locale', 'zh-CN'))
            )
            : [];
        $riasecProjectionV2 = $scaleCode === 'RIASEC'
            ? $this->riasecPublicProjectionService->buildV2FromResult(
                $result,
                (string) ($attempt?->locale ?? config('content_packs.default_locale', 'zh-CN')),
                false,
                true
            )
            : [];

        $mbtiEventMeta = $scaleCode === 'MBTI'
            ? $this->resolveMbtiResultViewEventMeta($request, $result, $attempt, $attemptId)
            : [];
        $big5EventMeta = $scaleCode === 'BIG5_OCEAN'
            ? $this->resolveBigFiveEventMetaFromProjection($big5Projection)
            : [];

        $request->merge(['attempt_id' => $attemptId]);
        $this->eventRecorder->recordFromRequest($request, 'result_view', $this->resolveUserId($request), [
            'scale_code' => $scaleCode,
            'pack_id' => $packId,
            'dir_version' => $dirVersion,
            'type_code' => (string) ($result->type_code ?? ''),
            'attempt_id' => $attemptId,
            ...$mbtiEventMeta,
            ...$this->mbtiFormEventMeta($mbtiFormSummary),
            ...$this->big5FormEventMeta($big5FormSummary),
            ...$this->enneagramFormEventMeta($enneagramFormSummary),
            ...$this->riasecFormEventMeta($riasecFormSummary),
            ...$big5EventMeta,
        ]);
        if ($scaleCode === 'ENNEAGRAM') {
            $this->eventRecorder->recordFromRequest($request, 'enneagram_result_viewed', $this->resolveUserId($request), $this->resolveEnneagramAnalyticsEventMeta(
                $attempt,
                $result,
                $enneagramProjectionV2,
            ));
        }

        $responsePayload = [
            'ok' => true,
            'attempt_id' => $attemptId,
            'type_code' => $compatTypeCode,
            'scores' => $compatScores,
            'scores_pct' => $compatScoresPct,
            'result' => $payload,
            'meta' => [
                'scale_code' => $responseCodes['scale_code'],
                'scale_code_legacy' => $responseCodes['scale_code_legacy'],
                'scale_code_v2' => $responseCodes['scale_code_v2'],
                'scale_uid' => $responseCodes['scale_uid'],
                'pack_id' => $packId,
                'dir_version' => $dirVersion,
                'content_package_version' => $contentPackageVersion,
                'scoring_spec_version' => $scoringSpecVersion,
                'report_engine_version' => $reportEngineVersion,
            ],
        ];
        if ($big5Projection !== []) {
            $responsePayload['big5_public_projection_v1'] = $big5Projection;
            $authority = data_get($big5Report, 'report._meta.big5_private_result_authority');
            if (is_array($authority)) {
                $responsePayload['big5_private_result_authority'] = $authority;
            }
            $controlledNarrative = is_array($big5Projection['controlled_narrative_v1'] ?? null)
                ? $big5Projection['controlled_narrative_v1']
                : [];
            if ($controlledNarrative !== []) {
                $responsePayload['controlled_narrative_v1'] = $controlledNarrative;
            }
            $culturalCalibration = is_array($big5Projection['cultural_calibration_v1'] ?? null)
                ? $big5Projection['cultural_calibration_v1']
                : [];
            if ($culturalCalibration !== []) {
                $responsePayload['cultural_calibration_v1'] = $culturalCalibration;
            }
            $comparative = is_array($big5Projection['comparative_v1'] ?? null)
                ? $big5Projection['comparative_v1']
                : [];
            if ($comparative !== []) {
                $responsePayload['comparative_v1'] = $comparative;
            }
        }
        if (is_array($mbtiFormSummary)) {
            $responsePayload['mbti_form_v1'] = $mbtiFormSummary;
        }
        if (is_array($big5FormSummary)) {
            $responsePayload['big5_form_v1'] = $big5FormSummary;
        }
        if ($scaleCode === 'EQ_60') {
            $snapshot = DB::table('report_snapshots')
                ->where('org_id', $orgId)
                ->where('attempt_id', $attemptId)
                ->where('status', 'ready')
                ->first();
            $snapshotReport = $snapshot !== null
                ? $this->decodeArray($snapshot->report_full_json ?? $snapshot->report_json ?? null)
                : [];
            $authority = data_get($snapshotReport, '_meta.eq60_private_result_authority');
            $snapshotBinding = data_get($snapshotReport, '_meta.snapshot_binding_v1');
            if (is_array($authority)) {
                $responsePayload['eq60_private_result_authority'] = $authority;
            }
            if (is_array($snapshotBinding)) {
                $responsePayload['eq60_snapshot_binding_v1'] = $snapshotBinding;
            }
        }
        if ($enneagramProjection !== []) {
            $responsePayload['enneagram_public_projection_v1'] = $enneagramProjection;
        }
        if ($enneagramProjectionV2 !== []) {
            $responsePayload['enneagram_public_projection_v2'] = $enneagramProjectionV2;
            $authority = data_get($enneagramProjectionV2, 'private_result_authority');
            if (is_array($authority)) {
                $responsePayload['enneagram_private_result_authority'] = $authority;
            }
        }
        if (is_array($enneagramFormSummary)) {
            $responsePayload['enneagram_form_v1'] = $enneagramFormSummary;
        }
        if ($riasecProjection !== []) {
            $responsePayload['riasec_public_projection_v1'] = $riasecProjection;
        }
        if ($riasecProjectionV2 !== []) {
            $responsePayload['riasec_public_projection_v2'] = $riasecProjectionV2;
            $authority = data_get($riasecProjectionV2, 'private_result_authority');
            if (is_array($authority)) {
                $responsePayload['riasec_private_result_authority'] = $authority;
            }
        }
        if (is_array($riasecFormSummary)) {
            $responsePayload['riasec_form_v1'] = $riasecFormSummary;
        }

        if (IqResultPayloadRedactor::isIqScale($responseCodes['scale_code_legacy'], $responseCodes['scale_code_v2'])) {
            $responsePayload = IqResultPayloadRedactor::redactAnswerKeys($responsePayload);
        }

        $responsePayload['result_visibility_receipt'] = app(ResultVisibilityObservation::class)->issue($attempt, $result);
        $responsePayload = TaiwanResultCopy::attach($attempt, $responsePayload);

        return $this->privateNoStoreJson($this->withProcessingTiming($responsePayload, $orgId, $id));
    }

    /** Owner-authenticated acknowledgment, separate from public analytics ingress. */
    public function observeResult(Request $request, string $id): JsonResponse
    {
        if (array_diff(array_keys($request->all()), ['receipt', 'consent_state', 'interaction']) !== []) {
            throw ValidationException::withMessages(['payload' => 'Unexpected observation fields.']);
        }
        $data = $request->validate([
            'receipt' => ['required', 'string', 'max:4096'],
            'consent_state' => ['required', 'in:granted'],
            'interaction' => ['sometimes', 'required', 'string', 'in:entry_visible,entry_clicked,payment_visible,payment_clicked'],
        ]);
        $attempt = $this->ownedAttemptQuery($request, $id)->first();
        $isMainstreamPurchase = $attempt?->scale_code !== 'MBTI' && app(MainstreamReportPurchase::class)->managed($attempt);
        if (! $attempt || ! ResultVisibilityObservation::supportsScale((string) $attempt->scale_code, $isMainstreamPurchase)) {
            throw new ApiProblemException(404, 'RESOURCE_NOT_FOUND', 'attempt not found.');
        }
        $orgId = (int) $attempt->org_id;
        $this->enforceEmailBindingForRead($request, $orgId, $attempt, (string) $attempt->scale_code);
        $result = Result::query()->where('org_id', $orgId)->where('attempt_id', $id)->first();
        $proof = $result ? app(ResultVisibilityObservation::class)->verify($data['receipt'], $attempt, $result) : null;
        if ($proof === null) {
            throw new ApiProblemException(422, 'INVALID_OBSERVATION_RECEIPT', 'invalid result observation receipt.');
        }
        $interaction = $data['interaction'] ?? null;
        $event = ResultVisibilityObservation::EVENT;
        $deduplicationKey = 'result-visible:'.$orgId.':'.$proof['nonce'];
        $purchaseEligible = ($proof['purchase_eligible'] ?? false) === true;
        $purchaseObservation = [];
        if ($purchaseEligible || $interaction !== null) {
            $riasecPurchase = app(RiasecReportPurchase::class);
            $isRiasec = $riasecPurchase->managed($attempt) && data_get($result->result_json, 'form_code') === 'riasec_60';
            abort_unless($purchaseEligible && ($isRiasec || $isMainstreamPurchase), 404);
            if ($isRiasec) {
                $riasecPurchase->owner($request, $attempt);
            }

            if ($interaction !== null) {
                $event = ($isRiasec ? 'riasec_purchase_' : 'report_purchase_').$interaction;
                $deduplicationKey .= ':'.$interaction;
            }
            $userAgent = (string) $request->userAgent();
            $purchaseObservation['purchase_eligible'] = true;
            $purchaseObservation['browser_family'] = match (true) {
                stripos($userAgent, 'MicroMessenger/') !== false => 'wechat',
                preg_match('/Android.+(?:; wv\)|Version\/4\.0.+Chrome\/)/i', $userAgent) === 1 => 'android_webview',
                default => 'other',
            };
        }
        $received = now()->utc();
        $persisted = $this->eventRecorder->recordConfirmed($event, null, [
            'measurement_observation' => [
                'version' => ResultVisibilityObservation::VERSION, 'consent_state' => 'granted',
                'server_read_at' => $proof['read_at'], 'server_received_at' => $received->toISOString(),
                ...$purchaseObservation,
            ],
        ], [
            '_event_id' => (string) Uuid::uuid5(Uuid::NAMESPACE_URL, $deduplicationKey),
            'org_id' => $orgId, 'attempt_id' => $id, 'anon_id' => $attempt->anon_id,
            'scale_code' => $attempt->scale_code, 'locale' => $attempt->locale, 'occurred_at' => $received,
        ]);

        return $this->privateNoStoreJson(['ok' => $persisted, 'persisted' => $persisted], $persisted ? 202 : 503);
    }

    /**
     * GET /api/v0.3/attempts/{id}/report
     */
    public function report(Request $request, string $id): JsonResponse
    {
        $refreshRaw = strtolower(trim((string) $request->query('refresh', '0')));
        $forceRefresh = in_array($refreshRaw, ['1', 'true', 'yes', 'on'], true);
        $requestedReportLocale = $this->normalizeReportLocale((string) $request->query('locale', ''));

        $orgId = $this->currentOrgContext()->orgId();
        $userId = $this->resolveUserId($request);
        $anonId = $this->resolveAnonId($request);
        $submissionPayload = $this->latestReadableSubmission($request, $id);
        if (($submissionPayload['ok'] ?? false) === true) {
            $submissionState = strtolower(trim((string) data_get($submissionPayload, 'submission.state', 'pending')));
            if (in_array($submissionState, ['pending', 'running'], true)) {
                return $this->pendingSubmissionResponse($id, $submissionPayload, includeReport: true);
            }

            if ($submissionState === 'failed') {
                return $this->failedSubmissionResponse($id, $submissionPayload, includeReport: true);
            }
        }

        $result = Result::query()->where('org_id', $orgId)->where('attempt_id', $id)->first();
        if (! $result instanceof Result) {
            if (($submissionPayload['ok'] ?? false) === true) {
                $submissionState = strtolower(trim((string) data_get($submissionPayload, 'submission.state', 'pending')));
                if ($submissionState === 'succeeded') {
                    return $this->missingResultAfterSubmissionResponse($id, $submissionPayload, includeReport: true);
                }
            }

            throw new ApiProblemException(404, 'RESULT_NOT_FOUND', 'result not found.');
        }
        $responseCodes = $this->resolveResponseScaleCodes($result);
        $scaleCode = $this->resolveNormalizedScaleCode($responseCodes);
        $attempt = $this->resolveAttemptForReportRead($request, $id, $scaleCode);
        if (app(RiasecReportPurchase::class)->managed($attempt)) {
            return $this->privateNoStoreJson(TaiwanResultCopy::attach($attempt, app(RiasecReportPurchase::class)->present($request, $attempt)));
        }
        $this->enforceEmailBindingForRead($request, $orgId, $attempt, $scaleCode);
        $emailTokenActor = $this->resultEmailReadAccess()->tokenActorForRequest($request, $orgId, $id);
        $readUserId = $emailTokenActor['user_id'] ?? ($userId !== null ? (string) $userId : null);
        $readAnonId = $emailTokenActor['anon_id'] ?? $anonId;
        $mbtiFormSummary = $scaleCode === 'MBTI'
            ? $this->resolveMbtiFormSummary($request, $attempt, $result)
            : null;
        $big5FormSummary = $scaleCode === 'BIG5_OCEAN'
            ? $this->resolveBigFiveFormSummary($request, $attempt, $result)
            : null;
        $enneagramFormSummary = $scaleCode === 'ENNEAGRAM'
            ? $this->resolveEnneagramFormSummary($request, $attempt, $result)
            : null;
        $riasecFormSummary = $scaleCode === 'RIASEC'
            ? $this->riasecPublicFormSummaryBuilder->build($attempt, $result)
            : null;

        $gate = $this->resolveReportGate(
            $orgId,
            $id,
            $readUserId,
            $readAnonId,
            $this->currentOrgContext()->role(),
            $this->shouldUsePublicArtifactFallback($request, $attempt),
            $forceRefresh,
            PurchaseRequestActor::from($request, $attempt),
            $requestedReportLocale,
        );

        $scaleCode = strtoupper(trim((string) ($attempt->scale_code ?? '')));
        $reportViewMeta = [
            'variant' => strtolower(trim((string) ($gate['variant'] ?? 'free'))),
            'locked' => (bool) ($gate['locked'] ?? false),
            'source' => 'report_api',
            'access_level' => strtolower(trim((string) ($gate['access_level'] ?? 'free'))),
        ];
        if ($scaleCode === 'CLINICAL_COMBO_68') {
            app(ClinicalComboTelemetry::class)->reportViewed($attempt, $reportViewMeta);
        } elseif ($scaleCode === 'SDS_20') {
            app(Sds20Telemetry::class)->reportViewed($attempt, $reportViewMeta);
        }

        $gateMeta = [];
        if (isset($gate['meta']) && is_array($gate['meta'])) {
            $gateMeta = $gate['meta'];
        }
        // Bind the original composer payload before adding response-only scale aliases.
        $eqReadingCopy = $scaleCode === 'EQ_60' && is_array($gate['report'] ?? null)
            ? app(Eq60ReadingCopyProjection::class)->project($gate['report'])
            : null;
        $eqResultPage = $eqReadingCopy !== null && ! ($gate['locked'] ?? true)
            && ($gate['access_level'] ?? '') === 'full'
            ? app(Eq60ResultPageProjection::class)->project($gate['report'])
            : null;
        if (isset($gate['report']) && is_array($gate['report'])) {
            $gate['report'] = $this->projectScaleCodePayload($gate['report'], $responseCodes);
        }

        $responsePayload = array_merge($gate, [
            'scale_code' => $responseCodes['scale_code'],
            'scale_code_legacy' => $responseCodes['scale_code_legacy'],
            'scale_code_v2' => $responseCodes['scale_code_v2'],
            'scale_uid' => $responseCodes['scale_uid'],
            'meta' => array_merge($gateMeta, [
                'scale_code' => $responseCodes['scale_code'],
                'scale_code_legacy' => $responseCodes['scale_code_legacy'],
                'scale_code_v2' => $responseCodes['scale_code_v2'],
                'scale_uid' => $responseCodes['scale_uid'],
                'pack_id' => (string) ($attempt->pack_id ?? ''),
                'dir_version' => (string) ($attempt->dir_version ?? ''),
                'content_package_version' => (string) ($attempt->content_package_version ?? ''),
                'scoring_spec_version' => (string) ($attempt->scoring_spec_version ?? ''),
                'report_engine_version' => (string) ($result->report_engine_version ?? 'v1.2'),
            ]),
        ]);

        if ($eqResultPage !== null) {
            $responsePayload['eq60_result_page_v1'] = $eqResultPage;
        }

        if ($eqReadingCopy !== null) {
            $responsePayload['eq60_reading_copy_v1'] = $eqReadingCopy;
        }

        if ($scaleCode === 'ENNEAGRAM' && (bool) ($gate['generating'] ?? false)) {
            if (is_array($enneagramFormSummary)) {
                $responsePayload['enneagram_form_v1'] = $enneagramFormSummary;
            }

            return $this->privateNoStoreJson($this->withProcessingTiming($responsePayload, $orgId, $id), 202);
        }

        if ($scaleCode === 'MBTI') {
            if (($attempt->locale ?? '') === 'en') {
                $printContent = app(PersonalityDesktopCloneContentService::class)
                    ->getPublishedForAuthorizedReport(
                        (string) $result->type_code,
                        (int) $attempt->org_id,
                        'en',
                        $gate
                    );
                if ($printContent !== null) {
                    $responsePayload['mbti_pdf_content'] = $printContent;
                }
            }
            $responsePayload['mbti_public_summary_v1'] = $this->mbtiPublicSummaryV1Builder->buildFromReportEnvelope(
                $result,
                $responsePayload,
                (string) ($attempt->locale ?? config('content_packs.default_locale', 'zh-CN'))
            );
            $responsePayload['mbti_public_projection_v1'] = $this->mbtiPublicProjectionService->buildForReportEnvelope(
                $result,
                $responsePayload,
                (string) ($attempt->locale ?? config('content_packs.default_locale', 'zh-CN')),
                (int) ($attempt->org_id ?? 0)
            );
            $responsePayload[ReportAccess::ACCESS_HUB_KEY] = $this->mbtiAccessHubBuilder->buildForReportContext(
                $attempt,
                $gate,
                $readUserId,
                $readAnonId
            );
            $responsePayload[MbtiPreviewContractBuilder::KEY] = $this->mbtiPreviewContractBuilder->buildFromReportEnvelope(
                $responsePayload
            );
            if (is_array($mbtiFormSummary)) {
                $responsePayload['mbti_form_v1'] = $mbtiFormSummary;
            }
        } elseif ($scaleCode === 'BIG5_OCEAN') {
            if (is_array($big5FormSummary)) {
                $responsePayload['big5_form_v1'] = $big5FormSummary;
            }
            // Keep the original snapshot and its identity; the reader consumes this separate view.
            $readingCopy = app(BigFiveReadingCopyProjection::class)->project(
                is_array($responsePayload['report'] ?? null) ? $responsePayload['report'] : [],
            );
            if ($readingCopy !== null) {
                $responsePayload['big5_reading_copy_v1'] = $readingCopy;
            }
            $projection = data_get($responsePayload, 'report._meta.big5_public_projection_v1');
            if (! is_array($projection)) {
                $projection = [
                    'schema_version' => 'big5.public_projection.v1',
                    'sections' => [],
                    '_meta' => [
                        'scale_code' => 'BIG5_OCEAN',
                        'source' => 'immutable_legacy_snapshot',
                    ],
                ];
            }
            $responsePayload['big5_public_projection_v1'] = $projection;
            $controlledNarrative = is_array($projection['controlled_narrative_v1'] ?? null)
                ? $projection['controlled_narrative_v1']
                : [];
            if ($controlledNarrative !== []) {
                $responsePayload['controlled_narrative_v1'] = $controlledNarrative;
            }
            $culturalCalibration = is_array($projection['cultural_calibration_v1'] ?? null)
                ? $projection['cultural_calibration_v1']
                : [];
            if ($culturalCalibration !== []) {
                $responsePayload['cultural_calibration_v1'] = $culturalCalibration;
            }
            $comparative = is_array($projection['comparative_v1'] ?? null)
                ? $projection['comparative_v1']
                : [];
            if ($comparative !== []) {
                $responsePayload['comparative_v1'] = $comparative;
            }
            $engineV2Payload = data_get($responsePayload, 'report._meta.big5_report_engine_v2');
            if (is_array($engineV2Payload)) {
                $responsePayload[BigFiveLiveRuntimeBridge::RESPONSE_KEY] = $engineV2Payload;
            }
        } elseif ($scaleCode === 'ENNEAGRAM') {
            if (is_array($enneagramFormSummary)) {
                $responsePayload['enneagram_form_v1'] = $enneagramFormSummary;
            }
            $projection = data_get($responsePayload, 'report._meta.enneagram_public_projection_v1');
            if (! is_array($projection)) {
                $projection = $this->enneagramPublicProjectionService->buildFromResult(
                    $result,
                    (string) ($attempt->locale ?? config('content_packs.default_locale', 'zh-CN')),
                    strtolower(trim((string) ($gate['variant'] ?? 'free'))),
                    (bool) ($gate['locked'] ?? false)
                );
            }
            $projectionV2 = data_get($responsePayload, 'report._meta.enneagram_public_projection_v2');
            if (! is_array($projectionV2)) {
                $projectionV2 = $this->enneagramPublicProjectionService->buildV2FromResult(
                    $result,
                    (string) ($attempt->locale ?? config('content_packs.default_locale', 'zh-CN')),
                    strtolower(trim((string) ($gate['variant'] ?? 'free'))),
                    (bool) ($gate['locked'] ?? false)
                );
            }
            $responsePayload['enneagram_public_projection_v1'] = $projection;
            $responsePayload['enneagram_public_projection_v2'] = $projectionV2;
            $responsePayload['locale'] = (string) ($projection['locale'] ?? $projectionV2['locale'] ?? '');
            $reportV2 = data_get($responsePayload, 'report._meta.enneagram_report_v2');
            if (is_array($reportV2)) {
                $responsePayload['enneagram_report_v2'] = $reportV2;
            }
            $readingCopy = app(EnneagramReadingCopyProjection::class)->project(
                is_array($responsePayload['report'] ?? null) ? $responsePayload['report'] : [],
            );
            if ($readingCopy !== null) {
                $responsePayload['enneagram_reading_copy_v1'] = $readingCopy;
            }
        } elseif ($scaleCode === 'RIASEC') {
            if (is_array($riasecFormSummary)) {
                $responsePayload['riasec_form_v1'] = $riasecFormSummary;
            }
            $projection = data_get($responsePayload, 'report._meta.riasec_public_projection_v1');
            if (! is_array($projection)) {
                $projection = $this->riasecPublicProjectionService->buildFromResult(
                    $result,
                    (string) ($attempt->locale ?? config('content_packs.default_locale', 'zh-CN'))
                );
            }
            $projectionV2 = data_get($responsePayload, 'report._meta.riasec_public_projection_v2');
            if (! is_array($projectionV2)) {
                $projectionV2 = $this->riasecPublicProjectionService->buildV2FromResult(
                    $result,
                    (string) ($attempt->locale ?? config('content_packs.default_locale', 'zh-CN')),
                    false,
                    true
                );
            }
            $responsePayload['riasec_public_projection_v1'] = $projection;
            $responsePayload['riasec_public_projection_v2'] = $projectionV2;
        }

        $effectiveMbtiPersonalization = $scaleCode === 'MBTI'
            ? $this->resolveEffectiveMbtiPersonalization(
                $result,
                $attempt,
                $responsePayload,
                ! ((bool) ($gate['locked'] ?? false))
            )
            : [];

        if ($effectiveMbtiPersonalization !== []) {
            $responsePayload = $this->applyMbtiPersonalizationToEnvelope($responsePayload, $effectiveMbtiPersonalization);
            $readContract = data_get($responsePayload, 'report._meta.personalization.read_contract_v1');
            if (is_array($readContract)) {
                $responsePayload['mbti_read_contract_v1'] = $readContract;
            }
            $privacyContract = data_get($responsePayload, 'report._meta.personalization.privacy_contract_v1');
            if (is_array($privacyContract)) {
                $responsePayload['mbti_privacy_contract_v1'] = $privacyContract;
            }
            $narrativeRuntime = data_get($responsePayload, 'report._meta.personalization.narrative_runtime_contract_v1');
            if (is_array($narrativeRuntime)) {
                $responsePayload['narrative_runtime_contract_v1'] = $narrativeRuntime;
            }
            $controlledNarrative = data_get($responsePayload, 'report._meta.personalization.controlled_narrative_v1');
            if (is_array($controlledNarrative)) {
                $responsePayload['controlled_narrative_v1'] = $controlledNarrative;
            }
            $culturalCalibration = data_get($responsePayload, 'report._meta.personalization.cultural_calibration_v1');
            if (is_array($culturalCalibration)) {
                $responsePayload['cultural_calibration_v1'] = $culturalCalibration;
            }
            $crossAssessment = data_get($responsePayload, 'report._meta.personalization.cross_assessment_v1');
            if (is_array($crossAssessment)) {
                $responsePayload['mbti_cross_assessment_v1'] = $crossAssessment;
            }
            $comparative = data_get($responsePayload, 'report._meta.personalization.comparative_v1');
            if (is_array($comparative)) {
                $responsePayload['comparative_v1'] = $comparative;
            }
        }

        $mbtiEventMeta = $scaleCode === 'MBTI'
            ? $this->mbtiTelemetryMetaFromPersonalization($effectiveMbtiPersonalization)
            : [];
        $big5EventMeta = $scaleCode === 'BIG5_OCEAN'
            ? $this->resolveBigFiveEventMetaFromProjection(is_array($responsePayload['big5_public_projection_v1'] ?? null) ? $responsePayload['big5_public_projection_v1'] : [])
            : [];

        $request->merge(['attempt_id' => (string) $attempt->id]);
        $this->eventRecorder->recordFromRequest($request, 'report_view', $this->resolveUserId($request), [
            'scale_code' => (string) ($attempt->scale_code ?? ''),
            'pack_id' => (string) ($attempt->pack_id ?? ''),
            'dir_version' => (string) ($attempt->dir_version ?? ''),
            'type_code' => (string) ($result->type_code ?? ''),
            'attempt_id' => (string) $attempt->id,
            'locked' => (bool) ($gate['locked'] ?? false),
            ...$mbtiEventMeta,
            ...$this->mbtiFormEventMeta($mbtiFormSummary),
            ...$this->big5FormEventMeta($big5FormSummary),
            ...$this->enneagramFormEventMeta($enneagramFormSummary),
            ...$this->riasecFormEventMeta($riasecFormSummary),
            ...$big5EventMeta,
        ]);
        if (strtoupper(trim((string) ($attempt->scale_code ?? ''))) === 'ENNEAGRAM') {
            $this->eventRecorder->recordFromRequest($request, 'enneagram_report_viewed', $this->resolveUserId($request), $this->resolveEnneagramAnalyticsEventMeta(
                $attempt,
                $result,
                is_array($responsePayload['enneagram_public_projection_v2'] ?? null) ? $responsePayload['enneagram_public_projection_v2'] : null,
            ));
        }

        if (IqResultPayloadRedactor::isIqScale($responseCodes['scale_code_legacy'], $responseCodes['scale_code_v2'])) {
            $responsePayload = IqResultPayloadRedactor::redactAnswerKeys($responsePayload);
        }

        $responsePayload['result_visibility_receipt'] = app(ResultVisibilityObservation::class)->issue($attempt, $result);
        $responsePayload = TaiwanResultCopy::attach($attempt, $responsePayload);

        return $this->privateNoStoreJson($this->withProcessingTiming($responsePayload, $orgId, $id));
    }

    /**
     * GET /api/v0.3/attempts/{id}/eq/agent-context
     */
    public function eqAgentContext(Request $request, string $id): JsonResponse
    {
        $requestedReportLocale = $this->normalizeReportLocale((string) $request->query('locale', ''));
        $orgId = $this->currentOrgContext()->orgId();
        $userId = $this->resolveUserId($request);
        $anonId = $this->resolveAnonId($request);
        $submissionPayload = $this->latestReadableSubmission($request, $id);
        if (($submissionPayload['ok'] ?? false) === true) {
            $submissionState = strtolower(trim((string) data_get($submissionPayload, 'submission.state', 'pending')));
            if (in_array($submissionState, ['pending', 'running'], true)) {
                return response()->json(array_merge(
                    $this->eqAgentContextBuilder->nonReady($id, 'submission_pending', 'EQ_60'),
                    [
                        'submission_state' => $submissionState,
                        'submission' => is_array($submissionPayload['submission'] ?? null) ? $submissionPayload['submission'] : [],
                    ]
                ), 202);
            }

            if ($submissionState === 'failed') {
                return response()->json(array_merge(
                    $this->eqAgentContextBuilder->nonReady($id, 'submission_failed', 'EQ_60'),
                    [
                        'ok' => false,
                        'submission_state' => $submissionState,
                        'submission' => is_array($submissionPayload['submission'] ?? null) ? $submissionPayload['submission'] : [],
                    ]
                ), 409);
            }
        }

        $result = Result::query()->where('org_id', $orgId)->where('attempt_id', $id)->first();
        if (! $result instanceof Result) {
            if (($submissionPayload['ok'] ?? false) === true) {
                $submissionState = strtolower(trim((string) data_get($submissionPayload, 'submission.state', 'pending')));
                if ($submissionState === 'succeeded') {
                    return response()->json(array_merge(
                        $this->eqAgentContextBuilder->nonReady($id, 'result_not_ready', 'EQ_60'),
                        [
                            'submission_state' => $submissionState,
                            'submission' => is_array($submissionPayload['submission'] ?? null) ? $submissionPayload['submission'] : [],
                        ]
                    ), 202);
                }
            }

            throw new ApiProblemException(404, 'RESULT_NOT_FOUND', 'result not found.');
        }

        $responseCodes = $this->resolveResponseScaleCodes($result);
        $scaleCode = $this->resolveNormalizedScaleCode($responseCodes);
        $attempt = $this->resolveAttemptForReportRead($request, $id, $scaleCode);
        $this->enforceEmailBindingForRead($request, $orgId, $attempt, $scaleCode);
        if (! in_array($scaleCode, ['EQ_60', 'EQ_EMOTIONAL_INTELLIGENCE'], true)) {
            throw new ApiProblemException(422, 'SCALE_NOT_SUPPORTED', 'Agent context is only available for EQ attempts.');
        }
        $emailTokenActor = $this->resultEmailReadAccess()->tokenActorForRequest($request, $orgId, $id);
        $readUserId = $emailTokenActor['user_id'] ?? ($userId !== null ? (string) $userId : null);
        $readAnonId = $emailTokenActor['anon_id'] ?? $anonId;

        $gate = $this->resolveReportGate(
            $orgId,
            $id,
            $readUserId,
            $readAnonId,
            $this->currentOrgContext()->role(),
            $this->shouldUsePublicArtifactFallback($request, $attempt),
            false,
            PurchaseRequestActor::from($request, $attempt),
            $requestedReportLocale,
        );

        if ((bool) ($gate['generating'] ?? false) || ! is_array($gate['report'] ?? null)) {
            return response()->json(array_merge(
                $this->eqAgentContextBuilder->nonReady($id, 'report_not_ready', $responseCodes['scale_code']),
                [
                    'access_state' => (string) ($gate['access_state'] ?? ''),
                    'report_state' => (string) ($gate['report_state'] ?? ''),
                    'variant' => (string) ($gate['variant'] ?? ''),
                    'access_level' => (string) ($gate['access_level'] ?? ''),
                ]
            ), 202);
        }

        $reportEnvelope = array_merge($gate, [
            'scale_code' => $responseCodes['scale_code'],
            'scale_code_legacy' => $responseCodes['scale_code_legacy'],
            'scale_code_v2' => $responseCodes['scale_code_v2'],
            'scale_uid' => $responseCodes['scale_uid'],
        ]);

        $payload = $this->eqAgentContextBuilder->build(
            $attempt,
            $result,
            $reportEnvelope,
            $responseCodes,
            $requestedReportLocale,
            (string) $request->query('intent', '')
        );

        return response()->json($payload);
    }

    /**
     * POST /api/v0.3/attempts/{id}/eq/agent-runtime/messages
     */
    public function eqAgentRuntimeMessage(Request $request, string $id): JsonResponse
    {
        $message = trim((string) $request->input('message', ''));
        if ($message === '') {
            throw new ApiProblemException(422, 'MESSAGE_REQUIRED', 'message is required.');
        }

        if (mb_strlen($message) > 1200) {
            throw new ApiProblemException(422, 'MESSAGE_TOO_LONG', 'message must be 1200 characters or fewer.');
        }

        $locale = $this->normalizeReportLocale((string) $request->input('locale', $request->query('locale', '')));
        $intent = trim((string) $request->input('intent', $request->query('intent', '')));
        $request->query->set('locale', $locale);
        $request->query->set('intent', $intent);

        $contextResponse = $this->eqAgentContext($request, $id);
        $context = json_decode((string) $contextResponse->getContent(), true);
        if (! is_array($context)) {
            return response()->json(
                $this->eqAgentRuntimeResponder->nonReady($id, 'context_decode_failed', [], $locale),
                202
            );
        }

        $runtimePayload = ((bool) ($context['ready'] ?? false))
            ? $this->eqAgentRuntimeResponder->respond($context, $message, $intent, $locale)
            : $this->eqAgentRuntimeResponder->nonReady(
                $id,
                (string) ($context['reason_code'] ?? 'context_not_ready'),
                is_array($context['guardrails'] ?? null) ? $context['guardrails'] : [],
                $locale
            );

        $status = (int) $contextResponse->getStatusCode();
        if ((bool) ($runtimePayload['ready'] ?? false)) {
            $status = Response::HTTP_OK;
        } elseif ($status < Response::HTTP_BAD_REQUEST) {
            $status = Response::HTTP_ACCEPTED;
        }

        return response()->json($runtimePayload, $status);
    }

    /**
     * GET /api/v0.3/attempts/{id}/report-access
     */
    public function reportAccess(Request $request, string $id): JsonResponse
    {
        $startedAt = hrtime(true);
        $orgId = $this->currentOrgContext()->orgId();
        $attempt = $this->resolveAttemptForAccessRead($request, $orgId, $id);
        $riasecPurchase = app(RiasecReportPurchase::class);
        if ($riasecPurchase->managed($attempt) && $riasecPurchase->eligible($attempt)) {
            $owner = $riasecPurchase->owner($request, $attempt);
            $commerce = app(CareerAssessmentPurchase::class);
            $complimentary = $commerce->hasComplimentaryReportAccess($attempt, $owner, PurchaseRequestActor::from($request)->userId);
            $unlocked = $complimentary || $commerce->hasAccess((string) $attempt->id, $owner);

            return $this->privateNoStoreJson([
                'ok' => true, 'attempt_id' => $attempt->id,
                'access_state' => $unlocked ? 'ready' : 'locked', 'report_state' => 'ready',
                'pdf_state' => $unlocked ? 'ready' : 'missing', 'projection_version' => 1,
                'complete_pdf' => $unlocked,
                ...(ReportPdfDocumentService::supportsTraditionalReportPdf($attempt) ? ['pdf_display_locales' => ['zh-TW']] : []),
                'reason_code' => $complimentary ? 'complimentary_account' : ($unlocked ? 'payment_verified' : 'payment_required'),
                'actions' => $this->reportAccessActions($attempt, $unlocked ? 'ready' : 'locked', 'ready', $unlocked ? 'ready' : 'missing'),
                'payload' => ['locked' => ! $unlocked, 'paywall_suppressed' => false, 'free_full_report_mode' => false],
            ]);
        }
        $scaleCode = strtoupper(trim((string) ($attempt->scale_code ?? '')));
        $resultPagePdfTokenGrant = $this->resultPagePdfTokenGrantForRequest($request, $orgId, (string) $attempt->id);
        $hasResultPagePdfTokenAccess = is_array($resultPagePdfTokenGrant);
        $submissionPayload = $this->latestReadableSubmission($request, (string) $attempt->id);
        $resultExists = Result::query()
            ->where('org_id', $orgId)
            ->where('attempt_id', (string) $attempt->id)
            ->exists();
        if ($resultExists) {
            $this->enforceEmailBindingForRead($request, $orgId, $attempt, $scaleCode);
        }

        $emailTokenActor = $this->resultEmailReadAccess()->tokenActorForRequest($request, $orgId, (string) $attempt->id);
        $readUserId = $emailTokenActor['user_id'] ?? $this->resolveUserId($request);
        $readAnonId = $emailTokenActor['anon_id'] ?? $this->resolveAnonId($request);
        $repairFailed = false;
        $repairFailureCode = null;
        if ($resultExists && strtoupper(trim((string) ($attempt->scale_code ?? ''))) === 'MBTI') {
            try {
                $this->projectionRepair->repairResultReadyProjectionIfNeeded(
                    $orgId,
                    (string) $attempt->id,
                    $readUserId,
                    $readAnonId
                );
            } catch (\Throwable $e) {
                $repairFailed = true;
                $repairFailureCode = 'projection_repair_runtime_exception';
                Log::error('REPORT_ACCESS_PROJECTION_REPAIR_FAILED', [
                    'org_id' => $orgId,
                    'attempt_fingerprint' => SensitiveDiagnosticRedactor::fingerprint((string) $attempt->id),
                    'exception' => $e,
                ]);
            }
        }

        $projectionReadFailed = false;
        $projectionReadFailureCode = null;
        $projection = $this->resolveProjectionForReportAccess(
            $orgId,
            (string) $attempt->id,
            $projectionReadFailed,
            $projectionReadFailureCode
        );
        $submissionProjectionStates = $this->submissionProjectionStates($resultExists, $submissionPayload);

        if ($submissionProjectionStates !== null) {
            $accessState = trim((string) ($submissionProjectionStates['access_state'] ?? 'locked'));
            $reportState = trim((string) ($submissionProjectionStates['report_state'] ?? 'pending'));
            $pdfState = trim((string) ($submissionProjectionStates['pdf_state'] ?? 'missing'));
            $reasonCode = trim((string) ($submissionProjectionStates['reason_code'] ?? ''));
            $projectionVersion = 1;
            $payloadJson = is_array($submissionProjectionStates['payload_json'] ?? null) ? $submissionProjectionStates['payload_json'] : [];
            $producedAt = optional($projection?->produced_at)->toIso8601String();
            $refreshedAt = optional($projection?->refreshed_at)->toIso8601String();
        } else {
            $fallbackStates = $this->fallbackProjectionStates($orgId, (string) $attempt->id, $submissionPayload);
            $accessState = trim((string) ($projection?->access_state ?? $fallbackStates['access_state']));
            $reportState = trim((string) ($projection?->report_state ?? $fallbackStates['report_state']));
            $pdfState = trim((string) ($projection?->pdf_state ?? $fallbackStates['pdf_state']));
            $reasonCode = trim((string) ($projection?->reason_code ?? $fallbackStates['reason_code']));
            $projectionVersion = (int) ($projection?->projection_version ?? 1);
            $payloadJson = is_array($projection?->payload_json) ? $projection->payload_json : $fallbackStates['payload_json'];
            $producedAt = optional($projection?->produced_at)->toIso8601String();
            $refreshedAt = optional($projection?->refreshed_at)->toIso8601String();
        }

        $isBigFive = strtoupper(trim((string) ($attempt->scale_code ?? ''))) === ReportAccess::SCALE_BIG5_OCEAN;
        $isEq60 = strtoupper(trim((string) ($attempt->scale_code ?? ''))) === ReportAccess::SCALE_EQ_60;
        $isEnneagram = strtoupper(trim((string) ($attempt->scale_code ?? ''))) === ReportAccess::SCALE_ENNEAGRAM;
        $isRiasec = strtoupper(trim((string) ($attempt->scale_code ?? ''))) === ReportAccess::SCALE_RIASEC;
        $freeFullReportModeRequested = $resultExists && $this->freeFullReportModeEnabledForScale($scaleCode);
        $freeFullReportModeGate = $freeFullReportModeRequested
            ? $this->reportGatekeeper->ensureAccess(
                $orgId,
                (string) $attempt->id,
                $readUserId,
                $readAnonId,
                $this->currentOrgContext()->role(),
                PurchaseRequestActor::from($request, $attempt),
            )
            : ['ok' => false];
        $freeFullReportModeEnabled = ($freeFullReportModeGate['ok'] ?? false) === true
            && ! (bool) ($freeFullReportModeGate['locked'] ?? true)
            && (bool) ($freeFullReportModeGate['free_full_report_mode'] ?? false);
        $hasBigFiveFullAccess = $isBigFive && $resultExists && $this->hasBigFiveFullAccess($request, $orgId, $attempt, $readUserId, $readAnonId);
        if (($hasBigFiveFullAccess || $isEq60 || $isEnneagram || $isRiasec) && $resultExists) {
            $accessState = 'ready';
            $reportState = 'ready';
            $pdfState = 'ready';
            $payloadJson['access_level'] = ReportAccess::REPORT_ACCESS_FULL;
            $payloadJson['variant'] = ReportAccess::VARIANT_FULL;
            $payloadJson['unlock_stage'] = ReportAccess::UNLOCK_STAGE_FULL;
            $payloadJson['unlock_source'] = ReportAccess::UNLOCK_SOURCE_NONE;
            if ($isEq60) {
                $payloadJson['access'] = [
                    'all_results_free' => true,
                    'locked' => false,
                    'blur' => false,
                    'paywall' => false,
                ];
                $payloadJson['locked'] = false;
                $payloadJson['upgrade_sku'] = null;
                $payloadJson['upgrade_sku_effective'] = null;
                $payloadJson['offers'] = [];
                $payloadJson['modules_allowed'] = ReportAccess::eq60AllRuntimeModules();
                $payloadJson['modules_preview'] = [];
                $payloadJson['view_policy'] = [
                    'free_sections' => ReportAccess::eq60FreeSectionKeys(),
                    'blur_others' => false,
                ];
            }
        }
        if ($freeFullReportModeEnabled) {
            $accessState = 'ready';
            $reportState = 'ready';
            if ($this->reportAccessSupportsPdfWhenUnlocked($scaleCode)) {
                $pdfState = 'ready';
            }
            $payloadJson = array_merge(
                $payloadJson,
                $this->freeFullReportModePayloadForScale(
                    $scaleCode,
                    (string) ($freeFullReportModeGate['access_source'] ?? 'free_full_report_mode')
                )
            );
        }
        if ($hasResultPagePdfTokenAccess && $scaleCode === 'MBTI' && $resultExists) {
            $tokenVariant = ReportAccess::normalizeVariant((string) ($resultPagePdfTokenGrant['variant'] ?? ReportAccess::VARIANT_FREE));
            $tokenEntitlement = strtolower(trim((string) ($resultPagePdfTokenGrant['entitlement'] ?? 'locked')));
            $tokenGrantsFullAccess = $tokenEntitlement === 'unlocked' && $tokenVariant === ReportAccess::VARIANT_FULL;
            $accessState = $tokenGrantsFullAccess ? 'ready' : 'locked';
            $reportState = 'ready';
            $pdfState = $tokenGrantsFullAccess ? 'ready' : 'missing';
            $reasonCode = $tokenGrantsFullAccess ? 'result_page_pdf_token' : 'result_page_pdf_token_locked';
            $payloadJson = array_merge($payloadJson, [
                'locked' => ! $tokenGrantsFullAccess,
                'access_level' => $tokenGrantsFullAccess ? ReportAccess::REPORT_ACCESS_FULL : ReportAccess::REPORT_ACCESS_FREE,
                'variant' => $tokenGrantsFullAccess ? ReportAccess::VARIANT_FULL : ReportAccess::VARIANT_FREE,
                'unlock_stage' => $tokenGrantsFullAccess ? ReportAccess::UNLOCK_STAGE_FULL : ReportAccess::UNLOCK_STAGE_LOCKED,
                'unlock_source' => ReportAccess::UNLOCK_SOURCE_NONE,
                'access_source' => 'result_page_pdf_export_token',
                'paywall_suppressed' => $tokenGrantsFullAccess,
                'result_page_pdf_export' => true,
                'result_page_pdf_token_entitlement' => $tokenGrantsFullAccess ? 'unlocked' : 'locked',
            ]);
        }

        $completePdf = $accessState === 'ready' && $reportState === 'ready'
            && CompleteAssessmentPdf::supports($scaleCode);
        if ($completePdf) {
            $pdfState = 'ready';
        }

        if (ReportAccess::isIqScale($scaleCode)) {
            $pdfState = 'missing';
            if ($resultExists && $accessState === 'ready' && $reportState === 'ready') {
                $iqResult = Result::where('org_id', $orgId)->where('attempt_id', $attempt->id)->first();
                if ($iqResult instanceof Result) {
                    $iqGate = $this->reportGatekeeper->resolve($orgId, (string) $attempt->id,
                        $readUserId !== null ? (string) $readUserId : null, $readAnonId, $this->currentOrgContext()->role(), false, false,
                        purchaseActor: PurchaseRequestActor::from($request, $attempt));
                    try {
                        app(IqReportPdfProjection::class)->project($attempt, $iqResult, $iqGate);
                        $pdfState = 'ready';
                    } catch (ApiProblemException) {
                        // Preserve readable results and text exports without advertising an unavailable PDF.
                    }
                }
            }
        }

        if ($repairFailed && $resultExists) {
            $reasonCode = in_array($reasonCode, ['', 'projection_missing_result_ready'], true)
                ? 'projection_repair_failed_result_ready_fallback'
                : $reasonCode;
            $payloadJson = array_merge($payloadJson, [
                'fallback' => true,
                'result_exists' => true,
                'repair_fallback' => true,
                'repair_error_code' => $repairFailureCode,
            ]);

            Log::warning('REPORT_ACCESS_PROJECTION_REPAIR_FALLBACK_APPLIED', [
                'org_id' => $orgId,
                'attempt_fingerprint' => SensitiveDiagnosticRedactor::fingerprint((string) $attempt->id),
                'reason_code' => $reasonCode,
                'access_state' => $accessState,
                'report_state' => $reportState,
                'pdf_state' => $pdfState,
            ]);
        }

        if ($projectionReadFailed) {
            if (in_array($reasonCode, ['', 'projection_missing_result_ready', 'projection_missing_result_pending'], true)) {
                $reasonCode = $resultExists
                    ? 'projection_read_failed_result_ready_fallback'
                    : 'projection_read_failed_result_pending_fallback';
            }

            $payloadJson = array_merge($payloadJson, [
                'fallback' => true,
                'projection_read_fallback' => true,
                'projection_error_code' => $projectionReadFailureCode,
                'result_exists' => $resultExists,
            ]);
        }

        $mbtiFormSummary = strtoupper(trim((string) ($attempt->scale_code ?? ''))) === 'MBTI'
            ? $this->resolveMbtiFormSummary($request, $attempt)
            : null;
        $big5FormSummary = strtoupper(trim((string) ($attempt->scale_code ?? ''))) === 'BIG5_OCEAN'
            ? $this->resolveBigFiveFormSummary($request, $attempt)
            : null;
        $enneagramFormSummary = strtoupper(trim((string) ($attempt->scale_code ?? ''))) === 'ENNEAGRAM'
            ? $this->resolveEnneagramFormSummary($request, $attempt)
            : null;
        $riasecFormSummary = strtoupper(trim((string) ($attempt->scale_code ?? ''))) === 'RIASEC'
            ? $this->riasecPublicFormSummaryBuilder->build($attempt)
            : null;
        $responsePayload = [
            'ok' => true,
            'attempt_id' => (string) $attempt->id,
            'access_state' => $accessState,
            'report_state' => $reportState,
            'pdf_state' => $pdfState,
            'complete_pdf' => $completePdf,
            ...(ReportPdfDocumentService::supportsTraditionalMbtiResultPagePdf($attempt)
                || ($pdfState === 'ready' && ReportPdfDocumentService::supportsTraditionalReportPdf($attempt))
                ? ['pdf_display_locales' => ['zh-TW']] : []),
            'reason_code' => $reasonCode !== '' ? $reasonCode : null,
            'projection_version' => $projectionVersion,
            'actions' => $this->reportAccessActions($attempt, $accessState, $reportState, $pdfState),
            'payload' => $payloadJson,
            'meta' => [
                'produced_at' => $producedAt,
                'refreshed_at' => $refreshedAt,
            ],
        ];
        if (is_array($mbtiFormSummary)) {
            $responsePayload['mbti_form_v1'] = $mbtiFormSummary;
        }
        if (is_array($big5FormSummary)) {
            $responsePayload['big5_form_v1'] = $big5FormSummary;
        }
        if (is_array($enneagramFormSummary)) {
            $responsePayload['enneagram_form_v1'] = $enneagramFormSummary;
        }
        if (is_array($riasecFormSummary)) {
            $responsePayload['riasec_form_v1'] = $riasecFormSummary;
        }

        $unlockStage = ReportAccess::normalizeUnlockStage((string) data_get(
            $payloadJson,
            'unlock_stage',
            $accessState === 'ready' ? ReportAccess::UNLOCK_STAGE_FULL : ReportAccess::UNLOCK_STAGE_LOCKED
        ));
        $unlockSource = ReportAccess::normalizeUnlockSource((string) data_get(
            $payloadJson,
            'unlock_source',
            ReportAccess::UNLOCK_SOURCE_NONE
        ));
        $payloadJson['unlock_stage'] = $unlockStage;
        $payloadJson['unlock_source'] = $unlockSource;
        $payloadJson['access_level'] = ReportAccess::normalizeReportAccessLevel((string) data_get(
            $payloadJson,
            'access_level',
            $unlockStage === ReportAccess::UNLOCK_STAGE_PARTIAL
                ? ReportAccess::REPORT_ACCESS_PARTIAL
                : ($unlockStage === ReportAccess::UNLOCK_STAGE_FULL
                    ? ReportAccess::REPORT_ACCESS_FULL
                    : ReportAccess::REPORT_ACCESS_FREE)
        ));
        $payloadJson['variant'] = ReportAccess::normalizeVariant((string) data_get(
            $payloadJson,
            'variant',
            $unlockStage === ReportAccess::UNLOCK_STAGE_PARTIAL
                ? ReportAccess::VARIANT_PARTIAL
                : ($unlockStage === ReportAccess::UNLOCK_STAGE_FULL
                    ? ReportAccess::VARIANT_FULL
                    : ReportAccess::VARIANT_FREE)
        ));
        $payloadJson['access_source'] = trim((string) data_get($payloadJson, 'access_source', 'none')) ?: 'none';
        $payloadJson['free_full_report_mode'] = (bool) data_get($payloadJson, 'free_full_report_mode', false);
        $payloadJson['paywall_suppressed'] = (bool) data_get($payloadJson, 'paywall_suppressed', false);
        $modulesAllowed = ReportAccess::normalizeModules((array) data_get(
            $payloadJson,
            'modules_allowed',
            ReportAccess::defaultModulesAllowedForLocked($scaleCode)
        ));
        $modulesOffered = ReportAccess::normalizeModules((array) data_get(
            $payloadJson,
            'modules_offered',
            data_get($payloadJson, 'modules_preview', ReportAccess::allDefaultModulesOffered($scaleCode))
        ));
        $fullReportEntitlement = $this->reportUnlockOptions->resolve(
            $scaleCode,
            (string) ($attempt->locale ?? 'zh-CN'),
            $orgId,
            $unlockStage,
            $unlockSource,
            $modulesAllowed,
            $modulesOffered,
            (string) data_get($payloadJson, 'three_channel_unlock_source', $unlockSource),
            $attempt,
        );
        $responsePayload['unlock_stage'] = $unlockStage;
        $responsePayload['unlock_source'] = $unlockSource;
        if (data_get($fullReportEntitlement, 'rollout.state') === 'enabled') {
            $payloadJson['full_report_entitlement_v1'] = $fullReportEntitlement;
            $responsePayload['access_level'] = $fullReportEntitlement['access_level'];
            $responsePayload['modules_allowed'] = $fullReportEntitlement['modules_allowed'];
            $responsePayload['modules_offered'] = $fullReportEntitlement['modules_offered'];
            $responsePayload['unlock_options'] = $fullReportEntitlement['unlock_options'];
            $responsePayload['rollout'] = $fullReportEntitlement['rollout'];
            $responsePayload['full_report_entitlement_v1'] = $fullReportEntitlement;
        }
        $responsePayload['access_source'] = $payloadJson['access_source'];
        if ($scaleCode === ReportAccess::SCALE_MBTI) {
            $responsePayload['access_mode'] = MbtiReportAccessPolicy::mode();
        }
        $responsePayload['free_full_report_mode'] = $payloadJson['free_full_report_mode'];
        $responsePayload['paywall_suppressed'] = $payloadJson['paywall_suppressed'];
        $inviteSnapshotFailureCode = null;
        $inviteSnapshot = $this->resolveInviteSnapshot(
            (int) ($attempt->org_id ?? 0),
            (string) ($attempt->id ?? ''),
            $inviteSnapshotFailureCode
        );
        if ($inviteSnapshotFailureCode !== null) {
            $payloadJson = array_merge($payloadJson, [
                'fallback' => true,
                'invite_snapshot_fallback' => true,
                'invite_snapshot_error_code' => $inviteSnapshotFailureCode,
                'result_exists' => $resultExists,
            ]);
        }
        $inviteSummary = $this->inviteUnlockSummaryBuilder->build(
            (string) ($attempt->scale_code ?? ''),
            $unlockStage,
            $unlockSource,
            (int) ($inviteSnapshot['completed_invitees'] ?? 0),
            (int) ($inviteSnapshot['required_invitees'] ?? 2)
        );
        $inviteDiagnostics = InviteUnlockDiagnostics::build(
            (int) ($inviteSnapshot['completed_invitees'] ?? 0),
            (int) ($inviteSnapshot['required_invitees'] ?? 2),
            $unlockStage,
            $unlockSource,
            null
        );
        $responsePayload['invite_unlock_v1'] = $inviteSummary;
        $responsePayload['invite_unlock_diag_v1'] = $inviteDiagnostics;
        $payloadJson['invite_unlock_v1'] = $inviteSummary;
        $payloadJson['invite_unlock_diag_v1'] = $inviteDiagnostics;
        $responsePayload['payload'] = $payloadJson;
        $durationMs = (int) floor((hrtime(true) - $startedAt) / 1_000_000);
        Log::info('REPORT_ACCESS_INVITE_UNLOCK_DIAGNOSTIC', [
            'org_id' => $orgId,
            'attempt_fingerprint' => SensitiveDiagnosticRedactor::fingerprint((string) ($attempt->id ?? '')),
            'source' => __METHOD__,
            'access_state' => $accessState,
            'report_state' => $reportState,
            'pdf_state' => $pdfState,
            'reason_code' => $reasonCode !== '' ? $reasonCode : null,
            'invite_snapshot_failure_code' => $inviteSnapshotFailureCode,
            'diagnostic_status' => (string) ($inviteDiagnostics['status'] ?? 'locked'),
            'diagnostic_status_reason' => (string) ($inviteDiagnostics['status_reason'] ?? 'unlock_stage_locked'),
            'unlock_stage' => (string) ($inviteDiagnostics['unlock_stage'] ?? 'locked'),
            'unlock_source' => (string) ($inviteDiagnostics['unlock_source'] ?? 'none'),
            'completed_invitees' => (int) ($inviteDiagnostics['completed_invitees'] ?? 0),
            'required_invitees' => (int) ($inviteDiagnostics['required_invitees'] ?? 2),
            'remaining_invitees' => (int) ($inviteDiagnostics['remaining_invitees'] ?? 2),
            'progress_percent' => (int) ($inviteDiagnostics['progress_percent'] ?? 0),
            'duration_ms' => $durationMs,
        ]);

        return $this->privateNoStoreJson($responsePayload);
    }

    /**
     * @return array{completed_invitees:int,required_invitees:int}|null
     */
    private function resolveInviteSnapshot(int $orgId, string $attemptId, ?string &$failureCode = null): ?array
    {
        $failureCode = null;
        $attemptId = trim($attemptId);
        if ($attemptId === '') {
            return null;
        }

        $table = 'attempt_invite_unlocks';
        $tableCheckReason = null;
        $tableCheckExceptionClass = null;
        if (! SchemaBaseline::hasTableWithMeta($table, $tableCheckReason, $tableCheckExceptionClass)) {
            $failureCode = $tableCheckReason === 'schema_query_exception'
                ? 'invite_snapshot_schema_guard_exception'
                : 'invite_snapshot_table_missing';
            Log::warning('REPORT_ACCESS_INVITE_SNAPSHOT_FAILED', [
                'org_id' => $orgId,
                'attempt_fingerprint' => SensitiveDiagnosticRedactor::fingerprint($attemptId),
                'branch' => 'schema_guard',
                'source' => __METHOD__,
                'failure_code' => $failureCode,
                'schema_guard_reason' => $tableCheckReason,
                'schema_guard_exception_class' => $tableCheckExceptionClass,
            ]);

            return null;
        }

        $requiredColumns = ['target_org_id', 'target_attempt_id', 'required_invitees', 'completed_invitees'];
        $missingColumns = [];
        $columnGuardException = null;
        foreach ($requiredColumns as $column) {
            $columnCheckReason = null;
            $columnCheckExceptionClass = null;
            if (! SchemaBaseline::hasColumnWithMeta($table, $column, $columnCheckReason, $columnCheckExceptionClass)) {
                if (in_array($columnCheckReason, ['table_check_exception', 'column_listing_exception'], true)) {
                    $columnGuardException = [
                        'column' => $column,
                        'reason' => $columnCheckReason,
                        'exception_class' => $columnCheckExceptionClass,
                    ];
                    break;
                }
                $missingColumns[] = $column;
            }
        }
        if (is_array($columnGuardException)) {
            $failureCode = 'invite_snapshot_schema_guard_exception';
            Log::warning('REPORT_ACCESS_INVITE_SNAPSHOT_FAILED', [
                'org_id' => $orgId,
                'attempt_fingerprint' => SensitiveDiagnosticRedactor::fingerprint($attemptId),
                'branch' => 'schema_guard',
                'source' => __METHOD__,
                'failure_code' => $failureCode,
                'schema_guard_column' => $columnGuardException['column'],
                'schema_guard_reason' => $columnGuardException['reason'],
                'schema_guard_exception_class' => $columnGuardException['exception_class'],
            ]);

            return null;
        }
        if ($missingColumns !== []) {
            $failureCode = 'invite_snapshot_columns_missing';
            Log::warning('REPORT_ACCESS_INVITE_SNAPSHOT_FAILED', [
                'org_id' => $orgId,
                'attempt_fingerprint' => SensitiveDiagnosticRedactor::fingerprint($attemptId),
                'branch' => 'schema_guard',
                'source' => __METHOD__,
                'failure_code' => $failureCode,
                'missing_columns' => $missingColumns,
            ]);

            return null;
        }

        try {
            $invite = AttemptInviteUnlock::query()
                ->where('target_org_id', $orgId)
                ->where('target_attempt_id', $attemptId)
                ->first(['required_invitees', 'completed_invitees']);
        } catch (QueryException $e) {
            $failureCode = 'invite_snapshot_query_exception';
            Log::error('REPORT_ACCESS_INVITE_SNAPSHOT_FAILED', [
                'org_id' => $orgId,
                'attempt_fingerprint' => SensitiveDiagnosticRedactor::fingerprint($attemptId),
                'branch' => 'query_exception',
                'source' => __METHOD__,
                'failure_code' => $failureCode,
                'exception_class' => $e::class,
                'message' => SensitiveDiagnosticRedactor::redactString($e->getMessage()),
                'sql_state' => $e->errorInfo[0] ?? null,
            ]);

            return null;
        } catch (\Throwable $e) {
            $failureCode = 'invite_snapshot_runtime_exception';
            Log::error('REPORT_ACCESS_INVITE_SNAPSHOT_FAILED', [
                'org_id' => $orgId,
                'attempt_fingerprint' => SensitiveDiagnosticRedactor::fingerprint($attemptId),
                'branch' => 'runtime_exception',
                'source' => __METHOD__,
                'failure_code' => $failureCode,
                'exception_class' => $e::class,
                'message' => SensitiveDiagnosticRedactor::redactString($e->getMessage()),
            ]);

            return null;
        }

        if (! $invite instanceof AttemptInviteUnlock) {
            return null;
        }

        return [
            'required_invitees' => max(1, (int) ($invite->required_invitees ?? 2)),
            'completed_invitees' => max(0, (int) ($invite->completed_invitees ?? 0)),
        ];
    }

    private function resolveProjectionForReportAccess(
        int $orgId,
        string $attemptId,
        bool &$readFailed = false,
        ?string &$failureCode = null
    ): ?UnifiedAccessProjection {
        $readFailed = false;
        $failureCode = null;
        $attemptId = trim($attemptId);
        if ($attemptId === '') {
            return null;
        }

        $table = 'unified_access_projections';
        if (! SchemaBaseline::hasTable($table)) {
            $readFailed = true;
            $failureCode = 'projection_table_missing';
            Log::warning('REPORT_ACCESS_PROJECTION_READ_FAILED', [
                'org_id' => $orgId,
                'attempt_fingerprint' => SensitiveDiagnosticRedactor::fingerprint($attemptId),
                'branch' => 'schema_guard',
                'source' => __METHOD__,
                'failure_code' => $failureCode,
            ]);

            return null;
        }

        if (! SchemaBaseline::hasColumn($table, 'attempt_id')) {
            $readFailed = true;
            $failureCode = 'projection_attempt_id_column_missing';
            Log::warning('REPORT_ACCESS_PROJECTION_READ_FAILED', [
                'org_id' => $orgId,
                'attempt_fingerprint' => SensitiveDiagnosticRedactor::fingerprint($attemptId),
                'branch' => 'schema_guard',
                'source' => __METHOD__,
                'failure_code' => $failureCode,
                'missing_columns' => ['attempt_id'],
            ]);

            return null;
        }

        try {
            return UnifiedAccessProjection::query()
                ->where('attempt_id', $attemptId)
                ->first();
        } catch (QueryException $e) {
            $readFailed = true;
            $failureCode = 'projection_query_exception';
            Log::error('REPORT_ACCESS_PROJECTION_READ_FAILED', [
                'org_id' => $orgId,
                'attempt_fingerprint' => SensitiveDiagnosticRedactor::fingerprint($attemptId),
                'branch' => 'query_exception',
                'source' => __METHOD__,
                'failure_code' => $failureCode,
                'exception_class' => $e::class,
                'message' => SensitiveDiagnosticRedactor::redactString($e->getMessage()),
                'sql_state' => $e->errorInfo[0] ?? null,
            ]);

            return null;
        } catch (\Throwable $e) {
            $readFailed = true;
            $failureCode = 'projection_runtime_exception';
            Log::error('REPORT_ACCESS_PROJECTION_READ_FAILED', [
                'org_id' => $orgId,
                'attempt_fingerprint' => SensitiveDiagnosticRedactor::fingerprint($attemptId),
                'branch' => 'runtime_exception',
                'source' => __METHOD__,
                'failure_code' => $failureCode,
                'exception_class' => $e::class,
                'message' => SensitiveDiagnosticRedactor::redactString($e->getMessage()),
            ]);

            return null;
        }
    }

    private function localizedAttempt(Attempt $attempt): bool
    {
        return data_get($attempt->answers_summary_json, 'assessment_release') !== null
            || (in_array($attempt->scale_code, ['CAREER94', 'DISC_BEHAVIOR'], true)
                && data_get($attempt->answers_summary_json, 'meta.localized_form') !== null);
    }

    private function requireReportScope(Attempt $attempt): Attempt
    {
        if ($this->localizedAttempt($attempt)) {
            throw new ApiProblemException(404, 'RESOURCE_NOT_FOUND', 'Report unavailable.');
        }

        return $attempt;
    }

    private function resolveAttemptForReportRead(
        Request $request,
        string $attemptId,
        string $scaleCode
    ): Attempt {
        if ($this->isPublicReportScale($scaleCode)) {
            $tokenAttempt = $this->resolveAttemptForResultAccessToken($request, $this->currentOrgContext()->orgId(), $attemptId);
            if ($tokenAttempt instanceof Attempt) {
                return $this->requireReportScope($tokenAttempt);
            }

            $actor = $this->reportActor($request);
            $attempt = $this->reportSubjects->findAttemptForCurrentContext($attemptId, $actor);

            if ($attempt instanceof Attempt) {
                return $this->requireReportScope($attempt);
            }

            throw new ApiProblemException(404, 'ATTEMPT_NOT_FOUND', 'attempt not found.');
        }

        $attempt = $this->ownedAttemptQuery($request, $attemptId)->first();
        if ($attempt instanceof Attempt) {
            return $this->requireReportScope($attempt);
        }

        throw new ApiProblemException(404, 'RESOURCE_NOT_FOUND', 'attempt not found.');
    }

    private function resolveAttemptForAccessRead(Request $request, int $orgId, string $attemptId): Attempt
    {
        $tokenAttempt = $this->resolveAttemptForResultAccessToken($request, $orgId, $attemptId);
        if ($tokenAttempt instanceof Attempt) {
            return $this->requireReportScope($tokenAttempt);
        }

        $result = Result::query()->where('org_id', $orgId)->where('attempt_id', $attemptId)->first();
        if ($result instanceof Result) {
            $responseCodes = $this->resolveResponseScaleCodes($result);
            $scaleCode = $this->resolveNormalizedScaleCode($responseCodes);

            return $this->resolveAttemptForReportRead($request, $attemptId, $scaleCode);
        }

        $attempt = $this->reportSubjects->findAttemptForCurrentContext($attemptId, $this->reportActor($request));
        if ($attempt instanceof Attempt) {
            return $this->requireReportScope($attempt);
        }

        $attempt = $this->ownedAttemptQuery($request, $attemptId)->first();
        if ($attempt instanceof Attempt) {
            return $this->requireReportScope($attempt);
        }

        throw new ApiProblemException(404, 'RESOURCE_NOT_FOUND', 'attempt not found.');
    }

    /**
     * @return array{access_state:string,report_state:string,pdf_state:string,reason_code:string,payload_json:array<string,mixed>}
     */
    private function fallbackProjectionStates(int $orgId, string $attemptId, ?array $submissionPayload = null): array
    {
        $resultExists = Result::query()
            ->where('org_id', $orgId)
            ->where('attempt_id', $attemptId)
            ->exists();

        if (! $resultExists && ($submissionPayload['ok'] ?? false) === true) {
            $submissionState = strtolower(trim((string) data_get($submissionPayload, 'submission.state', 'pending')));
            if (in_array($submissionState, ['pending', 'running'], true)) {
                return [
                    'access_state' => 'locked',
                    'report_state' => 'pending',
                    'pdf_state' => 'missing',
                    'reason_code' => 'submission_pending',
                    'payload_json' => [
                        'fallback' => true,
                        'result_exists' => false,
                        'submission' => is_array($submissionPayload['submission'] ?? null) ? $submissionPayload['submission'] : [],
                    ],
                ];
            }

            if ($submissionState === 'failed') {
                return [
                    'access_state' => 'locked',
                    'report_state' => 'unavailable',
                    'pdf_state' => 'missing',
                    'reason_code' => 'submission_failed',
                    'payload_json' => [
                        'fallback' => true,
                        'result_exists' => false,
                        'submission' => is_array($submissionPayload['submission'] ?? null) ? $submissionPayload['submission'] : [],
                        'result' => is_array($submissionPayload['result'] ?? null) ? $submissionPayload['result'] : null,
                    ],
                ];
            }

            if ($submissionState === 'succeeded') {
                return [
                    'access_state' => 'locked',
                    'report_state' => 'restoring',
                    'pdf_state' => 'missing',
                    'reason_code' => 'submission_succeeded_result_missing',
                    'payload_json' => [
                        'fallback' => true,
                        'result_exists' => false,
                        'submission' => is_array($submissionPayload['submission'] ?? null) ? $submissionPayload['submission'] : [],
                    ],
                ];
            }
        }

        return [
            'access_state' => $resultExists ? 'locked' : 'pending',
            'report_state' => $resultExists ? 'ready' : 'pending',
            'pdf_state' => 'missing',
            'reason_code' => $resultExists ? 'projection_missing_result_ready' : 'projection_missing_result_pending',
            'payload_json' => [
                'fallback' => true,
                'result_exists' => $resultExists,
            ],
        ];
    }

    private function hasBigFiveFullAccess(
        Request $request,
        int $orgId,
        Attempt $attempt,
        ?string $userId = null,
        ?string $anonId = null
    ): bool {
        $gate = $this->reportGatekeeper->ensureAccess(
            $orgId,
            (string) $attempt->id,
            $userId ?? $this->resolveUserId($request),
            $anonId ?? $this->resolveAnonId($request),
            $this->currentOrgContext()->role(),
            PurchaseRequestActor::from($request, $attempt),
        );

        if (! ($gate['ok'] ?? false)) {
            return false;
        }

        return ! (bool) ($gate['locked'] ?? true);
    }

    /**
     * @return array<string,mixed>
     */
    private function freeFullReportModePayloadForScale(string $scaleCode, string $accessSource = 'free_full_report_mode'): array
    {
        $scaleCode = strtoupper(trim($scaleCode));
        $viewPolicy = [
            'free_sections' => $scaleCode === ReportAccess::SCALE_EQ_60
                ? ReportAccess::eq60FreeSectionKeys()
                : [],
            'blur_others' => false,
            'teaser_percent' => 0.0,
            'upgrade_sku' => null,
        ];

        return [
            'locked' => false,
            'access_level' => ReportAccess::REPORT_ACCESS_FULL,
            'variant' => ReportAccess::VARIANT_FULL,
            'unlock_stage' => ReportAccess::UNLOCK_STAGE_FULL,
            'unlock_source' => ReportAccess::UNLOCK_SOURCE_NONE,
            'access_source' => trim($accessSource) !== '' ? $accessSource : 'free_full_report_mode',
            ...($scaleCode === ReportAccess::SCALE_MBTI ? ['access_mode' => MbtiReportAccessPolicy::mode()] : []),
            'free_full_report_mode' => true,
            'paywall_suppressed' => true,
            'upgrade_sku' => null,
            'upgrade_sku_effective' => null,
            'offers' => [],
            'modules_allowed' => $this->fullRuntimeModulesForScale($scaleCode),
            'modules_preview' => [],
            'view_policy' => $viewPolicy,
        ];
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

    private function reportAccessSupportsPdfWhenUnlocked(string $scaleCode): bool
    {
        return strtoupper(trim($scaleCode)) !== ReportAccess::SCALE_IQ_RAVEN;
    }

    private function freeFullReportModeEnabledForScale(string $scaleCode): bool
    {
        return app(AccessResolver::class)->freeFullReportModeEnabled($scaleCode);
    }

    /**
     * @return array{access_state:string,report_state:string,pdf_state:string,reason_code:string,payload_json:array<string,mixed>}|null
     */
    private function submissionProjectionStates(bool $resultExists, ?array $submissionPayload): ?array
    {
        if (($submissionPayload['ok'] ?? false) !== true) {
            return null;
        }

        $submissionState = strtolower(trim((string) data_get($submissionPayload, 'submission.state', 'pending')));
        if (in_array($submissionState, ['pending', 'running'], true)) {
            return [
                'access_state' => 'locked',
                'report_state' => 'pending',
                'pdf_state' => 'missing',
                'reason_code' => 'submission_pending',
                'payload_json' => [
                    'fallback' => true,
                    'result_exists' => $resultExists,
                    'submission' => is_array($submissionPayload['submission'] ?? null) ? $submissionPayload['submission'] : [],
                ],
            ];
        }

        if ($submissionState === 'failed') {
            return [
                'access_state' => 'locked',
                'report_state' => 'unavailable',
                'pdf_state' => 'missing',
                'reason_code' => 'submission_failed',
                'payload_json' => [
                    'fallback' => true,
                    'result_exists' => $resultExists,
                    'submission' => is_array($submissionPayload['submission'] ?? null) ? $submissionPayload['submission'] : [],
                    'result' => is_array($submissionPayload['result'] ?? null) ? $submissionPayload['result'] : null,
                ],
            ];
        }

        if (! $resultExists && $submissionState === 'succeeded') {
            return [
                'access_state' => 'locked',
                'report_state' => 'restoring',
                'pdf_state' => 'missing',
                'reason_code' => 'submission_succeeded_result_missing',
                'payload_json' => [
                    'fallback' => true,
                    'result_exists' => false,
                    'submission' => is_array($submissionPayload['submission'] ?? null) ? $submissionPayload['submission'] : [],
                ],
            ];
        }

        return null;
    }

    /**
     * @return array<string,string|null>
     */
    private function reportAccessActions(Attempt $attempt, string $accessState, string $reportState, string $pdfState): array
    {
        $pageHref = $this->resultPagePathForAttempt($attempt);
        $lookupHref = '/orders/lookup';
        $historyHref = strtoupper(trim((string) ($attempt->scale_code ?? ''))) === 'MBTI'
            ? '/history/mbti'
            : null;

        return [
            'page_href' => $this->supportsPageEntry($accessState, $reportState) ? $pageHref : null,
            'pdf_href' => $this->supportsPdfDownload($accessState, $pdfState)
                ? "/api/v0.3/attempts/{$attempt->id}/report.pdf"
                : null,
            'wait_href' => $this->isWaitingState($reportState) ? $pageHref : null,
            'history_href' => $historyHref,
            'lookup_href' => $lookupHref,
        ];
    }

    private function resultPagePathForAttempt(Attempt $attempt): string
    {
        $scaleCode = strtoupper(trim((string) ($attempt->scale_code ?? '')));

        return in_array($scaleCode, ['SDS_20', 'CLINICAL_COMBO_68'], true)
            ? "/attempts/{$attempt->id}/report"
            : "/result/{$attempt->id}";
    }

    private function supportsPageEntry(string $accessState, string $reportState): bool
    {
        return ! in_array($this->normalizeProjectionState($accessState, 'access'), ['deleted', 'expired'], true)
            && ! in_array($this->normalizeProjectionState($reportState, 'report'), ['deleted', 'expired', 'unavailable'], true);
    }

    private function supportsPdfDownload(string $accessState, string $pdfState): bool
    {
        return $this->normalizeProjectionState($accessState, 'access') === 'ready'
            && $this->normalizeProjectionState($pdfState, 'pdf') === 'ready';
    }

    private function isWaitingState(string $state): bool
    {
        return in_array($this->normalizeProjectionState($state, 'report'), ['pending', 'restoring'], true);
    }

    private function normalizeProjectionState(string $state, string $kind): string
    {
        $normalized = strtolower(trim($state));

        return match (true) {
            $normalized === 'ready' => 'ready',
            in_array($normalized, ['pending', 'generating', 'queued', 'running', 'submitted'], true) => 'pending',
            in_array($normalized, ['restoring', 'rehydrating'], true) => 'restoring',
            in_array($normalized, ['deleted', 'purged', 'anonymized'], true) => 'deleted',
            $normalized === 'expired' => 'expired',
            $kind === 'access' && in_array($normalized, ['locked', 'recovery_available'], true) => 'locked',
            in_array($normalized, ['missing', 'unavailable', 'archived', 'shrunk', 'failed', 'blocked'], true) => 'unavailable',
            default => $kind === 'access' ? 'locked' : 'unavailable',
        };
    }

    private function resolveReportGate(
        int $orgId,
        string $attemptId,
        ?string $userId,
        ?string $anonId,
        ?string $role,
        bool $forceSystemAccess,
        bool $forceRefresh,
        PurchaseActor $purchaseActor,
        ?string $reportLocale = null
    ): array {
        $gate = $this->reportGatekeeper->resolve(
            $orgId,
            $attemptId,
            $userId,
            $anonId,
            $role,
            $forceSystemAccess,
            $forceRefresh,
            $reportLocale,
            $purchaseActor,
        );

        if ($gate['ok'] ?? false) {
            return $gate;
        }

        $errorCode = strtoupper((string) data_get($gate, 'error_code', data_get($gate, 'error', 'REPORT_FAILED')));
        $status = (int) ($gate['status'] ?? 0);
        if ($status <= 0) {
            $status = match ($errorCode) {
                'ATTEMPT_REQUIRED', 'SCALE_REQUIRED' => 400,
                'ATTEMPT_NOT_FOUND', 'RESULT_NOT_FOUND', 'SCALE_NOT_FOUND' => 404,
                default => 500,
            };
        }

        $message = trim((string) ($gate['message'] ?? 'report generation failed.'));
        if ($message === '') {
            $message = 'report generation failed.';
        }

        throw new ApiProblemException($status, $errorCode !== '' ? $errorCode : 'REPORT_FAILED', $message);
    }

    private function normalizeReportLocale(string $locale): ?string
    {
        $locale = strtolower(trim($locale));
        if ($locale === '') {
            return null;
        }

        return str_starts_with($locale, 'zh') ? 'zh-CN' : 'en';
    }

    /**
     * @return array{scale_code:string,scale_code_legacy:string,scale_code_v2:string,scale_uid:?string}
     */
    private function resolveResponseScaleCodes(object $attempt): array
    {
        return $this->responseProjector->project(
            (string) ($attempt->scale_code ?? ''),
            (string) ($attempt->scale_code_v2 ?? ''),
            $attempt->scale_uid !== null ? (string) $attempt->scale_uid : null
        );
    }

    /**
     * @param  array{scale_code:string,scale_code_legacy:string,scale_code_v2:string,scale_uid:?string}  $responseCodes
     * @return array<string,mixed>
     */
    private function projectScaleCodePayload(array $payload, array $responseCodes): array
    {
        if (array_key_exists('scale_code', $payload)) {
            $payload['scale_code'] = $this->shouldPreserveCanonicalScaleCode($payload)
                ? $responseCodes['scale_code_v2']
                : $responseCodes['scale_code'];
            $payload['scale_code_legacy'] = $responseCodes['scale_code_legacy'];
            $payload['scale_code_v2'] = $responseCodes['scale_code_v2'];
            $payload['scale_uid'] = $responseCodes['scale_uid'];
        }

        return $payload;
    }

    /**
     * @param  array<string,mixed>  $payload
     */
    private function shouldPreserveCanonicalScaleCode(array $payload): bool
    {
        return (string) ($payload['schema_version'] ?? '') === 'iq.report.v1';
    }

    private function resolveAttemptForResultRead(Request $request, int $orgId, string $attemptId, string $scaleCode): ?Attempt
    {
        if ($this->isPublicResultScale($scaleCode)) {
            $tokenAttempt = $this->resolveAttemptForResultAccessToken($request, $orgId, $attemptId);
            if ($tokenAttempt instanceof Attempt) {
                return $tokenAttempt;
            }

            $attempt = $this->reportSubjects->findAttemptForCurrentContext($attemptId, $this->reportActor($request));
            if ($attempt instanceof Attempt) {
                return $attempt;
            }

            throw new ApiProblemException(404, 'RESOURCE_NOT_FOUND', 'attempt not found.');
        }

        $attempt = $this->ownedAttemptQuery($request, $attemptId)->first();
        if ($attempt instanceof Attempt) {
            return $attempt;
        }

        throw new ApiProblemException(404, 'RESOURCE_NOT_FOUND', 'attempt not found.');
    }

    private function resolveMbtiResultViewEventMeta(
        Request $request,
        Result $result,
        ?Attempt $attempt,
        string $attemptId
    ): array {
        if (! $attempt instanceof Attempt) {
            return [];
        }

        $gate = $this->reportGatekeeper->resolve(
            (int) ($attempt->org_id ?? 0),
            $attemptId,
            $this->resolveUserId($request),
            $this->resolveAnonId($request),
            $this->currentOrgContext()->role(),
            false,
            false,
            purchaseActor: PurchaseRequestActor::from($request, $attempt),
        );

        if (! ($gate['ok'] ?? false)) {
            return [];
        }

        return $this->resolveMbtiEventMetaFromReportEnvelope($result, $attempt, $gate);
    }

    /**
     * @param  array<string,mixed>  $reportEnvelope
     * @return array<string,mixed>
     */
    private function resolveMbtiEventMetaFromReportEnvelope(
        Result $result,
        Attempt $attempt,
        array $reportEnvelope
    ): array {
        return $this->mbtiTelemetryMetaFromPersonalization(
            $this->resolveEffectiveMbtiPersonalization(
                $result,
                $attempt,
                $reportEnvelope,
                ! ((bool) data_get($reportEnvelope, 'locked', false))
            )
        );
    }

    /**
     * @param  array<string,mixed>  $projection
     * @return array<string,mixed>
     */
    private function resolveBigFiveEventMetaFromProjection(array $projection): array
    {
        $traitBands = is_array($projection['trait_bands'] ?? null) ? $projection['trait_bands'] : [];
        $dominantTraits = is_array($projection['dominant_traits'] ?? null) ? $projection['dominant_traits'] : [];
        $sceneFingerprint = is_array($projection['scene_fingerprint'] ?? null) ? $projection['scene_fingerprint'] : [];
        $variantKeys = is_array($projection['variant_keys'] ?? null) ? $projection['variant_keys'] : [];
        $orderedSectionKeys = is_array($projection['ordered_section_keys'] ?? null) ? $projection['ordered_section_keys'] : [];
        $controlledNarrative = is_array($projection['controlled_narrative_v1'] ?? null) ? $projection['controlled_narrative_v1'] : [];
        $culturalCalibration = is_array($projection['cultural_calibration_v1'] ?? null) ? $projection['cultural_calibration_v1'] : [];
        $comparative = is_array($projection['comparative_v1'] ?? null) ? $projection['comparative_v1'] : [];

        $meta = [
            'trait_bands' => $traitBands,
            'dominant_traits' => array_values(array_filter(array_map(
                static fn (mixed $trait): string => is_array($trait) ? trim((string) ($trait['key'] ?? '')) : '',
                $dominantTraits
            ))),
            'scene_fingerprint' => $sceneFingerprint,
            'variant_keys' => array_values(array_filter(array_map('strval', $variantKeys))),
            'ordered_section_keys' => array_values(array_filter(array_map('strval', $orderedSectionKeys))),
        ];

        if ($controlledNarrative !== []) {
            $meta['narrative_contract_version'] = trim((string) ($controlledNarrative['narrative_contract_version'] ?? ''));
            $meta['narrative_runtime_mode'] = trim((string) ($controlledNarrative['runtime_mode'] ?? ''));
            $meta['narrative_provider_name'] = trim((string) ($controlledNarrative['provider_name'] ?? ''));
            $meta['narrative_model_version'] = trim((string) ($controlledNarrative['model_version'] ?? ''));
            $meta['narrative_prompt_version'] = trim((string) ($controlledNarrative['prompt_version'] ?? ''));
            $meta['narrative_fingerprint'] = trim((string) ($controlledNarrative['narrative_fingerprint'] ?? ''));
        }
        if ($culturalCalibration !== []) {
            $meta['locale_context'] = trim((string) ($culturalCalibration['locale_context'] ?? ''));
            $meta['cultural_context'] = trim((string) ($culturalCalibration['cultural_context'] ?? ''));
            $meta['calibrated_section_keys'] = array_values(array_filter(array_map(
                'strval',
                is_array($culturalCalibration['calibrated_section_keys'] ?? null) ? $culturalCalibration['calibrated_section_keys'] : []
            )));
            $meta['calibration_fingerprint'] = trim((string) ($culturalCalibration['calibration_fingerprint'] ?? ''));
            $meta['calibration_contract_version'] = trim((string) ($culturalCalibration['calibration_contract_version'] ?? ''));
            $meta['calibration_policy_version'] = trim((string) ($culturalCalibration['calibration_policy_version'] ?? ''));
            $meta['calibration_source'] = trim((string) ($culturalCalibration['calibration_source'] ?? ''));
        }
        if ($comparative !== []) {
            $meta['comparative_v1'] = $comparative;
            $meta['comparative_contract_version'] = trim((string) ($comparative['comparative_contract_version'] ?? ''));
            $meta['comparative_fingerprint'] = trim((string) ($comparative['comparative_fingerprint'] ?? ''));
            $meta['norming_version'] = trim((string) ($comparative['norming_version'] ?? ''));
            $meta['norming_scope'] = trim((string) ($comparative['norming_scope'] ?? ''));
            $meta['norming_source'] = trim((string) ($comparative['norming_source'] ?? ''));
        }

        return array_filter($meta, static function (mixed $value): bool {
            return is_array($value) ? $value !== [] : $value !== null;
        });
    }

    /**
     * @param  array<string,mixed>  $personalization
     * @return array<string,mixed>
     */
    private function mbtiTelemetryMetaFromPersonalization(array $personalization): array
    {
        $sceneFingerprint = [];
        foreach ((array) ($personalization['scene_fingerprint'] ?? []) as $sceneKey => $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $styleKey = trim((string) ($entry['style_key'] ?? $entry['styleKey'] ?? ''));
            if ($styleKey !== '') {
                $sceneFingerprint[(string) $sceneKey] = $styleKey;
            }
        }

        $meta = [
            'identity' => trim((string) ($personalization['identity'] ?? '')),
            'schema_version' => trim((string) ($personalization['schema_version'] ?? '')),
            'dynamic_sections_version' => trim((string) ($personalization['dynamic_sections_version'] ?? '')),
            'variant_keys' => is_array($personalization['variant_keys'] ?? null) ? $personalization['variant_keys'] : [],
            'contrast_keys' => is_array($personalization['contrast_keys'] ?? null) ? $personalization['contrast_keys'] : [],
            'scene_fingerprint' => $sceneFingerprint,
            'boundary_flags' => is_array($personalization['boundary_flags'] ?? null) ? $personalization['boundary_flags'] : [],
            'axis_bands' => is_array($personalization['axis_bands'] ?? null) ? $personalization['axis_bands'] : [],
            'explainability_summary' => trim((string) ($personalization['explainability_summary'] ?? '')),
            'close_call_axes' => is_array($personalization['close_call_axes'] ?? null) ? $personalization['close_call_axes'] : [],
            'neighbor_type_keys' => is_array($personalization['neighbor_type_keys'] ?? null) ? $personalization['neighbor_type_keys'] : [],
            'confidence_or_stability_keys' => is_array($personalization['confidence_or_stability_keys'] ?? null) ? $personalization['confidence_or_stability_keys'] : [],
            'work_style_summary' => trim((string) ($personalization['work_style_summary'] ?? '')),
            'role_fit_keys' => is_array($personalization['role_fit_keys'] ?? null) ? $personalization['role_fit_keys'] : [],
            'collaboration_fit_keys' => is_array($personalization['collaboration_fit_keys'] ?? null) ? $personalization['collaboration_fit_keys'] : [],
            'work_env_preference_keys' => is_array($personalization['work_env_preference_keys'] ?? null) ? $personalization['work_env_preference_keys'] : [],
            'career_next_step_keys' => is_array($personalization['career_next_step_keys'] ?? null) ? $personalization['career_next_step_keys'] : [],
            'action_plan_summary' => trim((string) ($personalization['action_plan_summary'] ?? '')),
            'weekly_action_keys' => is_array($personalization['weekly_action_keys'] ?? null) ? $personalization['weekly_action_keys'] : [],
            'relationship_action_keys' => is_array($personalization['relationship_action_keys'] ?? null) ? $personalization['relationship_action_keys'] : [],
            'work_experiment_keys' => is_array($personalization['work_experiment_keys'] ?? null) ? $personalization['work_experiment_keys'] : [],
            'watchout_keys' => is_array($personalization['watchout_keys'] ?? null) ? $personalization['watchout_keys'] : [],
            'ordered_recommendation_keys' => is_array($personalization['ordered_recommendation_keys'] ?? null) ? $personalization['ordered_recommendation_keys'] : [],
            'ordered_action_keys' => is_array($personalization['ordered_action_keys'] ?? null) ? $personalization['ordered_action_keys'] : [],
            'recommendation_priority_keys' => is_array($personalization['recommendation_priority_keys'] ?? null) ? $personalization['recommendation_priority_keys'] : [],
            'action_priority_keys' => is_array($personalization['action_priority_keys'] ?? null) ? $personalization['action_priority_keys'] : [],
            'reading_focus_key' => trim((string) ($personalization['reading_focus_key'] ?? '')),
            'action_focus_key' => trim((string) ($personalization['action_focus_key'] ?? '')),
            'cross_assessment_v1' => is_array($personalization['cross_assessment_v1'] ?? null) ? $personalization['cross_assessment_v1'] : [],
            'synthesis_keys' => is_array($personalization['synthesis_keys'] ?? null) ? $personalization['synthesis_keys'] : [],
            'supporting_scales' => is_array($personalization['supporting_scales'] ?? null) ? $personalization['supporting_scales'] : [],
            'big5_influence_keys' => is_array($personalization['big5_influence_keys'] ?? null) ? $personalization['big5_influence_keys'] : [],
            'mbti_adjusted_focus_keys' => is_array($personalization['mbti_adjusted_focus_keys'] ?? null) ? $personalization['mbti_adjusted_focus_keys'] : [],
            'working_life_v1' => is_array($personalization['working_life_v1'] ?? null) ? $personalization['working_life_v1'] : [],
            'action_journey_v1' => is_array($personalization['action_journey_v1'] ?? null) ? $personalization['action_journey_v1'] : [],
            'pulse_check_v1' => is_array($personalization['pulse_check_v1'] ?? null) ? $personalization['pulse_check_v1'] : [],
            'longitudinal_memory_v1' => is_array($personalization['longitudinal_memory_v1'] ?? null) ? $personalization['longitudinal_memory_v1'] : [],
            'adaptive_selection_v1' => is_array($personalization['adaptive_selection_v1'] ?? null) ? $personalization['adaptive_selection_v1'] : [],
            'tone_profile_v1' => is_array($personalization['tone_profile_v1'] ?? null) ? $personalization['tone_profile_v1'] : [],
            'comparative_v1' => is_array($personalization['comparative_v1'] ?? null) ? $personalization['comparative_v1'] : [],
            'career_focus_key' => trim((string) ($personalization['career_focus_key'] ?? '')),
            'career_journey_keys' => is_array($personalization['career_journey_keys'] ?? null) ? $personalization['career_journey_keys'] : [],
            'career_action_priority_keys' => is_array($personalization['career_action_priority_keys'] ?? null) ? $personalization['career_action_priority_keys'] : [],
            'intra_type_profile_v1' => is_array($personalization['intra_type_profile_v1'] ?? null) ? $personalization['intra_type_profile_v1'] : [],
            'profile_seed_key' => trim((string) ($personalization['profile_seed_key'] ?? '')),
            'same_type_divergence_keys' => is_array($personalization['same_type_divergence_keys'] ?? null) ? $personalization['same_type_divergence_keys'] : [],
            'section_selection_keys' => is_array($personalization['section_selection_keys'] ?? null) ? $personalization['section_selection_keys'] : [],
            'action_selection_keys' => is_array($personalization['action_selection_keys'] ?? null) ? $personalization['action_selection_keys'] : [],
            'recommendation_selection_keys' => is_array($personalization['recommendation_selection_keys'] ?? null) ? $personalization['recommendation_selection_keys'] : [],
            'cta_bundle_v1' => is_array($personalization['cta_bundle_v1'] ?? null) ? $personalization['cta_bundle_v1'] : [],
            'selection_fingerprint' => trim((string) ($personalization['selection_fingerprint'] ?? '')),
            'selection_evidence' => is_array($personalization['selection_evidence'] ?? null) ? $personalization['selection_evidence'] : [],
            'user_state' => is_array($personalization['user_state'] ?? null) ? $personalization['user_state'] : [],
            'orchestration' => is_array($personalization['orchestration'] ?? null) ? $personalization['orchestration'] : [],
            'continuity' => is_array($personalization['continuity'] ?? null) ? $personalization['continuity'] : [],
            'cultural_calibration_v1' => is_array($personalization['cultural_calibration_v1'] ?? null) ? $personalization['cultural_calibration_v1'] : [],
            'engine_version' => trim((string) ($personalization['engine_version'] ?? '')),
        ];

        if (is_array($personalization['cta_bundle_v1'] ?? null)) {
            $meta['cta_bundle_key'] = trim((string) data_get($personalization, 'cta_bundle_v1.bundle_key', ''));
            $meta['cta_entry_reason'] = trim((string) data_get($personalization, 'cta_bundle_v1.entry_reason', ''));
            $meta['cta_softness_mode'] = trim((string) data_get($personalization, 'cta_bundle_v1.softness_mode', ''));
            $meta['cta_intent'] = trim((string) data_get($personalization, 'cta_bundle_v1.cta_intent', ''));
        }

        $adaptiveSelection = is_array($personalization['adaptive_selection_v1'] ?? null)
            ? $personalization['adaptive_selection_v1']
            : [];
        if ($adaptiveSelection !== []) {
            $meta['adaptive_contract_version'] = trim((string) ($adaptiveSelection['adaptive_contract_version'] ?? $adaptiveSelection['version'] ?? ''));
            $meta['adaptive_fingerprint'] = trim((string) ($adaptiveSelection['adaptive_fingerprint'] ?? ''));
            $meta['selection_rewrite_reason'] = trim((string) ($adaptiveSelection['selection_rewrite_reason'] ?? ''));
            $meta['content_feedback_weights'] = is_array($adaptiveSelection['content_feedback_weights'] ?? null)
                ? $adaptiveSelection['content_feedback_weights']
                : [];
            $meta['action_effect_weights'] = is_array($adaptiveSelection['action_effect_weights'] ?? null)
                ? $adaptiveSelection['action_effect_weights']
                : [];
            $meta['recommendation_effect_weights'] = is_array($adaptiveSelection['recommendation_effect_weights'] ?? null)
                ? $adaptiveSelection['recommendation_effect_weights']
                : [];
            $meta['cta_effect_weights'] = is_array($adaptiveSelection['cta_effect_weights'] ?? null)
                ? $adaptiveSelection['cta_effect_weights']
                : [];
            $meta['next_best_action_v1'] = is_array($adaptiveSelection['next_best_action_v1'] ?? null)
                ? $adaptiveSelection['next_best_action_v1']
                : [];
            $meta['next_best_action_key'] = trim((string) data_get($adaptiveSelection, 'next_best_action_v1.key', ''));
            $meta['next_best_action_section_key'] = trim((string) data_get($adaptiveSelection, 'next_best_action_v1.section_key', ''));
            $meta['next_best_action_reason'] = trim((string) data_get($adaptiveSelection, 'next_best_action_v1.reason', ''));
        }

        $toneProfile = is_array($personalization['tone_profile_v1'] ?? null)
            ? $personalization['tone_profile_v1']
            : [];
        if ($toneProfile !== []) {
            $meta['tone_contract_version'] = trim((string) ($toneProfile['tone_contract_version'] ?? $toneProfile['version'] ?? ''));
            $meta['tone_fingerprint'] = trim((string) ($toneProfile['tone_fingerprint'] ?? ''));
            $meta['tone_scope'] = trim((string) ($toneProfile['tone_scope'] ?? ''));
            $meta['default_tone_mode'] = trim((string) ($toneProfile['default_tone_mode'] ?? ''));
            $meta['tone_reason'] = trim((string) ($toneProfile['tone_reason'] ?? ''));
            $meta['phrasing_mode'] = trim((string) ($toneProfile['phrasing_mode'] ?? ''));
            $meta['tone_softness_mode'] = trim((string) ($toneProfile['tone_softness_mode'] ?? ''));
            $meta['section_tone_modes'] = is_array($toneProfile['section_tone_modes'] ?? null)
                ? $toneProfile['section_tone_modes']
                : [];
            $meta['section_tone_reasons'] = is_array($toneProfile['section_tone_reasons'] ?? null)
                ? $toneProfile['section_tone_reasons']
                : [];
            $meta['tone_anchor_keys'] = array_values(array_filter(array_map(
                'strval',
                is_array($toneProfile['tone_anchor_keys'] ?? null) ? $toneProfile['tone_anchor_keys'] : []
            )));
            $meta['tone_evidence'] = is_array($toneProfile['tone_evidence'] ?? null)
                ? $toneProfile['tone_evidence']
                : [];
        }

        $narrativeRuntime = is_array($personalization['narrative_runtime_contract_v1'] ?? null)
            ? $personalization['narrative_runtime_contract_v1']
            : [];
        $controlledNarrative = is_array($personalization['controlled_narrative_v1'] ?? null)
            ? $personalization['controlled_narrative_v1']
            : [];
        if ($controlledNarrative !== []) {
            $meta['narrative_contract_version'] = trim((string) ($controlledNarrative['narrative_contract_version'] ?? ''));
        }
        if ($narrativeRuntime !== []) {
            $meta['narrative_runtime_contract_version'] = trim((string) ($narrativeRuntime['version'] ?? ''));
            $meta['narrative_runtime_mode'] = trim((string) ($narrativeRuntime['runtime_mode'] ?? ''));
            $meta['narrative_provider_name'] = trim((string) ($narrativeRuntime['provider_name'] ?? ''));
            $meta['narrative_model_version'] = trim((string) ($narrativeRuntime['model_version'] ?? ''));
            $meta['narrative_prompt_version'] = trim((string) ($narrativeRuntime['prompt_version'] ?? ''));
            $meta['narrative_fingerprint'] = trim((string) ($narrativeRuntime['narrative_fingerprint'] ?? ''));
            $meta['narrative_fail_open_mode'] = trim((string) ($narrativeRuntime['fail_open_mode'] ?? ''));
        }

        $privacyContract = is_array($personalization['privacy_contract_v1'] ?? null)
            ? $personalization['privacy_contract_v1']
            : [];
        if ($privacyContract !== []) {
            $meta = array_merge($meta, $this->mbtiPrivacyConsentContractService->buildTelemetryConsentMeta($privacyContract));
        }

        $culturalCalibration = is_array($personalization['cultural_calibration_v1'] ?? null)
            ? $personalization['cultural_calibration_v1']
            : [];
        if ($culturalCalibration !== []) {
            $meta['locale_context'] = trim((string) ($culturalCalibration['locale_context'] ?? ''));
            $meta['cultural_context'] = trim((string) ($culturalCalibration['cultural_context'] ?? ''));
            $meta['calibrated_section_keys'] = array_values(array_filter(array_map(
                'strval',
                is_array($culturalCalibration['calibrated_section_keys'] ?? null) ? $culturalCalibration['calibrated_section_keys'] : []
            )));
            $meta['calibration_fingerprint'] = trim((string) ($culturalCalibration['calibration_fingerprint'] ?? ''));
            $meta['calibration_contract_version'] = trim((string) ($culturalCalibration['calibration_contract_version'] ?? ''));
            $meta['calibration_policy_version'] = trim((string) ($culturalCalibration['calibration_policy_version'] ?? ''));
            $meta['calibration_source'] = trim((string) ($culturalCalibration['calibration_source'] ?? ''));
        }
        $comparative = is_array($personalization['comparative_v1'] ?? null)
            ? $personalization['comparative_v1']
            : [];
        if ($comparative !== []) {
            $meta['comparative_contract_version'] = trim((string) ($comparative['comparative_contract_version'] ?? ''));
            $meta['comparative_fingerprint'] = trim((string) ($comparative['comparative_fingerprint'] ?? ''));
            $meta['norming_version'] = trim((string) ($comparative['norming_version'] ?? ''));
            $meta['norming_scope'] = trim((string) ($comparative['norming_scope'] ?? ''));
            $meta['norming_source'] = trim((string) ($comparative['norming_source'] ?? ''));
        }

        $journey = is_array($personalization['action_journey_v1'] ?? null)
            ? $personalization['action_journey_v1']
            : [];
        if ($journey !== []) {
            $meta['journey_contract_version'] = trim((string) ($journey['journey_contract_version'] ?? ''));
            $meta['journey_fingerprint_version'] = trim((string) ($journey['journey_fingerprint_version'] ?? ''));
            $meta['journey_fingerprint'] = trim((string) ($journey['journey_fingerprint'] ?? ''));
            $meta['journey_scope'] = trim((string) ($journey['journey_scope'] ?? ''));
            $meta['journey_state'] = trim((string) ($journey['journey_state'] ?? ''));
            $meta['progress_state'] = trim((string) ($journey['progress_state'] ?? ''));
            $meta['completed_action_keys'] = array_values(array_filter(array_map(
                'strval',
                is_array($journey['completed_action_keys'] ?? null) ? $journey['completed_action_keys'] : []
            )));
            $meta['recommended_next_pulse_keys'] = array_values(array_filter(array_map(
                'strval',
                is_array($journey['recommended_next_pulse_keys'] ?? null) ? $journey['recommended_next_pulse_keys'] : []
            )));
            $meta['last_pulse_signal'] = trim((string) ($journey['last_pulse_signal'] ?? ''));
            $meta['revisit_reorder_reason'] = trim((string) ($journey['revisit_reorder_reason'] ?? ''));
        }

        $pulseCheck = is_array($personalization['pulse_check_v1'] ?? null)
            ? $personalization['pulse_check_v1']
            : [];
        if ($pulseCheck !== []) {
            $meta['pulse_contract_version'] = trim((string) ($pulseCheck['pulse_contract_version'] ?? ''));
            $meta['pulse_state'] = trim((string) ($pulseCheck['pulse_state'] ?? ''));
            $meta['pulse_prompt_keys'] = array_values(array_filter(array_map(
                'strval',
                is_array($pulseCheck['pulse_prompt_keys'] ?? null) ? $pulseCheck['pulse_prompt_keys'] : []
            )));
            $meta['pulse_feedback_mode'] = trim((string) ($pulseCheck['pulse_feedback_mode'] ?? ''));
            $meta['next_pulse_target'] = trim((string) ($pulseCheck['next_pulse_target'] ?? ''));
        }

        $longitudinalMemory = is_array($personalization['longitudinal_memory_v1'] ?? null)
            ? $personalization['longitudinal_memory_v1']
            : [];
        if ($longitudinalMemory !== []) {
            $meta['memory_contract_version'] = trim((string) ($longitudinalMemory['memory_contract_version'] ?? ''));
            $meta['memory_fingerprint'] = trim((string) ($longitudinalMemory['memory_fingerprint'] ?? ''));
            $meta['memory_scope'] = trim((string) ($longitudinalMemory['memory_scope'] ?? ''));
            $meta['memory_state'] = trim((string) ($longitudinalMemory['memory_state'] ?? ''));
            $meta['memory_progression_state'] = trim((string) ($longitudinalMemory['progression_state'] ?? ''));
            $meta['section_history_keys'] = array_values(array_filter(array_map(
                'strval',
                is_array($longitudinalMemory['section_history_keys'] ?? null) ? $longitudinalMemory['section_history_keys'] : []
            )));
            $meta['behavior_delta_keys'] = array_values(array_filter(array_map(
                'strval',
                is_array($longitudinalMemory['behavior_delta_keys'] ?? null) ? $longitudinalMemory['behavior_delta_keys'] : []
            )));
            $meta['dominant_interest_keys'] = array_values(array_filter(array_map(
                'strval',
                is_array($longitudinalMemory['dominant_interest_keys'] ?? null) ? $longitudinalMemory['dominant_interest_keys'] : []
            )));
            $meta['resume_bias_keys'] = array_values(array_filter(array_map(
                'strval',
                is_array($longitudinalMemory['resume_bias_keys'] ?? null) ? $longitudinalMemory['resume_bias_keys'] : []
            )));
            $meta['memory_rewrite_keys'] = array_values(array_filter(array_map(
                'strval',
                is_array($longitudinalMemory['memory_rewrite_keys'] ?? null) ? $longitudinalMemory['memory_rewrite_keys'] : []
            )));
            $meta['memory_rewrite_reason'] = trim((string) ($longitudinalMemory['memory_rewrite_reason'] ?? ''));
        }

        return array_filter($meta, static function (mixed $value, string $key): bool {
            if (in_array($key, [
                'same_type_divergence_keys',
                'section_selection_keys',
                'action_selection_keys',
                'recommendation_selection_keys',
                'section_history_keys',
                'behavior_delta_keys',
                'dominant_interest_keys',
                'resume_bias_keys',
                'memory_rewrite_keys',
            ], true)) {
                return true;
            }

            if (is_string($value)) {
                return $value !== '';
            }

            if (is_array($value)) {
                return $value !== [];
            }

            return $value !== null;
        }, ARRAY_FILTER_USE_BOTH);
    }

    /**
     * @param  array<string,mixed>  $reportEnvelope
     * @return array<string,mixed>
     */
    private function resolveMbtiPersonalizationFromReportEnvelope(
        Result $result,
        Attempt $attempt,
        array $reportEnvelope
    ): array {
        $reportPersonalization = data_get($reportEnvelope, 'report._meta.personalization');
        if (is_array($reportPersonalization) && $reportPersonalization !== []) {
            return $reportPersonalization;
        }

        $projectionPersonalization = data_get($reportEnvelope, 'mbti_public_projection_v1._meta.personalization');
        if (is_array($projectionPersonalization) && $projectionPersonalization !== []) {
            return $projectionPersonalization;
        }

        if (! is_array(data_get($reportEnvelope, 'report'))) {
            return [];
        }

        $normalizedEnvelope = $reportEnvelope;
        $normalizedEnvelope['meta'] = array_merge(
            is_array($reportEnvelope['meta'] ?? null) ? $reportEnvelope['meta'] : [],
            [
                'pack_id' => (string) ($attempt->pack_id ?? ''),
                'dir_version' => (string) ($attempt->dir_version ?? ''),
                'report_engine_version' => (string) ($result->report_engine_version ?? 'v1.2'),
            ],
        );

        $projection = $this->mbtiPublicProjectionService->buildForReportEnvelope(
            $result,
            $normalizedEnvelope,
            (string) ($attempt->locale ?? config('content_packs.default_locale', 'zh-CN')),
            (int) ($attempt->org_id ?? 0),
        );

        $projectionPersonalization = data_get($projection, '_meta.personalization');

        return is_array($projectionPersonalization) ? $projectionPersonalization : [];
    }

    /**
     * @param  array<string,mixed>  $reportEnvelope
     * @return array<string,mixed>
     */
    private function resolveEffectiveMbtiPersonalization(
        Result $result,
        Attempt $attempt,
        array $reportEnvelope,
        bool $hasUnlock
    ): array {
        $personalization = $this->resolveMbtiPersonalizationFromReportEnvelope($result, $attempt, $reportEnvelope);
        if ($personalization === []) {
            return [];
        }

        $effective = $this->mbtiUserStateOrchestrationService->overlayEffective(
            $personalization,
            (int) ($attempt->org_id ?? 0),
            (string) ($attempt->id ?? ''),
            $hasUnlock
        );

        $effective = app(MbtiBigFiveSynthesisService::class)->attach($effective, [
            'org_id' => (int) ($attempt->org_id ?? 0),
            'user_id' => $attempt->user_id ?? null,
            'anon_id' => $attempt->anon_id ?? null,
            'attempt_id' => (string) ($attempt->id ?? ''),
            'locale' => (string) ($attempt->locale ?? config('content_packs.default_locale', 'zh-CN')),
        ]);

        $effective = $this->mbtiWorkingLifeConsolidationService->attach($effective);
        $effective = $this->mbtiActionJourneyContractService->attach($effective);
        $effective = $this->mbtiIntraTypeProfileService->attach($effective);

        $longitudinalMemoryService = app(MbtiLongitudinalMemoryService::class);
        $canonicalMemory = is_array($personalization['longitudinal_memory_v1'] ?? null)
            ? $personalization['longitudinal_memory_v1']
            : [];

        if ($canonicalMemory !== []) {
            $effective = $longitudinalMemoryService->attachExistingMemory($effective, $canonicalMemory);
        } else {
            $effective = $longitudinalMemoryService->attach($effective, [
                'org_id' => (int) ($attempt->org_id ?? 0),
                'user_id' => $attempt->user_id ?? null,
                'anon_id' => $attempt->anon_id ?? null,
                'attempt_id' => (string) ($attempt->id ?? ''),
                'locale' => (string) ($attempt->locale ?? config('content_packs.default_locale', 'zh-CN')),
            ]);
        }

        $canonicalAdaptive = is_array($personalization['adaptive_selection_v1'] ?? null)
            ? $personalization['adaptive_selection_v1']
            : [];

        if ($canonicalAdaptive !== []) {
            $effective = $this->mbtiAdaptiveSelectionService->attachExistingAdaptive($effective, $canonicalAdaptive);
        } else {
            $effective = $this->mbtiAdaptiveSelectionService->attach($effective);
        }

        return app(MbtiResultPersonalizationService::class)
            ->attachCtaBundleForExistingPersonalization($effective, [
                'pack_id' => trim((string) ($personalization['pack_id'] ?? '')),
                'dir_version' => trim((string) ($personalization['content_package_dir'] ?? '')),
                'locale' => (string) ($attempt->locale ?? config('content_packs.default_locale', 'zh-CN')),
            ]);
    }

    /**
     * @param  array<string,mixed>  $reportEnvelope
     * @param  array<string,mixed>  $personalization
     * @return array<string,mixed>
     */
    private function applyMbtiPersonalizationToEnvelope(array $reportEnvelope, array $personalization): array
    {
        if ($personalization === []) {
            return $reportEnvelope;
        }

        if (is_array(data_get($reportEnvelope, 'report'))) {
            $reportMeta = is_array(data_get($reportEnvelope, 'report._meta')) ? data_get($reportEnvelope, 'report._meta') : [];
            $canonicalPersonalization = is_array($reportMeta['personalization'] ?? null) ? $reportMeta['personalization'] : [];
            $reportMeta['personalization'] = $this->mbtiReadModelContractService->applyOverlayPatch(
                $canonicalPersonalization,
                $personalization
            );
            data_set($reportEnvelope, 'report._meta', $reportMeta);
        }

        if (is_array(data_get($reportEnvelope, 'mbti_public_projection_v1'))) {
            $projectionMeta = is_array(data_get($reportEnvelope, 'mbti_public_projection_v1._meta'))
                ? data_get($reportEnvelope, 'mbti_public_projection_v1._meta')
                : [];
            $canonicalPersonalization = is_array($projectionMeta['personalization'] ?? null)
                ? $projectionMeta['personalization']
                : [];
            $projectionMeta['personalization'] = $this->mbtiReadModelContractService->applyOverlayPatch(
                $canonicalPersonalization,
                $personalization
            );
            data_set($reportEnvelope, 'mbti_public_projection_v1._meta', $projectionMeta);
        }

        return $reportEnvelope;
    }

    private function isPublicResultScale(string $scaleCode): bool
    {
        return in_array($scaleCode, self::PUBLIC_RESULT_READ_SCALES, true);
    }

    private function isPublicReportScale(string $scaleCode): bool
    {
        return $this->isPublicResultScale($scaleCode);
    }

    /**
     * @return array{0:Attempt,1:Result}
     */
    private function resolveEnneagramObservationSubject(Request $request, string $attemptId): array
    {
        $attempt = $this->resolveAttemptForReportRead($request, $attemptId, 'ENNEAGRAM');
        $orgId = (int) ($attempt->org_id ?? $this->currentOrgContext()->orgId());
        $result = Result::query()
            ->where('org_id', $orgId)
            ->where('attempt_id', $attemptId)
            ->first();

        if (! $result instanceof Result) {
            throw new ApiProblemException(404, 'RESULT_NOT_FOUND', 'result not found.');
        }

        $responseCodes = $this->resolveResponseScaleCodes($result);
        $scaleCode = $this->resolveNormalizedScaleCode($responseCodes);
        if ($scaleCode !== 'ENNEAGRAM') {
            throw new ApiProblemException(422, 'SCALE_NOT_SUPPORTED', 'observation is only available for ENNEAGRAM attempts.');
        }

        return [$attempt, $result];
    }

    /**
     * @return array{0:Attempt,1:Result}
     */
    private function resolveEqJourneySubject(Request $request, string $attemptId): array
    {
        $attempt = $this->resolveAttemptForReportRead($request, $attemptId, 'EQ_60');
        $orgId = (int) ($attempt->org_id ?? $this->currentOrgContext()->orgId());
        $result = Result::query()
            ->where('org_id', $orgId)
            ->where('attempt_id', $attemptId)
            ->first();

        if (! $result instanceof Result) {
            throw new ApiProblemException(404, 'RESULT_NOT_FOUND', 'result not found.');
        }

        $responseCodes = $this->resolveResponseScaleCodes($result);
        $scaleCode = $this->resolveNormalizedScaleCode($responseCodes);
        if (! in_array($scaleCode, ['EQ_60', 'EQ_EMOTIONAL_INTELLIGENCE'], true)) {
            throw new ApiProblemException(422, 'SCALE_NOT_SUPPORTED', 'journey state is only available for EQ attempts.');
        }

        return [$attempt, $result];
    }

    private function resolveNormalizedScaleCode(array $responseCodes): string
    {
        $legacy = strtoupper(trim((string) ($responseCodes['scale_code_legacy'] ?? '')));
        if ($legacy !== '') {
            return $legacy;
        }

        return strtoupper(trim((string) ($responseCodes['scale_code'] ?? '')));
    }

    private function reportActor(Request $request): ReportAccessActor
    {
        return ReportAccessActor::from(
            $this->resolveUserId($request),
            $this->resolveAnonId($request),
            $this->currentOrgContext()->role(),
        );
    }

    private function resultEmailReadAccess(): ResultEmailReadAccessService
    {
        return app(ResultEmailReadAccessService::class);
    }

    private function resolveAttemptForResultAccessToken(Request $request, int $orgId, string $attemptId): ?Attempt
    {
        $pdfTokenAttempt = $this->resolveAttemptForResultPagePdfToken($request, $orgId, $attemptId);
        if ($pdfTokenAttempt instanceof Attempt) {
            return $pdfTokenAttempt;
        }

        if ($orgId === 0 && $request->header('X-Result-Access-Token')) {
            $resumeAttempt = Attempt::query()->where('org_id', 0)->whereKey($attemptId)->first();
            if ($resumeAttempt instanceof Attempt && app(OrderManager::class)
                ->checkoutResumeOwner($resumeAttempt, $request->header('X-Result-Access-Token')) !== null) {
                return $resumeAttempt;
            }
        }

        if (! $this->resultEmailReadAccess()->activeTokenBindingForRequest($request, $orgId, $attemptId)) {
            return null;
        }

        $attempt = Attempt::query()
            ->where('org_id', $orgId)
            ->where('id', $attemptId)
            ->first();
        if (! $attempt instanceof Attempt) {
            return null;
        }

        $scaleCode = strtoupper(trim((string) ($attempt->scale_code ?? '')));
        if (! $this->isPublicResultScale($scaleCode) || in_array($scaleCode, self::SENSITIVE_RESULT_READ_SCALES, true)) {
            return null;
        }

        return $attempt;
    }

    private function resolveAttemptForResultPagePdfToken(Request $request, int $orgId, string $attemptId): ?Attempt
    {
        $grant = $this->resultPagePdfTokenGrantForRequest($request, $orgId, $attemptId);
        if (! is_array($grant)) {
            return null;
        }

        $attempt = Attempt::query()
            ->where('org_id', $orgId)
            ->where('id', $attemptId)
            ->first();
        if (! $attempt instanceof Attempt) {
            return null;
        }

        $scaleCode = strtoupper(trim((string) ($attempt->scale_code ?? '')));
        if ($scaleCode !== 'MBTI' || ! $this->isPublicResultScale($scaleCode) || in_array($scaleCode, self::SENSITIVE_RESULT_READ_SCALES, true)) {
            return null;
        }

        return $attempt;
    }

    /**
     * @return array<string,mixed>|null
     */
    private function resultPagePdfTokenGrantForRequest(Request $request, int $orgId, string $attemptId): ?array
    {
        $token = $this->resultAccessTokenCandidate($request);
        if ($token === '') {
            return null;
        }

        $grant = $this->resultPagePdfTokenService->verifyMbtiResultPageExport($token, $orgId, $attemptId);

        return is_array($grant) ? $grant : null;
    }

    private function resultAccessTokenCandidate(Request $request): string
    {
        $candidates = [
            $request->header('X-Result-Access-Token'),
            $request->query('result_access_token'),
            $request->query('access_token'),
        ];

        foreach ($candidates as $candidate) {
            if (! is_string($candidate) && ! is_numeric($candidate)) {
                continue;
            }

            $normalized = trim((string) $candidate);
            if ($normalized !== '') {
                return $normalized;
            }
        }

        return '';
    }

    private function enforceEmailBindingForRead(Request $request, int $orgId, Attempt $attempt, string $scaleCode): void
    {
        if (app(MainstreamReportPurchase::class)->managed($attempt)) {
            app(MainstreamReportPurchase::class)->owner($request, $attempt);

            return;
        }
        $attemptId = trim((string) ($attempt->id ?? ''));
        if ($attemptId === '' || ! $this->shouldApplyEmailBindingGate($scaleCode)) {
            return;
        }

        $emailAccess = $this->resultEmailReadAccess();
        if ($emailAccess->activeTokenBindingForRequest($request, $orgId, $attemptId) instanceof AttemptEmailBinding) {
            return;
        }

        if ($emailAccess->activeBindingExists($orgId, $attemptId)) {
            return;
        }

        throw new ApiProblemException(428, 'EMAIL_BIND_REQUIRED', 'email binding required to view this result.', [
            'attempt_id' => $attemptId,
            'scale_code' => strtoupper(trim($scaleCode)),
            'bind_endpoint' => "/api/v0.3/attempts/{$attemptId}/email-bind",
        ]);
    }

    private function shouldApplyEmailBindingGate(string $scaleCode): bool
    {
        if (! (bool) config('fap.features.email_first_result_access', false)) {
            return false;
        }

        if (! (bool) config('fap.result_email_gate.require_binding_for_read', false)) {
            return false;
        }

        $normalized = strtoupper(trim($scaleCode));
        if ($normalized === '' || in_array($normalized, self::SENSITIVE_RESULT_READ_SCALES, true)) {
            return false;
        }

        $enabledScales = array_map(
            static fn (mixed $code): string => strtoupper(trim((string) $code)),
            (array) config('fap.result_email_gate.enabled_scale_codes', self::PUBLIC_RESULT_READ_SCALES)
        );

        return in_array($normalized, $enabledScales, true);
    }

    private function currentOrgContext(): OrgContext
    {
        return app(OrgContext::class);
    }

    private function latestReadableSubmission(Request $request, string $attemptId): ?array
    {
        $attempt = $this->resolveReadableAttemptForSubmissionPayload($request, $attemptId);

        if (! $attempt instanceof Attempt) {
            return null;
        }

        $payload = $this->latestSubmissionPayload($request, $attemptId, $attempt);

        return ($payload['ok'] ?? false) === true ? $payload : null;
    }

    private function resolveAttemptForSubmissionRead(Request $request, string $attemptId): Attempt
    {
        $attempt = $this->resolveReadableAttemptForSubmissionPayload($request, $attemptId);
        if ($attempt instanceof Attempt) {
            return $attempt;
        }

        throw new ApiProblemException(404, 'RESOURCE_NOT_FOUND', 'attempt not found.');
    }

    private function resolveReadableAttemptForSubmissionPayload(Request $request, string $attemptId): ?Attempt
    {
        $attempt = $this->reportSubjects->findAttemptForCurrentContext($attemptId, $this->reportActor($request));
        if ($attempt instanceof Attempt) {
            return $attempt;
        }

        $attempt = $this->ownedAttemptQuery($request, $attemptId)->first();
        if ($attempt instanceof Attempt) {
            return $attempt;
        }

        return null;
    }

    /**
     * @return array<string,mixed>
     */
    private function latestSubmissionPayload(Request $request, string $attemptId, Attempt $attempt): array
    {
        $payload = $this->attemptSubmissionService->latestForAttempt(
            $this->currentOrgContext(),
            $attemptId,
            $this->resolveUserId($request),
            $this->resolveAnonId($request)
        );
        if (($payload['ok'] ?? false) === true) {
            return $this->redactIqSubmissionPayload($payload, $attempt);
        }

        if (! $this->shouldUsePublicArtifactFallback($request, $attempt)) {
            return $payload;
        }

        $fallbackUserId = isset($attempt->user_id) && $attempt->user_id !== null ? (string) $attempt->user_id : null;
        $fallbackAnonId = isset($attempt->anon_id) && $attempt->anon_id !== null ? (string) $attempt->anon_id : null;
        if ($fallbackUserId === null && $fallbackAnonId === null) {
            return $payload;
        }

        $fallbackPayload = $this->attemptSubmissionService->latestForAttempt(
            $this->currentOrgContext(),
            $attemptId,
            $fallbackUserId,
            $fallbackAnonId
        );

        return ($fallbackPayload['ok'] ?? false) === true
            ? $this->redactIqSubmissionPayload($fallbackPayload, $attempt)
            : $payload;
    }

    /**
     * @param  array<string,mixed>  $payload
     * @return array<string,mixed>
     */
    private function redactIqSubmissionPayload(array $payload, Attempt $attempt): array
    {
        if (! IqResultPayloadRedactor::isIqScale(
            (string) ($attempt->scale_code ?? ''),
            (string) ($attempt->scale_code_v2 ?? '')
        )) {
            return $payload;
        }

        if (is_array($payload['result'] ?? null)) {
            $payload['result'] = IqResultPayloadRedactor::redactAnswerKeys($payload['result']);
        }

        return $payload;
    }

    private function resolvePublicAttemptFromArtifacts(
        Request $request,
        int $orgId,
        string $attemptId,
        ?string $scaleCode = null
    ): ?Attempt {
        if ($this->hasResolvedReadActor($request)) {
            return null;
        }

        $attempt = $this->reportSubjects->findAttemptForSystem($orgId, $attemptId);
        if (! $attempt instanceof Attempt) {
            return null;
        }

        $normalizedScaleCode = strtoupper(trim($scaleCode !== null ? $scaleCode : (string) ($attempt->scale_code ?? '')));
        if (! $this->isPublicReportScale($normalizedScaleCode)) {
            return null;
        }

        if (! $this->hasPublicReadableArtifact($orgId, $attemptId)) {
            return null;
        }

        return $attempt;
    }

    private function shouldUsePublicArtifactFallback(Request $request, Attempt $attempt): bool
    {
        if ($this->hasResolvedReadActor($request)) {
            return false;
        }

        if (! $this->isPublicReportScale(strtoupper(trim((string) ($attempt->scale_code ?? ''))))) {
            return false;
        }

        return $this->hasPublicReadableArtifact((int) ($attempt->org_id ?? 0), (string) ($attempt->id ?? ''));
    }

    private function hasResolvedReadActor(Request $request): bool
    {
        return $this->resolveUserId($request) !== null || $this->resolveAnonId($request) !== null;
    }

    private function hasPublicReadableArtifact(int $orgId, string $attemptId): bool
    {
        if (Result::query()->where('org_id', $orgId)->where('attempt_id', $attemptId)->exists()) {
            return true;
        }

        return UnifiedAccessProjection::query()->where('attempt_id', $attemptId)->exists();
    }

    private function pendingSubmissionResponse(string $attemptId, array $submissionPayload, bool $includeReport): JsonResponse
    {
        $payload = [
            'ok' => true,
            'attempt_id' => $attemptId,
            'generating' => true,
            'submission_state' => (string) data_get($submissionPayload, 'submission.state', 'pending'),
            'submission' => is_array($submissionPayload['submission'] ?? null) ? $submissionPayload['submission'] : [],
            'result' => null,
        ];
        if ($includeReport) {
            $payload['report'] = [];
        }

        return $this->privateNoStoreJson($this->withProcessingTiming(
            $payload,
            $this->currentOrgContext()->orgId(),
            $attemptId
        ), 202);
    }

    private function failedSubmissionResponse(string $attemptId, array $submissionPayload, bool $includeReport): JsonResponse
    {
        $message = trim((string) data_get($submissionPayload, 'submission.error_message', ''));
        if ($message === '') {
            $message = trim((string) data_get($submissionPayload, 'result.message', 'submission failed.'));
        }

        $payload = [
            'ok' => false,
            'attempt_id' => $attemptId,
            'error_code' => 'SUBMISSION_FAILED',
            'message' => $message !== '' ? $message : 'submission failed.',
            'generating' => false,
            'submission_state' => (string) data_get($submissionPayload, 'submission.state', 'failed'),
            'submission' => is_array($submissionPayload['submission'] ?? null) ? $submissionPayload['submission'] : [],
            'result' => is_array($submissionPayload['result'] ?? null) ? $submissionPayload['result'] : null,
        ];
        if ($includeReport) {
            $payload['report'] = [];
        }

        return $this->privateNoStoreJson($this->withProcessingTiming(
            $payload,
            $this->currentOrgContext()->orgId(),
            $attemptId
        ));
    }

    private function missingResultAfterSubmissionResponse(string $attemptId, array $submissionPayload, bool $includeReport): JsonResponse
    {
        $payload = [
            'ok' => false,
            'attempt_id' => $attemptId,
            'error_code' => 'SUBMISSION_SUCCEEDED_RESULT_MISSING',
            'message' => 'submission succeeded but result is not readable yet.',
            'generating' => false,
            'submission_state' => (string) data_get($submissionPayload, 'submission.state', 'succeeded'),
            'submission' => is_array($submissionPayload['submission'] ?? null) ? $submissionPayload['submission'] : [],
            'result' => null,
        ];
        if ($includeReport) {
            $payload['report'] = [];
        }

        return $this->privateNoStoreJson($this->withProcessingTiming(
            $payload,
            $this->currentOrgContext()->orgId(),
            $attemptId
        ));
    }

    /**
     * @param  array<string,mixed>  $payload
     * @return array<string,mixed>
     */
    private function withProcessingTiming(array $payload, int $orgId, string $attemptId): array
    {
        $timing = $this->resultProcessingTimingService->forAttempt($orgId, $attemptId);
        if ($timing !== []) {
            $payload['processing_timing_v1'] = $timing;
        }

        return $payload;
    }

    /**
     * @param  array<string,mixed>  $payload
     */
    private function privateNoStoreJson(array $payload, int $status = 200): JsonResponse
    {
        return response()->json($payload, $status)->withHeaders(self::PRIVATE_NO_STORE_HEADERS);
    }

    private function resolveAttemptId(Result $result, ?Attempt $attempt, string $fallbackAttemptId): string
    {
        if ($attempt instanceof Attempt) {
            return (string) $attempt->id;
        }

        $resultAttemptId = trim((string) ($result->attempt_id ?? ''));
        if ($resultAttemptId !== '') {
            return $resultAttemptId;
        }

        return $fallbackAttemptId;
    }

    private function preferredStringField(object $primary, ?object $fallback, string $field, string $default = ''): string
    {
        $primaryValue = trim((string) ($primary->{$field} ?? ''));
        if ($primaryValue !== '') {
            return $primaryValue;
        }

        $fallbackValue = trim((string) ($fallback?->{$field} ?? ''));
        if ($fallbackValue !== '') {
            return $fallbackValue;
        }

        return $default;
    }

    /**
     * GET /api/v0.3/attempts/{id}/report.pdf
     */
    public function reportPdf(Request $request, string $id): Response|JsonResponse
    {
        $orgId = $this->currentOrgContext()->orgId();
        $userId = $this->resolveUserId($request);
        $anonId = $this->resolveAnonId($request);
        $result = Result::where('org_id', $orgId)->where('attempt_id', $id)->first();
        if (! $result instanceof Result) {
            return $this->privateNoStoreJson(['ok' => false, 'error_code' => 'RESULT_NOT_FOUND', 'message' => 'result not found.'], 404);
        }
        $responseCodes = $this->resolveResponseScaleCodes($result);
        $scaleCode = $this->resolveNormalizedScaleCode($responseCodes);
        try {
            $attempt = $this->resolveAttemptForReportRead($request, $id, $scaleCode);
            $riasecPurchase = app(RiasecReportPurchase::class);
            if ($riasecPurchase->managed($attempt)) {
                $owner = $riasecPurchase->owner($request, $attempt);
                abort_unless(app(CareerAssessmentPurchase::class)->hasReportAccess($attempt, $owner, PurchaseRequestActor::from($request)->userId), 403);
            }
        } catch (ApiProblemException $e) {
            if (($scaleCode !== 'MBTI' && ! ReportAccess::isIqScale($scaleCode)) || $e->getStatusCode() !== 404) {
                throw $e;
            }

            return $this->privateNoStoreJson(['ok' => false, 'error_code' => $e->errorCode(), 'message' => $e->getMessage()], 404);
        }
        $mbtiFormSummary = $scaleCode === 'MBTI'
            ? $this->resolveMbtiFormSummary($request, $attempt, $result)
            : null;
        $big5FormSummary = $scaleCode === 'BIG5_OCEAN'
            ? $this->resolveBigFiveFormSummary($request, $attempt, $result)
            : null;
        $enneagramFormSummary = $scaleCode === 'ENNEAGRAM'
            ? $this->resolveEnneagramFormSummary($request, $attempt, $result)
            : null;

        $emailTokenActor = null;
        if ($scaleCode === 'MBTI') {
            $this->enforceEmailBindingForRead($request, $orgId, $attempt, $scaleCode);
            $emailTokenActor = $this->resultEmailReadAccess()->tokenActorForRequest($request, $orgId, $id);
        }
        $gate = $this->reportGatekeeper->resolve(
            $orgId,
            $id,
            $emailTokenActor['user_id'] ?? ($userId !== null ? (string) $userId : null),
            $emailTokenActor['anon_id'] ?? $anonId,
            $this->currentOrgContext()->role(),
            false,
            false,
            purchaseActor: PurchaseRequestActor::from($request, $attempt),
        );

        if (! ($gate['ok'] ?? false)) {
            $status = (int) ($gate['status'] ?? 0);
            if ($status <= 0) {
                $error = strtoupper((string) data_get($gate, 'error_code', data_get($gate, 'error', 'REPORT_FAILED')));
                $status = match ($error) {
                    'ATTEMPT_REQUIRED', 'SCALE_REQUIRED' => 400,
                    'ATTEMPT_NOT_FOUND', 'RESULT_NOT_FOUND', 'SCALE_NOT_FOUND' => 404,
                    default => 500,
                };
            }

            if (ReportAccess::isIqScale($scaleCode)) {
                return $this->privateNoStoreJson([
                    'ok' => false, 'error_code' => 'IQ_PDF_NOT_AVAILABLE',
                    'message' => 'A complete original-30 report is not available.',
                ], $status);
            }

            abort($status, (string) ($gate['message'] ?? 'report generation failed.'));
        }

        if ($scaleCode === 'BIG5_OCEAN' && (bool) ($gate['generating'] ?? false)) {
            throw new ApiProblemException(409, 'REPORT_NOT_READY', 'Report is still generating. Please retry shortly.');
        }

        $variant = $this->reportPdfDocumentService->normalizeVariant((string) ($gate['variant'] ?? 'free'));
        $locked = (bool) ($gate['locked'] ?? false);
        $pdfMetadata = $this->reportPdfDocumentService->metadata($attempt, $gate, $result);
        $displayLocale = $request->query('display_locale');
        if ($displayLocale !== null && ($displayLocale !== 'zh-TW' || ! ReportPdfDocumentService::supportsTraditionalReportPdf($attempt))) {
            return $this->privateNoStoreJson([
                'ok' => false, 'error_code' => 'PDF_DISPLAY_LOCALE_UNAVAILABLE',
                'message' => 'The requested PDF display language is unavailable for this report.',
            ], 422);
        }
        $fileName = $displayLocale === 'zh-TW'
            ? match (true) {
                ReportPdfDocumentService::supportsTraditionalIqPdf($attempt) => 'fermatmind-iq-zh-TW.pdf',
                ReportPdfDocumentService::supportsTraditionalBigFivePdf($attempt) => 'fermatmind-big-five-zh-TW.pdf',
                default => 'fermatmind-'.strtolower($scaleCode).'-zh-TW.pdf',
            }
        : $this->reportPdfDocumentService->fileNameForAttempt($attempt, $gate, $result);
        if ($displayLocale === 'zh-TW') {
            $pdfMetadata['filename_hint'] = $fileName;
        }
        $inline = in_array(strtolower(trim((string) $request->query('inline', '0'))), ['1', 'true', 'yes', 'on'], true);
        $disposition = $inline ? 'inline' : 'attachment';

        $request->merge(['attempt_id' => (string) $attempt->id]);
        $this->eventRecorder->recordFromRequest($request, 'report_pdf_view', $this->resolveUserId($request), [
            'scale_code' => (string) ($attempt->scale_code ?? ''),
            'pack_id' => (string) ($attempt->pack_id ?? ''),
            'dir_version' => (string) ($attempt->dir_version ?? ''),
            'type_code' => (string) ($result->type_code ?? ''),
            'attempt_id' => (string) $attempt->id,
            'locked' => $locked,
            'variant' => $variant,
            ...$this->mbtiFormEventMeta($mbtiFormSummary),
            ...$this->big5FormEventMeta($big5FormSummary),
            ...$this->enneagramFormEventMeta($enneagramFormSummary),
        ]);
        if (strtoupper(trim((string) ($attempt->scale_code ?? ''))) === 'ENNEAGRAM') {
            $this->eventRecorder->recordFromRequest($request, 'enneagram_pdf_downloaded', $this->resolveUserId($request), $this->resolveEnneagramAnalyticsEventMeta($attempt, $result));
        }

        try {
            $generated = $displayLocale === null
                ? $this->reportPdfDocumentService->getOrGenerate($attempt, $gate, $result)
                : $this->reportPdfDocumentService->getOrGenerate($attempt, $gate, $result, $displayLocale);
        } catch (\Throwable $e) {
            if ($e instanceof ApiProblemException && $e->errorCode() === 'COMPLETE_PDF_UNAVAILABLE') {
                return $this->privateNoStoreJson(['ok' => false, 'error_code' => $e->errorCode(), 'message' => $e->getMessage()], $e->getStatusCode());
            }
            if (ReportAccess::isIqScale($scaleCode)) {
                return $this->privateNoStoreJson([
                    'ok' => false,
                    'error_code' => $e instanceof ApiProblemException ? $e->errorCode() : 'IQ_PDF_GENERATION_FAILED',
                    'message' => $e instanceof ApiProblemException ? $e->getMessage() : 'PDF is temporarily unavailable. Use TXT or Markdown and retry later.',
                ], $e instanceof ApiProblemException ? $e->getStatusCode() : 503);
            }
            if ($scaleCode !== 'MBTI') {
                throw $e;
            }

            return $this->resultPagePdfFailureResponse($request, $attempt, $userId, $e);
        }
        $pdfBinary = (string) ($generated['binary'] ?? '');
        $variant = (string) ($generated['variant'] ?? $variant);
        $locked = (bool) ($generated['locked'] ?? $locked);

        $responseHeaders = [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => $disposition.'; filename="'.$fileName.'"',
            'Cache-Control' => 'private, no-store',
            'X-Report-Scale' => strtoupper((string) ($attempt->scale_code ?? '')),
            'X-Report-Variant' => $variant,
            'X-Report-Locked' => $locked ? 'true' : 'false',
            'X-Pdf-Surface-Version' => (string) ($pdfMetadata['pdf_surface_version'] ?? ''),
            'X-Report-Form-Code' => (string) ($pdfMetadata['form_code'] ?? ''),
            'X-Report-Form-Label' => (string) ($pdfMetadata['form_label'] ?? ''),
            'X-Report-Filename-Hint' => (string) ($pdfMetadata['filename_hint'] ?? ''),
            'X-Report-Schema-Version' => (string) ($pdfMetadata['report_schema_version'] ?? ''),
            'X-Projection-Version' => (string) ($pdfMetadata['projection_version'] ?? ''),
            'X-Report-Engine-Version' => (string) ($pdfMetadata['report_engine_version'] ?? ''),
            'X-Interpretation-Context-Id' => (string) ($pdfMetadata['interpretation_context_id'] ?? ''),
            'X-Content-Release-Hash' => (string) ($pdfMetadata['content_release_hash'] ?? ''),
            'X-Content-Snapshot-Status' => (string) ($pdfMetadata['content_snapshot_status'] ?? ''),
            'X-Compare-Compatibility-Group' => (string) ($pdfMetadata['compare_compatibility_group'] ?? ''),
            'X-Cross-Form-Comparable' => is_bool($pdfMetadata['cross_form_comparable'] ?? null)
                ? (($pdfMetadata['cross_form_comparable'] ?? false) ? 'true' : 'false')
                : '',
        ];

        if ($displayLocale === 'zh-TW' || ReportAccess::isIqScale($scaleCode)) {
            $responseHeaders['X-Pdf-Artifact-Cache'] = $generated['cached'] ? 'HIT' : 'MISS';
        }

        if ($scaleCode === 'MBTI' && isset($generated['engine'])) {
            $responseHeaders = array_merge($responseHeaders, [
                'X-Report-Pdf-Engine' => $generated['engine'],
                'X-Pdf-Surface' => $generated['surface'],
                'X-Pdf-Surface-Version' => $generated['surface_version'],
                'X-Pdf-Render-Version' => $generated['render_version'],
                'X-Pdf-Print-Asset-Hash' => $generated['print_asset_hash'],
                'X-Pdf-Artifact-Cache' => $generated['cached'] ? 'HIT' : 'MISS',
                'X-Legacy-Mpdf-Fallback' => 'false',
                'X-Gotenberg-Trace' => $generated['trace_id'],
                ...$this->resultPagePdfCorsHeaders($request),
            ]);
        }

        if (strtoupper((string) ($attempt->scale_code ?? '')) === 'ENNEAGRAM') {
            foreach ([
                'X-Report-Schema-Version',
                'X-Projection-Version',
                'X-Report-Engine-Version',
                'X-Interpretation-Context-Id',
                'X-Content-Release-Hash',
                'X-Content-Snapshot-Status',
            ] as $internalHeader) {
                unset($responseHeaders[$internalHeader]);
            }
        }

        return response($pdfBinary, 200, $responseHeaders);
    }

    /**
     * GET /api/v0.3/attempts/{id}/result-page.pdf
     */
    public function resultPagePdf(Request $request, string $id): Response|JsonResponse
    {
        $orgId = $this->currentOrgContext()->orgId();
        $userId = $this->resolveUserId($request);
        $anonId = $this->resolveAnonId($request);
        $result = Result::where('org_id', $orgId)->where('attempt_id', $id)->first();
        if (! $result instanceof Result) {
            return $this->privateNoStoreJson(['ok' => false, 'error_code' => 'RESULT_NOT_FOUND', 'message' => 'result not found.'], 404);
        }
        $responseCodes = $this->resolveResponseScaleCodes($result);
        $scaleCode = $this->resolveNormalizedScaleCode($responseCodes);
        try {
            $attempt = $this->resolveAttemptForReportRead($request, $id, $scaleCode);
        } catch (ApiProblemException $e) {
            if ($scaleCode !== 'MBTI' || $e->getStatusCode() !== 404) {
                throw $e;
            }

            return $this->privateNoStoreJson(['ok' => false, 'error_code' => $e->errorCode(), 'message' => $e->getMessage()], 404);
        }

        if (strtoupper(trim((string) ($attempt->scale_code ?? ''))) !== 'MBTI') {
            abort(400, 'result-page PDF export is only available for MBTI attempts.');
        }

        $emailTokenActor = null;
        if ($scaleCode === 'MBTI') {
            $this->enforceEmailBindingForRead($request, $orgId, $attempt, $scaleCode);
            $emailTokenActor = $this->resultEmailReadAccess()->tokenActorForRequest($request, $orgId, $id);
        }
        $gate = $this->reportGatekeeper->resolve(
            $orgId,
            $id,
            $emailTokenActor['user_id'] ?? ($userId !== null ? (string) $userId : null),
            $emailTokenActor['anon_id'] ?? $anonId,
            $this->currentOrgContext()->role(),
            false,
            false,
            purchaseActor: PurchaseRequestActor::from($request, $attempt),
        );

        if (! ($gate['ok'] ?? false)) {
            $status = (int) ($gate['status'] ?? 0);
            if ($status <= 0) {
                $error = strtoupper((string) data_get($gate, 'error_code', data_get($gate, 'error', 'REPORT_FAILED')));
                $status = match ($error) {
                    'ATTEMPT_REQUIRED', 'SCALE_REQUIRED' => 400,
                    'ATTEMPT_NOT_FOUND', 'RESULT_NOT_FOUND', 'SCALE_NOT_FOUND' => 404,
                    default => 500,
                };
            }

            abort($status, (string) ($gate['message'] ?? 'report generation failed.'));
        }

        $displayLocale = $request->query('display_locale');
        if ($displayLocale !== null
            && ($displayLocale !== 'zh-TW' || ! ReportPdfDocumentService::supportsTraditionalMbtiResultPagePdf($attempt))) {
            return $this->privateNoStoreJson([
                'ok' => false,
                'error_code' => 'PDF_DISPLAY_LOCALE_UNAVAILABLE',
                'message' => 'Requested PDF display locale is unavailable.',
            ], 422);
        }

        $variant = $this->reportPdfDocumentService->normalizeVariant((string) ($gate['variant'] ?? 'free'));
        $locked = (bool) ($gate['locked'] ?? false);
        $date = $attempt->submitted_at?->format('Y-m-d')
            ?? $attempt->created_at?->format('Y-m-d')
            ?? now()->format('Y-m-d');
        $fileName = $displayLocale === 'zh-TW'
            ? sprintf('fermatmind-mbti-result-page-zh-TW-%s.pdf', $date)
            : sprintf('fermatmind-mbti-result-page-%s.pdf', $date);
        $inline = in_array(strtolower(trim((string) $request->query('inline', '0'))), ['1', 'true', 'yes', 'on'], true);
        $disposition = $inline ? 'inline' : 'attachment';

        $request->merge(['attempt_id' => (string) $attempt->id]);
        $this->eventRecorder->recordFromRequest($request, 'result_page_pdf_export_view', $this->resolveUserId($request), [
            'scale_code' => 'MBTI',
            'pack_id' => (string) ($attempt->pack_id ?? ''),
            'dir_version' => (string) ($attempt->dir_version ?? ''),
            'type_code' => (string) ($result->type_code ?? ''),
            'attempt_id' => (string) $attempt->id,
            'locked' => $locked,
            'variant' => $variant,
            'surface' => ReportPdfDocumentService::MBTI_RESULT_PAGE_SNAPSHOT_SURFACE_VERSION,
            'engine' => ReportPdfDocumentService::RESULT_PAGE_EXPORT_ENGINE,
        ]);

        try {
            $generated = $this->reportPdfDocumentService->getOrGenerateMbtiResultPageExport($attempt, $gate, $result, $displayLocale);
        } catch (\Throwable $e) {
            return $this->resultPagePdfFailureResponse($request, $attempt, $userId, $e);
        }

        $pdfBinary = (string) ($generated['binary'] ?? '');
        $variant = (string) ($generated['variant'] ?? $variant);
        $locked = (bool) ($generated['locked'] ?? $locked);

        return response($pdfBinary, 200, [
            'Content-Type' => 'application/pdf',
            ...($displayLocale === null ? [] : ['Content-Language' => $displayLocale]),
            'Content-Disposition' => $disposition.'; filename="'.$fileName.'"',
            'Cache-Control' => 'private, no-store',
            'X-Report-Scale' => 'MBTI',
            'X-Report-Variant' => $variant,
            'X-Report-Locked' => $locked ? 'true' : 'false',
            'X-Report-Filename-Hint' => $fileName,
            'X-Report-Pdf-Engine' => (string) ($generated['engine'] ?? ReportPdfDocumentService::RESULT_PAGE_EXPORT_ENGINE),
            'X-Pdf-Surface' => (string) ($generated['surface'] ?? ReportPdfDocumentService::MBTI_RESULT_PAGE_SNAPSHOT_SURFACE),
            'X-Pdf-Surface-Version' => (string) ($generated['surface_version'] ?? ReportPdfDocumentService::MBTI_RESULT_PAGE_SNAPSHOT_SURFACE_VERSION),
            'X-Pdf-Render-Version' => (string) ($generated['render_version'] ?? ReportPdfDocumentService::MBTI_RESULT_PAGE_SNAPSHOT_RENDER_VERSION),
            'X-Pdf-Print-Asset-Hash' => (string) ($generated['print_asset_hash'] ?? ReportPdfDocumentService::mbtiResultPageSnapshotPrintAssetHash()),
            'X-Pdf-Artifact-Cache' => ((bool) ($generated['cached'] ?? false)) ? 'HIT' : 'MISS',
            'X-Legacy-Mpdf-Fallback' => 'false',
            'X-Gotenberg-Trace' => (string) ($generated['trace_id'] ?? ''),
            ...$this->resultPagePdfCorsHeaders($request),
        ]);
    }

    private function resultPagePdfFailureResponse(Request $request, Attempt $attempt, ?int $userId, \Throwable $e): JsonResponse
    {
        $traceId = $e instanceof ResultPagePdfExportException
            ? $e->traceId()
            : 'mbti-result-page-pdf-error-'.now()->utc()->format('Ymd\THis\Z');
        $errorCode = $e instanceof ResultPagePdfExportException
            ? $e->errorCode()
            : 'RESULT_PAGE_PDF_EXPORT_FAILED';
        $publicMessage = $errorCode === 'PDF_GENERATION_TIMEOUT'
            ? 'PDF generation timed out'
            : 'Result-page PDF export is temporarily unavailable. Please retry shortly.';
        $printBaseHost = parse_url((string) config('gotenberg.result_print_base_url', ''), PHP_URL_HOST);
        Log::error('MBTI_RESULT_PAGE_PDF_EXPORT_FAILED', [
            'attempt_id' => (string) $attempt->id,
            'user_id' => $userId !== null ? (string) $userId : null,
            'surface' => ReportPdfDocumentService::MBTI_RESULT_PAGE_SNAPSHOT_SURFACE_VERSION,
            'engine' => ReportPdfDocumentService::RESULT_PAGE_EXPORT_ENGINE,
            'gotenberg_url_host' => is_string($printBaseHost) ? $printBaseHost : null,
            'trace_id' => $traceId,
            'error_code' => $errorCode,
            'exception_class' => $e::class,
            'message' => SensitiveDiagnosticRedactor::redactString($e->getMessage()),
        ]);

        $requestId = $this->resolvePublicDiagnosticRequestId($request) ?? $traceId;

        return response()->json([
            'ok' => false,
            'code' => $errorCode,
            'error_code' => $errorCode,
            'engine' => ReportPdfDocumentService::RESULT_PAGE_EXPORT_ENGINE,
            'surface' => ReportPdfDocumentService::MBTI_RESULT_PAGE_SNAPSHOT_SURFACE_VERSION,
            'trace' => $traceId,
            'message' => $publicMessage,
            'request_id' => $requestId,
            'trace_id' => $traceId,
        ], 503)->withHeaders($this->resultPagePdfFailureHeaders($request, $traceId, $errorCode));
    }

    /**
     * @return array<string, string>
     */
    private function resultPagePdfFailureHeaders(Request $request, string $traceId, string $errorCode): array
    {
        $headers = [
            'Cache-Control' => 'private, no-store',
            'X-Report-Scale' => 'MBTI',
            'X-Report-Pdf-Engine' => ReportPdfDocumentService::RESULT_PAGE_EXPORT_ENGINE,
            'X-Pdf-Surface' => ReportPdfDocumentService::MBTI_RESULT_PAGE_SNAPSHOT_SURFACE,
            'X-Pdf-Surface-Version' => ReportPdfDocumentService::MBTI_RESULT_PAGE_SNAPSHOT_SURFACE_VERSION,
            'X-Pdf-Render-Version' => ReportPdfDocumentService::MBTI_RESULT_PAGE_SNAPSHOT_RENDER_VERSION,
            'X-Pdf-Print-Asset-Hash' => ReportPdfDocumentService::mbtiResultPageSnapshotPrintAssetHash(),
            'X-Gotenberg-Trace' => $traceId,
            'X-Legacy-Mpdf-Fallback' => 'false',
            'X-Pdf-Error-Stage' => match ($errorCode) {
                'REPORT_NOT_READY', 'PDF_CONTENT_UNAVAILABLE' => 'report_content',
                default => 'gotenberg.convert_url',
            },
            'Vary' => 'Origin',
        ];

        return [
            ...$headers,
            ...$this->resultPagePdfCorsHeaders($request),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function resultPagePdfCorsHeaders(Request $request): array
    {
        $headers = [
            'Access-Control-Expose-Headers' => implode(', ', [
                'Content-Disposition',
                'X-Report-Pdf-Engine',
                'X-Pdf-Surface',
                'X-Pdf-Surface-Version',
                'X-Pdf-Render-Version',
                'X-Pdf-Print-Asset-Hash',
                'X-Legacy-Mpdf-Fallback',
                'X-Gotenberg-Trace',
                'X-Pdf-Error-Stage',
                'X-Request-Id',
            ]),
        ];

        $origin = trim((string) $request->headers->get('Origin', ''));
        if (in_array($origin, ['https://fermatmind.com', 'https://www.fermatmind.com'], true)) {
            $headers['Access-Control-Allow-Origin'] = $origin;
        }

        return $headers;
    }

    private function resolvePublicDiagnosticRequestId(Request $request): ?string
    {
        $requestId = trim((string) ($request->attributes->get('request_id') ?? ''));
        if ($requestId !== '') {
            return $requestId;
        }

        foreach (['X-Request-Id', 'X-Request-ID'] as $header) {
            $requestId = trim((string) $request->headers->get($header, ''));
            if ($requestId !== '') {
                return $requestId;
            }
        }

        return null;
    }

    /**
     * GET /api/v0.3/attempts/{id}/enneagram/observation
     */
    public function enneagramObservation(Request $request, string $id): JsonResponse
    {
        [$attempt, $result] = $this->resolveEnneagramObservationSubject($request, $id);

        return response()->json([
            'ok' => true,
            ...$this->enneagramObservationStateService->view($attempt, $result),
        ]);
    }

    /**
     * POST /api/v0.3/attempts/{id}/enneagram/observation/assign
     */
    public function assignEnneagramObservation(Request $request, string $id): JsonResponse
    {
        [$attempt, $result] = $this->resolveEnneagramObservationSubject($request, $id);
        $payload = $request->validate([
            'selected_action_id' => ['sometimes', 'string', 'regex:/^type-[1-9]-action-0[1-5]$/'],
        ]);
        $contract = $this->enneagramObservationStateService->assign($attempt, $result, isset($payload['selected_action_id']) ? (string) $payload['selected_action_id'] : null);
        $request->merge(['attempt_id' => (string) $attempt->id]);
        $this->eventRecorder->recordFromRequest($request, 'enneagram_observation_assigned', $this->resolveUserId($request), $this->resolveEnneagramAnalyticsEventMeta(
            $attempt,
            $result,
            null,
            [
                'observation_status' => data_get($contract, 'observation_state_v1.status'),
                'suggested_next_action' => data_get($contract, 'observation_state_v1.suggested_next_action'),
            ],
        ));

        return response()->json([
            'ok' => true,
            ...$contract,
        ]);
    }

    /**
     * POST /api/v0.3/attempts/{id}/enneagram/observation/day3
     */
    public function submitEnneagramObservationDay3(Request $request, string $id): JsonResponse
    {
        [$attempt, $result] = $this->resolveEnneagramObservationSubject($request, $id);
        $payload = $request->validate([
            'more_like' => ['required', 'string', 'in:top1,top2,unclear,other'],
            'evidence_sentence' => ['required', 'string', 'max:280'],
            'confidence_self_rating' => ['required', 'integer', 'between:1,5'],
            'scene_type' => ['required', 'string', 'in:work,relationship,pressure,alone,other'],
        ]);
        $contract = $this->enneagramObservationStateService->submitDay3($attempt, $result, $payload);
        $request->merge(['attempt_id' => (string) $attempt->id]);
        $this->eventRecorder->recordFromRequest($request, 'enneagram_day3_feedback_submitted', $this->resolveUserId($request), $this->resolveEnneagramAnalyticsEventMeta(
            $attempt,
            $result,
            null,
            [
                'observation_status' => data_get($contract, 'observation_state_v1.status'),
                'suggested_next_action' => data_get($contract, 'observation_state_v1.suggested_next_action'),
            ],
        ));

        return response()->json([
            'ok' => true,
            ...$contract,
        ]);
    }

    /**
     * POST /api/v0.3/attempts/{id}/enneagram/observation/day7
     */
    public function submitEnneagramObservationDay7(Request $request, string $id): JsonResponse
    {
        [$attempt, $result] = $this->resolveEnneagramObservationSubject($request, $id);
        $payload = $request->validate([
            'final_resonance' => ['required', 'string', 'in:top1,top2,top3,other,still_uncertain'],
            'user_confirmed_type' => ['nullable', 'string', 'regex:/^(?:[1-9]|T[1-9])$/i'],
            'wants_fc144' => ['sometimes', 'boolean'],
            'wants_retake_same_form' => ['sometimes', 'boolean'],
            'user_disagreed_reason' => ['nullable', 'string', 'max:255'],
        ]);
        $contract = $this->enneagramObservationStateService->submitDay7($attempt, $result, $payload);
        $request->merge(['attempt_id' => (string) $attempt->id]);
        $eventMeta = $this->resolveEnneagramAnalyticsEventMeta(
            $attempt,
            $result,
            null,
            [
                'observation_status' => data_get($contract, 'observation_state_v1.status'),
                'suggested_next_action' => data_get($contract, 'observation_state_v1.suggested_next_action'),
            ],
        );
        $this->eventRecorder->recordFromRequest($request, 'enneagram_day7_feedback_submitted', $this->resolveUserId($request), $eventMeta);
        $this->eventRecorder->recordFromRequest($request, 'enneagram_resonance_feedback_submitted', $this->resolveUserId($request), $eventMeta);
        if (trim((string) data_get($contract, 'observation_state_v1.user_confirmed_type', '')) !== '') {
            $this->eventRecorder->recordFromRequest($request, 'enneagram_user_confirmed_type', $this->resolveUserId($request), $eventMeta);
        }

        return response()->json([
            'ok' => true,
            ...$contract,
        ]);
    }

    /**
     * GET /api/v0.3/attempts/{id}/eq/journey
     */
    public function eqJourney(Request $request, string $id): JsonResponse
    {
        [$attempt, $result] = $this->resolveEqJourneySubject($request, $id);

        return response()->json([
            'ok' => true,
            ...$this->eqJourneyStateService->view($attempt, $result),
        ]);
    }

    /**
     * POST /api/v0.3/attempts/{id}/eq/journey
     */
    public function submitEqJourney(Request $request, string $id): JsonResponse
    {
        [$attempt, $result] = $this->resolveEqJourneySubject($request, $id);
        $payload = $request->validate([
            'consent_to_store' => ['sometimes', 'boolean'],
            'read_depth' => ['nullable', 'string', 'in:hero,evidence,matrix,mechanism,reality,career,action,boundary,complete'],
            'result_resonance' => ['nullable', 'string', 'in:strong,partial,low,uncertain'],
            'action_completion' => ['nullable', 'string', 'in:not_started,intended,started,completed,skipped'],
            'retest_intent' => ['nullable', 'string', 'in:none,later,soon,after_practice'],
            'source_surface' => ['nullable', 'string', 'in:result_page,share_page,email_revisit'],
            'primary_action_id' => ['nullable', 'string', 'regex:/^[a-zA-Z0-9][a-zA-Z0-9_.:-]{0,95}$/'],
            'selected_scene_ids' => ['nullable', 'array', 'max:6'],
            'selected_scene_ids.*' => ['string', 'regex:/^[a-zA-Z0-9][a-zA-Z0-9_.:-]{0,95}$/'],
        ]);

        $contract = $this->eqJourneyStateService->submit($attempt, $result, $payload);
        $consentToStore = (bool) data_get($contract, 'eq_journey_state_v1.consent.consent_to_store', false);
        $persisted = (bool) data_get($contract, 'eq_journey_state_v1.persisted', false);
        if ($consentToStore && $persisted) {
            $request->merge(['attempt_id' => (string) $attempt->id]);
            $this->eventRecorder->recordFromRequest($request, 'eq_journey_feedback_submitted', $this->resolveUserId($request), [
                'scale_code' => 'EQ_60',
                'eq_report_mode' => data_get($contract, 'eq_journey_state_v1.eq_report_mode'),
                'status' => data_get($contract, 'eq_journey_state_v1.status'),
                'persisted' => $persisted,
                'consent_to_store' => $consentToStore,
                'read_depth' => data_get($contract, 'eq_journey_state_v1.signals.read_depth'),
                'result_resonance' => data_get($contract, 'eq_journey_state_v1.signals.result_resonance'),
                'action_completion' => data_get($contract, 'eq_journey_state_v1.signals.action_completion'),
                'retest_intent' => data_get($contract, 'eq_journey_state_v1.signals.retest_intent'),
                'low_confidence_caution' => data_get($contract, 'eq_journey_state_v1.interpretation_guard.low_confidence_caution'),
                'affects_scores' => false,
                'profile_memory_write' => false,
            ]);
        }

        return response()->json([
            'ok' => true,
            ...$contract,
        ]);
    }

    /**
     * @return array<string,mixed>|null
     */
    private function resolveMbtiFormSummary(Request $request, ?Attempt $attempt, ?Result $result = null): ?array
    {
        return $this->mbtiPublicFormSummaryBuilder->summarizeForAttempt(
            $attempt,
            $result,
            $this->resolvePublicReadLocale($request, $attempt?->locale)
        );
    }

    /**
     * @return array<string,mixed>|null
     */
    private function resolveBigFiveFormSummary(Request $request, ?Attempt $attempt, ?Result $result = null): ?array
    {
        return $this->bigFivePublicFormSummaryBuilder->summarizeForAttempt(
            $attempt,
            $result,
            $this->resolvePublicReadLocale($request, $attempt?->locale)
        );
    }

    /**
     * @return array<string,mixed>|null
     */
    private function resolveEnneagramFormSummary(Request $request, ?Attempt $attempt, ?Result $result = null): ?array
    {
        return $this->enneagramPublicFormSummaryBuilder->summarizeForAttempt(
            $attempt,
            $result,
            $this->resolvePublicReadLocale($request, $attempt?->locale)
        );
    }

    /**
     * @param  array<string,mixed>|null  $summary
     * @return array<string,string>
     */
    private function mbtiFormEventMeta(?array $summary): array
    {
        $formCode = trim((string) ($summary['form_code'] ?? ''));

        return $formCode !== '' ? ['form_code' => $formCode] : [];
    }

    /**
     * @param  array<string,mixed>|null  $summary
     * @return array<string,string>
     */
    private function big5FormEventMeta(?array $summary): array
    {
        $formCode = trim((string) ($summary['form_code'] ?? ''));

        return $formCode !== '' ? ['form_code' => $formCode] : [];
    }

    /**
     * @param  array<string,mixed>|null  $summary
     * @return array<string,string>
     */
    private function enneagramFormEventMeta(?array $summary): array
    {
        $formCode = trim((string) ($summary['form_code'] ?? ''));

        return $formCode !== '' ? ['form_code' => $formCode] : [];
    }

    /**
     * @param  array<string,mixed>|null  $projection
     * @param  array<string,mixed>  $overrides
     * @return array<string,mixed>
     */
    private function resolveEnneagramAnalyticsEventMeta(?Attempt $attempt, ?Result $result, ?array $projection = null, array $overrides = []): array
    {
        $resolvedProjection = is_array($projection) && $projection !== []
            ? $projection
            : $this->enneagramPublicProjectionService->buildV2FromResult(
                $result,
                (string) ($attempt?->locale ?? config('content_packs.default_locale', 'zh-CN'))
            );

        $meta = [
            'scale_code' => 'ENNEAGRAM',
            'form_code' => $this->nullableScalar(data_get($resolvedProjection, 'form.form_code') ?? $attempt?->form_code),
            'form_kind' => $this->nullableScalar(data_get($resolvedProjection, 'form.form_kind')),
            'score_space_version' => $this->nullableScalar(data_get($resolvedProjection, 'form.score_space_version')),
            'interpretation_scope' => $this->nullableScalar(data_get($resolvedProjection, 'classification.interpretation_scope')),
            'confidence_level' => $this->nullableScalar(data_get($resolvedProjection, 'classification.confidence_level')),
            'close_call_pair' => is_array(data_get($resolvedProjection, 'dynamics.close_call_pair'))
                ? data_get($resolvedProjection, 'dynamics.close_call_pair')
                : null,
            'primary_candidate' => $this->nullableScalar(data_get($resolvedProjection, 'scores.primary_candidate')),
            'second_candidate' => $this->nullableScalar(data_get($resolvedProjection, 'scores.second_candidate')),
            'third_candidate' => $this->nullableScalar(data_get($resolvedProjection, 'scores.third_candidate')),
            'compare_compatibility_group' => $this->nullableScalar(data_get($resolvedProjection, 'methodology.compare_compatibility_group')),
            'cross_form_comparable' => data_get($resolvedProjection, 'methodology.cross_form_comparable'),
            'interpretation_context_id' => $this->nullableScalar(data_get($resolvedProjection, 'content_binding.interpretation_context_id')),
            'content_release_hash' => $this->nullableScalar(data_get($resolvedProjection, 'content_binding.content_release_hash')),
            'registry_release_hash' => $this->nullableScalar(
                data_get($resolvedProjection, 'registry.registry_release_hash')
                ?? data_get($resolvedProjection, 'content_binding.registry_release_hash')
                ?? data_get(app(EnneagramPackLoader::class)->loadRegistryPack(), 'release_hash')
            ),
            'projection_version' => $this->nullableScalar(data_get($resolvedProjection, 'algorithmic_meta.projection_version')),
            'report_schema_version' => $this->nullableScalar(data_get($resolvedProjection, 'algorithmic_meta.report_schema_version')),
            'close_call_rule_version' => $this->nullableScalar(data_get($resolvedProjection, 'algorithmic_meta.close_call_rule_version')),
            'confidence_policy_version' => $this->nullableScalar(data_get($resolvedProjection, 'algorithmic_meta.confidence_policy_version')),
            'quality_policy_version' => $this->nullableScalar(data_get($resolvedProjection, 'algorithmic_meta.quality_policy_version')),
            'observation_status' => null,
            'suggested_next_action' => null,
        ];

        foreach ($overrides as $key => $value) {
            $meta[$key] = $value;
        }

        return $meta;
    }

    private function nullableScalar(mixed $value): string|int|float|bool|null
    {
        if (is_bool($value) || is_int($value) || is_float($value)) {
            return $value;
        }

        if (! is_scalar($value)) {
            return null;
        }

        $normalized = trim((string) $value);

        return $normalized !== '' ? $normalized : null;
    }

    /**
     * @param  array<string,mixed>|null  $summary
     * @return array<string,string>
     */
    private function riasecFormEventMeta(?array $summary): array
    {
        $formCode = trim((string) ($summary['form_code'] ?? ''));

        return $formCode !== '' ? ['form_code' => $formCode] : [];
    }

    private function resolvePublicReadLocale(Request $request, ?string $fallback = null): ?string
    {
        foreach ([
            $request->query('locale'),
            $request->header('X-Fap-Locale', ''),
            $request->header('X-Locale', ''),
            $request->getLocale(),
            $fallback,
            config('content_packs.default_locale', 'zh-CN'),
        ] as $candidate) {
            $normalized = trim((string) $candidate);
            if ($normalized !== '') {
                return $normalized;
            }
        }

        return null;
    }
}
