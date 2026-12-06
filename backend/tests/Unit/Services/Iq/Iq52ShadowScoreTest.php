<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Iq;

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
