<?php

declare(strict_types=1);

namespace Tests\Feature\V0_3;

use App\Models\Attempt;
use App\Models\Result;
use App\Services\Iq\IqOwnerOriginal30BankService;
use App\Services\Report\IqReportBuilder;
use App\Services\Report\ReportSnapshotStore;
use Database\Seeders\ScaleRegistrySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class IqOwnerOriginal30SessionDeliveryTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function all_thirty_questions_follow_requested_locale_without_changing_items_or_assets(): void
    {
        $service = app(IqOwnerOriginal30BankService::class);
        $attempt = $this->createOwnerAttempt('anon_iq_locale');
        $attempt->locale = 'en';
        for ($index = 0; $index < 30; $index++) {
            $english = $service->publicQuestionPayload($attempt, $index, Request::create('/', 'GET', ['locale' => 'en']));
            $chinese = $service->publicQuestionPayload($attempt, $index, Request::create('/', 'GET', ['locale' => 'zh-CN']));
            $fallback = $service->publicQuestionPayload($attempt, $index);
            $en = $english['questions']['items'][0];
            $zh = $chinese['questions']['items'][0];
            $this->assertSame('en', $english['locale']);
            $this->assertSame($en, $fallback['questions']['items'][0]);
            $this->assertSame('Choose the appropriate shape to replace the missing shape.', $en['title']);
            $this->assertSame('选择合适的形状来替换缺失的形状。', $zh['title']);
            $this->assertDoesNotMatchRegularExpression('/\\p{Han}/u', json_encode($en, JSON_UNESCAPED_UNICODE));
            foreach (['question_id', 'item_id', 'sequence', 'order', 'safe_dimension_aliases'] as $field) {
                $this->assertSame($zh[$field], $en[$field]);
            }
            foreach (['stem', ...array_keys($en['options'])] as $key) {
                $enMedia = $key === 'stem' ? $en['stem'] : $en['options'][$key];
                $zhMedia = $key === 'stem' ? $zh['stem'] : $zh['options'][$key];
                foreach (['src', 'sha256', 'width', 'height'] as $field) {
                    $this->assertSame($zhMedia[$field], $enMedia[$field]);
                }
            }
            $this->assertPayloadHasNoPrivateIqFields($english);
        }
        $attempt->locale = 'zh-CN';
        $this->assertSame('zh-CN', $service->publicQuestionPayload($attempt, 0)['locale']);
    }

    #[Test]
    public function owner_original_start_binds_attempt_to_bank_metadata(): void
    {
        config(['content_packs.iq_forms.default_form_code' => 'IQ_OWNER_ORIGINAL_30']);
        (new ScaleRegistrySeeder)->run();

        $anonId = 'anon_iq_owner_start';
        $response = $this->withHeaders([
            'X-Anon-Id' => $anonId,
        ])->postJson('/api/v0.3/attempts/start', [
            'scale_code' => 'IQ_INTELLIGENCE_QUOTIENT',
            'anon_id' => $anonId,
            'form_code' => 'IQ_OWNER_ORIGINAL_30',
        ]);

        $response->assertStatus(200);
        $response->assertJson([
            'ok' => true,
            'form_code' => 'IQ_OWNER_ORIGINAL_30',
            'question_count' => 30,
        ]);

        $attempt = Attempt::query()->findOrFail((string) $response->json('attempt_id'));
        $this->assertSame('IQ_OWNER_ORIGINAL_30', data_get($attempt->answers_summary_json, 'meta.bank_id'));
        $this->assertSame('current_question', data_get($attempt->answers_summary_json, 'meta.question_delivery_mode'));
        $this->assertSame('attempt_current_question_v1', data_get($attempt->answers_summary_json, 'meta.question_delivery_contract'));
    }

    #[Test]
    public function merged_form_delivers_and_scores_forty_questions(): void
    {
        config(['content_packs.iq_forms.default_form_code' => 'IQ_OWNER_ORIGINAL_30']);
        (new ScaleRegistrySeeder)->run();

        $anonId = 'anon_iq_merged_runtime';
        $token = $this->issueAnonToken($anonId);
        $this->withHeaders([
            'X-Anon-Id' => $anonId,
            'Authorization' => 'Bearer '.$token,
        ]);
        $start = $this->postJson('/api/v0.3/attempts/start', [
            'scale_code' => 'IQ_INTELLIGENCE_QUOTIENT',
            'anon_id' => $anonId,
            'form_code' => 'IQ_MERGED_40',
        ])->assertOk()->assertJsonPath('form_code', 'IQ_MERGED_40')->assertJsonPath('question_count', 40);
        $attemptId = $start->json('attempt_id');

        $answers = $this->perfectAnswers('IQ_MERGED_40', 40);
        foreach ($answers as $index => $answer) {
            $question = $this->getJson("/api/v0.3/attempts/{$attemptId}/questions?index={$index}&locale=zh")
                ->assertOk()
                ->assertJsonPath('bank_id', 'IQ_MERGED_40')
                ->assertJsonPath('question_count', 40)
                ->assertJsonPath('questions.items.0.question_id', $answer['question_id']);
            $item = $question->json('questions.items.0');
            $this->assertMatchesRegularExpression('/\p{Han}/u', $item['title']);
            if ($index === 0) {
                $this->assertSame('一个正方体有几个顶点？', $item['title']);
                $english = $this->getJson("/api/v0.3/attempts/{$attemptId}/questions?index=0&locale=en")
                    ->assertOk()
                    ->assertJsonPath('questions.items.0.title', 'How many corners does a cube have?')
                    ->json('questions.items.0.options');
                $this->assertSame(array_column($item['options'], 'code'), array_column($english, 'code'));
                $this->assertSame(array_column($item['options'], 'label'), array_column($english, 'label'));
            }
            $this->assertContains($answer['code'], array_column($item['options'], 'code'));
            if ($index === 1) {
                $this->get($item['stem']['src'])->assertOk()->assertHeader('Content-Type', 'image/png');
            }
            $this->assertPayloadHasNoPrivateIqFields($question->json());
        }

        $this->postJson('/api/v0.3/attempts/submit?mode=sync_legacy', [
            'attempt_id' => $attemptId,
            'answers' => $answers,
            'duration_ms' => 120000,
        ])->assertOk()
            ->assertJsonPath('result.raw_score', 40)
            ->assertJsonPath('result.normed_json.bank_id', 'IQ_MERGED_40')
            ->assertJsonPath('result.normed_json.norms.iq_estimate', null)
            ->assertJsonPath('result.normed_json.beta_reference.display_score', 145)
            ->assertJsonPath('result.normed_json.beta_reference.production_normed', false);
    }

    #[Test]
    public function mixed_form_delivers_all_questions_and_scores_without_profile_adjustments(): void
    {
        (new ScaleRegistrySeeder)->run();
        $anonId = 'anon_iq_mixed52_runtime';
        $this->withHeaders([
            'X-Anon-Id' => $anonId,
            'Authorization' => 'Bearer '.$this->issueAnonToken($anonId),
        ]);
        $startNew = fn () => $this->postJson('/api/v0.3/attempts/start', [
            'scale_code' => 'IQ_INTELLIGENCE_QUOTIENT',
            'anon_id' => $anonId,
            'form_code' => 'IQ_MIXED_52',
        ])->assertOk()->assertJsonPath('form_code', 'IQ_MIXED_52')->assertJsonPath('question_count', 52)->json('attempt_id');

        $attemptId = $startNew();
        $answers = $this->perfectAnswers('IQ_MIXED_52', 52);
        $answers[0]['elapsed_ms'] = 4096;
        foreach ($answers as $index => $answer) {
            foreach (['en', 'zh-CN', 'zh-TW'] as $locale) {
                $question = $this->getJson("/api/v0.3/attempts/{$attemptId}/questions?index={$index}&locale={$locale}")
                    ->assertOk()
                    ->assertJsonPath('locale', $locale)
                    ->assertJsonPath('question_count', 52)
                    ->assertJsonPath('questions.items.0.question_id', $answer['question_id']);
                $item = $question->json('questions.items.0');
                $this->assertContains($answer['code'], array_column($item['options'], 'code'));
                $this->assertPayloadHasNoPrivateIqFields($question->json());
                if ($index === 0 && $locale === 'en') {
                    $this->assertCount(6, $item['options']);
                    foreach ([$item['stem'], ...$item['options']] as $image) {
                        $this->assertStringStartsWith('/api/v0.3/iq-owner-original-30/assets/iq_mixed_52/', $image['src']);
                        $this->get($image['src'])->assertOk()->assertHeader('Content-Type', 'image/png');
                    }
                }
                if ($index >= 42 && $index < 46) {
                    $this->assertNotEmpty($item['memory_stimulus']);
                }
            }
        }

        $body = [
            'attempt_id' => $attemptId,
            'answers' => $answers,
            'duration_ms' => 252000,
        ];
        $this->postJson('/api/v0.3/attempts/submit?mode=sync_legacy', array_replace($body, [
            'iq_profile' => ['age_band' => 'unexpected'],
        ]))->assertUnprocessable();
        $this->postJson('/api/v0.3/attempts/submit?mode=sync_legacy', array_replace($body, [
            'answers' => array_slice($answers, 0, -1),
        ]))->assertUnprocessable()->assertJsonPath('error_code', 'IQ_OWNER_SUBMIT_MISSING_QUESTION');

        $profile = ['age_band' => '65_plus', 'primary_status' => 'retired', 'gender' => 'woman'];
        $response = $this->postJson('/api/v0.3/attempts/submit?mode=sync_legacy', $body + ['iq_profile' => $profile])
            ->assertOk()
            ->assertJsonPath('result.raw_score', 52)
            ->assertJsonPath('result.normed_json.irt_reference.display_score', '145+')
            ->assertJsonPath('result.normed_json.irt_reference.model_version', 'iq52-irt-v1.1')
            ->assertJsonMissingPath('result.normed_json.beta_reference')
            ->assertJsonPath('result.normed_json.norms.iq_estimate', null)
            ->assertJsonPath('result.normed_json.dimension_scores.WMR.correct_count', 4)
            ->assertJsonMissingPath('iq_profile')
            ->assertJsonMissingPath('result.normed_json.iq_profile')
            ->assertJsonMissingPath('result.normed_json.iq52_shadow');
        $shadow = Attempt::findOrFail($attemptId)->calculation_snapshot_json['iq52_shadow'];
        $this->assertSame('iq52-irt-v1.1', $shadow['scoring_shadow_version']);
        $this->assertSame(145, $shadow['beta_score']);
        $this->assertCount(52, $shadow['items']);
        $this->assertSame(4096, $shadow['items'][0]['elapsed_ms']);
        $this->assertNull($shadow['items'][1]['elapsed_ms']);
        $this->assertSame(['item_timing_incomplete'], $shadow['validity_flags']);

        $retry = $body;
        $retry['answers'][0]['elapsed_ms'] = 1024;
        $this->postJson('/api/v0.3/attempts/submit?mode=sync_legacy', $retry)
            ->assertOk()->assertJsonPath('result.normed_json.irt_reference.display_score', '145+');
        $this->assertSame($shadow, Attempt::findOrFail($attemptId)->calculation_snapshot_json['iq52_shadow']);
        $dimensions = $response->json('result.normed_json.dimension_scores');
        $this->assertCount(8, $dimensions);
        $this->assertSame(52, array_sum(array_column($dimensions, 'item_count')));
        $storedProfile = Attempt::findOrFail($attemptId)->answers_summary_json['iq_profile'];
        $this->assertCount(count($profile), $storedProfile);
        foreach (['test_start', 'test_submit'] as $eventCode) {
            $this->assertDatabaseHas('events', [
                'event_code' => $eventCode,
                'attempt_id' => $attemptId,
                'dir_version' => IqOwnerOriginal30BankService::MIXED52_EVENT_VERSION,
            ]);
        }

        foreach ($profile as $field => $value) {
            $this->assertSame($value, $storedProfile[$field] ?? null);
        }

        $skipped = $startNew();
        $this->postJson('/api/v0.3/attempts/submit?mode=sync_legacy', array_replace($body, ['attempt_id' => $skipped]))
            ->assertOk()->assertJsonPath('result.raw_score', 52);
        $this->assertArrayNotHasKey('iq_profile', Attempt::findOrFail($skipped)->answers_summary_json);

        $this->getJson("/api/v0.3/attempts/{$attemptId}/result")->assertOk()
            ->assertJsonPath('result.normed_json.irt_reference.display_score', '145+');
        $report = app(IqReportBuilder::class)->build(
            Attempt::findOrFail($attemptId),
            Result::where('attempt_id', $attemptId)->firstOrFail(),
        );
        $this->assertSame('145+', $report['summary']['irt_reference']['display_score']);
        $this->assertNull($report['summary']['beta_reference']);

        $publication = app(ReportSnapshotStore::class)->createSnapshotForAttempt([
            'org_id' => 0,
            'attempt_id' => $attemptId,
            'anon_id' => $anonId,
            'trigger_source' => 'attempt_submit',
        ]);
        $this->assertTrue($publication['ok']);
        $this->getJson("/api/v0.3/attempts/{$attemptId}/report")->assertOk()
            ->assertJsonPath('report.summary.irt_reference.display_score', '145+');
        $pdf = $this->get("/api/v0.3/attempts/{$attemptId}/report.pdf")->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());

        $fast = $startNew();
        $this->postJson('/api/v0.3/attempts/submit?mode=sync_legacy', array_replace($body, [
            'attempt_id' => $fast,
            'duration_ms' => 179999,
        ]))->assertOk()
            ->assertJsonPath('result.raw_score', 52)
            ->assertJsonPath('result.normed_json.irt_reference.status', 'invalid')
            ->assertJsonPath('result.normed_json.irt_reference.display_score', null)
            ->assertJsonPath('result.normed_json.irt_reference.interval95', null)
            ->assertJsonPath('result.normed_json.irt_reference.model_percentile', null)
            ->assertJsonMissingPath('result.normed_json.beta_reference')
            ->assertJsonMissingPath('result.breakdown_json.score_result.beta_reference')
            ->assertJsonMissingPath('result.axis_scores_json.score_result.beta_reference');
        $stored = Result::where('attempt_id', $fast)->firstOrFail()->result_json;
        $this->assertArrayNotHasKey('beta_reference', data_get($stored, 'axis_scores_json.score_result'));

    }

    #[Test]
    public function new_iq_starts_use_52_and_retired_forms_can_still_submit_existing_attempts(): void
    {
        (new ScaleRegistrySeeder)->run();
        foreach (['IQ_RAVEN', 'IQ_INTELLIGENCE_QUOTIENT'] as $scale) {
            $path = "/api/v0.3/scales/{$scale}/questions";
            $this->getJson($path)->assertConflict()->assertJsonPath('error_code', 'IQ_ATTEMPT_REQUIRED')->assertJsonMissingPath('questions');
            foreach (['IQ_OWNER_ORIGINAL_30', 'IQ_MERGED_40'] as $oldForm) {
                $this->getJson($path.'?form='.$oldForm)->assertStatus(410)->assertJsonPath('error_code', 'FORM_RETIRED')->assertJsonMissingPath('questions');
            }
        }

        $anonId = 'anon_iq_retired_start';
        $existing = $this->createOwnerAttempt($anonId);
        $this->withHeaders([
            'X-Anon-Id' => $anonId,
            'Authorization' => 'Bearer '.$this->issueAnonToken($anonId),
        ]);
        $body = ['scale_code' => 'IQ_INTELLIGENCE_QUOTIENT', 'anon_id' => $anonId];
        $this->postJson('/api/v0.3/attempts/start', $body)
            ->assertOk()->assertJsonPath('form_code', 'IQ_MIXED_52')->assertJsonPath('question_count', 52);
        foreach (['IQ_OWNER_ORIGINAL_30', 'IQ_MERGED_40'] as $formCode) {
            $this->postJson('/api/v0.3/attempts/start', $body + ['form_code' => $formCode])
                ->assertStatus(410)->assertJsonPath('error_code', 'FORM_RETIRED');
        }
        $this->postJson('/api/v0.3/attempts/submit?mode=sync_legacy', [
            'attempt_id' => (string) $existing->id, 'answers' => $this->perfectAnswers(), 'duration_ms' => 250000,
        ])->assertOk()->assertJsonPath('result.raw_score', 30);
    }

    #[Test]
    public function current_question_delivery_returns_one_public_safe_question(): void
    {
        $anonId = 'anon_iq_owner_delivery';
        $token = $this->issueAnonToken($anonId);
        $attempt = $this->createOwnerAttempt($anonId);

        $response = $this->withHeaders([
            'X-Anon-Id' => $anonId,
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-Host' => 'api.fermatmind.com',
            'Authorization' => 'Bearer '.$token,
        ])->withServerVariables([
            'HTTPS' => 'on',
            'HTTP_HOST' => 'api.fermatmind.com',
        ])->getJson('/api/v0.3/attempts/'.$attempt->id.'/questions?index=0&locale=en');

        $response->assertStatus(200);
        $response->assertJson([
            'ok' => true,
            'attempt_id' => (string) $attempt->id,
            'bank_id' => 'IQ_OWNER_ORIGINAL_30',
            'form_code' => 'IQ_OWNER_ORIGINAL_30',
            'question_count' => 30,
            'delivery' => [
                'mode' => 'current_question',
                'index' => 0,
                'window_size' => 1,
            ],
        ]);
        $response->assertJsonPath('locale', 'en');
        $response->assertJsonPath('questions.items.0.title', 'Choose the appropriate shape to replace the missing shape.');
        $this->assertCount(1, $response->json('questions.items'));
        $this->assertSame('IQOWNER30-Q01', $response->json('questions.items.0.question_id'));
        $this->assertSame(
            ['matrix_reasoning', 'pattern_recognition', 'visual_reasoning'],
            $response->json('questions.items.0.safe_dimension_aliases')
        );
        $this->assertOwnerOriginalQ1AssetsArePubliclyResolvable($response->json('questions.items.0'));
        $this->assertPayloadHasNoPrivateIqFields($response->json());
        foreach ($response->json('questions.items.0.options') as $option) {
            $this->assertStringContainsString('&v='.str_replace('sha256:', '', $option['sha256']), $option['src']);
        }
    }

    #[Test]
    public function current_question_payload_ignores_forwarded_origin_for_asset_urls(): void
    {
        config(['app.url' => 'https://api.fermatmind.com']);

        $attempt = $this->createOwnerAttempt('anon_iq_owner_public_origin');
        $request = Request::create(
            '/api/v0.3/attempts/'.$attempt->id.'/questions?index=0',
            'GET',
            [],
            [],
            [],
            [
                'HTTPS' => 'on',
                'HTTP_HOST' => 'api.fermatmind.com',
                'HTTP_X_FORWARDED_PROTO' => 'http',
                'HTTP_X_FORWARDED_HOST' => 'evil.example',
            ]
        );

        $this->assertSame('api.fermatmind.com', $request->getHost());
        $this->assertSame('http', $request->headers->get('x-forwarded-proto'));

        $payload = app(IqOwnerOriginal30BankService::class)->publicQuestionPayload($attempt, 0, $request);

        $this->assertOwnerOriginalQ1AssetsArePubliclyResolvable(
            $payload['questions']['items'][0],
            'https://api.fermatmind.com'
        );
        $this->assertStringNotContainsString('evil.example', json_encode($payload, JSON_THROW_ON_ERROR));
        $this->assertSame(
            ['matrix_reasoning', 'pattern_recognition', 'visual_reasoning'],
            data_get($payload, 'questions.items.0.safe_dimension_aliases')
        );
        $this->assertPayloadHasNoPrivateIqFields($payload);
    }

    #[Test]
    public function owner_original_asset_route_rejects_invalid_paths(): void
    {
        $anonId = 'anon_iq_owner_asset_invalid';
        $token = $this->issueAnonToken($anonId);
        $attempt = $this->createOwnerAttempt($anonId);

        $response = $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
        ])->getJson('/api/v0.3/iq-owner-original-30/assets/iq_owner_original_30/../banks/IQ_OWNER_ORIGINAL_30/answer_key.json?attempt_id='.$attempt->id);

        $response->assertStatus(404);
        $response->assertJson([
            'error_code' => 'IQ_OWNER_ASSET_NOT_FOUND',
        ]);
    }

    #[Test]
    public function owner_original_asset_route_requires_token_and_attempt_owner(): void
    {
        $attempt = $this->createOwnerAttempt('anon_iq_owner_asset_real');
        $assetPath = '/api/v0.3/iq-owner-original-30/assets/iq_owner_original_30/q01/stem.webp?attempt_id='.$attempt->id;

        $this->getJson($assetPath)->assertStatus(401);

        $wrongToken = $this->issueAnonToken('anon_iq_owner_asset_wrong');
        $this->withHeaders([
            'Authorization' => 'Bearer '.$wrongToken,
        ])->getJson($assetPath)->assertStatus(404);
    }

    #[Test]
    public function current_question_delivery_rejects_body_anon_id_spoofing(): void
    {
        $attempt = $this->createOwnerAttempt('anon_iq_owner_real_body_spoof');
        $wrongToken = $this->issueAnonToken('anon_iq_owner_wrong_body_spoof');

        $response = $this->withHeaders([
            'Authorization' => 'Bearer '.$wrongToken,
        ])->json('GET', '/api/v0.3/attempts/'.$attempt->id.'/questions?index=0', [
            'anon_id' => 'anon_iq_owner_real_body_spoof',
        ]);

        $response->assertStatus(404);
    }

    #[Test]
    public function current_question_delivery_rejects_wrong_owner_and_invalid_index(): void
    {
        $attempt = $this->createOwnerAttempt('anon_iq_owner_real');
        $wrongToken = $this->issueAnonToken('anon_iq_owner_wrong');

        $wrongOwner = $this->withHeaders([
            'X-Anon-Id' => 'anon_iq_owner_wrong',
            'Authorization' => 'Bearer '.$wrongToken,
        ])->getJson('/api/v0.3/attempts/'.$attempt->id.'/questions?index=0');
        $wrongOwner->assertStatus(404);

        $token = $this->issueAnonToken('anon_iq_owner_real');
        $badIndex = $this->withHeaders([
            'X-Anon-Id' => 'anon_iq_owner_real',
            'Authorization' => 'Bearer '.$token,
        ])->getJson('/api/v0.3/attempts/'.$attempt->id.'/questions?index=30');
        $badIndex->assertStatus(422);
        $badIndex->assertJson([
            'error_code' => 'IQ_QUESTION_INDEX_INVALID',
        ]);
    }

    #[Test]
    public function owner_original_submit_rejects_unknown_duplicate_missing_and_invalid_options(): void
    {
        $anonId = 'anon_iq_owner_submit';
        $token = $this->issueAnonToken($anonId);
        $attempt = $this->createOwnerAttempt($anonId);

        $cases = [
            'unknown' => [
                'answers' => array_merge($this->validAnswers(), [['question_id' => 'IQOWNER30-Q99', 'code' => 'A']]),
                'error_code' => 'IQ_OWNER_SUBMIT_UNKNOWN_QUESTION',
            ],
            'duplicate' => [
                'answers' => array_merge($this->validAnswers(), [['question_id' => 'IQOWNER30-Q01', 'code' => 'A']]),
                'error_code' => 'IQ_OWNER_SUBMIT_DUPLICATE_QUESTION',
            ],
            'missing' => [
                'answers' => array_slice($this->validAnswers(), 0, 29),
                'error_code' => 'IQ_OWNER_SUBMIT_MISSING_QUESTION',
            ],
            'invalid_option' => [
                'answers' => array_replace($this->validAnswers(), [
                    0 => ['question_id' => 'IQOWNER30-Q01', 'code' => 'Z'],
                ]),
                'error_code' => 'IQ_OWNER_SUBMIT_INVALID_OPTION',
            ],
        ];

        foreach ($cases as $case) {
            $response = $this->withHeaders([
                'X-Anon-Id' => $anonId,
                'Authorization' => 'Bearer '.$token,
            ])->postJson('/api/v0.3/attempts/submit?mode=sync_legacy', [
                'attempt_id' => (string) $attempt->id,
                'answers' => $case['answers'],
                'duration_ms' => 120000,
            ]);

            $response->assertStatus(422);
            $response->assertJson([
                'error_code' => $case['error_code'],
            ]);
        }
    }

    #[Test]
    public function owner_original_submit_scores_with_private_answer_key_without_public_answer_leak(): void
    {
        (new ScaleRegistrySeeder)->run();

        $anonId = 'anon_iq_owner_runtime_score';
        $token = $this->issueAnonToken($anonId);
        $attempt = $this->createOwnerAttempt($anonId);

        $response = $this->withHeaders([
            'X-Anon-Id' => $anonId,
            'Authorization' => 'Bearer '.$token,
        ])->postJson('/api/v0.3/attempts/submit?mode=sync_legacy', [
            'attempt_id' => (string) $attempt->id,
            'answers' => $this->perfectAnswers(),
            'duration_ms' => 120000,
        ]);

        $response->assertStatus(200);
        $response->assertJson([
            'ok' => true,
            'result' => [
                'raw_score' => 30,
                'final_score' => 30,
                'normed_json' => [
                    'scale_code' => 'IQ_INTELLIGENCE_QUOTIENT',
                    'bank_id' => 'IQ_OWNER_ORIGINAL_30',
                    'status' => 'scored',
                    'scoring_mode' => 'scored',
                    'raw_score' => 30,
                    'quality' => [
                        'level' => 'A',
                        'flags' => [],
                    ],
                    'norms' => [
                        'iq_estimate' => null,
                        'percentile' => null,
                        'confidence_interval' => null,
                        'norm_table_version' => null,
                        'score_claim_level' => 'raw_score_only',
                        'claim_warnings' => ['no_norm_table'],
                        'claim_policy' => [
                            'claim_eligible' => false,
                            'score_claim_level' => 'raw_score_only',
                        ],
                    ],
                ],
            ],
        ]);
        $this->assertSame('raw_score_only', $response->json('result.normed_json.score_claim_level'));
        $this->assertContains('no_norm_table', $response->json('result.normed_json.claim_warnings'));
        $this->assertFalse((bool) $response->json('result.normed_json.claim_policy.claim_eligible'));
        $this->assertSame('raw_score_only', $response->json('result.normed_json.claim_policy.score_claim_level'));
        $this->assertFalse((bool) $response->json('result.normed_json.norms.claim_policy.claim_eligible'));
        $this->assertContains('no_norm_table', $response->json('result.normed_json.norms.claim_warnings'));
        $this->assertSame('iq_owner_original_30_runtime_scoring_v1', $response->json('meta.scoring_spec_version'));
        $this->assertCount(3, $response->json('result.normed_json.dimension_scores'));
        $this->assertSame(30, array_sum(array_map(
            static fn (array $row): int => (int) ($row['correct_count'] ?? 0),
            $response->json('result.normed_json.dimension_scores')
        )));
        $this->assertPayloadHasNoPrivateIqFields($response->json());
    }

    #[Test]
    public function owner_original_submit_emits_iq_claims_when_claim_eligible_norm_authority_exists(): void
    {
        (new ScaleRegistrySeeder)->run();
        $this->insertClaimEligibleIqNormAuthority();

        $anonId = 'anon_iq_owner_runtime_normed_score';
        $token = $this->issueAnonToken($anonId);
        $attempt = $this->createOwnerAttempt($anonId);

        $response = $this->withHeaders([
            'X-Anon-Id' => $anonId,
            'Authorization' => 'Bearer '.$token,
        ])->postJson('/api/v0.3/attempts/submit?mode=sync_legacy', [
            'attempt_id' => (string) $attempt->id,
            'answers' => $this->perfectAnswers(),
            'duration_ms' => 120000,
        ]);

        $response->assertStatus(200);
        $response->assertJson([
            'ok' => true,
            'result' => [
                'raw_score' => 30,
                'final_score' => 30,
                'normed_json' => [
                    'scale_code' => 'IQ_INTELLIGENCE_QUOTIENT',
                    'bank_id' => 'IQ_OWNER_ORIGINAL_30',
                    'status' => 'scored',
                    'raw_score' => 30,
                    'norm_table_version' => 'iq_owner30_norm_fixture_v1',
                    'score_claim_level' => 'iq_estimate',
                    'claim_policy' => [
                        'claim_eligible' => true,
                        'score_claim_level' => 'iq_estimate',
                        'iq_estimate_allowed' => true,
                    ],
                    'claim_warnings' => [],
                    'norms' => [
                        'status' => 'production_normed',
                        'iq_estimate' => 145.0,
                        'percentile' => 99.87,
                        'confidence_interval' => [140.5, 149.5],
                        'norm_table_version' => 'iq_owner30_norm_fixture_v1',
                        'score_claim_level' => 'iq_estimate',
                        'claim_warnings' => [],
                        'claim_policy' => [
                            'claim_eligible' => true,
                            'score_claim_level' => 'iq_estimate',
                            'iq_estimate_allowed' => true,
                        ],
                    ],
                ],
            ],
        ]);
        $this->assertSame('iq_owner_original_30_runtime_scoring_v1', $response->json('meta.scoring_spec_version'));
        $this->assertPayloadHasNoPrivateIqFields($response->json());
    }

    private function issueAnonToken(string $anonId): string
    {
        $token = 'fm_'.(string) Str::uuid();
        DB::table('auth_tokens')->insert([
            'token_hash' => hash('sha256', $token),
            'user_id' => null,
            'anon_id' => $anonId,
            'org_id' => 0,
            'role' => 'public',
            'meta_json' => null,
            'expires_at' => now()->addDay(),
            'revoked_at' => null,
            'last_used_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $token;
    }

    private function createOwnerAttempt(string $anonId): Attempt
    {
        $attempt = new Attempt;
        $attempt->forceFill([
            'org_id' => 0,
            'anon_id' => $anonId,
            'user_id' => null,
            'scale_code' => 'IQ_RAVEN',
            'scale_version' => 'v0.3',
            'region' => 'CN_MAINLAND',
            'locale' => 'zh-CN',
            'question_count' => 30,
            'client_platform' => 'phpunit',
            'started_at' => now(),
            'pack_id' => 'default',
            'dir_version' => 'IQ_INTELLIGENCE_QUOTIENT-CN-v0.3.0-DEMO',
            'content_package_version' => 'IQ_INTELLIGENCE_QUOTIENT-CN-v0.3.0-DEMO',
            'duration_ms' => 0,
            'answers_summary_json' => [
                'stage' => 'start',
                'meta' => [
                    'form_code' => 'IQ_OWNER_ORIGINAL_30',
                    'bank_id' => 'IQ_OWNER_ORIGINAL_30',
                    'question_delivery_mode' => 'current_question',
                    'question_delivery_contract' => 'attempt_current_question_v1',
                ],
            ],
        ]);
        $attempt->saveOrFail();

        return $attempt;
    }

    private function insertClaimEligibleIqNormAuthority(): void
    {
        DB::table('iq_norm_authorities')->insert([
            'id' => (string) Str::uuid(),
            'org_id' => 0,
            'scale_code' => 'IQ_INTELLIGENCE_QUOTIENT',
            'bank_id' => 'IQ_OWNER_ORIGINAL_30',
            'norm_table_version' => 'iq_owner30_norm_fixture_v1',
            'status' => 'production_normed',
            'population_key' => 'general_adult_online',
            'locale' => 'zh-CN',
            'sample_size' => 1200,
            'mean' => 15.0,
            'standard_deviation' => 5.0,
            'min_raw_score' => 0.0,
            'max_raw_score' => 30.0,
            'source_kind' => 'internal_calibration',
            'source_ref' => 'iq-owner30-runtime-bind-test-fixture',
            'license_verified' => true,
            'locked' => true,
            'effective_at' => now(),
            'retired_at' => null,
            'metadata' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * @return array<int,array{question_id:string,code:string}>
     */
    private function validAnswers(): array
    {
        $answers = [];
        for ($index = 1; $index <= 30; $index++) {
            $answers[] = [
                'question_id' => sprintf('IQOWNER30-Q%02d', $index),
                'code' => 'A',
            ];
        }

        return $answers;
    }

    /**
     * @return array<int,array{question_id:string,code:string}>
     */
    private function perfectAnswers(string $bankId = 'IQ_OWNER_ORIGINAL_30', int $count = 30): array
    {
        $path = base_path('../content_packages/default/CN_MAINLAND/zh-CN/IQ_INTELLIGENCE_QUOTIENT-CN-v0.3.0-DEMO/banks/IQ_OWNER_ORIGINAL_30/answer_key.json');
        if ($bankId === 'IQ_MERGED_40') {
            $path = resource_path('iq_merged40/banks/IQ_MERGED_40/answer_key.json');
        }
        if ($bankId === 'IQ_MIXED_52') {
            $path = resource_path('iq_mixed52/banks/IQ_MIXED_52/answer_key.json');
        }
        $doc = json_decode((string) file_get_contents($path), true);
        $this->assertIsArray($doc);

        $answers = [];
        foreach (($doc['answers'] ?? []) as $item) {
            $this->assertIsArray($item);
            $answers[] = [
                'question_id' => (string) ($item['question_id'] ?? ''),
                'code' => (string) ($item['correct_answer'] ?? ''),
            ];
        }

        $this->assertCount($count, $answers);

        return $answers;
    }

    private function assertPayloadHasNoPrivateIqFields(array $payload, string $path = '$'): void
    {
        $forbidden = [
            'answer_key',
            'answerKey',
            'answer_key_version',
            'answerKeyVersion',
            'correct_answer',
            'correctAnswer',
            'solution_rule',
            'solutionRule',
            'source_capture_urls',
            'sourceCaptureUrls',
            'asset_hashes',
            'assetHashes',
            'generator_metadata',
            'generatorMetadata',
            'provenance',
            'answer_key_status',
        ];

        foreach ($payload as $key => $value) {
            $this->assertNotContains($key, $forbidden, 'Forbidden IQ private field leaked at '.$path.'.'.$key);

            if (is_array($value)) {
                $this->assertPayloadHasNoPrivateIqFields($value, $path.'.'.$key);
            }
        }
    }

    private function assertOwnerOriginalQ1AssetsArePubliclyResolvable(array $item, ?string $expectedOrigin = null): void
    {
        $media = [
            'stem' => data_get($item, 'stem'),
        ];

        foreach (['A', 'B', 'C', 'D', 'E', 'F'] as $code) {
            $option = collect(data_get($item, 'options', []))
                ->first(static fn (array $candidate): bool => ($candidate['code'] ?? null) === $code);
            $this->assertIsArray($option, 'missing option '.$code);
            $media['option_'.$code] = $option;
        }

        foreach ($media as $label => $payload) {
            $this->assertIsArray($payload, $label.' media payload missing');
            $src = (string) data_get($payload, 'src');
            $publicUrl = (string) data_get($payload, 'public_url');

            $this->assertNotSame('', $src, $label.' src missing');
            $this->assertSame($src, $publicUrl, $label.' public_url should match src');
            $this->assertArrayNotHasKey('assets', $payload);
            if ($expectedOrigin !== null) {
                $this->assertStringStartsWith($expectedOrigin.'/api/v0.3/iq-owner-original-30/assets/iq_owner_original_30/q01/', $src);
            }
            $this->assertStringContainsString('/api/v0.3/iq-owner-original-30/assets/iq_owner_original_30/q01/', $src);
            $this->assertStringContainsString('attempt_id=', $src);
            $this->assertStringNotContainsString('139.224.130.204', $src);
            $this->assertStringNotContainsString(base_path(), $src);
            $this->assertStringNotContainsString('/private/', $src);
            $this->assertStringNotContainsString('../', $src);

            $assetResponse = $this->withHeaders([
                'Authorization' => 'Bearer '.$this->issueAnonToken($this->anonIdFromAttemptUrl($src)),
            ])->get($this->pathFromPublicUrl($src));
            $assetResponse->assertStatus(200);
            $assetResponse->assertHeader('X-Content-Type-Options', 'nosniff');
            $this->assertStringStartsWith('image/webp', (string) $assetResponse->headers->get('content-type'));
            $this->assertGreaterThan(0, $assetResponse->baseResponse->getFile()->getSize());
        }
    }

    private function pathFromPublicUrl(string $url): string
    {
        $path = parse_url($url, PHP_URL_PATH);
        $this->assertIsString($path);
        $this->assertStringStartsWith('/api/v0.3/iq-owner-original-30/assets/', $path);
        $query = parse_url($url, PHP_URL_QUERY);
        $this->assertIsString($query);

        return $path.'?'.$query;
    }

    private function anonIdFromAttemptUrl(string $url): string
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $attempt = Attempt::query()->findOrFail((string) ($query['attempt_id'] ?? ''));

        return (string) $attempt->anon_id;
    }
}
