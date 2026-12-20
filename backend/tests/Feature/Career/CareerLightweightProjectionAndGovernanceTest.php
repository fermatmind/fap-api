<?php

declare(strict_types=1);

namespace Tests\Feature\Career;

use App\Domain\Career\Display\CareerContentV3AuthorityPackage;
use App\Domain\Career\Display\CareerContentV3CanonicalReader;
use App\Domain\Career\Display\CareerContentV3FactResolver;
use App\Domain\Career\Display\CareerCurrentAuthorityPackage;
use App\Domain\Career\Display\CareerJobDetailCanonicalCacheReader;
use App\Domain\Career\Display\CareerPageProjector;
use App\Domain\Career\Display\CareerPublicGovernanceResolver;
use App\Domain\Career\Publish\CareerRuntimePublishProjectionVisibility;
use App\Services\Career\CareerFilePageReader;
use App\Support\PublicProjectionCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\Fixtures\Career\CareerRuntimePublishProjectionVisibilityFixture;
use Tests\TestCase;

final class CareerLightweightProjectionAndGovernanceTest extends TestCase
{
    use RefreshDatabase;

    private function publication(bool $published, array $items = []): void
    {
        $this->app->instance(
            CareerRuntimePublishProjectionVisibility::class,
            new CareerRuntimePublishProjectionVisibilityFixture(
                defaultItemPublished: $published,
                items: $items,
            ),
        );
    }

    public function test_recruitment_signals_survive_compaction_and_old_v2_entries_are_bypassed(): void
    {
        $this->publication(true);

        foreach (['en', 'zh-CN', 'zh-TW'] as $locale) {
            $path = "/api/v0.5/career/jobs/paperhangers?locale={$locale}&projection_contract=career.detail.page.";
            $v1 = $this->getJson($path.'v1')->assertOk()->json('career_page');
            $v2 = $this->getJson($path.'v2')->assertOk()->json('career_page');
            $suffix = "paperhangers:{$locale}:".$v1['source_content_sha256'];
            self::assertSame('career:page:career.detail.page.v1:'.$suffix, CareerFilePageReader::cacheKey($v1));
            self::assertNotSame('career:page:career.detail.page.v2:'.$suffix, CareerFilePageReader::cacheKey($v2));

            $signals = static fn (array $page): array => collect($page['content']['blocks'])
                ->pluck('items')->flatten(1)->where('copy_key', 'career.item.recruitment-signals')->values()->all();
            self::assertNotEmpty($signals($v1));
            self::assertSame($signals($v1), $signals($v2));
        }
    }

