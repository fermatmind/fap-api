<?php

declare(strict_types=1);

namespace Tests\Unit\Assessment;

use App\Services\Assessment\DiscLikertScorer;
use App\Services\Commerce\MainstreamReportPurchase;
use Tests\TestCase;

final class DiscLikertScorerTest extends TestCase
{
    // Independent counter-key; lower-case entries are reverse-scored.
    private const KEY = 'DCDIsIcSdCiDSIcIdCsDSDIcSIsCIcDSCSiDCISDSCDIDCsCISdSCIdSiDCi';

    public function test_every_key_and_all_three_locales_are_complete(): void
    {
        $scorer = new DiscLikertScorer;
        $answers = [];
        foreach ($scorer->questions() as $index => $item) {
            $this->assertSame(sprintf('DISC_L60_%03d', $index + 1), $item['id']);
            $this->assertSame(strtoupper(self::KEY[$index]), $item['direction']);
            $this->assertSame(ctype_lower(self::KEY[$index]), $item['reverse']);
            $answers[$item['id']] = '3';
        }
        foreach (['zh', 'en', 'zh-TW'] as $locale) {
            $this->assertCount(60, array_unique(array_column(array_column($scorer->questions(), 'text'), $locale)));
        }
        foreach ($scorer->questions() as $index => $item) {
            $copy = array_replace($answers, [$item['id'] => '4']);
            $expected = array_fill_keys(DiscLikertScorer::AXES, 45);
            $expected[strtoupper(self::KEY[$index])] += ctype_lower(self::KEY[$index]) ? -1 : 1;
            $this->assertSame($expected, $scorer->score($copy)['raw_sums']);
        }
        foreach ([1 => 0, 3 => 50, 5 => 100] as $value => $expected) {
            foreach ($scorer->questions() as $index => $item) {
                $answers[$item['id']] = (string) (ctype_lower(self::KEY[$index]) ? 6 - $value : $value);
            }
            $this->assertEquals(array_fill_keys(DiscLikertScorer::AXES, $expected), $scorer->score($answers)['scores_100']);
        }
        $bank = json_decode(file_get_contents(base_path('content_assets/web_report/disc60.json')), true, 512, JSON_THROW_ON_ERROR);
        $bank['questions'][0]['reverse'] = true;
        $this->expectException(\LogicException::class);
        DiscLikertScorer::validateBank($bank);
    }

    public function test_profile_boundaries_are_relative_to_the_maximum_and_never_chain(): void
    {
        $score = DiscLikertScorer::classify(['D' => 72, 'I' => 68, 'S' => 69, 'C' => 66]);
        $this->assertSame('tied-d-s', $score['profile_id']);
        $this->assertSame(['D'], $score['exact_leaders']);
        $this->assertSame(['D', 'S'], $score['interpretation_leaders']);
        $this->assertSame('tied-d-i-s-c', DiscLikertScorer::classify(['D' => 18, 'I' => 16, 'S' => 15, 'C' => 18])['profile_id']);
        $this->assertFalse(MainstreamReportPurchase::supportsForm('DISC_BEHAVIOR', DiscLikertScorer::FORM, 24));
        $this->assertFalse(MainstreamReportPurchase::supportsForm('DISC_BEHAVIOR', null, 60));
    }

    public function test_all_45_localized_pdf_readings_preserve_the_selected_content_and_scores(): void
    {
        $readings = json_decode(file_get_contents(base_path('content_assets/web_report/disc60-readings.json')), true, 512, JSON_THROW_ON_ERROR);
        $profiles = (new \App\Services\Assessment\DiscReport)->source()['profiles'];
        $pdf = new \App\Services\Report\Pdf\CompleteAssessmentPdf;
        foreach (['zh-CN' => 'zh', 'en' => 'en', 'zh-TW' => 'zh-TW'] as $locale => $key) {
            $attempt = new \App\Models\Attempt(['scale_code' => 'DISC_BEHAVIOR', 'scale_version' => '2.0.0',
                'question_count' => 60, 'locale' => $locale]);
            $equal = DiscLikertScorer::classify(array_fill_keys(DiscLikertScorer::AXES, 60))
                + ['quality' => ['level' => 'standard', 'flags' => []]];
            $equalHtml = $pdf->html($attempt, ['ok' => true, 'locked' => false, 'variant' => 'full',
                'report' => ['schema_version' => 'disc.report.v2', 'disc' => $equal]], null);
            $this->assertStringContainsString(['zh' => '四项同分', 'zh-TW' => '四項同分', 'en' => 'All four scores are equal'][$key], $equalHtml);
            foreach ($profiles as $profile) {
                $sums = array_fill_keys(DiscLikertScorer::AXES, 43);
                foreach (array_slice(explode('-', $profile['id']), 1) as $index => $letter) {
                    $sums[strtoupper($letter)] = 65 - $index;
                }
                $disc = DiscLikertScorer::classify($sums) + ['quality' => ['level' => 'standard', 'flags' => []]];
                $this->assertSame($profile['id'], $disc['profile_id']);
                $html = $pdf->html($attempt, ['ok' => true, 'locked' => false, 'variant' => 'full',
                    'report' => ['schema_version' => 'disc.report.v2', 'disc' => $disc]], null);
                $this->assertStringContainsString('83.3 / 100', $html);
                $this->assertStringNotContainsString(' / 12<', $html);
                $this->assertStringContainsString('<html lang="'.$locale.'">', $html);
                if ($profile['id'] === 'tied-d-i-s-c') {
                    $this->assertStringContainsString(['zh' => '四项分数接近', 'zh-TW' => '四項分數接近', 'en' => 'All four scores are close'][$key], $html);
                }
                $sections = $readings[$key][$profile['id']];
                $this->assertNotEmpty($sections);
                foreach ($sections as $section) {
                    $this->assertStringContainsString(htmlspecialchars($section['title'], ENT_QUOTES, 'UTF-8'), $html);
                    foreach ($section['paragraphs'] as $paragraph) {
                        $this->assertStringContainsString(htmlspecialchars($paragraph, ENT_QUOTES, 'UTF-8'), $html);
                    }
                }
            }
        }
    }

    public function test_quality_uses_original_order_and_raw_selections(): void
    {
        $scorer = new DiscLikertScorer;
        $ids = array_column($scorer->questions(), 'id');
        $quality = fn (string $values, ?int $ms = null) => $scorer->score(array_reverse(array_combine($ids, str_split($values)), true), $ms)['quality'];
        $this->assertSame('low_information', $quality(str_repeat('3', 60))['level']);
        $repeat = str_repeat('3', 55).'12345';
        $this->assertSame('low_information', $quality($repeat, 119999)['level']);
        $this->assertSame('review', $quality($repeat, 120000)['level']);
        $this->assertSame(['long_run'], $quality(str_repeat('4', 30).str_repeat('23', 15))['flags']);
        $this->assertSame(['extreme'], $quality(str_repeat('15', 30))['flags']);
        $this->assertSame(['fast'], $quality(str_repeat('234', 20), 0)['flags']);
        $this->assertSame('standard', $quality(str_repeat('234', 20))['level']);
    }
}
