<?php

namespace Tests\Unit;

use App\Console\Commands\CorrectIqArticleCta;
use PHPUnit\Framework\TestCase;

class CorrectIqArticleCtaTest extends TestCase
{
    public function test_only_two_labels_change_and_rollback_is_exact(): void
    {
        $old = '看看费马原创 30 题矩阵测试';
        $a = ['other' => 1, 'editorial_package_v1' => ['sensitivity_level' => 'normal', 'primary_cta' => $old, 'cta_slots' => [['slot' => 'primary', 'type' => 'test', 'label' => $old, 'href' => '/zh/tests/iq-test-intelligence-quotient-assessment'], ['label' => $old]]]];
        $b = CorrectIqArticleCta::corrected($a, false);
        $this->assertSame('看看费马 52 题综合推理测试', $b['editorial_package_v1']['primary_cta']);
        $this->assertSame($old, $b['editorial_package_v1']['cta_slots'][1]['label']);
        $this->assertSame($a, CorrectIqArticleCta::corrected($b, true));
        foreach (['href', 'slot', 'label', 'type'] as $field) {
            $bad = $a;
            $bad['editorial_package_v1']['cta_slots'][0][$field] = 'different';
            try {
                CorrectIqArticleCta::corrected($bad, false);
                $this->fail();
            } catch (\DomainException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(\DomainException::class);
        CorrectIqArticleCta::corrected($b, false);
    }
}
