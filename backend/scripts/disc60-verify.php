<?php

declare(strict_types=1);

use App\Services\Assessment\DiscLikertScorer;
use App\Services\Assessment\DiscReport;

require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/bootstrap/app.php';

function checkDisc(bool $condition, string $reason): void
{
    if (! $condition) {
        throw new RuntimeException($reason);
    }
}

$axes = DiscLikertScorer::AXES;
$profiles = array_column((new DiscReport)->source()['profiles'], 'id');
$empty = array_fill_keys($profiles, 0);
checkDisc(count($empty) === 15, 'Unexpected legacy profile set');
$ids = [];
for ($mask = 1; $mask < 16; $mask++) {
    $letters = [];
    foreach ($axes as $i => $axis) {
        if (($mask & (1 << $i)) !== 0) {
            $letters[] = strtolower($axis);
        }
    }
    $ids[$mask] = (count($letters) === 1 ? 'single-' : 'tied-').implode('-', $letters);
    checkDisc(isset($empty[$ids[$mask]]), 'Missing legacy ID');
}

// Independent integer oracle, including all permutations of every raw tuple.
if (! in_array('--simulation-only', $argv, true)) {
    $hits = $empty;
    $range = range(15, 75);
    foreach ($range as $d) {
        foreach ($range as $i) {
            foreach ($range as $s) {
                foreach ($range as $c) {
                    $raw = ['D' => $d, 'I' => $i, 'S' => $s, 'C' => $c];
                    $result = DiscLikertScorer::classify($raw);
                    $m = max($raw);
                    $mask = 0;
                    $winners = $leaders = [];
                    foreach ($axes as $bit => $axis) {
                        if ($raw[$axis] === $m) {
                            $winners[] = $axis;
                        }
                        if ($raw[$axis] >= $m - 3) {
                            $mask |= 1 << $bit;
                            $leaders[] = $axis;
                        }
                    }
                    checkDisc($result['profile_id'] === $ids[$mask] && $winners === $result['exact_leaders']
                        && $leaders === $result['interpretation_leaders'], 'Mismatch '.implode(',', $raw));
                    $hits[$result['profile_id']]++;
                }
            }
        }
    }
    checkDisc(min($hits) > 0 && array_sum($hits) === 61 ** 4, 'Incomplete classification');
    echo json_encode(['exhaustive' => array_sum($hits), 'ids' => $hits], JSON_THROW_ON_ERROR)."\n";
}
if (in_array('--exhaustive-only', $argv, true)) {
    exit;
}

function gaussianDisc(): float
{
    return sqrt(-2 * log((mt_rand() + 1) / (mt_getrandmax() + 2))) * cos(2 * M_PI * mt_rand() / mt_getrandmax());
}

$scorer = new DiscLikertScorer;
$items = $scorer->questions();
$seed = 20261212;
mt_srand($seed);
$offset = array_map(fn () => .18 * gaussianDisc(), $items);
echo json_encode(['synthetic' => true, 'seed' => $seed, 'bank_sha256' => hash_file('sha256', base_path('content_assets/web_report/disc60.json'))], JSON_THROW_ON_ERROR)."\n";
// Hypothetical dispersion, common behavior, pair-specific covariance and response bias.
foreach (['low' => [.3, .4, 0, 0], 'medium' => [.6, .35, .15, 0], 'high' => [.9, .2, .3, 0], 'acquiescent' => [.6, .35, .15, .85]] as $label => [$sd, $shared, $pair, $bias]) {
    $counts = array_fill(2, 4, $empty);
    for ($person = 0; $person < 10000; $person++) {
        $common = $shared * gaussianDisc();
        $pairShift = $pair * gaussianDisc();
        foreach ($axes as $a => $axis) {
            $trait[$axis] = $common + $sd * gaussianDisc() + ($a < 2 ? $pairShift : -$pairShift);
        }
        $answers = [];
        foreach ($items as $i => $item) {
            $value = 3 + $bias + $offset[$i] + ($item['reverse'] ? -1 : 1) * $trait[$item['direction']] + gaussianDisc();
            $answers[$item['id']] = (string) min(5, max(1, round($value)));
        }
        $score = $scorer->score($answers);
        $raw = $score['raw_sums'];
        $m = max($raw);
        foreach ([2, 3, 4, 5] as $threshold) {
            $mask = 0;
            foreach ($axes as $bit => $axis) {
                if ($raw[$axis] >= $m - $threshold) {
                    $mask |= 1 << $bit;
                }
            }
            $counts[$threshold][$ids[$mask]]++;
            checkDisc($threshold !== 3 || $ids[$mask] === $score['profile_id'], 'Simulation mismatch');
        }
    }
    foreach ($counts as $threshold => $buckets) {
        $pct = array_fill(0, 4, 0);
        foreach ($buckets as $id => $n) {
            $pct[substr_count($id, '-') - 1] += $n;
        }
        echo json_encode(['scenario' => $label, 'threshold' => $threshold, 'percent' => array_map(fn ($n) => $n / 100, $pct), 'ids' => $buckets], JSON_THROW_ON_ERROR)."\n";
    }
}

foreach (['middle' => ['3'], 'straight' => ['4'], 'extremes' => ['1', '5']] as $label => $choices) {
    $answers = [];
    foreach ($items as $i => $item) {
        $answers[$item['id']] = $choices[$i % count($choices)];
    }
    $score = $scorer->score($answers, 250000);
    echo json_encode(['control' => $label, 'profile' => $score['profile_id'], 'quality' => $score['quality']], JSON_THROW_ON_ERROR)."\n";
}
