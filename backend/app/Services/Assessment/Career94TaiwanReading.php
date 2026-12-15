<?php

declare(strict_types=1);

namespace App\Services\Assessment;

/** Career94 wording for the compiled Taiwan interest readings. Never rewrite IDs, scores or provenance. */
final class Career94TaiwanReading
{
    private const COPY = [
        '谨慎阅读' => '請審慎解讀',
        '暂不显示' => '暫不顯示',
        '60Q 與 140Q 只能讀作線索強調不同，不比較原始分數，不輸出優劣或覆蓋判斷。' => '不同題本著重的線索不同，請勿直接比較原始分數或用另一份結果取代本次結果。',
        '60Q 最小質量邊界' => '如何看待這次作答',
        '60Q 當前只在明確缺題或完成度不足時強降級；其他較弱訊號只做謹慎提示，不把 60Q 寫成低質量人格判斷。' => '若漏答太多，部分興趣分數可能無法解讀。其他提醒是為了協助你判讀本次作答，不能用來評斷人格。',
        '60Q 的質量邊界只限制閱讀方式，不比較 60Q 和 140Q 的正確性。' => '作答狀況只影響本次結果的解讀方式，無法用來比較不同題本的準確程度。',
        '當用戶想區分自己更被任務動作、環境條件還是角色責任吸引時，可以引導 140Q；140Q 只補充情境細節，不提升準確度，也不覆蓋 60Q。' => '挑一則職缺，分開列出日常任務、工作環境和職責，看看真正吸引你的是哪一部分。',
        '可參考 alternate code' => '也可以參考另一種排序',
        'alternate code 是閱讀輔助，不是第二個答案。它幫助你理解不同排序下活動線索組合的重心變化。' => '另一種排序能幫你看出，分數相近的興趣換個順序後，哪些活動更受重視。本次測驗仍只有一份結果。',
    ];

    private const TERMS = [
        '現實型' => '實作型', '霍蘭德程式碼' => '何倫碼', '結果程式碼' => '結果代碼',
        '崗位' => '職位', '反饋' => '回饋', '不是隻' => '不是只', '還是隻' => '還是只', '結果隻' => '結果只',
        '資訊保安' => '資訊安全', '運營' => '營運', '質量邊界' => '品質界線',
    ];

    public static function localize(array $projection): array
    {
        $projection['content_locale'] = 'zh-TW';
        $projection['translation_status'] = 'machine_translated';
        $projection['human_review_completed'] = false;
        foreach (['scores', 'quality', 'interpretation_state', 'structural_difference', 'activity_explorer_v0_1', 'deep_content_slots_v1'] as $key) {
            array_walk_recursive($projection[$key], static function (&$text): void {
                if (is_string($text) && preg_match('/\p{Han}/u', $text)) {
                    // Current and earlier RIASEC editions use different Taiwan terms.
                    $lookup = strtr($text, ['品質' => '質量', '使用者' => '用戶']);
                    $text = self::COPY[$lookup] ?? strtr($text, self::TERMS);
                }
            });
        }

        return $projection;
    }
}
