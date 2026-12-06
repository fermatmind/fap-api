<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Iq;

use App\Services\Assessment\Drivers\IqTestDriver;
use App\Services\Iq\Iq52ShadowScore;
use App\Services\Iq\IqOwnerOriginal30BankService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class Iq52ShadowScoreTest extends TestCase
{
    #[DataProvider('cases')]
    public function test_shadow_reference_and_validity(
        array $target,
        int $beta,
        int $duration,
        ?int $elapsed,
        bool $sameOption,
        string $status,
        array $flags,
        float $expectedRaw
    ): void {
        $bank = (new IqOwnerOriginal30BankService)->forRequest('IQ_MIXED_52');
        $definitions = $bank->shadowItemDefinitions();
        $this->assertSame([2 => 1, 4 => 29, 5 => 6, 6 => 16], $this->optionCounts($definitions));
        $this->assertCount(1, array_filter($definitions, static fn (array $item): bool => $item['difficulty'] === 5));

        $items = [];
        $answers = [];
        foreach ($definitions as $index => $item) {
            $dimension = $item['dimension'];
            $correct = ($target[$dimension] ?? 0) > 0;
            if ($correct) {
                $target[$dimension]--;
            }
            $selected = $sameOption ? 'A' : ($index % 2 === 0 ? 'A' : 'B');
            $items[] = [
                'item_id' => $item['item_id'],
                'question_id' => $item['question_id'],
                'is_correct' => $correct,
                'selected_code' => $selected,
            ];
            $answers[] = ['question_id' => $item['question_id'], 'elapsed_ms' => $elapsed];
        }

        $shadow = (new Iq52ShadowScore)->calculate([
            'bank_id' => 'IQ_MIXED_52',
            'items' => $items,
            'beta_reference' => ['display_score' => $beta],
        ], $answers, $duration);

        $this->assertSame('iq52-irt-v1.1', $shadow['scoring_shadow_version']);
        $this->assertSame($beta, $shadow['beta_score']);
        $this->assertSame($status, $shadow['validity_status']);
        $this->assertSame($flags, $shadow['validity_flags']);
        $this->assertCount(52, $shadow['items']);
        $this->assertSame($elapsed, $shadow['items'][0]['elapsed_ms']);
        $this->assertSame($items[0]['selected_code'], $shadow['items'][0]['selected_option']);
        $this->assertSame($items[0]['is_correct'], $shadow['items'][0]['is_correct']);
        $this->assertSame($items[0]['item_id'], $shadow['items'][0]['item_id']);
        $this->assertEqualsWithDelta($expectedRaw, $shadow['v11_iq_raw'], 0.0001);
        $this->assertGreaterThan(0, $shadow['v11_se']);
        $this->assertGreaterThan($shadow['v11_ci95'][0], $shadow['v11_ci95'][1]);
        $this->assertSame($status === 'invalid', $shadow['v11_iq_display'] === null);
        $this->assertSame([29, 8, 10, 5], array_map(static fn ($key) => $shadow['domains'][$key]['total'], ['fluid', 'spatial', 'executive', 'verbal']));
    }

    public function test_200_synthetic_answer_sheets_against_the_live_bank(): void
    {
        $bank = (new IqOwnerOriginal30BankService)->forRequest('IQ_MIXED_52');
        $spec = $bank->runtimeScoringSpec();
        $optionCounts = array_column($bank->shadowItemDefinitions(), 'options_count', 'question_id');
        $random = new \Random\Randomizer(new \Random\Engine\Mt19937(52011));
        $driver = new IqTestDriver;
        $model = new Iq52ShadowScore;
        $statusCounts = ['valid' => 0, 'caution' => 0, 'invalid' => 0];

        for ($i = 0; $i < 200; $i++) {
            $target = $i < 160 ? $i % 53 : $random->getInt(20, 50);
            $correctItems = array_fill_keys(array_slice($random->shuffleArray(array_keys($spec['items'])), 0, $target), true);
            $answers = [];
            foreach ($spec['items'] as $index => $item) {
                $id = $item['question_id'];
                $correct = $item['correct_answer'];
                $options = array_slice(['A', 'B', 'C', 'D', 'E', 'F'], 0, $optionCounts[$id]);
                $distractors = array_values(array_diff($options, [$correct]));
                $answers[] = [
                    'question_id' => $id,
                    'code' => isset($correctItems[$index]) ? $correct : $distractors[$random->getInt(0, count($distractors) - 1)],
                    'elapsed_ms' => $i >= 180 && $index < 21 ? 1000 : 5300,
                ];
            }
            $duration = $i >= 160 && $i < 180 ? 179999 : 252000;
            $scored = $driver->score($answers, $spec, ['duration_ms' => $duration]);
            $snapshot = $model->calculate($scored->normedJson, $answers, $duration);
            $this->assertNotNull($snapshot);
            $this->assertSame($target, $snapshot['total_correct']);
            $reference = $model->reference($snapshot);
            $status = $i >= 160 || $target <= 12 ? 'invalid' : ($target <= 15 ? 'caution' : 'valid');
            $this->assertSame($status, $reference['status'], "Synthetic submission {$i}");
            $statusCounts[$status]++;

            if ($status === 'invalid') {
                $this->assertNull($reference['display_score']);
                $this->assertNull($reference['interval95']);
                $this->assertNull($reference['model_percentile']);
            } else {
                $this->assertMatchesRegularExpression('/^(<70|[0-9]{2,3}|145\+)$/', $reference['display_score']);
                $this->assertLessThan($reference['interval95'][1], $reference['interval95'][0]);
                $this->assertGreaterThanOrEqual(0.1, $reference['model_percentile']);
                $this->assertLessThanOrEqual(99.9, $reference['model_percentile']);
            }
        }

        $this->assertSame(['valid' => 111, 'caution' => 9, 'invalid' => 80], $statusCounts);
    }

    public static function cases(): array
    {
        $a = ['VSPR' => 10, 'VSI' => 6, 'NPR' => 5, 'LGR' => 4, 'WMR' => 3, 'PLN' => 2, 'ATN' => 1, 'VRB' => 3];
        $b = ['VSPR' => 3, 'VSI' => 2, 'NPR' => 1, 'LGR' => 1, 'WMR' => 2, 'ATN' => 1, 'VRB' => 3];
        $perfect = ['VSPR' => 14, 'VSI' => 8, 'NPR' => 8, 'LGR' => 7, 'WMR' => 4, 'PLN' => 3, 'ATN' => 3, 'VRB' => 5];

        return [
            'sample A synthetic pattern' => [$a, 115, 252000, 4000, false, 'valid', [], 109.54628597],
            'sample B synthetic pattern' => [$b, 86, 180000, 1500, false, 'caution', ['near_chance'], 78.8904281],
            'fast items despite slow total' => [$b, 86, 252000, 500, false, 'invalid', ['too_fast', 'near_chance'], 78.8904281],
            'fast total despite slow items' => [$b, 86, 179999, 4000, false, 'invalid', ['too_fast', 'near_chance'], 78.8904281],
            'all A despite score above chance' => [$a, 115, 252000, 4000, true, 'invalid', ['straight_lining'], 109.54628597],
            'perfect' => [$perfect, 145, 252000, 4000, false, 'valid', [], 145.91989366],
            'missing timing and low score' => [[], 73, 252000, null, false, 'invalid', ['near_chance', 'item_timing_incomplete'], 57.15546129],
        ];
    }

    private function optionCounts(array $definitions): array
    {
        $counts = array_count_values(array_column($definitions, 'options_count'));
        ksort($counts);

        return $counts;
    }
}
