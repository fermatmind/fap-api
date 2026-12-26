<?php

declare(strict_types=1);

namespace App\Services\Assessment;

use App\Exceptions\Api\ApiProblemException;
use App\Models\Attempt;
use App\Services\Assessment\Scorers\CareerAssessmentScorer;
use App\Services\Attempts\AttemptReleaseService;
use App\Services\Commerce\MainstreamReportPurchase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/** DISC and Career94 submit completed forms directly, outside the scale start API. */
final class LocalizedForm
{
    public const LOCALES = ['es', 'pt', 'fr', 'de', 'ja', 'ko', 'it', 'nl', 'pl', 'tr', 'id', 'ar', 'fa', 'ur', 'hi', 'bn', 'mr', 'ta', 'ru', 'vi', 'th', 'tl'];

    // Direct-submit forms have no attempt row until completion. Keep only the
    // server-validated binding, never answers or a caller-supplied saved pin.
    public static function draft(string $scale, string $ownerRef, string $locale, string $form, mixed $revision, bool $start): ?array
    {
        if (! in_array($locale, self::LOCALES, true)) {
            abort_if($start, 409);

            return self::pin($scale, $locale, $form, $revision);
        }
        $key = 'assessment:form:'.hash('sha256', $scale.'|'.$ownerRef);
        $saved = Cache::get($key);
        $pin = self::pin($scale, $locale, $form, $revision, $saved);
        if ($start && $saved === null && ! Cache::add($key, $pin, 86400)) {
            abort_unless(Cache::get($key) === $pin, 409);
        }

        return $pin;
    }

    public static function pin(string $scale, string $locale, string $form, mixed $revision, ?array $saved = null): ?array
    {
        if (! in_array($locale, self::LOCALES, true)) {
            if ($revision === null && $saved === null && in_array($locale, ['zh', 'zh-CN', 'zh-TW', 'en'], true)) {
                return null;
            }
            throw new ApiProblemException(409, 'ASSESSMENT_RELEASE_MISMATCH', 'Unsupported form language.');
        }
        $entry = config('content_packs.assessment_releases', [])[$scale][$locale][$form] ?? [];
        $version = is_string($revision) ? ($entry['versions'][$revision] ?? []) : [];
        $scoring = match ($scale) {
            'DISC_BEHAVIOR' => DiscLikertScorer::SCORING,
            'CAREER94' => CareerAssessmentScorer::MODEL_VERSION,
        };
        if (! is_string($revision) || trim($revision) === ''
            || ($saved === null && (($entry['current'] ?? null) !== $revision || ($version['newAttempt'] ?? false) !== true))
            || ($version['oldRead'] ?? false) !== true || ($version['scoring'] ?? null) !== $scoring
            || ($version['locale'] ?? null) !== $locale || ($version['form'] ?? null) !== $form
            || ! is_string($version['questions'] ?? null) || trim($version['questions']) === ''
            || ! is_string($version['result'] ?? null) || trim($version['result']) === '') {
            throw new ApiProblemException(409, 'ASSESSMENT_RELEASE_UNAVAILABLE', 'Form version unavailable.');
        }
        $pin = ['id' => $revision, 'locale' => $locale, 'form' => $form, 'questions' => $version['questions'],
            'scoring' => $scoring, 'result' => $version['result']];
        if ($saved !== null) {
            ksort($saved);
            ksort($pin);
        }
        if ($saved !== null && $saved !== $pin) {
            throw new ApiProblemException(409, 'ASSESSMENT_RELEASE_MISMATCH', 'Form version changed.');
        }

        return $pin;
    }

    /** Called only after the existing result owner/token and binding checks. */
    public static function freeResult(Request $request, Attempt $attempt): array
    {
        $saved = data_get($attempt->answers_summary_json, 'meta.localized_form');
        if ($attempt->scale_code === 'DISC_BEHAVIOR' && is_array($saved)) {
            app(MainstreamReportPurchase::class)->owner($request, $attempt);
            $pin = self::pin('DISC_BEHAVIOR', $attempt->locale, DiscLikertScorer::FORM, $saved['id'] ?? null, $saved);
            $revision = $pin['result'];
            $form = $pin['form'];
            $scale = $attempt->scale_code;
        } else {
            $pin = data_get($attempt->answers_summary_json, 'assessment_release');
            $edition = app(AttemptReleaseService::class)->pinned($attempt);
            $revision = data_get($edition, 'free_result.revision');
            $form = data_get($edition, 'binding.form_code');
            $scale = data_get($edition, 'binding.scale_code');
            if (data_get($edition, 'free_result.locale') !== $attempt->locale) {
                throw new ApiProblemException(409, 'ASSESSMENT_RELEASE_UNAVAILABLE', 'Original result unavailable.');
            }
        }
        if (! is_string($revision) || trim($revision) === '' || ! is_string($form) || trim($form) === ''
            || ! is_string($pin['id'] ?? null) || $request->query('locale', $attempt->locale) !== $attempt->locale
            || $request->query('release', $pin['id']) !== $pin['id']) {
            throw new ApiProblemException(409, 'ASSESSMENT_RELEASE_MISMATCH', 'Restore the original assessment.');
        }
        $service = app(MainstreamReportPurchase::class);
        if ((int) $attempt->org_id !== 0 || ! $service->result($attempt)) {
            throw new ApiProblemException(404, 'RESULT_NOT_FOUND', 'Result unavailable.');
        }
        $view = $service->overviewForPurchase($attempt, ['offers' => []]);
        $result = $view['result'];
        $result['scale_code'] = $scale;
        if ($attempt->scale_code === 'EQ_60') {
            $unlock = $view['eq60_unlock_v1'] ?? null;
            if (! is_array($unlock) || ! is_bool($unlock['low_confidence'] ?? null)) {
                throw new ApiProblemException(409, 'ASSESSMENT_RELEASE_UNAVAILABLE', 'Original result unavailable.');
            }
            // Carry only the codes and values shared by every translation.
            $dimensions = array_values($unlock['dimensions'] ?? []);
            $result = ['low_confidence' => $unlock['low_confidence'], 'scores_pct' => $unlock['low_confidence']
                ? [] : array_column($dimensions[0] ?? [], 'score', 'code')];
        }
        if ($attempt->scale_code === 'JUNG_COGNITIVE_FUNCTIONS') {
            $result['scores_pct'] = data_get($result, 'cognitive_summary.scores', []);
        }
        if ($attempt->scale_code === 'RIASEC') {
            $result['scores_pct'] = array_intersect_key($result['scores_pct'], array_flip(['R', 'I', 'A', 'S', 'E', 'C']));
        }

        return ['ok' => true, 'access_level' => 'free', 'attempt_id' => $attempt->id, 'locale' => $attempt->locale, 'form_code' => $form,
            'scale_code' => $scale, 'release' => $pin['id'], 'result_revision' => $revision,
            'result' => $result];
    }
}