    public function test_lightweight_v2_projection_preserves_display_sources_faq_native_items_and_reduces_bytes(): void
    {
        $this->publication(true);

        foreach (['accountants-and-auditors', 'electrical-engineers', 'acupuncturists', 'retail-sales-workers'] as $slug) {
            foreach (['en', 'zh-CN', 'zh-TW'] as $locale) {
                $v1Response = $this->getJson("/api/v0.5/career/jobs/{$slug}?locale={$locale}&projection_contract=career.detail.page.v1&include_alternate_index=1")
                    ->assertOk();
                $v2Response = $this->getJson("/api/v0.5/career/jobs/{$slug}?locale={$locale}&projection_contract=career.detail.page.v2&include_alternate_index=1")
                    ->assertOk();

                $v1 = $v1Response->json();
                $v2 = $v2Response->json();

                self::assertSame('career.detail.page.v1', $v1['bundle_version']);
                self::assertSame('career.detail.page.v2', $v2['bundle_version']);
                self::assertSame('career.detail.page.v2', $v2['career_page']['contract_version']);

                // All visible display components, hero, seo, facts, subject, crosswalks, and source hash stay identical.
                self::assertSame($v1['career_page']['source_content_sha256'], $v2['career_page']['source_content_sha256']);
                self::assertSame($v1['career_page']['subject'], $v2['career_page']['subject']);
                self::assertSame($v1['career_page']['hero'], $v2['career_page']['hero']);
                self::assertSame($v1['career_page']['seo'], $v2['career_page']['seo']);
                self::assertSame($v1['career_page']['display'], $v2['career_page']['display']);
                self::assertSame($v1['career_page']['content']['fact_register'] ?? null, $v2['career_page']['content']['fact_register'] ?? null);
                self::assertSame($v1['seo_contract'], $v2['seo_contract']);
                self::assertSame($v1['ontology']['crosswalks'], $v2['ontology']['crosswalks']);

                // Duplicate hero/seo inside content are stripped in v2.
                self::assertArrayNotHasKey('hero', $v2['career_page']['content']);
                self::assertArrayNotHasKey('seo', $v2['career_page']['content']);

                // Native items, FAQ items, sources, and missing markers remain 100% verbatim in blocks;
                // projected display items collapse to one stub per unique (copy_key, type) per block.
                $nativeIds = array_flip(array_column($v1['career_page']['display']['native_items'] ?? [], 'id'));
                foreach ($v1['career_page']['content']['blocks'] as $bIdx => $v1Block) {
                    $v2Block = $v2['career_page']['content']['blocks'][$bIdx];
                    self::assertSame($v1Block['id'], $v2Block['id']);
                    self::assertSame($v1Block['availability'], $v2Block['availability']);
                    $v2ById = array_column($v2Block['items'], null, 'id');
                    $v1CopyKeys = array_values(array_unique(array_column($v1Block['items'], 'copy_key')));
                    $v2CopyKeys = array_values(array_unique(array_column($v2Block['items'], 'copy_key')));
                    self::assertSame($v1CopyKeys, $v2CopyKeys, "{$slug}|{$locale}|{$v1Block['id']} copy_keys");
                    foreach ($v1Block['items'] as $v1Item) {
                        if (
                            $v1Item['availability'] !== 'available'
                            || in_array($v1Item['type'], ['sources', 'faq'], true)
                            || ($v1Item['copy_key'] ?? null) === 'career.item.recruitment-signals'
                            || isset($nativeIds[$v1Item['id']])
                        ) {
                            self::assertSame($v1Item, $v2ById[$v1Item['id']] ?? null, "{$slug}|{$locale}|{$v1Item['id']}");
                        } elseif (isset($v2ById[$v1Item['id']])) {
                            self::assertSame(['_projected_in_display' => true], $v2ById[$v1Item['id']]['data']);
                        }
                    }
                }

                // Heavy pages see strict payload reduction.
                self::assertLessThan(strlen($v1Response->getContent()), strlen($v2Response->getContent()));

                // Governance fields exist on both v1 and v2 with identical semantics.
                self::assertSame('published', $v2['publish_status']);
                self::assertTrue($v1['ai_link_eligible']);
                self::assertTrue($v2['ai_link_eligible']);
                self::assertIsBool($v2['ai_link_eligible']);
                self::assertSame(['en', 'zh', 'zh-TW'], $v2['verified_locales']);
                self::assertSame($slug, $v2['qualification_binding']['entity_id']);
                self::assertSame(
                    CareerPublicGovernanceResolver::toPublicLocale($locale),
                    $v2['qualification_binding']['locale'],
                );
                self::assertSame('career.detail.page.v2', $v2['qualification_binding']['content_version']);
                self::assertSame($v2['career_page']['source_content_sha256'], $v2['qualification_binding']['content_fingerprint']);

                // Alternate index parity for en/zh.
                if ($locale !== 'zh-TW') {
                    self::assertSame($v1['alternate_index_v1'], $v2['alternate_index_v1']);
                }
            }
        }
    }

    public function test_v2_uses_isolated_cache_key_and_does_not_corrupt_v1_cache(): void
    {
        $this->publication(true);
        $codec = app(CareerJobDetailCanonicalCacheReader::class);

        $v2 = $this->getJson('/api/v0.5/career/jobs/actors?locale=zh-CN&projection_contract=career.detail.page.v2')
            ->assertOk()
            ->json('career_page');
        $v1 = $this->getJson('/api/v0.5/career/jobs/actors?locale=zh-CN&projection_contract=career.detail.page.v1')
            ->assertOk()
            ->json('career_page');

        $v1Key = CareerFilePageReader::cacheKey($v1);
        $v2Key = CareerFilePageReader::cacheKey($v2);
        self::assertNotSame($v1Key, $v2Key);
        self::assertSame($v1, $codec->decode(PublicProjectionCache::get($v1Key)));
        self::assertSame($v2, $codec->decode(PublicProjectionCache::get($v2Key)));
    }

