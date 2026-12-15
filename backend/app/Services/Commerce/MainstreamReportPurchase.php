<?php

declare(strict_types=1);

namespace App\Services\Commerce;

use App\DTO\Commerce\PurchaseActor;
use App\Http\Requests\PurchaseRequestActor;
use App\Models\Attempt;
use App\Models\Order;
use App\Models\Result;
use App\Services\Analytics\ResultVisibilityObservation;
use App\Services\Assessment\DiscLikertScorer;
use App\Services\Assessment\DiscReport;
use App\Services\Assessment\Jung\CognitiveProfile;
use App\Services\Eq\Eq60ResultPageProjection;
use App\Services\Iq\Iq52ShadowScore;
use App\Services\Iq\IqBetaReferenceScore;
use App\Services\Report\Pdf\CompleteAssessmentPdf;
use App\Services\Report\Pdf\ReportPdfDocumentService;
use App\Support\Mbti\MbtiReportAccessPolicy;
use Illuminate\Http\Request;

/** Web-only, per-attempt purchases; old attempts keep their original access policy. */
final class MainstreamReportPurchase
{
    public const COUNTS = [
        'MBTI' => [93, 144], 'BIG5_OCEAN' => [90, 120], 'ENNEAGRAM' => [105, 144],
        'IQ_RAVEN' => [30, 40, 52], 'IQ_INTELLIGENCE_QUOTIENT' => [30, 40, 52], 'EQ_60' => [60],
        'JUNG_ARCHETYPES' => [48], 'JUNG_COGNITIVE_FUNCTIONS' => [64], 'DISC_BEHAVIOR' => [24, 60],
    ];

    public static function supports(string $scale): bool
    {
        return isset(self::COUNTS[$scale]);
    }

    public static function supportsForm(string $scale, ?string $form, int $count): bool
    {
        if ($scale === 'DISC_BEHAVIOR') {
            return ($count === 24 && ($form === null || $form === DiscReport::LEGACY_FORM))
                || ($count === 60 && $form === DiscLikertScorer::FORM);
        }

        return in_array($count, self::COUNTS[$scale] ?? [], true);
    }

    public static function skuMap(): array
    {
        $map = [];
        foreach (array_keys(self::COUNTS) as $scale) {
            $map[$scale] = ['CNY' => $scale.'_WEB_REPORT_CNY_299', 'USD' => $scale.'_WEB_REPORT_USD_299'];
        }

        return $map;
    }

    public static function skus(): array
    {
        return array_merge(...array_values(array_map('array_values', self::skuMap())));
    }

    public function managed(?Attempt $attempt): bool
    {
        if ($attempt?->scale_code === 'DISC_BEHAVIOR' && (int) $attempt->org_id === 0
            && data_get($attempt->answers_summary_json, 'meta.web_report_commerce') === 'v1') {
            $form = data_get($attempt->answers_summary_json, 'meta.form_code');
            $count = (int) $attempt->question_count;
            // Corrupt purchases must never fall through to an unmanaged reader.
            abort_unless(($form === null || is_string($form)) && self::supportsForm('DISC_BEHAVIOR', $form, $count)
                && ($count === 60 ? $attempt->scale_version === DiscLikertScorer::VERSION
                    : in_array($attempt->scale_version, ['1.0.0', 'v0.3'], true)), 503, 'Invalid DISC purchase identity.');

            return true;
        }

        // MBTI follows its native free-full policy, including attempts enrolled
        // before this exception. Ownership remains enforced by native readers.
        return $attempt !== null
            && ! MbtiReportAccessPolicy::grantsFreeFull((string) $attempt->scale_code)
            && (int) $attempt->org_id === 0
            && self::supportsForm((string) $attempt->scale_code, null, (int) $attempt->question_count)
            && data_get($attempt->answers_summary_json, 'meta.web_report_commerce') === 'v1';
    }

    public function matchesGuest(?string $actual, Attempt $attempt): bool
    {
        $expected = data_get($attempt->answers_summary_json, 'meta.web_report_guest_owner');

        return is_string($expected) && $expected !== '' && $actual !== null && hash_equals($expected, $actual);
    }

    public function owner(Request $request, Attempt $attempt): string
    {
        abort_unless((int) $request->attributes->get('fm_org_id', 0) === 0, 404);
        if (($reader = PurchaseRequestActor::trustedReadOwner($request, $attempt)) !== null) {
            return $reader;
        }

        return $this->ownerForActor(PurchaseRequestActor::from($request), $attempt);
    }

