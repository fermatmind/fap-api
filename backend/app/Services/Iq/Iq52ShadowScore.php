<?php

declare(strict_types=1);

namespace App\Services\Iq;

final class Iq52ShadowScore
{
    public const VERSION = 'iq52-irt-v1.1';

    private const DIFFICULTIES = [1 => -1.0, 0.0, 0.8, 1.8, 2.3];

    private const DISCRIMINATIONS = [
        'VSPR' => 1.25, 'NPR' => 1.15, 'LGR' => 1.15, 'VSI' => 1.10,
        'WMR' => 0.90, 'PLN' => 0.85, 'ATN' => 0.80, 'VRB' => 1.05,
    ];

    private const DOMAINS = [
        'VSPR' => 'fluid', 'NPR' => 'fluid', 'LGR' => 'fluid', 'VSI' => 'spatial',
        'WMR' => 'executive', 'PLN' => 'executive', 'ATN' => 'executive', 'VRB' => 'verbal',
    ];

    public function calculate(array $score, array $answers, int $durationMs): ?array
    {
        $beta = $score['beta_reference']['display_score'] ?? null;
        if (($score['bank_id'] ?? null) !== IqOwnerOriginal30BankService::MIXED52_FORM_CODE || ! is_int($beta)) {
            return null;
        }

        $bank = (new IqOwnerOriginal30BankService)->forRequest(IqOwnerOriginal30BankService::MIXED52_FORM_CODE);
        $definitions = $bank->shadowItemDefinitions();
        $scored = array_column($score['items'], null, 'question_id');
        $answersById = array_column($answers, null, 'question_id');
        if (count($scored) !== 52 || count($definitions) !== 52) {
            return null;
        }

        $responses = [];
        $parameters = [];
        $domains = [];
        $optionCounts = [];
        $timedCount = 0;
        $fastCount = 0;
        $totalCorrect = 0;
        foreach ($definitions as $item) {
            $qid = $item['question_id'];
            $response = $scored[$qid] ?? null;
            if ($response === null || $item['item_id'] !== $response['item_id']) {
                return null;
            }

            $selected = $response['selected_code'];
            $correct = $response['is_correct'];
            $elapsed = filter_var($answersById[$qid]['elapsed_ms'] ?? null, FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 0, 'max_range' => 86400000, 'default' => null],
            ]);
            $optionsCount = $item['options_count'];
            $b = self::DIFFICULTIES[$item['difficulty']] ?? null;
            if ($optionsCount < 2 || $b === null) {
                return null;
            }

            $a = $optionsCount === 2 ? 0.65 : self::DISCRIMINATIONS[$item['dimension']];
            $parameters[] = [$a, $b, 1 / $optionsCount, $correct];
            $responses[] = [
                'item_id' => $item['item_id'],
                'is_correct' => $correct,
                'selected_option' => $selected,
                'elapsed_ms' => $elapsed,
            ];
            $domain = self::DOMAINS[$item['dimension']];
            $domains[$domain] ??= ['correct' => 0, 'total' => 0];
            $domains[$domain]['correct'] += (int) $correct;
            $domains[$domain]['total']++;
            $totalCorrect += (int) $correct;
            $optionCounts[$selected] = ($optionCounts[$selected] ?? 0) + 1;
            $timedCount += (int) ($elapsed !== null);
            $fastCount += (int) ($elapsed !== null && $elapsed < 1500);
        }
        foreach ($domains as &$domain) {
            $domain['accuracy'] = $domain['correct'] / $domain['total'];
        }
        unset($domain);

        $flags = [];
        if ($durationMs < 180000 || $fastCount / 52 > 0.4) {
            $flags[] = 'too_fast';
        }
        if (max($optionCounts) / 52 >= 0.7) {
            $flags[] = 'straight_lining';
        }
        $invalid = $flags !== [] || $totalCorrect <= 12;
        if ($totalCorrect <= 15) {
            $flags[] = 'near_chance';
        }
        if ($timedCount < 52) {
            $flags[] = 'item_timing_incomplete';
        }

        [$theta, $se] = $this->estimate($parameters);
        $raw = 100 + 15 * $theta;
        // This interval describes the preset model's posterior uncertainty.
        $margin = 1.96 * 15 * $se;

        return [
            'scoring_shadow_version' => self::VERSION,
            'beta_score' => $beta,
            'v11_theta' => $theta,
            'v11_se' => $se,
            'v11_iq_raw' => $raw,
            'v11_iq_display' => $invalid ? null : $this->formatScore($raw),
            'v11_ci95' => [(int) round($raw - $margin), (int) round($raw + $margin)],
            'validity_status' => $invalid ? 'invalid' : ($totalCorrect <= 15 ? 'caution' : 'valid'),
            'validity_flags' => $flags,
            'duration_ms' => $durationMs,
            'total_correct' => $totalCorrect,
            'domains' => $domains,
            'items' => $responses,
        ];
    }

    public function reference(?array $snapshot): array
    {
        $label = $snapshot['v11_iq_display'] ?? null;
        $status = $snapshot['validity_status'] ?? 'unavailable';

        return [
            'model_version' => self::VERSION,
            'status' => $status,
            'display_score' => $label,
            'interval95' => $label === null ? null : $snapshot['v11_ci95'],
            'model_percentile' => $label === null ? null : max(0.1, min(99.9, 100 * IqBetaReferenceScore::normalCdf($snapshot['v11_theta']))),
        ];
    }

    private function formatScore(float $raw): string
    {
        if ($raw < 70) {
            return '<70';
        }

        return $raw > 145 ? '145+' : (string) round($raw);
    }

    /** @return array{float, float} Posterior mean and standard deviation. */
    private function estimate(array $items): array
    {
        $logWeights = [];
        for ($i = -40; $i <= 40; $i++) {
            $theta = $i / 10;
            $logWeight = -0.5 * $theta ** 2;
            foreach ($items as [$a, $b, $c, $correct]) {
                $probability = $c + (1 - $c) / (1 + exp(-$a * ($theta - $b)));
                $logWeight += $correct ? log($probability) : log1p(-$probability);
            }
            $logWeights[$i] = $logWeight;
        }

        $peak = max($logWeights);
        $weights = array_map(static fn (float $weight): float => exp($weight - $peak), $logWeights);
        $total = array_sum($weights);
        $mean = 0.0;
        foreach ($weights as $i => $weight) {
            $mean += $weight * ($i / 10) / $total;
        }
        $variance = 0.0;
        foreach ($weights as $i => $weight) {
            $variance += $weight * (($i / 10) - $mean) ** 2 / $total;
        }

        return [$mean, sqrt($variance)];
    }
}
