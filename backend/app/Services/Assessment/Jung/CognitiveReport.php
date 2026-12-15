<?php

declare(strict_types=1);

namespace App\Services\Assessment\Jung;

/** Only attach to full reports or the fixed public example. Names, not display order, bind the nine chapters. */
final class CognitiveReport
{
    public static function make(array $raw, string $locale, bool $sample = false): array
    {
        $p = CognitiveProfile::summary($raw);
        $i = match ($locale) {
            'en' => 0,'zh-CN' => 1,'zh-TW' => 2
        };
        $t = static fn (string $en, string $zh, string $tw) => [$en, $zh, $tw][$i];
        static $data;
        $data ??= json_decode(file_get_contents(__DIR__.'/../../../../content_assets/web_report/cognitive.editorial.v2.json'), true, 512, JSON_THROW_ON_ERROR);
        $bank = $data['languages'][$locale];
        $f = $bank['functions'];
        $s = $p['scores'];
        $keys = array_keys($s);
        [$a,$b,$c] = $keys;
        $flat = max($s) - min($s) <= 3.125;
        $ties = array_keys(array_filter($s, fn ($x) => $x === max($s)));
        $many = $flat || count($ties) > 1;
        $state = $flat ? 'flat' : ($many ? 'tied' : ($s[$a] - $s[$b] <= 3.125 ? 'near' : 'single'));
        $label = match ($state) {
            'flat' => $t('Similar scores', '分布接近', '分數接近'),'tied' => $t('Joint leaders', '最高分并列', '最高分並列'),'near' => $t('Close scores', '高分接近', '高分接近'),default => $t('Single leader', '单一领先', '單一領先')
        };
        $main = $many ? ($flat ? JungBank::FUNCTION_DIMENSIONS : $ties) : [$a];
        $each = static fn (string $field) => implode(' ', array_map(fn ($k) => $k.' · '.$f[$k][$field], $main));
        $ranked = implode(' · ', array_map(fn ($k) => $k.' '.$s[$k], $keys));
        $dist = $flat ? $t('Read all eight in parallel.', '并行探索八项，不指定主导。', '八項一起看，暫不指定主導。') : implode(' + ', $ties).' · '.$label;
        $pair = $many || $s[$b] === $s[$c] ? $t('Compare the tied processes in the same event. What did you actually do first?', '把同分项放回同一件事，回忆当时真正先做了什么。', '把同分項放回同一件事，回想當時先做了什麼。') : $t("{$a} → {$b} · {$f[$a]['start']}, then {$f[$b]['next']}.", "{$a} → {$b} · 先{$f[$a]['start']}，再{$f[$b]['next']}。", "{$a} → {$b} · 先{$f[$a]['start']}，再{$f[$b]['next']}。");
        if ($flat) {
            $pair = $t('Pick two approaches and try both on one task. The small differences give no reason to choose a starting point.', '在同一件事上任选两种做法试一遍。分差很小，不必预设谁先谁后。', '挑兩種做法試在同一件事上。分數差距很小，不必先排順序。');
        }
        $first = $p['candidates'][0] ?? null;
        $caution = match ($p['stability']) {
            'insufficient' => $t('No clear candidate.', '区分不足，暂不分型。', '差距不足，暫不分型。'),'unstable' => $t('Several candidates are close.', '候选不稳定，保留多种解释。', '候選不穩定，保留幾種解釋。'),default => $t('The leading candidate is a reference only.', '首位候选只供对照。', '第一個候選僅供參考。')
        };
        $limits = $t('Score order is separate from theory.', '分数顺序与理论位置分别阅读。', '分數順序和理論位置分開看。').' '.$caution;
        $group = $flat ? JungBank::FUNCTION_DIMENSIONS : array_keys(array_filter($s, fn ($v) => $v >= $s[$c]));
        $cards = [];
        foreach ($group as $k) {
            $rank = 1 + count(array_filter($s, fn ($v) => $v > $s[$k]));
            $parallel = $flat || count(array_keys($s, $s[$k])) > 1;
            $role = match (true) {
                $parallel => $t('Explore side by side', '并行探索', '並行探索').' · '.$f[$k]['check'],
                $rank === 1 => $t('Your most frequently reported starting point', '最常自报的起点', '自評最常用的起手式').' · '.$f[$k]['start'],
                $rank === 2 => $pair,
                default => ($many ? $t('Check the leading group', '核对领先组', '核對領先組') : $a.' + '.$b).' → '.$k.' · '.$f[$k]['check']
            };
            if (! $parallel && ! $many && $rank === 3 && $a === 'Ni' && $b === 'Te' && $k === 'Ti') {
                $role = $t('Ni suggests a change in direction. Te checks a deadline. Ti asks whether meeting that deadline actually tests the explanation.', 'Ni 猜测方向在变，Te 设下执行期限。Ti 会追问，按时交付这个标准，真的能验证方向是否改变吗？', 'Ni 推測方向變了，Te 訂下完成期限。Ti 接著問，準時交件真的能驗證方向有沒有改變嗎？');
            }
            if (! $parallel && $rank === 3 && $first && $first['stack'][2] !== $k) {
                $other = $first['stack'][2];
                $type = $first['type'];
                $role .= $t(" {$k} ranks third by score. {$type} places {$other} third by convention.", " 实测第三是 {$k}，{$type} 的理论第三位是 {$other}。", " 實測第三名是 {$k}，{$type} 的理論第三位是 {$other}。");
            }
            $cards[$k] = ['role' => $role, 'score' => $s[$k], 'rank' => $flat ? null : $rank] + $f[$k];
        }
        $leading = $flat ? [] : array_keys($cards);
        $jobs = [];
        foreach ($bank['careers'] as $slug => $job) {
            [$x,$y,$z] = $job['keys'];
            $jobs[$slug] = ['weight' => $flat ? 0 : 3 * $s[$x] + 2 * $s[$y] + $s[$z], 'slug' => $slug, 'why' => $job['connection']] + $job;
        }
        uasort($jobs, static fn ($u, $v) => $v['weight'] <=> $u['weight'] ?: strcmp($u['slug'], $v['slug']));
        $jobs = array_values(array_slice($jobs, 0, 5));
        foreach ($jobs as &$job) {
            unset($job['weight']);
            $shared = implode(' + ', array_intersect($leading, $job['keys']));
            $gap = implode(' + ', array_diff($leading, $job['keys']));
            $tags = implode(' + ', $job['keys']);
            $job['evidence'] = $flat
                ? $t('Example task', '探索示例', '探索範例').' · '.$tags
                : $t('Shared', '高分重合', '高分重疊').' · '.($shared ?: '—').'    /    '.$t('Ask about', '待核实', '待確認').' · '.($gap ?: $t('time per task', '各项用时', '各項工時'));
        }
        unset($job);
        $lens = $many ? $t('Try two approaches to one task', '同一任务，试两种做法', '同一件工作，試兩種做法') : $f[$a]['title'];
        $work = [
            $t('Work together', '做事与协作', '做事與協作') => $pair,
            $t('Share a handoff', '沟通与交接', '溝通與交接') => $each('hand'),
            $t('Under pressure', '压力下的变化', '壓力下的變化') => $t('A possibility to check.', '下列反应只是假设，请用一次赶工的经历核对。', '以下反應只是假設，請用一次趕工經驗確認。').' '.$each('stress'),
            $t('Change the pace', '调整节奏', '調整步調') => $each('check').' '.$t('Pause for ten minutes and ask a teammate what changed.', '暂停十分钟，问同事哪条新信息会影响决定。', '停十分鐘，問同事哪項新資訊會影響決定。'),
            $t('What is worth paying for?', '金钱 · 投入的用途', '金錢 · 花費的用途') => $t('Try the task once with tools you own. What exactly would a purchase improve?', '先用已有工具把任务做一遍，再指出新工具具体能改善哪一步。', '先用手邊工具做一次，再指出新工具能改善哪一步。'),
            $t('Set a limit', '金钱 · 条件与边界', '金錢 · 條件和界線') => $t('Check the trial period, renewal charge and the time you can actually spend.', '核对试用期、续费和能真正用上的时间，给试用设一个结束日。', '確認試用期、續費和實際可用的時間，替試用訂個結束日。')];
        $work[$t('Conditions that help you work', '什么样的工作条件值得争取', '哪些工作條件值得爭取')] = $flat
            ? $t('Compare a quiet solo draft with a short joint trial. Which leaves fewer questions for the next person?', '同一任务先独立起草，再和同事一起试做。哪一次给接手的人留下的疑问更少？', '同一件事先自己擬稿，再找同事一起試做。哪次讓接手的人少問了幾個問題？')
            : $each('environment');
        $work[$t('Reverse the first two moves', '换个顺序处理同一次延期', '換個順序處理同一次延誤')] = $many || $s[$b] === $s[$c]
            ? $t('Choose two processes with similar scores. Use each to open a five-minute discussion about a missed deadline. Compare what each reveals before choosing a response.', '从分数接近的几项中任选两项。假设任务延期，分别用两种做法开始五分钟讨论，比较它们各自让你发现了什么。', '從分數相近的項目挑兩個。假設工作延誤，各用一個做法展開五分鐘的討論，比較兩次分別看見了什麼。')
            : $t("A delivery has slipped. Start with {$b} this time and {$f[$b]['next']}. Then use {$a} to {$f[$a]['next']}. Compare the first question you ask with your usual one. Does a different person now need to be in the room?", "假设交付延期。这次先用 {$b}，{$f[$b]['next']}。再换到 {$a}，{$f[$a]['next']}。和你平常的第一句话对照。换个顺序后，最需要找谁来谈，有变化吗？", "假設交期延後。這次先用 {$b}，{$f[$b]['next']}。接著用 {$a}，{$f[$a]['next']}。比一比平常你會先問什麼。順序換了，最想先找誰談，有沒有改變？");
        $relation = [
            $t('Showing care', '表达关心', '表達關心') => $each('care').' '.$t('Advice may feel like a rush to fix things.', '急着建议可能让对方觉得没被听见。', '急著給建議可能讓對方覺得沒被聽見。').' '.$each('say'),
            $t('Disagreement', '面对分歧', '面對分歧') => ! $many ? $f[$a]['dispute'] : $t('You may remember different details. That alone need not signal distrust. “Which part did I get wrong?”', '你们可能先记住不同细节，未必是谁不信任谁。可以问“刚才我复述的哪一处和你的经历不一样？”', '兩人可能記得不同細節，不見得是誰不信任誰。試著問「我剛才說的哪一段跟你的經驗不同？」'),
            $t('Space and closeness', '亲近与个人空间', '親近與個人空間') => ! $many ? $f[$a]['space'] : $t('Silence can mean time to think. Avoid reading it as rejection. “Can we come back to this after dinner?”', '沉默可能只是需要想一想，别急着解读为拒绝。“我想先整理一下，晚饭后再接着聊，可以吗？”', '安靜可能只是需要時間整理，別急著當成拒絕。「我想先理一下，晚餐後繼續聊好嗎？」')];
        $relation[$t('Repair a misunderstanding', '误会发生后，怎样重新开口', '有了誤會，怎麼重新開口')] = $flat
            ? $t('When someone goes quiet, try “I took that pause as disagreement. What was happening for you?” Let their answer change your interpretation.', '对方沉默时，可以说“我刚才以为你不同意。那一刻你在想什么？”听过回答再修正自己的猜想。', '對方沉默時，可以說「我剛才以為你不同意。那時你在想什麼？」聽完對方的說法，再調整原先的猜測。')
            : $each('repair');
        $balance = [$t('Repeat what worked once.', '保留一次管用的做法。', '留下曾經管用的做法。'), $t('Note which conditions helped.', '记录当时有利的条件。', '記下當時有利的條件。'), $t('Ask who benefited.', '问问谁真正受益。', '問問誰真的受益。')];
        $keep = $many ? $balance : array_slice($f[$a]['signals'], 0, 3);
        $grow = $many ? [$t('Switch the order.', '交换先后顺序。', '交換先後次序。'), $t('Compare the time spent.', '比较耗时。', '比較花的時間。'), $t('Find one exception.', '找一个例外。', '找一個例外。'), $t('Ask for a counterexample.', '请伙伴举反例。', '請夥伴舉反例。')] : $f[$a]['practice'];
        $low = array_keys(array_filter($s, fn ($v) => $v === min($s)));
        $alternative = $flat ? $t('Alternate observation and explanation.', '轮流试试观察和解释。', '輪流試試觀察和解釋。') : implode(' ', array_map(fn ($k) => $k.' · '.$f[$k]['practice'][1], $low));
        $actions = [
            [$t('This week', '本周', '本週'), $t('Describe a recent choice', '回看一次选择', '回顧一次選擇'), $many ? $pair : $f[$a]['question'], $t('Write one observable action.', '写下一个看得见的动作。', '寫下一個看得到的動作。')],
            [$t('Next week', '下周', '下週'), $t('Try a different process', '换个过程试一次', '換個做法試一次'), $alternative, $t('Compare the result with your first attempt.', '和第一次的结果对照。', '跟第一次的結果比對。')],
            [$t('Weeks 3–4', '第 3–4 周', '第 3–4 週'), $t('Find an exception', '寻找反例', '找出反例'), $flat ? $grow[0] : $each('experiment'), $t('Name one case where your starting point failed.', '举一个惯常起点不管用的例子。', '舉一個慣用做法不管用的例子。')],
            [$t('Month two', '第 2 个月', '第 2 個月'), $t('Complete a cycle', '做完一轮', '完成一輪'), $t('Repeat the task with a partner.', '和伙伴再做一遍同一任务。', '跟夥伴再做一次同一件事。'), $t('Count the handoffs that required another explanation.', '数一数交接时需要补充说明几次。', '記下交接時需要補充幾次說明。')],
            [$t('Quarterly', '每季度', '每季'), $t('Review the evidence', '回看证据', '回顧證據'), $t('Compare two notes from different months.', '找出不同月份的两次记录。', '找出不同月份的兩次紀錄。'), $t('Keep one change that helped and drop one that did not.', '保留一个有用的调整，停掉一个无效尝试。', '保留一個有用的調整，停掉一個無效嘗試。')]];
        $method = [
            $t('The theory', '概念与应用', '概念與應用') => $t('Jung described psychological types. The reference stacks here use a later model. The orientation of the third process is debated.', '荣格用心理类型讨论感知与判断。这里采用后续的功能栈模型，第三功能的内外倾方向仍有不同解释。', '榮格用心理類型討論感知與判斷。這裡採用後來的功能順序模型，第三功能的內外向仍有不同解釋。'),
            $t('What you rated', '题本询问什么', '題本詢問什麼') => $t('64 frequency ratings over three months, eight per process. All eight can be high.', '回想近三个月的实际做法。64 道五档频率题，每项 8 题，八项可以同时偏高。', '回想近三個月的實際做法。64 題五級頻率題，每項 8 題，八項可以同時偏高。'),
            $t('From answers to scores', '分数如何进入报告', '分數如何進入報告') => $t('Subtract 8 from each sum and multiply by 3.125. 50 is the midpoint. We keep ties and mark gaps up to 3.125 as close. A total spread this small has no leader.', '单项原始和减 8 再乘 3.125。50 是量尺中点。同分并列，相差不超过 3.125 视为接近。最高最低也在此范围内时不指定主导。', '單項總和減 8 再乘 3.125。50 是量尺中點。同分並列，差距在 3.125 以內視為接近。最高最低也在此範圍時不指定主導。'),
            $t('Evidence limits', '证据边界', '證據界線') => $t('Self-reports have no population percentiles here. This instrument does not establish ability, diagnosis, job fit or an official MBTI result.', '本题本没有可供换算人群百分位的常模。自评不能证明能力、诊断或职业适合度，也不提供官方 MBTI 结果。', '本題本沒有可換算百分等級的常模。自評無法證明能力、診斷或職業適配度，也不提供官方 MBTI 結果。'),
            $t('Check with experience', '用经历验证', '用經驗確認') => $t('Compare a matching situation with a counterexample. Check changes in your role and constraints.', '找一段符合解读的经历，再找一个反例，看看角色和条件怎样改变了做法。', '找一段符合解讀的經驗，再找一個反例，看看角色和條件怎麼改變了做法。')];
        $prompt = ($sample ? $t('Fictional sample scores. These are not my own.', '这是固定虚构示例，不能当作我的真实测评结果。', '這是固定虛構範例，不能當作我的實際測驗結果。') : $t('My self-reported frequencies', '我的八维自评频率', '我的八維自評頻率'))."\n".$ranked."\n".$dist.' '.$limits."\n".($many ? $pair : $f[$a]['check'])."\n".$t('Ask me about a recent decision, one question at a time. Separate observations from assumptions. Compare two processes, ask for a counterexample, then plan one small action and a review date. Do not assign a type.', '先问我最近一次具体决定，每次只问一个问题。分开事实和推测，对照两种认知过程，追问一个反例。最后选一个小行动并约定回看时间，不替我定型。', '先問我最近一次具體決定，一次只問一個問題。分開事實和推測，比較兩種認知歷程，再問一個反例。最後挑一個小行動並約好回顧時間，別替我定型。');

        return ['version' => 'jcf.report.2', 'locale' => $locale, 'sample' => $sample, 'profile' => ['state' => $state, 'label' => $label, 'intro' => $dist, 'pair' => $pair, 'scores' => $ranked],
            'dimensions' => ['pairs' => $raw['axes'], 'limit' => $limits, 'balance' => $p['balance'], 'candidates' => $p['candidates']],
            'reading' => ['cards' => $cards, 'shadow' => $t('Lower frequency cannot prove a shadow. Try a less familiar move and check when it helps.', '低频不能证实阴影功能。试一种不常用的做法，核对它什么时候有帮助。', '較少使用無法證明是陰影功能。試試不熟悉的做法，看看何時有幫助。').' '.$alternative],
            'careers' => $jobs, 'work' => ['title' => $lens, 'items' => $work, 'keep' => $keep, 'grow' => $grow],
            'relationships' => ['title' => $t('Ask before interpreting', '解释之前，先问一句', '解釋之前，先問一句'), 'items' => $relation, 'keep' => [$t('Allow time to answer.', '给对方时间回答。', '留時間讓對方回答。'), $t('Respect a request to pause.', '尊重暂停的请求。', '尊重暫停的請求。'), $t('Reflect back what you heard.', '复述你听见的重点。', '重述聽見的重點。')], 'grow' => [$t('Ask before advising.', '建议前先征得同意。', '給建議前先問意願。'), $t('Name your feeling.', '直接说出一种感受。', '直接說出一種感受。'), $t('Invite a correction.', '请对方纠正误解。', '請對方更正誤解。'), $t('Agree on a time to reconnect.', '约好再谈的时间。', '約好下次談的時間。')]],
            'actions' => $actions, 'method' => $method, 'ai' => $prompt];
    }