    public function test_verified_locales_excludes_unpublished_and_never_treats_zh_cn_as_zh_tw(): void
    {
        $this->publication(true, ['actors|zh' => ['runtime_publish_state' => 'held']]);
        $bundle = $this->getJson('/api/v0.5/career/jobs/actors?locale=en&projection_contract=career.detail.page.v2&include_alternate_index=1')
            ->assertOk()
            ->json();

        self::assertSame('published', $bundle['publish_status']);
        self::assertSame(['en'], $bundle['verified_locales']);
        self::assertFalse($bundle['alternate_index_v1']);

        // Bilingual-only package must NOT list zh-TW even when zh-CN is published.
        $backendRoot = sys_get_temp_dir().'/career-gov-bilingual-'.bin2hex(random_bytes(8));
        try {
            $relative = CareerCurrentAuthorityPackage::RELATIVE_PATH;
            $root = $backendRoot.'/'.$relative;
            $source = base_path($relative);
            mkdir($root.'/careers/actors', 0700, true);
            $files = [];
            foreach (['en', 'zh-CN'] as $loc) {
                $relPath = 'careers/actors/'.$loc.'.json';
                $bytes = (string) file_get_contents($source.'/'.$relPath);
                $decoded = json_decode($bytes, true, 512, JSON_THROW_ON_ERROR);
                file_put_contents($root.'/'.$relPath, $bytes);
                $files[] = [
                    'bytes' => strlen($bytes),
                    'canonical_slug' => 'actors',
                    'locale' => $loc,
                    'path' => $relPath,
                    'sha256' => hash('sha256', $bytes),
                    'source_content_sha256' => $decoded['source_content_sha256'],
                ];
            }
            $slugHash = CareerCurrentAuthorityPackage::hashValue(['actors']);
            $manifest = [
                'authority_path' => 'backend/content_assets/career/current',
                'compiler_version' => CareerContentV3AuthorityPackage::COMPILER_VERSION,
                'contract_version' => CareerContentV3AuthorityPackage::CONTRACT_VERSION,
                'schema_version' => CareerContentV3AuthorityPackage::SCHEMA_VERSION,
                'source_registry_sha256' => str_repeat('a', 64),
                'coverage' => ['slugs' => 1, 'locales' => 2, 'locale_pages' => 2, 'files' => 2, 'enhanced_locale_pages' => 2, 'legacy_locale_pages' => 0],
                'files' => $files,
                'locales' => ['en', 'zh-CN'],
                'set_hashes' => [
                    'slug_set_sha256' => $slugHash,
                    'locale_page_set_sha256' => CareerCurrentAuthorityPackage::hashValue(['actors|en', 'actors|zh-CN']),
                    'source_semantic_aggregate_sha256' => CareerCurrentAuthorityPackage::hashValue(array_column($files, 'source_content_sha256')),
                ],
            ];
            $manifest['aggregate_sha256'] = CareerCurrentAuthorityPackage::hashValue($manifest);
            file_put_contents($root.'/manifest.json', CareerCurrentAuthorityPackage::encodePrettyCanonical($manifest));

            $package = new CareerContentV3AuthorityPackage(1, 2, 2, $slugHash);
            $reader = new CareerContentV3CanonicalReader($package, $backendRoot);
            $this->app->instance(CareerContentV3CanonicalReader::class, $reader);
            $this->app->instance(CareerPageProjector::class, new CareerPageProjector($reader, $package, new CareerContentV3FactResolver));
            $this->publication(true);

            $bilingual = $this->getJson('/api/v0.5/career/jobs/actors?locale=zh-CN&projection_contract=career.detail.page.v2')
                ->assertOk()
                ->json();
            self::assertSame(['en', 'zh'], $bilingual['verified_locales']);
        } finally {
            File::deleteDirectory($backendRoot);
        }
    }

