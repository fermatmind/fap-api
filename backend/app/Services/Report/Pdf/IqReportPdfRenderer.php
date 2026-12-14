<?php

declare(strict_types=1);

namespace App\Services\Report\Pdf;

use App\Services\Report\TaiwanResultCopy;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;

class IqReportPdfRenderer
{
    public const SURFACE_VERSION = 'iq.original30.full_pdf.v1';

    public const TAIWAN_COPY_VERSION = 'v1';

    private const TAIWAN_COPY = [
        '未提供' => '未提供',
        '原创30题矩阵推理报告' => '原創 30 題矩陣推理報告',
        '本题本表现' => '本題本表現',
        '实际用时（分:秒）：' => '實際作答時間（分:秒）：',
        '正确率描述本次题目表现，不代表人群排名。逻辑与言语未独立测量；未测不等于0分。用时仅在返回时显示，不是强制时限。' => '答對率描述本次作答的表現，不代表在人群中的排名。邏輯與語文能力未獨立測量，未測量不等於 0 分。系統有提供作答時間時才會顯示，該時間並非作答時限。',
        '已测类别的正确率' => '各已測類別的答對率',
        '图表范围：0-100%；不是能力百分位。' => '圖表範圍為 0–100% 的答對率，並非能力百分位。',
        '类别' => '類別',
        '正确题数 / 题数' => '答對題數 / 題數',
        '正确率' => '答對率',
        '逻辑 / 言语' => '邏輯 / 語文',
        '未独立测量' => '未獨立測量',
        '参照与适用范围' => '參照與適用範圍',
        '未提供合格参照分；有效正确数和本题本表现仍可阅读。缺失参照不表示零分。' => '未提供符合條件的參照分數，仍可查看有效答對題數和本題本的表現。缺少參照分數不代表得 0 分。',
        'Beta参考分' => 'Beta 參照分數',
        '推理标准分' => '推理標準分數',
        '模型参考百分位：' => '模型參照百分位：',
        '参考样本百分位：' => '參照樣本百分位：',
        '显示范围：' => '顯示範圍：',
        '参照来源 / 版本：' => '參照來源 / 版本：',
        '参考人群：' => '參照群體：',
        '作答质量与未知项' => '作答品質與未知項目',
        '作答质量：' => '作答品質：',
        '未解释的质量标记：' => '未提供解釋的品質標記：',
        '稳定性状态：' => '穩定性狀態：',
        '计分版本：' => '計分版本：',
        '质量说明缺失不表示质量良好；请结合实际作答条件阅读。' => '缺少品質說明不代表作答品質良好。請搭配實際作答情況解讀。',
        '解释限制' => '解讀限制',
        '正确率只描述本次题目表现。Beta设计参考分/模型百分位不是人口排名、正式IQ或门萨资格；合格常模解释也限本报告来源。未提供信息为未知，不由旧字段换算。' => '答對率僅描述本次題本表現。依設計基準推算的 Beta 參照分數與模型百分位，均不代表人群排名、正式 IQ 或門薩資格。符合條件的常模也只能依本報告所列來源解讀。未提供的資訊視為未知，不以舊欄位換算。',
        '中断、疲劳、图形显示及类似题型经验需由本人补充。逻辑、言语等未测能力不可推断；图表可访问性不证明等价非视觉智测。原题、答卷和答案键均不导出。' => '作答中斷、疲勞、圖形顯示狀況與類似題型的經驗，需由作答者自行補充。不得推論未測量的邏輯、語文等能力。圖表具備無障礙設計，並不表示已有等效的非視覺智力測驗。匯出的報告不含原始題目、作答內容或標準答案。',
        '视觉空间洞察' => '視覺空間洞察',
        '视觉空间模式推理' => '視覺空間模式推理',
        '数字规律推理' => '數字規律推理',
    ];