    public function ownerForActor(PurchaseActor $actor, Attempt $attempt): string
    {
        abort_unless($actor->orgId === 0, 404);
        $user = $actor->userId;
        $anon = $actor->anonId;
        if ($user !== null && (string) $user === (string) $attempt->user_id) {
            return (string) $user;
        }
        abort_unless($attempt->user_id === null && is_string($anon) && $anon !== ''
            && hash_equals((string) $attempt->anon_id, $anon) && $this->matchesGuest($actor->guestAnonId, $attempt), 404);

        return 'guest:'.$anon;
    }

    public function ownerForReport(PurchaseActor $actor, Attempt $attempt): string
    {
        abort_unless($actor->orgId === 0, 404);
        if ($actor->trustedReadOwner !== null && $actor->trustedReadAttemptId === (string) $attempt->id) {
            $owner = $attempt->user_id !== null ? (string) $attempt->user_id : 'guest:'.$attempt->anon_id;
            if (hash_equals($owner, $actor->trustedReadOwner)) {
                return $owner;
            }
        }

        return $this->ownerForActor($actor, $attempt);
    }

    public function eligible(Attempt $attempt): bool
    {
        if (! $this->managed($attempt) || $attempt->submitted_at === null) {
            return false;
        }
        $result = $this->result($attempt);
        $status = $result ? data_get($result->result_json, 'status', data_get($result->result_json, 'breakdown_json.score_result.status', '')) : '';
        if (! $result || $result->is_valid === false || in_array(strtolower((string) $status), ['blocked_unscored', 'invalid', 'incomplete'], true)) {
            return false;
        }

        return ! in_array(strtolower((string) data_get($result->result_json, 'quality.level', '')), ['invalid', 'd'], true);
    }

    public function result(Attempt $attempt): ?Result
    {
        return Result::withoutGlobalScopes()->where('org_id', 0)->where('attempt_id', $attempt->id)
            ->where('scale_code', $attempt->scale_code)->first();
    }

    public function purchase(Request $request, Attempt $attempt): array
    {
        return $this->purchaseForOwner($attempt, $this->owner($request, $attempt), PurchaseRequestActor::from($request)->userId);
    }

    public function purchaseForActor(PurchaseActor $actor, Attempt $attempt): array
    {
        return $this->purchaseForOwner($attempt, $this->ownerForActor($actor, $attempt), $actor->userId);
    }

    private function purchaseForOwner(Attempt $attempt, string $owner, ?string $authenticatedUser): array
    {
        $commerce = app(CareerAssessmentPurchase::class);
        $eligible = $this->eligible($attempt);
        $complimentary = $eligible && $commerce->hasComplimentaryReportAccess($attempt, $owner, $authenticatedUser);
        $unlocked = $complimentary || $commerce->hasAccess((string) $attempt->id, $owner);
        $order = $commerce->latestOrder((string) $attempt->id);
        $state = $order ? Order::normalizePaymentState($order->payment_state, $order->status) : null;

        return ['attempt_id' => $attempt->id, 'unlocked' => $unlocked, 'order_no' => $order->order_no ?? null,
            ...($complimentary ? ['complimentary' => true] : []),
            'payment_state' => $state, 'offers' => ! $unlocked && (! $order || $state === 'canceled') && $eligible
                ? $commerce->offers((string) $attempt->region, (string) $attempt->scale_code) : []];
    }

    public function overview(Request $request, Attempt $attempt, ?array $purchase = null): array
    {
        return $this->overviewForPurchase($attempt, $purchase ?? $this->purchase($request, $attempt));
    }

