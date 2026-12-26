<?php

declare(strict_types=1);

namespace Tests\Feature\V0_3;

use App\Models\Attempt;
use App\Models\Result;
use App\Services\Assessment\AssessmentEngine;
use App\Services\Assessment\Drivers\MbtiDriver;
use App\Services\Mbti\MbtiFormCatalog;
use App\Services\Psychometrics\MbtiQualityEvaluator;
use App\Services\Report\ReportComposer;
use Database\Seeders\ScaleRegistrySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class MbtiFormVersionFlowTest extends TestCase
{
    use RefreshDatabase;

    private function issueAnonToken(string $anonId): string
    {
        $token = 'fm_'.(string) Str::uuid();
        DB::table('fm_tokens')->insert([
            'token' => $token,
            'token_hash' => hash('sha256', $token),
            'user_id' => null,
            'anon_id' => $anonId,
            'org_id' => 0,
            'role' => 'public',
            'expires_at' => now()->addDay(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $token;
    }

    private function seedScales(): void
    {
        (new ScaleRegistrySeeder)->run();
    }

    public function test_mbti_questions_default_to_144_form(): void
    {
        $this->seedScales();

        $response = $this->getJson('/api/v0.3/scales/MBTI/questions');

        $response->assertStatus(200);
        $response->assertJsonPath('form_code', 'mbti_144');
        $response->assertJsonPath('dir_version', 'MBTI-CN-v0.3');
        $response->assertJsonPath('content_package_version', 'v0.3');
        $this->assertCount(144, $response->json('questions.items'));
    }

    public function test_mbti_questions_can_load_93_form_by_alias(): void
    {
        $this->seedScales();

        $response = $this->getJson('/api/v0.3/scales/MBTI/questions?form=standard_93');

        $response->assertStatus(200);
        $response->assertJsonPath('form_code', 'mbti_93');
        $response->assertJsonPath('dir_version', 'MBTI-CN-v0.3-form-93');
        $response->assertJsonPath('content_package_version', 'v0.3-form-93');
        $this->assertCount(93, $response->json('questions.items'));
    }

    public function test_mbti_questions_reject_unknown_form_code(): void
    {
        $this->seedScales();

        $response = $this->getJson('/api/v0.3/scales/MBTI/questions?form_code=mbti_unknown');

        $response->assertStatus(422);
        $response->assertJsonPath('error_code', 'INVALID_FORM_CODE');
    }

    public function test_fresh_legacy_starts_are_rejected_without_remapping_to_the_deep_form(): void
    {
        $this->seedScales();
        $anon = 'mbti-retired-form';
        foreach ([['mbti_93', null], ['standard_93', 0], ['93', 94], ['mbti_93', true]] as [$form, $count]) {
            $this->withHeaders(['X-Anon-Id' => $anon])->postJson('/api/v0.3/attempts/start', [
                'scale_code' => 'MBTI', 'anon_id' => $anon, 'form_code' => $form,
                'meta' => $count === null ? [] : ['mbti_legacy_answered_count' => $count],
            ])->assertStatus(409)->assertJsonPath('error_code', 'MBTI_FORM_RETIRED');
        }
        $this->assertDatabaseMissing('attempts', ['anon_id' => $anon]);
    }

    public function test_mbti_start_persists_93_form_truth_without_schema_changes(): void
    {
        $this->seedScales();

        $anonId = 'mbti-form-start-anon';
        $response = $this->withHeaders([
            'X-Anon-Id' => $anonId,
        ])->postJson('/api/v0.3/attempts/start', [
            'scale_code' => 'MBTI',
            'anon_id' => $anonId,
            'form_code' => 'mbti_93',
            'meta' => [
                'mbti_legacy_answered_count' => 1,
                'entry_surface' => 'mbti_test_landing',
                'mbti_landing_analytics_consent' => true,
                'landing_path' => '/zh-TW/tests/mbti-personality-test-16-personality-types',
            ],
        ]);

        $response->assertStatus(200);
        $response->assertJsonPath('form_code', 'mbti_93');
        $response->assertJsonPath('dir_version', 'MBTI-CN-v0.3-form-93');
        $response->assertJsonPath('content_package_version', 'v0.3-form-93');
        $response->assertJsonPath('scoring_spec_version', '2026.12.mbti_93');
        $response->assertJsonPath('norm_version', 'mbti.cn-mainland.zh-CN.2026.form93.provisional');
        $response->assertJsonPath('question_count', 93);

        $attemptId = (string) $response->json('attempt_id');
        $attempt = Attempt::query()->findOrFail($attemptId);

        $this->assertSame('MBTI-CN-v0.3-form-93', (string) $attempt->dir_version);
        $this->assertSame('v0.3-form-93', (string) $attempt->content_package_version);
        $this->assertSame('2026.12.mbti_93', (string) $attempt->scoring_spec_version);
        $this->assertSame('mbti.cn-mainland.zh-CN.2026.form93.provisional', (string) $attempt->norm_version);
        $this->assertSame(93, (int) $attempt->question_count);
        $this->assertSame('mbti_93', data_get($attempt->answers_summary_json, 'meta.form_code'));

        $startEvent = DB::table('events')
            ->where('event_code', 'test_start')
            ->where('attempt_id', $attemptId)
            ->latest('created_at')
            ->first();
        $this->assertNotNull($startEvent);
        $this->assertSame('/zh-TW/tests/mbti-personality-test-16-personality-types', data_get(json_decode((string) $startEvent->meta_json, true), 'landing_path'));

        $this->assertSame('mbti_93', (string) data_get(json_decode((string) ($startEvent->meta_json ?? '{}'), true), 'form_code'));
    }

    public static function formLocales(): array
    {
        return [
            '36 zh-CN' => ['mbti_36', 'zh-CN', 36, [57, 57, 43, 57, 50], [43, 43, 57, 43, 50]],
            '36 en' => ['mbti_36', 'en', 36, [57, 57, 43, 57, 50], [43, 43, 57, 43, 50]],
            '93 zh-CN' => ['mbti_93', 'zh-CN', 93, [56, 47, 53, 53, 45], [44, 53, 47, 47, 55]],
            '93 en' => ['mbti_93', 'en', 93, [56, 47, 53, 53, 45], [44, 53, 47, 47, 55]],
            '144 zh-CN' => ['mbti_144', 'zh-CN', 144, [55, 46, 52, 55, 45], [45, 54, 48, 45, 55]],
            '144 en' => ['mbti_144', 'en', 144, [55, 46, 52, 55, 45], [45, 54, 48, 45, 55]],
        ];
    }

    #[DataProvider('formLocales')]
    public function test_mbti_scoring_uses_item_polarity_once_in_both_locales(
        string $formCode,
        string $locale,
        int $count,
        array $leftScores,
        array $rightScores,
    ): void {
        $this->seedScales();
        $form = app(MbtiFormCatalog::class)->resolve($formCode);
        $pack = base_path('../content_packages/default/CN_MAINLAND/zh-CN/'.$form['dir_version']);
        $questions = json_decode(File::get($pack.'/questions.json'), true, flags: JSON_THROW_ON_ERROR);
        $response = $this->getJson('/api/v0.3/scales/MBTI/questions?'.http_build_query([
            'form_code' => $formCode,
            'locale' => $locale,
        ]))->assertOk()->assertJsonPath('locale', $locale);
        $publicItems = $response->json('questions.items');
        $this->assertCount($count, $publicItems);
        $subjects = [
            'left' => [$count === 36 ? 'ESFJ-A' : 'ENTJ-T', $leftScores, 0],
            'right' => [$count === 36 ? 'INTP-A' : 'ISFP-A', $rightScores, 4],
            'neutral' => ['ESTJ-A', [50, 50, 50, 50, 50], 2],
            'INFP' => ['INFP-A', [0, 0, 0, 0, 100], ['EI' => 'I', 'SN' => 'N', 'TF' => 'F', 'JP' => 'P', 'AT' => 'A']],
            'ENTJ' => ['ENTJ-A', [100, 0, 100, 100, 100], ['EI' => 'E', 'SN' => 'N', 'TF' => 'T', 'JP' => 'J', 'AT' => 'A']],
        ];
        $attempt = ['scale_code' => 'MBTI', 'pack_id' => $form['pack_id'], 'dir_version' => $form['dir_version']];
        $engine = app(AssessmentEngine::class);
        $oldSpec = json_decode(File::get($pack.'/scoring_spec.json'), true, flags: JSON_THROW_ON_ERROR);
        $mbtiDriver = app(MbtiDriver::class);

        foreach ($subjects as $scenario => [$type, $scores, $choice]) {
            $answers = [];
            foreach ($questions['items'] as $index => $item) {
                $public = $publicItems[$index];
                $this->assertSame($item['question_id'], $public['question_id']);
                $this->assertSame(['A', 'B', 'C', 'D', 'E'], array_column($public['options'], 'code'));
                $position = is_int($choice) ? $choice : ($choice[$item['dimension']] === $item['key_pole'] ? 0 : 4);
                $answers[] = ['question_id' => $public['question_id'], 'code' => $public['options'][$position]['code']];
            }
            $scored = $engine->score($attempt, $answers, [
                'locale' => $locale,
                // An unfinished pre-release attempt must record the version actually applied at submission.
                'scoring_spec_version' => $count === 93 ? '2026.01.mbti_93' : '2026.01',
            ]);
            $this->assertTrue($scored['ok'], $scenario);
            $this->assertSame('2026.12.'.$formCode, $scored['scoring_spec_version']);
            $this->assertSame($type, $scored['result']->typeCode, $scenario);
            $this->assertSame(array_combine(['EI', 'SN', 'TF', 'JP', 'AT'], $scores), $scored['result']->axisScoresJson['scores_pct'], $scenario);
            $this->assertSame('generic_scoring', $scored['driver_type']);

            if ($count === 36 && $scenario === 'neutral') {
                $quality = app(MbtiQualityEvaluator::class)->evaluate(
                    'CN_MAINLAND', $locale, $form['content_package_version'], $form['dir_version'], $answers
                );
                $this->assertSame('B', $quality['grade'] ?? null);
                $this->assertCount(2, $quality['checks']);
                $incomplete = array_slice($answers, 1);
                foreach ([$incomplete, [...$incomplete, $answers[1]], [...$answers, $answers[0]]] as $bad) {
                    $this->assertSame('SCORING_INPUT_INVALID', $engine->score($attempt, $bad)['error']);
                }
                $answers[0]['code'] = 'B';
                $near = $engine->score($attempt, $answers);
                $this->assertSame(54, $near['result']->axisScoresJson['scores_pct']['EI']);
            }

            if ($scenario === 'left' && $count !== 36) {
                $legacy = $mbtiDriver->score($answers, $oldSpec, ['questions' => $questions]);
                $this->assertSame('ENTJ-A', $legacy->typeCode);
                $this->assertSame('mbti-legacy-v1', $legacy->axisScoresJson['engine_version']);
            }
        }
    }

    public static function reportForms(): array
    {
        return [[93], [36], [144]];
    }

    #[DataProvider('reportForms')]
    public function test_mbti_submit_scores_against_selected_source(int $size): void
    {
        $this->seedScales();

        $anonId = 'mbti-form-submit-anon';
        $anonToken = $this->issueAnonToken($anonId);

        $start = $this->withHeaders([
            'X-Anon-Id' => $anonId,
        ])->postJson('/api/v0.3/attempts/start', [
            'scale_code' => 'MBTI',
            'anon_id' => $anonId,
            'form_code' => "mbti_{$size}",
            'meta' => [
                ...($size === 93 ? ['mbti_legacy_answered_count' => 93] : []),
                'entry_surface' => 'mbti_test_landing',
                'landing_path' => '/zh/tests/mbti-personality-test-16-personality-types',
            ],
        ]);
        $start->assertStatus(200);

        $attemptId = (string) $start->json('attempt_id');
        $this->assertNotSame('', $attemptId);
        $startMeta = DB::table('events')->where('event_code', 'test_start')->where('attempt_id', $attemptId)->value('meta_json');
        $this->assertNotNull($startMeta);
        $this->assertArrayNotHasKey('landing_path', json_decode((string) $startMeta, true));

        $version = $size === 144 ? 'v0.3' : "v0.3-form-{$size}";
        $doc = json_decode((string) File::get(base_path("../content_packages/default/CN_MAINLAND/zh-CN/MBTI-CN-{$version}/questions.json")), true);
        $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];

        $answers = [];
        $preferredCodes = ['A', 'B', 'C', 'D', 'E'];
        foreach ($items as $index => $item) {
            $options = array_map(
                static fn (array $opt): string => (string) ($opt['code'] ?? ''),
                is_array($item['options'] ?? null) ? $item['options'] : []
            );
            $selectedCode = $preferredCodes[$index % count($preferredCodes)];
            if (! in_array($selectedCode, $options, true)) {
                $selectedCode = (string) ($options[0] ?? 'A');
            }

            $answers[] = [
                'question_id' => (string) ($item['question_id'] ?? ''),
                'code' => $selectedCode,
            ];
        }

        $submit = $this->withHeaders([
            'X-Anon-Id' => $anonId,
            'Authorization' => 'Bearer '.$anonToken,
        ])->postJson('/api/v0.3/attempts/submit', [
            'attempt_id' => $attemptId,
            'answers' => $answers,
            'duration_ms' => 180000,
        ]);

        $submit->assertStatus(200);
        $submit->assertJsonPath('ok', true);
        $submit->assertJsonPath('attempt_id', $attemptId);
        $this->assertIsString((string) $submit->json('result.type_code'));

        $attempt = Attempt::query()->findOrFail($attemptId);
        $this->assertSame("MBTI-CN-{$version}", (string) $attempt->dir_version);
        $this->assertSame("mbti_{$size}", data_get($attempt->answers_summary_json, 'meta.form_code'));

        $result = Result::query()->where('attempt_id', $attemptId)->first();
        $this->assertNotNull($result);
        $this->assertSame("MBTI-CN-{$version}", (string) ($result->dir_version ?? ''));
        $this->assertSame($version, (string) ($result->content_package_version ?? ''));
        $this->assertSame("2026.12.mbti_{$size}", (string) ($result->scoring_spec_version ?? ''));

        $report = $this->withHeaders([
            'X-Anon-Id' => $anonId,
            'Authorization' => 'Bearer '.$anonToken,
        ])->getJson("/api/v0.3/attempts/{$attemptId}/report");
        $report->assertOk();
        $report->assertJsonPath('locked', false)->assertJsonPath('variant', 'full')
            ->assertJsonPath('paywall_suppressed', true)->assertJsonPath('offers', []);
        $composed = app(ReportComposer::class)->compose($attempt, [], $result);
        $this->assertTrue($composed['ok']);
        $report->assertJsonPath('mbti_form_v1.form_code', "mbti_{$size}")
            ->assertJsonPath('mbti_form_v1.question_count', $size);
        $this->assertEqualsCanonicalizing(['traits', 'career', 'growth', 'relationships'], array_keys($composed['report']['sections']));
        foreach ($composed['report']['sections'] as $section) {
            $this->assertNotEmpty($section);
        }

        $submitEvent = DB::table('events')
            ->where('event_code', 'test_submit')
            ->where('attempt_id', $attemptId)
            ->latest('created_at')
            ->first();
        $this->assertNotNull($submitEvent);
        $this->assertSame("mbti_{$size}", (string) data_get(json_decode((string) ($submitEvent->meta_json ?? '{}'), true), 'form_code'));
    }
}