    public function render(array $view, ?string $displayLocale = null, ?TaiwanResultCopy $catalog = null): string
    {
        $dir = storage_path('framework/cache/mpdf');
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $pdf = new Mpdf(['mode' => 'utf-8', 'format' => 'A4', 'tempDir' => $dir,
            'autoScriptToLang' => true, 'autoLangToFont' => true,
            'default_font' => $view['locale'] === 'zh-CN' ? 'sun-exta' : 'dejavusans',
            'margin_left' => 18, 'margin_right' => 18, 'margin_top' => 18, 'margin_bottom' => 18]);
        $pdf->SetTitle($this->title($view, $displayLocale));
        $pdf->SetAuthor('FermatMind');
        $pdf->SetHTMLFooter('<div style="text-align:right;color:#64748b;font-size:9pt">FermatMind · {PAGENO} / {nbpg}</div>');
        $pdf->WriteHTML($this->html($view, $displayLocale, $catalog));

        return $pdf->Output('', Destination::STRING_RETURN);
    }

    private function title(array $view, ?string $displayLocale): string
    {
        if (in_array($view['total'], [40, 52], true)) {
            $total = (int) $view['total'];

            return match ($displayLocale ?? $view['locale']) {
                'zh-TW' => $total.' 題推理報告',
                'zh-CN' => $total.'题推理报告',
                default => $total.'-item reasoning report',
            };
        }

        return match ($displayLocale ?? $view['locale']) {
            'zh-TW' => self::TAIWAN_COPY['原创30题矩阵推理报告'],
            'zh-CN' => '原创30题矩阵推理报告',
            default => 'Original 30-item matrix reasoning report',
        };
    }

