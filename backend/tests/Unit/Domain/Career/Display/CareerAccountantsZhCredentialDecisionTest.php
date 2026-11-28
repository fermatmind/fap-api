<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Career\Display;

use App\Domain\Career\Display\CareerContentV3Contract;
use PHPUnit\Framework\TestCase;

final class CareerAccountantsZhCredentialDecisionTest extends TestCase
{
    public function test_credential_decision_distinguishes_accounting_qualifications_and_audit_signing(): void
    {
        $root = dirname(__DIR__, 5).'/content_assets/career/current/careers/accountants-and-auditors';
        $zh = json_decode((string) file_get_contents($root.'/zh-CN.json'), true, 512, JSON_THROW_ON_ERROR);
        $en = json_decode((string) file_get_contents($root.'/en.json'), true, 512, JSON_THROW_ON_ERROR);

        CareerContentV3Contract::assert($zh);
        CareerContentV3Contract::assert($en);

        $path = $zh['display']['components']['career_path_block'];
        $requirements = $path['locale_requirements'];
        self::assertSame('中国大陆', $requirements['jurisdiction']);
        foreach ([
            '初级或中级会计专业技术资格与注册会计师执业资格分别核对',
            '法定审计由事务所承接',
            '由具备相应资格的人员按执业准则签署',
            '内部结账或税务申报也须按本单位授权办理',
        ] as $requiredBoundary) {
            self::assertStringContainsString($requiredBoundary, $requirements['credential_boundary']);
        }
        self::assertStringNotContainsString('必然加薪', $requirements['credential_boundary']);

        $links = array_column($path['source_links'], 'href', 'id');
        self::assertStringStartsWith('https://kjs.mof.gov.cn/', $links['b2-local-1']);
        self::assertStringStartsWith('https://kjs.mof.gov.cn/', $links['b2-local-2']);

        $enCopyKeys = collect($en['blocks'])
            ->flatMap(static fn (array $block): array => $block['items'])
            ->pluck('copy_key');
        self::assertTrue($enCopyKeys->contains('career.item.credential-decision'));
        self::assertTrue($enCopyKeys->contains('career.item.credential-boundary'));
    }

    public function test_credential_sources_are_current_primary_authorities(): void
    {
        $path = dirname(__DIR__, 5).'/content_assets/career/current/careers/accountants-and-auditors/zh-CN.json';
        $zh = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $sourcesItem = collect($zh['blocks'])
            ->flatMap(static fn (array $block): array => $block['items'])
            ->firstWhere('type', 'sources');
        $sources = collect($sourcesItem['data']['entries'])->keyBy('id');

        self::assertSame('中华人民共和国财政部', $sources['source-18']['publisher']);
        self::assertSame('中国注册会计师协会', $sources['source-19']['publisher']);
        self::assertSame('中国注册会计师协会', $sources['source-20']['publisher']);
        self::assertSame('主管部门法律时效解读', $sources['source-cicpa-cpa-law-effective-2027-revision']['evidence_type']);
        self::assertStringContainsString('2027-01-01', $sources['source-cicpa-cpa-law-effective-2027-revision']['period']);

        foreach (['source-18', 'source-19', 'source-20', 'source-cicpa-cpa-law-effective-2027-revision'] as $sourceId) {
            self::assertSame('中国大陆', $sources[$sourceId]['market']);
            self::assertStringStartsWith('https://', $sources[$sourceId]['url']);
            self::assertSame($sourceId === 'source-cicpa-cpa-law-effective-2027-revision' ? '2026-11-09' : '2026-08-29', $sources[$sourceId]['accessed_at']);
            self::assertNotSame('', $sources[$sourceId]['scope']);
            self::assertNotSame('', $sources[$sourceId]['limitation']);
        }
    }
}
