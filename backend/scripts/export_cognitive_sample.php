<?php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
use App\Models\Attempt;
use App\Services\Assessment\Jung\CognitiveFunctionScorer;
use App\Services\Assessment\Jung\CognitiveProfile;
use App\Services\Assessment\Jung\CognitiveReport;
use App\Services\Assessment\Jung\JungBank;
use App\Services\Report\Pdf\CompleteAssessmentPdf;
use Illuminate\Contracts\Console\Kernel;

if (! $app->environment('local') || config('database.default') !== 'sqlite') {
    exit(2);
}
function calc($totals)
{
    $b = new JungBank(JungBank::FUNCTIONS);
    $a = [];
    $n = [];
    foreach ($b->data['items'] as $v) {
        $k = $v['dimension'];
        $x = $totals[$k];
        $n[$k] = ($n[$k] ?? 0) + 1;
        $a[] = ['question_id' => $v['id'], 'code' => (string) (intdiv($x, 8) + ($n[$k] <= $x % 8 ? 1 : 0))];
    }

    return (new CognitiveFunctionScorer)->score($a);
}
$r = calc(array_combine(JungBank::FUNCTION_DIMENSIONS, [36, 24, 28, 32, 20, 24, 16, 12]));
$o = ['profile' => CognitiveProfile::summary($r)];
$bank = json_decode(file_get_contents('content_assets/web_report/cognitive.editorial.v2.json'), true);
foreach (['en', 'zh-CN', 'zh-TW'] as $l) {
    $o['chapters'][$l] = CognitiveProfile::chapters($r, $l);
    $o['document'][$l] = CognitiveReport::make($r, $l, true);
    foreach ($bank['languages'][$l]['functions'] as $k => $x) {
        $pub[$l][$k] = array_intersect_key($x, array_flip(['title', 'signals', 'start', 'next', 'check', 'alt']));
    }
}
$w = $argv[1];
foreach (['sample' => $o, 'overview' => $pub] as $file => $body) {
    file_put_contents($w.'/components/cognitive/'.$file.'.json', json_encode($body, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
}
if (! isset($argv[2])) {
    exit;
}
foreach ($o['document'] as $l => $j) {
    $pdf = new CompleteAssessmentPdf;
    $at = new Attempt;
    $at->forceFill(['scale_code' => JungBank::FUNCTIONS, 'locale' => $l, 'question_count' => 64]);
    $body = $pdf->html($at, ['ok' => true, 'variant' => 'full', 'locked' => false, 'report' => ['jung' => $o]], $l);
    file_put_contents($w.'/public/reports/cognitive/'.($l === 'zh-CN' ? 'zh' : $l).'.pdf', $pdf->render($body));
}
