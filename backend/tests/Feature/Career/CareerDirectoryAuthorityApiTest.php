<?php

declare(strict_types=1);

namespace Tests\Feature\Career;

use App\Domain\Career\Display\CareerContentV3CanonicalReader;
use App\Domain\Career\Publish\CareerRuntimePublishProjectionVisibility;
use App\Models\CareerJobDisplayAsset;
use App\Models\Occupation;
use App\Models\OccupationCrosswalk;
use App\Models\OccupationFamily;
use App\Services\Career\PublicCareerAuthorityResponseCache;
use App\Support\Career\CareerVerifyOnlyRequestAuthorizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Tests\Concerns\UsesCareerDetailCacheFixture;
use Tests\Fixtures\Career\CareerRuntimePublishProjectionVisibilityFixture;
use Tests\TestCase;

final class CareerDirectoryAuthorityApiTest extends TestCase
{
    use RefreshDatabase;
    use UsesCareerDetailCacheFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->installCareerDetailCacheFixture();

        Cache::flush();
    }

    public function test_preschool_slugs_keep_independent_detail_and_directory_with_shared_onet_code(): void
    {
        $slugs = ['preschool-teachers', 'preschool-teachers-except-special-education'];
        foreach ($slugs as $slug) {
            $occupation = $this->createDirectoryOccupation($slug, $slug, '学前教师', 'education', 'Education');
            OccupationCrosswalk::query()->where('occupation_id', $occupation->id)
                ->where('source_system', 'onet_soc_2019')->update(['source_code' => '25-2011.00']);
            OccupationCrosswalk::query()->where('occupation_id', $occupation->id)
                ->where('source_system', 'us_soc')->update(['source_code' => '25-2011']);
        }
        $this->publishRuntimeProjection($slugs);
        $this->warmDirectoryAuthority();
        foreach (['en', 'zh-CN'] as $locale) {
            foreach ($slugs as $slug) {
                $this->getJson('/api/v0.5/career/jobs/'.$slug.'?locale='.$locale)
                    ->assertOk()->assertJsonPath('identity.canonical_slug', $slug)
                    ->assertJsonPath('career_page.subject.canonical_slug', $slug);
            }
            $items = $this->getJson('/api/v0.5/career/directory?locale='.$locale)
                ->assertOk()->assertJsonPath('pagination.total', 2)->json('items');
            self::assertEqualsCanonicalizing($slugs, array_column($items, 'slug'));
            $this->getJson('/api/v0.5/career/directory?locale='.$locale.'&q=preschool')
                ->assertOk()->assertJsonPath('pagination.total', 2);
        }
    }

    public function test_historical_url_outside_fixed_inventory_still_resolves_detail(): void
    {
        $target = 'preschool-teachers';
        $this->createDirectoryOccupation($target, 'Preschool Teachers', '学前教师', 'education', 'Education');
        $this->publishRuntimeProjection([$target]);
        $reader = $this->getMockBuilder(\App\Domain\Career\Display\CareerContentV3CanonicalReader::class)
            ->setConstructorArgs([app(\App\Domain\Career\Display\CareerContentV3AuthorityPackage::class)])
            ->onlyMethods(['authority'])->getMock();
        $authority = app(\App\Domain\Career\Display\CareerContentV3CanonicalReader::class)->authority();
        $authority['manifest']['identity_aliases'] = ['old-preschool-teacher-url' => $target];
        $reader->expects(self::atLeastOnce())->method('authority')->willReturn($authority);
        app()->instance(\App\Domain\Career\Display\CareerCurrentIdentity::class,
            new \App\Domain\Career\Display\CareerCurrentIdentity($reader));
        $this->getJson('/api/v0.5/career/jobs/old-preschool-teacher-url?locale=zh-CN')
            ->assertOk()->assertJsonPath('identity.canonical_slug', $target);
    }

    public function test_fermatmind_career_slugs_keep_distinct_detail_and_directory_identity(): void
    {
        $careers = [
            'insulation-workers' => ['Insulation Workers', '机械保温隔热工', 'construction', 'Construction'],
            'insulation-workers-mechanical' => ['Insulation Workers, Mechanical', '机械绝缘工', 'construction', 'Construction'],
            'librarians' => ['Librarians', '图书馆员与媒体馆藏专员', 'education', 'Education'],
            'librarians-and-media-collections-specialists' => ['Librarians and Media Collections Specialists', '图书管理员及媒体资料专员', 'education', 'Education'],
        ];
        foreach ($careers as $slug => [$english, $chinese, $family, $familyName]) {
            $this->createDirectoryOccupation($slug, $english, $chinese, $family, $familyName);
        }
        $this->publishRuntimeProjection(array_keys($careers));
        $this->warmDirectoryAuthority();
        foreach (array_keys($careers) as $slug) {
            $this->getJson('/api/v0.5/career/jobs/'.$slug.'?locale=zh-CN')
                ->assertOk()->assertJsonPath('identity.canonical_slug', $slug)
                ->assertJsonPath('career_page.subject.canonical_slug', $slug);
        }
        $items = $this->getJson('/api/v0.5/career/directory?locale=zh-CN')
            ->assertOk()->assertJsonPath('pagination.total', 4)->json('items');
        self::assertEqualsCanonicalizing(array_keys($careers), array_column($items, 'slug'));
    }

    public function test_preschool_detail_does_not_depend_on_other_slug_publication(): void
    {
        $slug = 'preschool-teachers';
        $this->createDirectoryOccupation($slug, 'Preschool Teachers', '学前教师', 'education', 'Education');
        $this->publishRuntimeProjection([$slug]);
        $this->getJson('/api/v0.5/career/jobs/'.$slug.'?locale=zh-CN')
            ->assertOk()->assertJsonPath('identity.canonical_slug', $slug);
        $this->getJson('/api/v0.5/career/jobs/preschool-teachers-except-special-education?locale=zh-CN')
            ->assertNotFound();
    }

    public function test_current_names_reach_detail_directory_and_name_search(): void
    {
        $slugs = [
            'drywall-and-ceiling-tile-installers-and-tapers',
            'agents-and-business-managers-of-artists-performers-and-athletes',
            'airline-pilots-copilots-and-flight-engineers',
            'animal-control-workers',
        ];
        foreach ($slugs as $slug) {
            $this->createDirectoryOccupation($slug, 'Old name', '旧名称', 'test-family', 'Test family');
        }
        $this->publishRuntimeProjection($slugs);
        $this->warmDirectoryAuthority();
        $reader = app(\App\Domain\Career\Display\CareerContentV3CanonicalReader::class);
        foreach ($slugs as $slug) {
            foreach (['en', 'zh-CN'] as $locale) {
                $title = $reader->subjectName($slug, $locale);
                $field = $locale === 'en' ? 'canonical_en' : 'canonical_zh';
                $this->getJson('/api/v0.5/career/jobs/'.$slug.'?locale='.$locale)
                    ->assertOk()->assertJsonPath('titles.'.$field, $title)
                    ->assertJsonPath('identity.canonical_slug', $slug)
                    ->assertJsonPath('career_page.subject.canonical_slug', $slug);
                $this->getJson('/api/v0.5/career/directory?locale='.$locale.'&q='.urlencode($title))
                    ->assertOk()->assertJsonPath('pagination.total', 1)
                    ->assertJsonPath('items.0.title', $title)
                    ->assertJsonPath('items.0.slug', $slug);
            }
        }
    }

    public function test_step2_directory_fixture_previews_activates_reads_back_and_restores_both_locales(): void
    {
        $stream = fopen(base_path('tests/Fixtures/Career/step2_directory_511.csv'), 'r');
        self::assertSame(['slug', 'priority', 'before_directory_name'], fgetcsv($stream, escape: ''));
        $oldNames = [];
        $families = [];
        $priorities = [];
        while (($row = fgetcsv($stream, escape: '')) !== false) {
            [$slug, $priority, $legacyTitle] = $row;
            self::assertArrayNotHasKey($slug, $oldNames);
            $oldNames[$slug] = $legacyTitle;
            $priorities[$priority] = ($priorities[$priority] ?? 0) + 1;
            $family = match ($slug) {
                'database-architects' => 'computer-and-information-technology',
                'radiologic-technologists-and-technicians' => 'healthcare',
                'astronomers' => 'life-physical-and-social-science',
                default => 'step2-replay',
            };
            $families[$slug] = $family;
            $this->createDirectoryOccupation($slug, $slug, $legacyTitle, $family, $family);
        }
        fclose($stream);
        self::assertSame(['P0' => 39, 'P1' => 446, 'P2' => 26], $priorities);
        $this->publishRuntimeProjection(array_keys($oldNames));
        $cache = app(PublicCareerAuthorityResponseCache::class);
        $reader = app(CareerContentV3CanonicalReader::class);

        $legacy = $cache->previewDirectoryReadModels();
        foreach ($legacy as $locale => &$payload) {
            foreach ($payload['items'] as &$item) {
                unset($item['current_zh_title']);
                $item['title_zh'] = $oldNames[$item['slug']];
                if ($locale === 'zh-CN') {
                    $item['title'] = $item['title_zh'];
                }
                $item['search_text'] = $item['slug'].' '.$item['title_en'].' '.$item['title_zh'];
            }
            unset($item);
        }
        unset($payload);
        $oldVersions = $cache->publishDirectoryReadModelsAtomically($legacy);
        $warm = ['--directory-only' => true, '--directory-names-only' => true, '--json' => true];

        self::assertSame(0, Artisan::call('career:warm-public-authority-cache', $warm + ['--dry-run' => true]));
        $preview = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('dry-run', $preview['status']);
        foreach ($oldVersions as $locale => $version) {
            self::assertSame(511, $preview['entries'][$locale]['members']);
            self::assertSame(511, $preview['entries'][$locale]['detail_ready']);
            self::assertSame($version, $cache->directoryCacheStatus($locale)['active_version']);
            self::assertSame($legacy[$locale], $cache->directoryReadModelPayload($locale, false));
        }

        $compareActive = '--expect-directory-active';
        self::assertSame(1, Artisan::call('career:warm-public-authority-cache', $warm + [
            $compareActive => $oldVersions['zh-CN'].','.$oldVersions['en'],
        ]));
        foreach ($oldVersions as $locale => $version) {
            self::assertSame($version, $cache->directoryCacheStatus($locale)['active_version']);
        }
        self::assertSame(0, Artisan::call('career:warm-public-authority-cache', $warm + [
            $compareActive => $oldVersions['en'].','.$oldVersions['zh-CN'],
        ]));
        $active = [];
        $names = [];
        foreach ($oldVersions as $locale => $version) {
            $status = $cache->directoryCacheStatus($locale);
            self::assertNotSame($version, $status['active_version']);
            self::assertSame($version, $status['lkg_version']);
            $active[$locale] = $status['active_version'];
            $items = array_column($cache->directoryReadModelPayload($locale, false)['items'], null, 'slug');
            self::assertEqualsCanonicalizing(array_keys($oldNames), array_keys($items));
            $legacyBySlug = array_column($legacy[$locale]['items'], null, 'slug');
            foreach ($items as $slug => $item) {
                self::assertSame($legacyBySlug[$slug]['canonical_path'], $item['canonical_path']);
                self::assertSame($legacyBySlug[$slug]['detail_ready'], $item['detail_ready']);
                $expected = $slug === 'secondary-school-teachers-except-special-and-career-technical-education'
                    ? '普通中学学科教师'
                    : $reader->subjectName($slug, 'zh-CN');
                self::assertSame($expected, $item['title_zh'], $slug);
                self::assertSame($families[$slug], $item['family']['slug']);
                $names[$slug] = $item['title_zh'];
            }
        }
        self::assertSame(0, Artisan::call('career:warm-public-authority-cache', $warm + [
            $compareActive => $active['en'].','.$active['zh-CN'],
        ]));
        self::assertSame($active['en'], $cache->directoryCacheStatus('en')['active_version']);
        self::assertSame($active['zh-CN'], $cache->directoryCacheStatus('zh-CN')['active_version']);

        $readback = [];
        for ($page = 1; $page <= 6; $page++) {
            $items = $this->getJson('/api/v0.5/career/directory?locale=zh-CN&per_page=100&page='.$page)
                ->assertOk()->assertJsonPath('pagination.total', 511)->json('items');
            foreach ($items as $item) {
                self::assertArrayNotHasKey($item['slug'], $readback);
                self::assertSame($families[$item['slug']], $item['family']['slug']);
                $readback[$item['slug']] = $item['title'];
            }
        }
        self::assertEquals($names, $readback);
        foreach (['database-architects' => '数据库架构师', 'radiologic-technologists-and-technicians' => '医学影像技师',
            'astronomers' => '天文学家'] as $slug => $name) {
            $this->getJson('/api/v0.5/career/directory?locale=zh-CN&q='.urlencode($name))
                ->assertOk()->assertJsonFragment(['slug' => $slug, 'title' => $name]);
        }

        $restore = '--restore-directory-lkg';
        self::assertSame(1, Artisan::call('career:warm-public-authority-cache', [$restore => implode(',', [...array_values($oldVersions), ...array_values($oldVersions)])]));
        self::assertSame($active['en'], $cache->directoryCacheStatus('en')['active_version']);
        self::assertSame($active['zh-CN'], $cache->directoryCacheStatus('zh-CN')['active_version']);
        self::assertSame(1, Artisan::call('career:warm-public-authority-cache', [
            $restore => implode(',', [...array_values($active), $oldVersions['zh-CN'], $oldVersions['en']]),
        ]));
        self::assertSame($active['en'], $cache->directoryCacheStatus('en')['active_version']);
        self::assertSame($active['zh-CN'], $cache->directoryCacheStatus('zh-CN')['active_version']);
        self::assertSame(0, Artisan::call('career:warm-public-authority-cache', [
            $restore => implode(',', [...array_values($active), ...array_values($oldVersions)]),
        ]));
        foreach ($oldVersions as $locale => $version) {
            $status = $cache->directoryCacheStatus($locale);
            self::assertSame($version, $status['active_version']);
            self::assertSame($version, $status['lkg_version']);
            self::assertSame($legacy[$locale], $cache->directoryReadModelPayload($locale, false));
        }
        $this->getJson('/api/v0.5/career/directory?locale=zh-CN&q=astronomers')
            ->assertOk()->assertJsonPath('items.0.title', '其他职业');
    }

    public function test_current_source_scope_survives_legacy_transport_cleanup(): void
    {
        $slug = 'administrative-services-managers';
        $sourceScopes = static function (array $content): array {
            $blocks = array_column($content['blocks'], null, 'id');
            $sources = $blocks['source-register']['items'][0]['data']['entries'];

            return array_column($sources, 'scope', 'id');
        };
        $expected = $sourceScopes(app(CareerContentV3CanonicalReader::class)->page($slug, 'zh-CN'));
        self::assertSame('industry_proxy', $expected['nbs'] ?? null);
        $this->createDirectoryOccupation($slug, 'Administrative Services Managers', '行政服务经理', 'business-finance', 'Business and Finance');
        $this->publishRuntimeProjection([$slug]);

        $public = $this->getJson('/api/v0.5/career/jobs/'.$slug.'?locale=zh-CN')
            ->assertOk()
            ->assertJsonPath('identity.canonical_slug', $slug)
            ->assertJsonMissingPath('display_surface_v1')
            ->json('career_page.content');

        self::assertSame($expected, $sourceScopes($public));
        self::assertArrayNotHasKey('audit_fields', $public);
    }

    public function test_it_returns_paginated_lightweight_directory_authority(): void
    {
        $this->createDirectoryOccupation('accountants-and-auditors', 'Accountants and Auditors', '会计师与审计师', 'business-finance', 'Business and Finance');
        $this->createDirectoryOccupation('actuaries', 'Actuaries', '精算师', 'business-finance', 'Business and Finance');
        $this->createDirectoryOccupation('actors', 'Actors', '演员', 'arts-media', 'Arts and Media');
        $this->publishRuntimeProjection(['accountants-and-auditors', 'actuaries', 'actors']);
        $this->assertTrue(app(PublicCareerAuthorityResponseCache::class)->jobDetailCacheIsReady('accountants-and-auditors', 'en'));
        $this->assertTrue(app(PublicCareerAuthorityResponseCache::class)->jobDetailCacheIsReady('actuaries', 'en'));
        $this->assertTrue(app(PublicCareerAuthorityResponseCache::class)->jobDetailCacheIsReady('actors', 'en'));
        $warmSummary = app(PublicCareerAuthorityResponseCache::class)->warm();
        $this->assertSame(3, data_get($warmSummary, 'job_index_en.member_count'));

        $response = $this->getJson('/api/v0.5/career/directory?locale=en&page=1&per_page=2')
            ->assertOk()
            ->assertJsonPath('authority_version', 'career.directory_authority.v1')
            ->assertJsonPath('bundle_kind', 'career_directory')
            ->assertJsonPath('public_truth.public_detail_indexable_count', 3)
            ->assertJsonPath('public_truth.directory_member_count', 3)
            ->assertJsonPath('public_truth.future_scale_ready', true)
            ->assertJsonPath('pagination.page', 1)
            ->assertJsonPath('pagination.per_page', 2)
            ->assertJsonPath('pagination.total', 3)
            ->assertJsonPath('pagination.total_pages', 2)
            ->assertJsonPath('pagination.has_next_page', true)
            ->assertJsonPath('filters.locale', 'en')
            ->assertJsonCount(2, 'items')
            ->assertJsonPath('items.0.canonical_path', '/en/career/jobs/accountants-and-auditors')
            ->assertJsonPath('items.0.detail_ready', true)
            ->assertJsonPath('items.0.indexable', true)
            ->assertJsonPath('items.0.family.slug', 'business-finance')
            ->assertJsonMissingPath('items.0.truth_summary')
            ->assertJsonMissingPath('items.0.score_summary')
            ->assertJsonMissingPath('items.0.provenance_meta');

        $response->assertJsonPath('items.1.slug', 'actors')
            ->assertJsonPath('items.1.detail_ready', true)
            ->assertJsonPath('items.1.indexable', true);
        self::assertSame(['accountants-and-auditors', 'actors', 'actuaries'], array_column(
            app(\App\Services\Career\CareerDirectoryAuthorityService::class)->indexableItems('en'), 'slug',
        ));
        $traditional = app(\App\Services\Career\CareerDirectoryAuthorityService::class)->indexableItems('zh-TW');
        self::assertSame(['accountants-and-auditors', 'actors', 'actuaries'], array_column($traditional, 'slug'));
        self::assertSame('/zh-TW/career/jobs/accountants-and-auditors', $traditional[0]['canonical_path']);
        self::assertSame('zh-TW', $traditional[0]['locale']);

        $this->assertSame(
            ['arts-media', 'business-finance'],
            collect($response->json('facets.families'))->pluck('slug')->all(),
        );
    }

    public function test_signed_verify_only_directory_read_does_not_write_cache_state_log(): void
    {
        $this->createDirectoryOccupation('actuaries', 'Actuaries', '精算师', 'business-finance', 'Business and Finance');
        $this->publishRuntimeProjection(['actuaries']);
        $this->warmDirectoryAuthority();
        Log::spy();
        $requestUri = '/api/v0.5/career/directory?locale=en&per_page=100';

        $this->withHeaders($this->verifyOnlyHeaders($requestUri))
            ->getJson($requestUri)
            ->assertOk()
            ->assertJsonPath('pagination.total', 1);

        Log::shouldNotHaveReceived('info');
    }

    public function test_url_truth_accepts_browsable_locale_with_zero_indexable_bodies(): void
    {
        $reader = $this->getMockBuilder(\Tests\Support\DynamicCareerContentV3CanonicalReader::class)
            ->setConstructorArgs([app(\App\Domain\Career\Compilation\CareerContentV3Projector::class)])
            ->onlyMethods(['hasPublicBody'])->getMock();
        $reader->method('hasPublicBody')->willReturn(false);
        app()->instance(\App\Domain\Career\Display\CareerContentV3CanonicalReader::class, $reader);

        $this->createDirectoryOccupation('actuaries', 'Actuaries', '精算师', 'business-finance', 'Business and Finance');
        $this->publishRuntimeProjection(['actuaries']);
        $this->warmDirectoryAuthority();
        config(['seo_intel.enabled' => true]);

        $directory = app(\App\Services\Career\CareerDirectoryAuthorityService::class);
        $this->assertCount(1, $directory->browseItems('en', false));
        $this->assertSame([], $directory->indexableItems('en', false));
        $records = app(\App\Services\SeoIntel\Sources\CurrentPublicUrlAuthoritySource::class)->candidates();
        $this->assertNotEmpty($records);
        $this->assertSame([], array_values(array_filter($records, static fn ($record): bool => $record->locale === 'en' && $record->sourceAuthority === 'career_runtime_publish_projection')));
        $manifestRecord = current(array_filter($records, static fn ($record): bool => $record->locale === 'en' && $record->sourceAuthority === 'career_current_manifest'
            && $record->entityIdOrSlug === 'actuaries'));
        $this->assertNotFalse($manifestRecord);
        $this->assertFalse((new \App\Services\SeoIntel\UrlTruth\EffectivePublicUrlEvaluator)
            ->evaluate($manifestRecord)['effective_public']);
    }

    public function test_url_truth_still_rejects_unavailable_directory_authority(): void
    {
        $this->createDirectoryOccupation('actuaries', 'Actuaries', '精算师', 'business-finance', 'Business and Finance');
        $this->publishRuntimeProjection(['actuaries']);
        $this->warmDirectoryAuthority();
        Cache::flush();
        config(['seo_intel.enabled' => true]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('PUBLIC_AUTHORITY_CAREER_UNAVAILABLE');
        app(\App\Services\SeoIntel\Sources\CurrentPublicUrlAuthoritySource::class)->candidates();
    }

    public function test_url_truth_still_rejects_truly_empty_directory_authority(): void
    {
        $this->warmDirectoryAuthority();
        config(['seo_intel.enabled' => true]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('PUBLIC_AUTHORITY_CAREER_UNDETERMINED');
        app(\App\Services\SeoIntel\Sources\CurrentPublicUrlAuthoritySource::class)->candidates();
    }

    public function test_signed_verify_only_directory_failure_returns_bounded_503_without_logging(): void
    {
        Log::spy();
        Cache::shouldReceive('get')->andThrow(new \RuntimeException('cache unavailable'));
        $requestUri = '/api/v0.5/career/directory?locale=en&per_page=100';

        $this->withHeaders($this->verifyOnlyHeaders($requestUri))
            ->getJson($requestUri)
            ->assertStatus(503)
            ->assertExactJson(['message' => 'career verify-only read unavailable.']);

        Log::shouldNotHaveReceived('info');
        Log::shouldNotHaveReceived('error');
    }

    public function test_it_filters_by_family_and_query_without_exposing_full_job_index_fields(): void
    {
        $this->createDirectoryOccupation('accountants-and-auditors', 'Accountants and Auditors', '会计师与审计师', 'business-finance', 'Business and Finance');
        $this->createDirectoryOccupation('actuaries', 'Actuaries', '精算师', 'business-finance', 'Business and Finance');
        $this->createDirectoryOccupation('actors', 'Actors', '演员', 'arts-media', 'Arts and Media');
        $this->publishRuntimeProjection(['accountants-and-auditors', 'actuaries', 'actors']);
        $this->warmDirectoryAuthority();

        $this->getJson('/api/v0.5/career/directory?locale=zh-CN&family=business-finance&q=actuar&page=1&per_page=50')
            ->assertOk()
            ->assertJsonPath('filters.locale', 'zh-CN')
            ->assertJsonPath('filters.family', 'business-finance')
            ->assertJsonPath('filters.q', 'actuar')
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.slug', 'actuaries')
            ->assertJsonPath('items.0.title', '精算师')
            ->assertJsonPath('items.0.canonical_path', '/zh/career/jobs/actuaries');
    }

    public function test_it_excludes_held_noindex_and_stub_only_entries(): void
    {
        $this->createDirectoryOccupation('actuaries', 'Actuaries', '精算师', 'business-finance', 'Business and Finance');
        $this->createDirectoryOccupation('software-developers', 'Software Developers', '软件开发人员', 'software', 'Software');
        $this->createDirectoryOccupation('private-investigators', 'Private Investigators', '私家侦探', 'protective-service', 'Protective Service');
        $this->publishRuntimeProjection([
            'actuaries',
            'software-developers',
            'private-investigators' => [
                'robots_indexable' => false,
                'runtime_publish_state' => 'blocked',
                'detail_route_enabled' => false,
                'release_gate_pass' => false,
            ],
        ]);
        $this->warmDirectoryAuthority();

        $slugs = collect($this->getJson('/api/v0.5/career/directory?locale=en&per_page=100')->assertOk()->json('items'))
            ->pluck('slug')
            ->all();

        $this->assertSame(['actuaries'], $slugs);
    }

    public function test_transient_detail_cache_loss_preserves_internal_authority_but_removes_the_public_link(): void
    {
        $this->createDirectoryOccupation('actuaries', 'Actuaries', '精算师', 'business-finance', 'Business and Finance');
        $this->publishRuntimeProjection(['actuaries']);
        $this->warmDirectoryAuthority();

        $this->getJson('/api/v0.5/career/directory?locale=en&per_page=100')
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('items.0.indexable', true)
            ->assertJsonPath('items.0.detail_ready', true);

        $responseCache = app(PublicCareerAuthorityResponseCache::class);
        $responseCache->forgetJobDetailPayload('actuaries', 'en');
        $responseCache->warmDirectoryReadModels(['en']);

        $internalReadModel = $responseCache->directoryReadModelPayload('en');
        $this->assertSame(1, $internalReadModel['public_count']);
        $this->assertFalse($internalReadModel['items'][0]['detail_ready']);

        $this->getJson('/api/v0.5/career/directory?locale=en&per_page=100')
            ->assertOk()
            ->assertJsonPath('public_truth.public_detail_indexable_count', 0)
            ->assertJsonPath('public_truth.directory_member_count', 0)
            ->assertJsonPath('pagination.total', 0)
            ->assertJsonCount(0, 'facets.families')
            ->assertJsonCount(0, 'items');

        $this->assertDatabaseHas('occupations', ['canonical_slug' => 'actuaries']);
    }

    public function test_full_warm_keeps_the_job_index_complete_when_detail_caches_are_cold(): void
    {
        $this->createDirectoryOccupation('accountants-and-auditors', 'Accountants and Auditors', '会计师与审计师', 'business-finance', 'Business and Finance');
        $this->createDirectoryOccupation('actuaries', 'Actuaries', '精算师', 'business-finance', 'Business and Finance');
        $this->publishRuntimeProjection(['accountants-and-auditors', 'actuaries']);

        $cache = app(PublicCareerAuthorityResponseCache::class);
        foreach (['accountants-and-auditors', 'actuaries'] as $slug) {
            foreach (['en', 'zh-CN'] as $locale) {
                $cache->forgetJobDetailPayload($slug, $locale);
                $this->assertFalse($cache->jobDetailCacheIsReady($slug, $locale));
            }
        }

        $summary = $cache->warm();

        $this->assertSame(2, data_get($summary, 'job_index_en.member_count'));
        $this->assertSame(2, data_get($summary, 'job_index_zh_cn.member_count'));
        $this->assertSame(
            ['accountants-and-auditors', 'actuaries'],
            collect($cache->jobIndexPayload('en')['items'])->pluck('identity.canonical_slug')->all(),
        );
        $this->assertSame(
            ['accountants-and-auditors', 'actuaries'],
            collect($cache->jobIndexPayload('zh-CN')['items'])->pluck('identity.canonical_slug')->all(),
        );
    }

    private function createDirectoryOccupation(
        string $slug,
        string $titleEn,
        string $titleZh,
        string $familySlug,
        string $familyTitle
    ): Occupation {
        $family = OccupationFamily::query()->firstOrCreate(
            ['canonical_slug' => $familySlug],
            [
                'title_en' => $familyTitle,
                'title_zh' => $familyTitle,
            ],
        );

        $occupation = Occupation::query()->create([
            'family_id' => $family->id,
            'canonical_slug' => $slug,
            'entity_level' => 'dataset_candidate',
            'truth_market' => 'US',
            'display_market' => 'zh-CN',
            'crosswalk_mode' => 'direct_match',
            'canonical_title_en' => $titleEn,
            'canonical_title_zh' => $titleZh,
            'search_h1_zh' => $titleZh,
            'structural_stability' => null,
            'task_prototype_signature' => [],
            'market_semantics_gap' => null,
            'regulatory_divergence' => null,
            'toolchain_divergence' => null,
            'skill_gap_threshold' => null,
            'trust_inheritance_scope' => [],
            'created_at' => Carbon::create(2026, 1, 31, 12, 54, 0),
            'updated_at' => Carbon::create(2026, 1, 31, 12, 54, 0),
        ]);

        foreach ([
            ['source_system' => 'us_soc', 'source_code' => '15-1252'],
            ['source_system' => 'onet_soc_2019', 'source_code' => '15-1252.00'],
        ] as $crosswalk) {
            OccupationCrosswalk::query()->create([
                'occupation_id' => $occupation->id,
                'source_system' => $crosswalk['source_system'],
                'source_code' => $crosswalk['source_code'],
                'source_title' => $titleEn,
                'mapping_type' => 'direct_match',
                'confidence_score' => 1.0,
            ]);
        }

        CareerJobDisplayAsset::query()->create([
            'occupation_id' => $occupation->id,
            'canonical_slug' => $slug,
            'surface_version' => 'display.surface.v1',
            'asset_version' => 'v4.2',
            'template_version' => 'v4.2',
            'asset_type' => 'career_job_public_display',
            'asset_role' => 'formal_pilot_master',
            'status' => 'ready_for_pilot',
            'component_order_json' => range(1, 24),
            'page_payload_json' => [
                'zh' => ['hero' => ['title' => $titleZh]],
                'en' => ['hero' => ['title' => $titleEn]],
            ],
            'seo_payload_json' => [
                'indexability_state' => 'index',
                'robots_policy' => 'index,follow',
            ],
            'sources_json' => [
                'primary' => [
                    ['label' => 'Fixture source', 'url' => 'https://example.test/career'],
                ],
            ],
            'structured_data_json' => [],
            'implementation_contract_json' => [],
            'metadata_json' => [],
            'created_at' => Carbon::create(2026, 1, 31, 12, 55, 0),
            'updated_at' => Carbon::create(2026, 1, 31, 12, 55, 0),
        ]);

        return $occupation;
    }

    /** @return array<string, string> */
    private function verifyOnlyHeaders(string $requestUri): array
    {
        $timestamp = (string) time();

        return [
            CareerVerifyOnlyRequestAuthorizer::MARKER_HEADER => '1',
            CareerVerifyOnlyRequestAuthorizer::TIMESTAMP_HEADER => $timestamp,
            CareerVerifyOnlyRequestAuthorizer::SIGNATURE_HEADER => hash_hmac(
                'sha256',
                CareerVerifyOnlyRequestAuthorizer::signaturePayload($requestUri, $timestamp),
                (string) config('app.key'),
            ),
        ];
    }

    private function warmDirectoryAuthority(): void
    {
        app(PublicCareerAuthorityResponseCache::class)->warm();
    }

    /**
     * @param  list<string>|array<string, array<string, mixed>>  $slugs
     */
    private function publishRuntimeProjection(array $slugs): void
    {
        $items = [];
        foreach ($slugs as $key => $value) {
            $slug = is_int($key) ? (string) $value : (string) $key;
            $overrides = is_array($value) ? $value : [];
            $published = ($overrides['runtime_publish_state'] ?? 'published') === 'published';

            $items[$slug.'|en'] = array_merge([
                'slug' => $slug,
                'locale' => 'en',
                'dataset_visible' => $published,
                'search_visible' => $published,
                'detail_route_enabled' => $published,
                'robots_indexable' => $published,
                'release_gate_pass' => $published,
                'runtime_publish_state' => $published ? 'published' : 'blocked',
            ], $overrides);
        }

        $this->app->instance(
            CareerRuntimePublishProjectionVisibility::class,
            new CareerRuntimePublishProjectionVisibilityFixture(
                defaultDatasetVisible: false,
                defaultSearchVisible: false,
                defaultDetailRouteEnabled: false,
                defaultRobotsIndexable: false,
                defaultReleaseGatePass: false,
                items: $items,
            ),
        );

        Cache::flush();
        $responseCache = app(PublicCareerAuthorityResponseCache::class);
        foreach ($items as $item) {
            if (($item['runtime_publish_state'] ?? null) !== 'published') {
                continue;
            }

            foreach (['en', 'zh-CN'] as $locale) {
                $responseCache->publishJobDetailReadModel($item['slug'], $locale, $this->detailCacheFixture([
                    'identity' => ['canonical_slug' => $item['slug']],
                    'titles' => ['canonical_en' => 'Fixture title', 'canonical_zh' => '测试旧名称'],
                    'ontology' => ['crosswalks' => []],
                    'locale' => $locale,
                    'fixture' => true,
                ], $item['slug'], $locale));
            }
        }
    }
}
