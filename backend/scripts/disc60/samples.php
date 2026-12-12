<?php

// Run from backend. Supply a path to the web samples JSON to verify parity.
use App\Services\Assessment\DiscLikertScorer;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$engine = new DiscLikertScorer;
$samples = $answers = [];
foreach (json_decode(file_get_contents(base_path('content_assets/web_report/disc.json')), true)['profiles'] as $profile) {
    $id = $profile['id'];
    $letters = array_map('strtoupper', array_slice(explode('-', $id), 1));
    $totals = ['D' => 49, 'I' => 53, 'S' => 43, 'C' => 51];
    foreach ($letters as $i => $axis) {
        $totals[$axis] = count($letters) === 4 ? 57 - $i : 65 - ($i === 0 ? 0 : 3);
    }
    $n = array_fill_keys(DiscLikertScorer::AXES, 0);
    foreach ($engine->questions() as $item) {
        $axis = $item['direction'];
        $total = $totals[$axis];
        $value = intdiv($total, 15) + (int) (($n[$axis]++ * 7) % 15 < $total % 15);
        $answers[$id][$item['id']] = (string) ($item['reverse'] ? 6 - $value : $value);
    }
    $score = $engine->score($answers[$id], 360000);
    if ($score['profile_id'] !== $id || $score['raw_sums'] !== $totals) {
        throw new LogicException($id);
    }
    $samples[$id] = $score;
}
if (isset($argv[1]) && json_decode(file_get_contents($argv[1]), true) !== $samples) {
    throw new LogicException('Web sample drift');
}
echo json_encode(in_array('--answers', $argv, true) ? $answers : $samples, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n";