    public function overviewForPurchase(Attempt $attempt, array $purchase): array
    {
        $result = $this->result($attempt);
        $scores = $result?->scores_pct;
        $scores = is_array($scores) ? array_filter($scores, static fn ($value) => is_numeric($value)) : [];
        $source = (array) ($result?->result_json ?? []);
        $score = data_get($source, 'breakdown_json.score_result', data_get($source, 'axis_scores_json.score_result', $source));
        $score = is_array($score) ? $score : [];
        if (str_starts_with((string) $attempt->scale_code, 'IQ_')) {
            $scores = [];
        }
        // Only numeric score values and diagnostic state belong in the unpaid response.
        $summary = [];
        foreach (['raw_score', 'correct', 'total', 'percent_correct', 'duration_ms'] as $key) {
            $value = $score[$key] ?? $source[$key] ?? data_get($source, 'summary.'.$key);
            if (is_numeric($value)) {
                $summary[$key] = $value;
            }
        }
        if (str_starts_with((string) $attempt->scale_code, 'IQ_')) {
            $correct = $score['correct_count'] ?? null;
            $total = $score['expected_item_count'] ?? $attempt->question_count;
            if (is_numeric($correct) && is_numeric($total) && $total > 0) {
                $summary['correct'] = (int) $correct;
                $summary['total'] = (int) $total;
                $summary['percent_correct'] = round($correct / $total * 100, 1);
                if ($summary['total'] === 52 && array_key_exists('irt_reference', $score)) {
                    $irt = is_array($score['irt_reference']) ? $score['irt_reference'] : [];
                    $status = $irt['status'] ?? 'unavailable';
                    $label = $irt['display_score'] ?? null;
                    $summary['irt_reference'] = [
                        'model_version' => $irt['model_version'] ?? null,
                        'status' => $status,
                        'display_score' => $result?->is_valid !== false
                            && $attempt->question_count === 52
                            && ($irt['model_version'] ?? null) === Iq52ShadowScore::VERSION
                            && in_array($status, ['valid', 'caution'], true)
                            && is_string($label)
                            && preg_match('/^(<70|145\+|[0-9]{2,3})$/D', $label) === 1
                                ? $label
                                : null,
                    ];
                } elseif ($result?->is_valid !== false) {
                    $reference = app(IqBetaReferenceScore::class)->fromScore($score);
                    if ($reference !== null && $reference['raw_score'] === $summary['correct']
                        && $attempt->question_count === $summary['total']) {
                        $summary['model_reference_score'] = $reference['display_score'];
                    }
                }
            }
        }
        if (is_numeric($attempt->duration_ms)) {
            $summary['duration_ms'] = (int) $attempt->duration_ms;
        }
        $quality = data_get($source, 'quality.level', data_get($score, 'quality.level'));
        $type = $result?->type_code;
        $receipt = $attempt->scale_code !== 'MBTI' && $result && $purchase['offers'] !== []
            ? app(ResultVisibilityObservation::class)->issue($attempt, $result, purchaseEligible: true)
            : null;

        $overview = ['ok' => true, 'attempt_id' => $attempt->id, 'scale_code' => $attempt->scale_code,
            'meta' => ['scale_code' => $attempt->scale_code, 'form_code' => data_get($attempt->answers_summary_json, 'meta.form_code')],
            'result' => ['scale_code' => $attempt->scale_code, 'type_code' => $type, 'scores_pct' => $scores, 'summary' => $summary,
                'quality' => is_string($quality) ? ['level' => $quality] : null],
            'report_purchase' => $purchase,
            ...($receipt === null ? [] : ['result_visibility_receipt' => $receipt]),
            'locked' => true, 'access_level' => 'free', 'variant' => 'free',
            'free_full_report_mode' => false, 'paywall_suppressed' => false];
        if ($attempt->scale_code === 'JUNG_COGNITIVE_FUNCTIONS' && is_array(data_get($source, 'axis_scores_json.jung.scores'))) {
            $overview['result']['cognitive_summary'] = CognitiveProfile::summary((array) data_get($source, 'axis_scores_json.jung', []));
        }
        if ($attempt->scale_code === 'DISC_BEHAVIOR' && (int) $attempt->question_count === 60) {
            abort_unless($result instanceof Result, 503, 'Report is unavailable.');
            $overview['result']['disc'] = app(DiscReport::class)->likertPayload($attempt, $result);
        }
        if ($attempt->scale_code === 'EQ_60') {
            $eqScore = is_array($source['normed_json'] ?? null) ? $source['normed_json'] : $score;
            $teaser = app(Eq60ResultPageProjection::class)->unlock($eqScore);
            if ($teaser !== null) {
                $overview['eq60_unlock_v1'] = $teaser;
            }
        }

        return $overview;
    }

    public function access(Request $request, Attempt $attempt, array $purchase): array
    {
        $paid = $purchase['unlocked'];
        $complete = $this->result($attempt) !== null;

        return ['ok' => true, 'attempt_id' => $attempt->id, 'scale_code' => $attempt->scale_code,
            'access_state' => $complete ? ($paid ? 'ready' : 'locked') : 'pending',
            'report_state' => $complete ? 'ready' : 'pending', 'pdf_state' => $paid ? 'ready' : 'missing',
            'complete_pdf' => $complete && $paid && CompleteAssessmentPdf::supports((string) $attempt->scale_code),
            ...(ReportPdfDocumentService::supportsTraditionalReportPdf($attempt) ? ['pdf_display_locales' => ['zh-TW']] : []),
            'projection_version' => 1, 'reason_code' => ($purchase['complimentary'] ?? false) ? 'complimentary_account' : ($paid ? 'payment_verified' : 'payment_required'),
            'actions' => ['page_href' => '/result/'.$attempt->id, 'pdf_href' => $paid ? '/api/v0.3/attempts/'.$attempt->id.'/report.pdf' : null, 'wait_href' => $complete ? null : '/result/'.$attempt->id, 'history_href' => null, 'lookup_href' => '/orders/lookup'],
            'report_purchase' => $purchase,
            'payload' => ['locked' => ! $paid, 'paywall_suppressed' => false, 'free_full_report_mode' => false]];
    }
}
