<?php

declare(strict_types=1);

namespace Tests\Feature\Content;

use App\Services\Assessment\Drivers\IqTestDriver;
use App\Services\Iq\IqOwnerOriginal30BankService;
use App\Services\Iq\IqResultPayloadRedactor;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class IqOwnerOriginal30PrivateScoringTest extends TestCase
{
    private function bankDir(): string
    {
        return base_path('../content_packages/default/CN_MAINLAND/zh-CN/IQ_INTELLIGENCE_QUOTIENT-CN-v0.3.0-DEMO/banks/IQ_OWNER_ORIGINAL_30');
    }

    private function readJson(string $file): array
    {
        $payload = json_decode((string) file_get_contents($this->bankDir().'/'.$file), true);
        $this->assertIsArray($payload);

        return $payload;
    }

    #[Test]
    public function private_answer_key_and_scoring_spec_are_present_and_runtime_bound(): void
    {
        $manifest = $this->readJson('manifest.json');
        $answerKey = $this->readJson('answer_key.json');
        $scoring = $this->readJson('scoring_spec.json');

        $this->assertSame('IQ_OWNER_ORIGINAL_30', $manifest['bank_id']);
        $this->assertSame('answer_key.json', $manifest['files']['answer_key']);
        $this->assertSame('scoring_spec.json', $manifest['files']['scoring_spec']);
        $this->assertTrue($manifest['runtime_bound']);
        $this->assertFalse($manifest['public_payload_policy']['may_emit_answer_key']);
        $this->assertFalse($answerKey['public_payload']);
        $this->assertSame('backend_only_never_emit_to_public_api', $answerKey['storage_policy']);
        $this->assertCount(30, $answerKey['answers']);
        $this->assertSame(30, $scoring['raw_score']['max']);
        $this->assertSame(1, $scoring['raw_score']['correct_item_value']);
        $this->assertFalse($scoring['norm_policy']['iq_claims_enabled']);
        $this->assertTrue($scoring['runtime_binding']['enabled']);
        $this->assertSame('backend_private_answer_key', $scoring['runtime_binding']['mode']);
    }

    #[Test]
    public function runtime_scoring_spec_matches_driver_contract_without_becoming_public_payload(): void
    {
        $spec = app(IqOwnerOriginal30BankService::class)->runtimeScoringSpec();

        $this->assertSame('IQ_OWNER_ORIGINAL_30', data_get($spec, 'item_bank.bank_id'));
        $this->assertSame('scored', $spec['scoring_mode'] ?? null);
        $this->assertSame('unavailable', $spec['norm_table_version'] ?? null);
        $this->assertFalse((bool) data_get($spec, 'norm_policy.iq_claims_enabled'));
        $this->assertFalse((bool) data_get($spec, 'public_payload_policy.may_emit_answer_key'));
        $this->assertCount(30, $spec['items'] ?? []);

        foreach (($spec['items'] ?? []) as $item) {
            $this->assertContains($item['correct_answer'] ?? null, ['A', 'B', 'C', 'D', 'E', 'F']);
            $this->assertContains($item['dimension'] ?? null, ['VSPR', 'VSI', 'NPR']);
            $this->assertNotEmpty($item['item_family'] ?? '');
            $this->assertNotEmpty($item['difficulty_level'] ?? '');
            $this->assertNotEmpty($item['solution_rule'] ?? '');
            $this->assertNotEmpty($item['distractor_logic'] ?? '');
            $this->assertNotEmpty($item['assets'] ?? []);
            $this->assertNotEmpty($item['asset_hashes'] ?? []);
            $this->assertNotEmpty($item['generator_metadata'] ?? []);
        }
    }

    #[Test]
    public function answer_key_covers_every_item_without_exposing_correct_answers_in_items(): void
    {
        $items = $this->readJson('items.json')['items'] ?? [];
        $answers = $this->readJson('answer_key.json')['answers'] ?? [];
        $this->assertCount(30, $items);
        $this->assertCount(30, $answers);

        foreach ($items as $index => $item) {
            $itemId = sprintf('IQ_OWNER_ORIGINAL_30_%02d', $index + 1);
            $this->assertSame($itemId, $item['item_id'] ?? null);
            $this->assertSame('private_backend_answer_key_available', $item['answer_key_status'] ?? null);
            $this->assertArrayHasKey($itemId, $answers);
            $this->assertSame($item['question_id'] ?? null, $answers[$itemId]['question_id'] ?? null);
            $this->assertContains($answers[$itemId]['correct_answer'] ?? null, ['A', 'B', 'C', 'D', 'E', 'F']);
            $this->assertPayloadHasNoPrivateIqFields($item);
        }
    }

    #[Test]
    public function public_items_include_only_v1_safe_dimension_aliases(): void
    {
        $items = $this->readJson('items.json')['items'] ?? [];
        $this->assertCount(30, $items);

        $allowed = [
            'matrix_reasoning',
            'visual_reasoning',
            'pattern_recognition',
            'spatial_reasoning',
        ];
        $forbidden = [
            implode('_', ['working', 'memory']),
            implode('_', ['processing', 'speed']),
            implode('_', ['quantitative', 'reasoning']),
            implode('_', ['verbal', 'comprehension']),
        ];

        foreach ($items as $index => $item) {
            $aliases = $item['safe_dimension_aliases'] ?? null;
            $this->assertIsArray($aliases, 'missing safe aliases for item '.($index + 1));
            $this->assertNotEmpty($aliases, 'empty safe aliases for item '.($index + 1));
            $this->assertSame(array_values(array_unique($aliases)), $aliases);

            foreach ($aliases as $alias) {
                $this->assertContains($alias, $allowed);
                $this->assertNotContains($alias, $forbidden);
            }
        }
    }

    #[Test]
    public function redacted_public_payload_contains_no_answer_key_or_solution_fields(): void
    {
        $items = $this->readJson('items.json')['items'] ?? [];
        $this->assertNotEmpty($items);

        $redacted = IqResultPayloadRedactor::redactAnswerKeys([
            'scale_code' => 'IQ_INTELLIGENCE_QUOTIENT',
            'bank_id' => 'IQ_OWNER_ORIGINAL_30',
            'answer_key_version' => 'owner_original_30_answer_key_2026_06_23',
            'items' => [$items[0]],
            'answer_key' => $this->readJson('answer_key.json'),
            'scoring_spec' => $this->readJson('scoring_spec.json'),
        ]);

        $this->assertSame('IQ_OWNER_ORIGINAL_30', $redacted['bank_id'] ?? null);
        $this->assertPayloadHasNoPrivateIqFields($redacted);
    }

    #[Test]
    public function corrected_private_answers_are_used_by_runtime_scoring(): void
    {
        $spec = app(IqOwnerOriginal30BankService::class)->runtimeScoringSpec();
        $answerKey = $this->readJson('answer_key.json');
        $this->assertSame('owner_original_30_answer_key_2026_12_02', $answerKey['answer_key_version']);
        $this->assertSame($answerKey['answer_key_version'], $spec['answer_key_version']);

        $corrections = [
            5 => ['old' => 'E', 'correct' => 'A'],
            9 => ['old' => 'E', 'correct' => 'A'],
            10 => ['old' => 'F', 'correct' => 'E'],
            18 => ['old' => 'E', 'correct' => 'A'],
            24 => ['old' => 'C', 'correct' => 'E'],
            26 => ['old' => 'D', 'correct' => 'F'],
        ];
        $answers = [];
        $obsoleteAnswers = [];
        foreach ($spec['items'] as $index => $item) {
            $correction = $corrections[$index + 1] ?? null;
            if ($correction !== null) {
                $this->assertSame($correction['correct'], $item['correct_answer']);
            }
            $answers[] = ['question_id' => $item['question_id'], 'code' => $item['correct_answer']];
            $obsoleteAnswers[] = [
                'question_id' => $item['question_id'],
                'code' => $correction['old'] ?? $item['correct_answer'],
            ];
        }

        $driver = new IqTestDriver;
        $context = ['duration_ms' => 600000];
        $result = $driver->score($answers, $spec, $context);
        $this->assertSame(30.0, $result->rawScore);
        $this->assertSame(30.0, $result->finalScore);
        $this->assertSame(30, $result->normedJson['correct_count']);
        $this->assertSame(30, $result->normedJson['expected_item_count']);
        $this->assertSame(100.0, 100.0 * $result->rawScore / $result->normedJson['expected_item_count']);
        $this->assertSame($answerKey['answer_key_version'], $result->normedJson['answer_key_version']);

        $this->assertSame('IQOWNER30-Q05', $answers[4]['question_id']);
        $this->assertSame('IQOWNER30-Q05', $result->normedJson['items'][4]['question_id']);
        $this->assertTrue($result->normedJson['items'][4]['is_correct']);
        $answers[4]['code'] = 'E';
        $incorrect = $driver->score($answers, $spec, $context);
        $this->assertFalse($incorrect->normedJson['items'][4]['is_correct']);
        $this->assertSame(29.0, $incorrect->rawScore);
        $this->assertSame(24.0, $driver->score($obsoleteAnswers, $spec, $context)->rawScore);
        $this->assertPayloadHasNoPrivateIqFields(IqResultPayloadRedactor::redactAnswerKeys($result->toArray()));
    }

    #[Test]
    public function second_question_has_six_distinct_assets_with_matching_runtime_hashes(): void
    {
        $item = $this->readJson('items.json')['items'][1];
        $hashes = [];
        foreach ($item['options'] as $option) {
            $path = base_path('../content_packages/default/CN_MAINLAND/zh-CN/IQ_INTELLIGENCE_QUOTIENT-CN-v0.3.0-DEMO/'.$option['assets']['image']);
            $hash = 'sha256:'.hash_file('sha256', $path);
            $this->assertSame($hash, $option['sha256']);
            $this->assertSame($hash, $item['asset_hashes']['options'][$option['code']]);
            $dimensions = getimagesize($path);
            $this->assertSame(296, $dimensions[0]);
            $this->assertSame(168, $dimensions[1]);
            $hashes[] = $hash;
        }
        $this->assertCount(6, array_unique($hashes));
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
            'distractor_logic',
            'distractorLogic',
            'generator_metadata',
            'generatorMetadata',
        ];

        foreach ($payload as $key => $value) {
            $this->assertNotContains($key, $forbidden, 'Forbidden IQ private field leaked at '.$path.'.'.$key);

            if (is_array($value)) {
                $this->assertPayloadHasNoPrivateIqFields($value, $path.'.'.$key);
            }
        }
    }
}