    public static function printChapters(array $d): array
    {
        $i = match ($d['locale']) {
            'en' => 0,'zh-CN' => 1,'zh-TW' => 2
        };
        $t = static fn ($a, $b, $c) => [$a, $b, $c][$i];
        $heading = $t(['Overview', 'All scores', 'Function readings', 'Career tasks', 'Work and life', 'Relationships', 'Action plan', 'Method and evidence', 'Explore with AI'], ['结果总览', '完整分数', '功能解读', '职业匹配', '工作与生活', '人际关系', '行动计划', '科学依据', 'AI 继续探索'], ['結果總覽', '完整分數', '功能解讀', '職涯探索', '工作與生活', '人際關係', '行動計畫', '科學依據', 'AI 繼續探索']);
        $profile = $d['profile'];
        $dim = $d['dimensions'];
        $read = $d['reading'];
        $a = [$profile['intro'], $profile['pair']];
        $cards = [];
        foreach ($read['cards'] as $k => $x) {
            if ($profile['state'] === 'single' || $profile['state'] === 'near') {
                if ($x['rank'] === 1) {
                    array_push($a, $x['title'], $x['benefit'], $x['risk'], $x['practice'][0]);
                }
            }
            array_push($cards, $k.' · '.$x['score'].' / 100    '.$x['title'], $x['role'], $x['start'], $x['benefit'], implode(' ', $x['signals']), $x['scene'], $x['risk'], ...array_filter([$x['pressureCase'] ?? null, implode(' ', $x['practice'])]));
        }
        $cards[] = $read['shadow'];
        $b = [$profile['scores']];
        foreach ($dim['pairs'] as $x) {
            $b[] = $x['left'].' / '.$x['right'].'    Δ '.$x['difference'];
        }
        foreach ($dim['balance'] as $k => $x) {
            $b[] = $k.'    '.$x['left'].' / '.$x['right'].'    Δ '.$x['difference'];
        }
        foreach ($dim['candidates'] as $x) {
            $b[] = $x['type'].'    '.implode(' → ', $x['stack']);
        }
        $b[] = $dim['limit'];
        $jobs = [$t('Shared tags link frequently reported processes to tasks. Ask about the remaining processes in an interview. These examples cannot predict job fit.', '高分重合指任务标签与靠前功能的交集。待核实项可在面谈时询问，不能据此推断适岗程度。', '高分重疊指任務標籤和分數靠前的功能相符。待確認項目可在面談時詢問，無法據此預測職業適配度。')];
        foreach ($d['careers'] as $job) {
            array_push($jobs, $job['name'].'    '.$job['task'], $job['why'], ...array_filter([$job['evidence'] ?? null, $job['trial'], $job['interview'] ?? null]));
        }
        $entries = static fn ($map) => array_map(fn ($k) => $k.' · '.$map[$k], array_keys($map));
        $application = static fn ($x) => [$x['title'], ...$entries($x['items']), $t('Keep', '值得保留', '值得保留').' · '.implode(' ', $x['keep']), $t('Explore', '成长空间', '成長空間').' · '.implode(' ', $x['grow'])];
        $lines = [$a, $b, $cards, $jobs, $application($d['work']), $application($d['relationships']), array_map(fn ($x) => implode(' · ', $x), $d['actions']), $entries($d['method']), explode("\n", $d['ai'])];

        return array_map(fn ($n) => ['0'.($n + 1).'  '.$heading[$n], $lines[$n]], array_keys($heading));
    }
}
