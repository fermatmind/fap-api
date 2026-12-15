<?php

declare(strict_types=1);

namespace Tests\Feature\Report;

use App\Exceptions\Api\ApiProblemException;
use App\Models\Attempt;
use App\Services\Assessment\DiscLikertScorer;
use App\Services\Report\Pdf\CompleteAssessmentPdf;
use App\Services\Report\TaiwanResultCopy;
use Tests\TestCase;

final class TaiwanResultCopyTest extends TestCase
{
    private function attempt(string $scale): Attempt
    {
        return new Attempt(['scale_code' => $scale, 'locale' => 'zh-CN',
            'answers_summary_json' => ['meta' => ['result_copy_version' => TaiwanResultCopy::VERSION]]]);
    }

    public function test_translation_never_adds_unselected_content_or_changes_the_source(): void
    {
        $payload = ['locked' => true, 'scores' => [100, 75], 'label' => '实作型', 'unknown' => '尚未加入的文字'];
        $response = TaiwanResultCopy::attach($this->attempt('RIASEC'), $payload);
        self::assertSame(['实作型' => '實作型'], (array) $response['result_copy_zh_tw_v1']);
        unset($response['result_copy_zh_tw_v1']);
        self::assertSame($payload, $response);
        self::assertSame($payload, TaiwanResultCopy::attach(new Attempt(['scale_code' => 'RIASEC']), $payload));
        self::assertSame($payload, TaiwanResultCopy::attach($this->attempt('MBTI'), $payload));
    }

    public function test_dynamic_values_must_match_the_translated_message(): void
    {
        $copy = new TaiwanResultCopy('RIASEC');
        self::assertSame('RIA（並列：I/A/S/E/C）', $copy->text('RIA（并列：I/A/S/E/C）'));
        self::assertSame('實作型 · 98.5', $copy->text('实作型 · 98.5'));
        self::assertSame('優先留意的情境：壓力恢復', (new TaiwanResultCopy('BIG5_OCEAN'))->text('优先场景：压力恢复'));
        $this->expectException(ApiProblemException::class);
        $copy->text('缺少译文的段落 · 98.5');
    }

    public function test_translations_preserve_numbers_and_template_fields(): void
    {
        foreach (['RIASEC', 'ENNEAGRAM', 'BIG5_OCEAN', 'IQ', 'EQ_60', 'JUNG_ARCHETYPES', 'DISC_BEHAVIOR', 'common'] as $name) {
            $rows = json_decode(file_get_contents(resource_path("i18n/result/zh-TW/{$name}.json")), true, 512, JSON_THROW_ON_ERROR);
            self::assertNotEmpty($rows);
            foreach ($rows as $source => $target) {
                if (! is_string($target) || trim($target) === '') {
                    self::fail("Missing translation: {$name} {$source}");
                }
                preg_match_all('/\{[^}]+\}|\d+/', $source, $before);
                preg_match_all('/\{[^}]+\}|\d+/', $target, $after);
                if ($before !== $after) {
                    self::fail("Changed placeholders: {$name} {$source}");
                }
            }
        }
    }

    public function test_disc60_uses_its_existing_taiwan_readings_in_the_pdf(): void
    {
        $scorer = new DiscLikertScorer;
        $answers = [];
        foreach ($scorer->questions() as $i => $question) {
            $answers[$question['id']] = (string) (1 + $i % 5);
        }
        $payload = $scorer->score($answers, 180000);
        $attempt = $this->attempt('DISC_BEHAVIOR');
        $attempt->question_count = 60;
        $gate = ['ok' => true, 'locked' => false, 'variant' => 'full', 'report' => ['disc' => $payload]];
        $renderer = app(CompleteAssessmentPdf::class);
        $html = $renderer->html($attempt, $gate, 'zh-TW');
        self::assertStringContainsString('DISC 行為風格報告', $html);
        self::assertStringContainsString('60 題', $html);
        self::assertStringStartsWith('%PDF-', $renderer->render($html));
    }
}