    public function html(array $v, ?string $displayLocale = null, ?TaiwanResultCopy $catalog = null): string
    {
        $zh = $v['locale'] === 'zh-CN';
        $taiwan = $zh && $displayLocale === 'zh-TW';
        $locale = $taiwan ? 'zh-TW' : $v['locale'];
        $l = static fn (string $a, string $b): string => $taiwan ? self::TAIWAN_COPY[$a] : ($zh ? $a : $b);
        $displayText = static fn (string $text): string => $taiwan
            ? (self::TAIWAN_COPY[$text] ?? ($catalog ?? new BigFiveTaiwanPdfCopy)->text($text))
            : $text;
        $unknown = $l('未提供', 'Not provided');
        $duration = $v['duration_ms'] === null ? $unknown : sprintf('%02d:%02d', (int) floor($v['duration_ms'] / 60000), (int) floor($v['duration_ms'] / 1000) % 60);
        $mixed = $v['total'] === 52;
        $mixedNote = match ($locale) {
            'en' => 'Each correct answer earns one point. The report describes performance on this form.',
            'zh-TW' => '每題答對計 1 分。報告呈現這次各題型的作答表現。',
            default => '每题答对计 1 分。报告呈现本次各题型的作答表现。',
        };
        $h = '<!doctype html><html lang="'.$locale.'"><head><meta charset="utf-8"><style>body{font-family:'.($zh ? 'sun-exta' : 'dejavusans').';color:#172b29;font-size:11pt;line-height:1.55}h1{font-size:25pt;color:#145344}h2{font-size:17pt;border-bottom:1px solid #bed8cf;padding-bottom:7px;page-break-after:avoid}h3{font-size:12pt;page-break-after:avoid}.note{background:#eff6f2;padding:12px}.metric{font-size:19pt;color:#145344}table{width:100%;border-collapse:collapse;margin:12px 0}td,th{padding:9px;border-bottom:1px solid #d5e3df;text-align:left}p{margin:8px 0}tr{page-break-inside:avoid}</style></head><body><p>FermatMind</p><h1>'
            .$this->escape($this->title($v, $displayLocale)).'</h1><h2>'.$l('本题本表现', 'Performance on this form').'</h2>'
            .'<p class="metric">'.$v['correct'].' / '.$v['total'].' · '.$this->escape($this->percent($v['percent'])).'</p><p>'.$l('实际用时（分:秒）：', 'Elapsed time (mm:ss): ').$duration.'</p>'
            .'<p class="note">'.($mixed ? $mixedNote : $l('正确率描述本次题目表现，不代表人群排名。逻辑与言语未独立测量；未测不等于0分。用时仅在返回时显示，不是强制时限。', 'Accuracy describes these items, not population rank. Logic and verbal ability were not separately measured; unmeasured is not zero. Elapsed time is shown only when supplied and is not a time limit.')).'</p>'
            .'<h2>'.$l('已测类别的正确率', 'Accuracy in the measured categories').'</h2><p>'.$l('图表范围：0-100%；不是能力百分位。', 'Chart range: 0-100% accuracy; not ability percentiles.').'</p>';
        foreach ($v['dimensions'] as $row) {
            $width = $row['percent'] * 4;
            $h .= '<p><b>'.$this->escape($displayText($row['label'])).'</b> · '.$row['correct'].'/'.$row['total'].' · '.$this->escape($this->percent($row['percent'])).'</p>'
                .'<svg width="450" height="22" viewBox="0 0 450 22"><rect x="0" y="3" width="400" height="13" fill="#e6eeeb"/><rect x="0" y="3" width="'.$width.'" height="13" fill="#247e65"/></svg>';
        }
        $h .= '<table><thead><tr><th>'.$l('类别', 'Category').'</th><th>'.$l('正确题数 / 题数', 'Correct / items').'</th><th>'.$l('正确率', 'Accuracy').'</th></tr></thead><tbody>';
        foreach ($v['dimensions'] as $row) {
            $h .= '<tr><td>'.$this->escape($displayText($row['label'])).'</td><td>'.$row['correct'].' / '.$row['total'].'</td><td>'.$this->escape($this->percent($row['percent'])).'</td></tr>';
        }
        foreach ($v['unmeasured_dimensions'] ?? [] as $label) {
            $h .= '<tr><td>'.$this->escape($displayText($label)).'</td><td colspan="2">'.$l('未独立测量', 'Not separately measured').'</td></tr>';
        }
        if (! $mixed) {
            $h .= '<tr><td>'.$l('逻辑 / 言语', 'Logic / verbal').'</td><td colspan="2">'.$l('未独立测量', 'Not separately measured').'</td></tr>';
        }
        $h .= '</tbody></table><pagebreak /><h2>'.$l('参照与适用范围', 'Reference and scope').'</h2>';
        $r = $v['reference'];
        if ($r === null) {
            $h .= '<p class="note">'.$l('未提供合格参照分；有效正确数和本题本表现仍可阅读。缺失参照不表示零分。', 'An eligible reference score was not provided. Valid correct-answer counts and form-specific performance remain readable. Missing references do not mean zero.').'</p>';
        } elseif ($r['kind'] === 'irt_reference') {
            $h .= '<h3>'.$l('模型估算参考分', 'Model-estimated reference score').'</h3>'
                .'<p>'.$l('基于 3PL-IRT 预设参数的参考量尺，尚无人群常模。', 'Reference scale based on preset 3PL-IRT parameters, without population norms.').'</p>';
            if ($r['label'] === null) {
                $h .= '<p>'.$l('本次作答暂不估算参考分。', 'A reference score is unavailable for this attempt.').'</p>';
            } else {
                $h .= '<p class="metric">'.$this->escape($r['label']).'</p>'
                    .'<p>'.$l('95% 模型估算区间：', '95% model interval: ').implode('–', $r['interval']).'</p>'
                    .'<p>'.$l('模型参考百分位：', 'Model-reference percentile: ').$this->escape($this->percent($r['percentile'])).'</p>';
                if ($r['status'] === 'caution') {
                    $h .= '<p>'.$l('单次估算波动较大，建议复测确认。', 'This estimate may vary. Consider retaking the test.').'</p>';
                }
            }
        } else {
            $beta = $r['kind'] === 'beta_reference';
            $title = $beta ? $l('Beta参考分', 'Beta reference score') : $l('推理标准分', 'Reasoning standard score');
            $h .= '<h3>'.$title.'</h3><p class="metric">'.$r['score'].'</p>'
                .'<p>'.($beta ? $l('模型参考百分位：', 'Model-reference percentile: ') : $l('参考样本百分位：', 'Reference-sample percentile: '))
                .($beta && $r['percentile'] >= 0.01 && $r['percentile'] <= 99.99 ? number_format($r['percentile'], 2, '.', '').'%' : $this->escape($this->percent($r['percentile']))).'</p>'
                .'<p>'.$l('显示范围：', 'Display range: ').$r['minimum'].'-'.$r['maximum'].'</p>'
                .'<svg width="450" height="32" viewBox="0 0 450 32"><rect x="0" y="10" width="400" height="12" fill="#e6eeeb"/><rect x="'.(($r['score'] - $r['minimum']) / ($r['maximum'] - $r['minimum']) * 394).'" y="4" width="6" height="24" fill="#247e65"/></svg>'
                .'<p>'.$l('参照来源 / 版本：', 'Reference source / versions: ').$this->escape($r['source'].' / '.$r['model_version'].($r['norm_version'] ? ' / '.$r['norm_version'] : '')).'</p>';
            if ($r['population'] !== null) {
                $h .= '<p>'.$l('参考人群：', 'Reference population: ').$this->escape($displayText($r['population'])).'</p>';
            }
        }
        $h .= '<h2>'.$l('作答质量与未知项', 'Response quality and unknowns').'</h2><p>'.$l('作答质量：', 'Response quality: ').$this->escape($v['quality'] ?? $unknown).'</p>';
        foreach ($v['quality_flags'] as $flag) {
            $h .= '<p>'.$this->escape($flag).'</p>';
        }
        if ($v['other_quality_flags'] > 0) {
            $h .= '<p>'.$l('未解释的质量标记：', 'Uninterpreted quality flags: ').$v['other_quality_flags'].'</p>';
        }
        $h .= '<p>'.$l('稳定性状态：', 'Stability status: ').$this->escape($v['stability'] ?? $unknown).'</p><p>'.$l('计分版本：', 'Scoring version: ').$this->escape($v['scoring_version'] ?? $unknown).'</p>'
            .'<p>'.$l('质量说明缺失不表示质量良好；请结合实际作答条件阅读。', 'Missing quality information does not establish good response quality; consider the conditions of this attempt.').'</p>'
            .'<h2>'.$l('解释限制', 'Interpretation limits').'</h2><p>'.$l('正确率只描述本次题目表现。Beta设计参考分/模型百分位不是人口排名、正式IQ或门萨资格；合格常模解释也限本报告来源。未提供信息为未知，不由旧字段换算。', 'Accuracy describes this form only. Designed Beta scores/model percentiles are not population ranks, formal IQ or Mensa eligibility. Eligible normative interpretation is limited to this report’s source. Missing information is unknown and is not derived from legacy fields.').'</p>'
            .($mixed ? '' : '<p>'.$l('中断、疲劳、图形显示及类似题型经验需由本人补充。逻辑、言语等未测能力不可推断；图表可访问性不证明等价非视觉智测。原题、答卷和答案键均不导出。', 'The user may add interruptions, fatigue, display issues and similar-task experience. Do not infer unmeasured logic or verbal ability. Accessible charts do not establish an equivalent nonvisual test. No questions, responses or answer keys are exported.').'</p>')
            .'</body></html>';

        return $h;
    }

    private function percent(float $value): string
    {
        if ($value > 0 && $value < 0.01) {
            return '<0.01%';
        }
        if ($value > 99.99 && $value < 100) {
            return '>99.99%';
        }

        return rtrim(rtrim(number_format($value, $value < 1 || $value > 99 ? 2 : 1, '.', ''), '0'), '.').'%';
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