    public function test_ai_link_eligible_fail_closed_rules_and_fingerprint_binding(): void
    {
        $projector = app(CareerPageProjector::class);
        $resolver = new CareerPublicGovernanceResolver;

        // 1. Clean page with matching fingerprint verdict => true; missing or drifted fingerprint => false.
        $cleanPage = $projector->read('acupuncturists', 'zh-TW');
        $version = $cleanPage['contract_version'];
        $hash = $cleanPage['source_content_sha256'];
        self::assertSame([], CareerPublicGovernanceResolver::detectAiTaskDefects($cleanPage));
        self::assertTrue($resolver->evaluateAiLinkEligible('acupuncturists', 'zh-TW', 'published', true, $cleanPage));
        self::assertFalse((new CareerPublicGovernanceResolver([]))->evaluateAiLinkEligible('acupuncturists', 'zh-TW', 'published', true, $cleanPage));
        $changed = $cleanPage;
        $changed['source_content_sha256'] = str_repeat('0', 64);
        self::assertFalse($resolver->evaluateAiLinkEligible('acupuncturists', 'zh-TW', 'published', true, $changed));
        self::assertFalse($resolver->evaluateAiLinkEligible('acupuncturists', 'zh-TW', 'published', true, $cleanPage, [
            "acupuncturists|zh-TW|{$hash}" => 'clean',
            "acupuncturists|zh-TW|stale|{$hash}" => 'clean',
        ]));
        self::assertTrue($resolver->evaluateAiLinkEligible('acupuncturists', 'zh-TW', 'published', true, $cleanPage, [
            "acupuncturists|zh-TW|{$version}|{$hash}" => 'clean',
        ]));
        // Fingerprint drift immediately revokes eligibility.
        self::assertFalse($resolver->evaluateAiLinkEligible('acupuncturists', 'zh-TW', 'published', true, $cleanPage, [
            "acupuncturists|zh-TW|{$version}|".str_repeat('0', 64) => 'clean',
        ]));
        // Non-published / withdrawn / noindex / unresolved hint all stay false.
        self::assertFalse($resolver->evaluateAiLinkEligible('acupuncturists', 'zh-TW', 'withdrawn', true, $cleanPage, [
            "acupuncturists|zh-TW|{$version}|{$hash}" => 'clean',
        ]));
        self::assertFalse($resolver->evaluateAiLinkEligible('acupuncturists', 'zh-TW', 'unknown', true, $cleanPage, [
            "acupuncturists|zh-TW|{$version}|{$hash}" => 'clean',
        ]));
        self::assertFalse($resolver->evaluateAiLinkEligible('acupuncturists', 'zh-TW', 'published', false, $cleanPage, [
            "acupuncturists|zh-TW|{$version}|{$hash}" => 'clean',
        ]));
        self::assertFalse($resolver->evaluateAiLinkEligible('acupuncturists', 'zh-TW', 'published', true, $cleanPage, [
            "acupuncturists|zh-TW|{$version}|{$hash}" => 'hint',
        ]));

        // Recreate defects on copies of the repaired pages. Even a matching grant must fail.
        foreach ([
            ['agricultural-sciences-teachers-postsecondary', 'en', 'G01'],
            ['agricultural-sciences-teachers-postsecondary', 'zh-CN', '编辑G01试验'],
            ['kindergarten-and-elementary-school-teachers', 'en', 'V lesson plan'],
            ['landscaping-and-groundskeeping-workers', 'en', 'three fictional observations'],
            ['oral-and-maxillofacial-surgeons', 'en', 'another occupation'],
            ['gambling-dealers', 'zh-TW', '虛構材料'],
            ['gaming-services-occupations', 'zh-TW', 'AT26-V1'],
        ] as [$badSlug, $badLocale, $leak]) {
            $badPage = $projector->read($badSlug, $badLocale);
            self::assertSame([], CareerPublicGovernanceResolver::detectAiTaskDefects($badPage));
            $duplicate = $badPage;
            $duplicate['display']['components']['ai_impact_table']['task_rows'][1] = $duplicate['display']['components']['ai_impact_table']['task_rows'][0];
            self::assertContains('duplicate_task_row', CareerPublicGovernanceResolver::detectAiTaskDefects($duplicate));
            $badPage['display']['components']['ai_impact_table']['task_rows'][0]['任务'] = $leak;
            $defects = CareerPublicGovernanceResolver::detectAiTaskDefects($badPage);
            self::assertNotEmpty($defects, "Expected defect detection on {$badSlug}|{$badLocale}");
            $pubLoc = CareerPublicGovernanceResolver::toPublicLocale($badLocale);
            self::assertFalse($resolver->evaluateAiLinkEligible($badSlug, $badLocale, 'published', true, $badPage, [
                "{$badSlug}|{$pubLoc}|{$badPage['contract_version']}|{$badPage['source_content_sha256']}" => 'clean',
            ]));
        }
    }

    public function test_build_public_projections_command_generates_verified_shards_and_manifest(): void
    {
        $outDir = sys_get_temp_dir().'/career-v2-projections-'.bin2hex(random_bytes(8));
        try {
            $this->artisan('career:build-public-projections', [
                '--slug' => 'accountants-and-auditors',
                '--output-dir' => $outDir,
                '--warm-cache' => true,
            ])->assertSuccessful();

            $manifestPath = $outDir.'/manifest.json';
            self::assertFileExists($manifestPath);
            $manifest = json_decode((string) file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('career.detail.page.v2', $manifest['contract_version']);
            self::assertSame(3, $manifest['count']);
            foreach ($manifest['items'] as $item) {
                $shard = $outDir.'/'.$item['shard_path'];
                self::assertFileExists($shard);
                self::assertSame($item['projection_sha256'], hash_file('sha256', $shard));
                self::assertLessThan($item['v1_bytes'], $item['v2_bytes']);
            }
        } finally {
            File::deleteDirectory($outDir);
        }
    }
}
