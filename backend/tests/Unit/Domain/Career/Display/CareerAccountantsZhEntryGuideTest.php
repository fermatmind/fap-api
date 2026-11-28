<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Career\Display;

use App\Domain\Career\Display\CareerContentV3Contract;
use App\Domain\Career\Display\CareerContentV3FactResolver;
use PHPUnit\Framework\TestCase;

final class CareerAccountantsZhEntryGuideTest extends TestCase
{
    public function test_entry_guide_exposes_both_practice_parts_in_the_body(): void
    {
        $zh = $this->content();
        $en = $this->content('en');
        CareerContentV3Contract::assert($zh);
        CareerContentV3Contract::assert($en);
        self::assertCount(13, $zh['blocks']);

        $samples = array_values(array_filter(
            $zh['display']['native_items'],
            static fn (array $item): bool => $item['copy_key'] === 'career.item.entry-work-sample-data',
        ));
        self::assertCount(2, $samples);
        self::assertSame(['cards', 'notice'], array_column($samples, 'type'));
        self::assertSame(['path', 'path'], array_column($samples, 'block'));
        self::assertSame(['entry_decisions', 'entry_decisions'], array_column($samples, 'location'));
        self::assertSame(
            ['accountants-and-auditors.path.entry-work-sample-data.1', 'accountants-and-auditors.path.entry-work-sample-data.2'],
            array_column($samples, 'id'),
        );

        $enKeys = collect($en['blocks'])->flatMap(static fn (array $block): array => $block['items'])->pluck('copy_key');
        foreach (['career.item.entry-role-comparison', 'career.item.employer-evidence', 'career.item.entry-work-sample-data', 'career.item.entry-portfolio', 'career.item.seven-day-trial'] as $key) {
            self::assertTrue($enKeys->contains($key));
        }
    }

    public function test_task_guidance_uses_official_sources_without_recruitment_statistics(): void
    {
        $zh = $this->content();
        $resolved = (new CareerContentV3FactResolver)->resolve($zh);
        $encoded = json_encode($resolved, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        foreach (['recruitment-signal-', 'source-11', 'source-12', 'source-13', 'source-14', 'source-15', '40 条', '20 笔', 'E01—E20', 'B01', 'B16', 'accountant-entry-work-sample-transactions', '{{fact:'] as $removed) {
            self::assertStringNotContainsString($removed, $encoded);
        }
        $path = $zh['display']['components']['career_path_block'];
        $ids = array_column($path['source_links'], 'id');
        $sourceRegister = collect($zh['blocks'])->firstWhere('id', 'source-register');
        $sources = array_column($sourceRegister['items'][0]['data']['entries'], null, 'id');
        foreach (['b2-local-1', 'b2-local-2'] as $sourceId) {
            self::assertContains($sourceId, $ids);
            self::assertSame('kjs.mof.gov.cn', parse_url($sources[$sourceId]['url'], PHP_URL_HOST));
        }
    }

    public function test_ledger_reconciliation_practice_is_self_contained_and_stays_out_of_the_faq(): void
    {
        $page = $this->content();
        $items = collect($page['blocks'])->firstWhere('id', 'path')['items'];
        $pathItems = collect($items)->keyBy('id');
        $sample = $pathItems['accountants-and-auditors.path.entry-work-sample-data.1'];
        $answer = $pathItems['accountants-and-auditors.path.entry-work-sample-data.2'];
        self::assertSame('cards', $sample['type']);
        self::assertSame('notice', $answer['type']);

        $entries = array_column($sample['data']['entries'], 'values', 'id');
        self::assertSame(['materials', 'task'], array_keys($entries));
        [$opening, $increase, $decrease, $ledger] = $this->numbers($entries['materials'][1]);
        self::assertSame([800, 240, 90, 930], [$opening, $increase, $decrease, $ledger]);
        self::assertStringContainsString('只用示例数据', $entries['task'][1]);

        $answerText = implode(' ', $answer['data']['paragraphs']);
        $expected = $opening + $increase - $decrease;
        self::assertSame([$expected, $expected - $ledger], $this->numbers($answerText));
        self::assertStringContainsString('请记账人复查', $answerText);
        self::assertStringContainsString('向复核人提交差异', $answerText);

        foreach ([$sample, $answer] as $exerciseItem) {
            self::assertArrayNotHasKey('source_refs', $exerciseItem);
            self::assertArrayNotHasKey('fact_refs', $exerciseItem);
        }
        $faq = collect($page['blocks'])
            ->flatMap(static fn (array $block): array => $block['items'])
            ->firstWhere('type', 'faq');
        self::assertIsArray($faq);
        $faqText = json_encode($faq, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString($answer['title'], $faqText);
        self::assertStringNotContainsString($answerText, $faqText);
    }

    private function content(string $locale = 'zh-CN'): array
    {
        $path = dirname(__DIR__, 5).'/content_assets/career/current/careers/accountants-and-auditors/'.$locale.'.json';

        return json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    }

    private function numbers(string $text): array
    {
        preg_match_all('/[0-9]+/', $text, $matches);

        return array_map(intval(...), $matches[0]);
    }
}
