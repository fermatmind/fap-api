<?php

declare(strict_types=1);

namespace App\Services\Assessment\Jung;

final class CognitiveProfile
{
    /** Derive only from the saved v1 projection, including historical attempts. */
    public static function summary(array $projection): array
    {
        $scores = [];
        foreach (JungBank::FUNCTION_DIMENSIONS as $key) {
            $value = $projection['scores'][$key] ?? null;
            if ((! is_int($value) && ! is_float($value)) || ! is_finite($value) || $value < 0 || $value > 100) {
                throw new \UnexpectedValueException('Incomplete cognitive profile');
            }
            $scores[$key] = $value;
        }
        arsort($scores, SORT_NUMERIC);
        $balance = [];
        foreach (['N/S' => [['Ni', 'Ne'], ['Si', 'Se']], 'T/F' => [['Ti', 'Te'], ['Fi', 'Fe']], 'I/E' => [['Ni', 'Si', 'Ti', 'Fi'], ['Ne', 'Se', 'Te', 'Fe']]] as $key => [$a,$b]) {
            $mean = static fn (array $keys): float => array_sum(array_intersect_key($scores, array_flip($keys))) / count($keys);
            $left = $mean($a);
            $right = $mean($b);
            $balance[$key] = ['left' => $left, 'right' => $right, 'difference' => $left - $right, 'close' => abs($left - $right) <= 3.125];
        }
        $candidates = [];
        foreach ($projection['candidates'] ?? [] as $candidate) {
            $candidates[] = ['type' => $candidate['type'], 'stack' => $candidate['stack']];
        }

        return ['version' => 'jcf.v1', 'scores' => $scores, 'balance' => $balance, 'stability' => $projection['stability'] ?? 'insufficient', 'candidates' => $candidates];
    }

    public static function chapters(array $projection, string $locale): array
    {
        $profile = self::summary($projection);
        $i = match ($locale) {
            'en' => 0,'zh-CN' => 1,'zh-TW' => 2
        };
        $t = static fn (string $en, string $cn, string $tw): string => [$en, $cn, $tw][$i];
        $scores = $profile['scores'];
        $keys = array_keys($scores);
        $copy = json_decode(file_get_contents(base_path('content_assets/web_report/cognitive.v1.json')), true, 512, JSON_THROW_ON_ERROR);
        $out = [];
        $out[] = [$t('Your eight processes', '八项认知过程', '八種認知歷程'), array_map(static fn ($k) => $k.' · '.$scores[$k].' / 100   '.$copy[$k][$i][0], $keys)];
        $lines = [];
        foreach ($projection['axes'] as $axis) {
            $lines[] = $axis['left'].' / '.$axis['right'].'    '.$axis['difference'].'   '.($axis['lean'] ?? $t('close', '相近', '接近'));
        }
        foreach ($profile['balance'] as $label => $pair) {
            $lines[] = $label.'    '.$pair['left'].' / '.$pair['right'].'   Δ '.$pair['difference'].($pair['close'] ? $t(' · close', ' · 相近', ' · 接近') : '');
        }
        $lines[] = $t('Read each difference from left to right. Both sides can be high. A gap of 3.125 or less is marked close.', '差值用左侧减右侧。两侧可以同时偏高，差距不超过 3.125 标为相近。', '差值是左邊減右邊。兩邊可以同時偏高，相差 3.125 以內標為接近。');
        $out[] = [$t('Four pairs and three balances', '四对功能与三组平衡', '四對功能與三組平衡'), $lines];
        $flat = $profile['stability'] === 'insufficient';
        $lines = [$t('The letters summarize preferences. A stack orders dominant, auxiliary, tertiary and inferior processes by theory. Your fourth score does not determine the last position.', '四字母概括偏好，参考栈按理论列出主导、辅助、第三、劣势。实测第四名不决定劣势位。', '四個字母概括偏好。參考順序依理論列出主導、輔助、第三與劣勢功能，分數第四名不能決定劣勢功能。')];
        foreach ($profile['candidates'] as $c) {
            $lines[] = $c['type'].'   '.implode(' → ', $c['stack']);
        }
        $lines[] = match ($profile['stability']) {
            'concentrated' => $t('The leading pattern survives a one-point raw change. Check the second process in a recent decision.', '原始分变化一分时领先组合仍居首。回想最近的决定，核对第二项。', '原始分數變動一分後，領先組合仍排首位。回想最近的決定，核對第二項。'),
            'unstable' => $t('Several patterns compete. Compare the first action in each stack before choosing a label.', '候选差距不稳，比较各组合的第一步如何不同，暂不定型。', '幾個組合相當接近，先比較各組合的起手式，暫時不定型。'),
            default => $t('There is too little separation to assign a stack. Record what you did first on two different days.', '区分不足，暂不分型。选两天记录遇事先做了什么。', '差距不足，暫不分型。選兩天記錄遇到事情先做了什麼。')
        };
        $out[] = [$t('Why your MBTI® result may differ', '为何可能与 MBTI 结果不同', '為什麼可能跟 MBTI 結果不同'), $lines];
        $high = array_keys(array_filter($scores, static fn ($v) => max($scores) - $v <= 3.125));
        $low = array_keys(array_filter($scores, static fn ($v) => $v - min($scores) <= 3.125));
        $actions = static fn (array $group, int $field): array => array_map(static fn ($k) => $k.' · '.$scores[$k].'   '.$copy[$k][$i][$field], $group);
        $out[] = [$t('Shadow as an alternative', '阴影功能与备选策略', '陰影功能與備用策略'), [$t('A low frequency cannot establish a shadow. Try one less familiar move and note when it was already useful.', '低频无法证实阴影。试一个不常用的动作，再找一次你已用好它的反例。', '較少使用不能證明是陰影。試一個較陌生的做法，再找一次你已經用得很好的例子。'), ...($flat ? [$t('Compare checking a detail with generating another option.', '比较核实细节和另提方案两种做法。', '比較查證細節和另提方案兩種做法。')] : $actions($low, 1))]];
        $out[] = [$t('Under pressure', '压力下的退行假设', '壓力下可能的反應'), [$t('This is a hypothesis. Discard it if your last deadline tells a different story.', '这是待核对的假设。若上次赶工没有这种反应，就舍弃这条解释。', '這是待確認的假設。上次趕工若沒有這種反應，就不用套用。'), ...($flat ? [$t('Compare your pace on a calm day and a busy one.', '比较从容与忙碌两天的决策速度。', '比較從容和忙碌兩天的決策速度。')] : $actions($high, 2))]];
        $out[] = [$t('At work', '工作中的下一步', '工作上的下一步'), $actions($flat ? ['Te', 'Ti'] : $high, 1)];
        $out[] = [$t('In a conversation', '关系中的一次对话', '關係裡的一段對話'), $actions($flat ? ['Fe', 'Fi'] : $high, 3)];
        $out[] = [$t('A seven-day experiment', '七天行动练习', '七天行動練習'), [$t('Days 1–2: log your first move. Days 3–6: try one alternative above in the same setting. Day 7: compare rework and misunderstandings. Keep only what helped.', '前两天记录第一反应。第 3–6 天在同一情境试一种备选策略。第 7 天对照返工次数与误会，只保留有帮助的做法。', '前兩天記下第一個反應。第 3–6 天在相同情境試一個替代做法。第 7 天比較重做次數和誤會，只留下有幫助的做法。')]];

        return $out;
    }
}
