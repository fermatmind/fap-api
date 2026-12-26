<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\V0_3;

use App\Http\Requests\PurchaseRequestActor;
use App\Models\Attempt;
use App\Models\Result;
use App\Services\Assessment\DiscLikertScorer;
use App\Services\Assessment\DiscReport;
use App\Services\Assessment\LocalizedForm;
use App\Services\Commerce\ComplimentaryReportAccess;
use App\Services\Commerce\MainstreamReportPurchase;
use App\Services\Report\TaiwanResultCopy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class DiscAssessmentController
{
    public function store(Request $request, DiscReport $reports, MainstreamReportPurchase $commerce): JsonResponse
    {
        $v2 = $request->input('form_code') === DiscLikertScorer::FORM;
        $form = $v2 ? DiscLikertScorer::FORM : DiscReport::LEGACY_FORM;
        $version = $v2 ? DiscLikertScorer::VERSION : '1.0.0';
        $draft = $v2 && $request->input('draft_only') === true;
        $data = $request->validate([
            'form_code' => 'sometimes|required|string|in:'.$form,
            'form_version' => ($v2 ? '' : 'sometimes|').'required|string|in:'.$version,
            'answers' => $draft ? 'prohibited' : 'required|array|size:'.($v2 ? 60 : 24),
            'active_ms' => 'sometimes|integer|min:0|max:2147483647',
            'locale' => 'required|in:zh-CN,zh-TW,en'.($v2 ? ','.implode(',', LocalizedForm::LOCALES) : ''),
            'release' => 'sometimes|required|string|max:96',
            'client_ref' => 'required|uuid',
        ]);
        $localized = in_array($data['locale'], LocalizedForm::LOCALES, true);
        abort_if(! $localized && isset($data['release']), 409);
        $actor = PurchaseRequestActor::from($request);
        abort_unless($actor->orgId === 0 && ($localized || config('payments.career94.enabled')
            || app(ComplimentaryReportAccess::class)->allowsAccount($actor->orgId, $actor->userId)), 404);
        $user = $request->attributes->get('fm_user_id');
        $anon = $request->attributes->get('fm_anon_id');
        $private = PurchaseRequestActor::guestAnonId($request);
        abort_unless($user !== null || (is_string($anon) && $anon !== '' && $private !== null), 422, 'A private browser credential is required.');
        $digest = hash('sha256', 'disc|'.($user ?? $anon).'|'.($user !== null ? 'account' : $private).'|'.$data['client_ref']);
        if ($draft) {
            $binding = LocalizedForm::draft('DISC_BEHAVIOR', $digest, $data['locale'], $form, $data['release'] ?? null, true);

            return response()->json(['ok' => true, 'release' => $binding['id'], 'draft_only' => true], 200, ['Cache-Control' => 'private, no-store']);
        }
        $score = $v2
            ? app(DiscLikertScorer::class)->score($data['answers'], isset($data['active_ms']) ? (int) $data['active_ms'] : null)
            : $reports->score($data['answers']);
        ksort($data['answers']);
        // Elapsed time is advisory and may change on a network retry.
        $fingerprint = hash('sha256', json_encode([$form, $version, $data['locale'], $data['answers'], ...($localized ? [$data['release'] ?? null] : [])], JSON_THROW_ON_ERROR));
        // The native attempts table has no unique client_ref column. Serialize just
        // this actor/ref to make retries idempotent without a schema mutation.
        $attempt = Cache::lock('disc:submit:'.$digest, 15)->block(5, function () use ($data, $digest, $score, $user, $anon, $private, $fingerprint, $form, $version, $v2) {
            return DB::transaction(function () use ($data, $digest, $score, $user, $anon, $private, $fingerprint, $form, $version, $v2) {
                $existing = Attempt::withoutGlobalScopes()->where('org_id', 0)->where('scale_code', 'DISC_BEHAVIOR')->where('answers_digest', $digest)->first();
                if ($existing) {
                    $previous = data_get($existing->answers_summary_json, 'meta.disc_submission');
                    abort_unless(($previous === null && ! $v2 && (int) $existing->question_count === 24)
                        || $previous === $fingerprint, 409, 'Submission reference already used.');

                    return $existing;
                }
                $pin = LocalizedForm::draft('DISC_BEHAVIOR', $digest, $data['locale'], $form, $data['release'] ?? null, false);
                $attempt = Attempt::withoutGlobalScopes()->create(['id' => (string) Str::uuid(), 'org_id' => 0, 'anon_id' => $anon ?? 'user:'.$user, 'user_id' => $user,
                    'scale_code' => 'DISC_BEHAVIOR', 'scale_version' => $version, 'region' => 'CN_MAINLAND', 'locale' => $data['locale'],
                    'question_count' => count($data['answers']), 'client_platform' => 'web', 'started_at' => now(), 'submitted_at' => now(), 'answers_digest' => $digest,
                    'answers_summary_json' => ['meta' => ['result_copy_version' => TaiwanResultCopy::VERSION, 'form_code' => $form, 'disc_submission' => $fingerprint, ...($pin === null ? ['web_report_commerce' => 'v1'] : ['localized_form' => $pin]), 'web_report_guest_owner' => $private]],
                ]);
                Result::withoutGlobalScopes()->create(['id' => (string) Str::uuid(), 'attempt_id' => $attempt->id, 'org_id' => 0, 'scale_code' => 'DISC_BEHAVIOR',
                    'scale_version' => $version, 'type_code' => $score['profile_id'], 'scores_json' => $score['raw_sums'] ?? [], 'scores_pct' => $score['scores_100'] ?? $score['counts'],
                    'result_json' => $score + ['form_code' => $form], 'is_valid' => true, 'computed_at' => now()]);

                return $attempt;
            });
        });

        if ($localized) {
            return response()->json(LocalizedForm::freeResult($request, $attempt),
                200, ['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow']);
        }

        return response()->json($commerce->overview($request, $attempt), 200, ['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow']);
    }
}
