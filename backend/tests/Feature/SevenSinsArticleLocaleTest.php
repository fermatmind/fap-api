<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Controllers\API\V0_5\Cms\ArticleController;
use App\Models\Article;
use App\Models\ArticleTranslationRevision;
use App\Services\Cms\ArticlePublicListQuery;
use App\Services\Cms\ArticleReviewedCounterpartService;
use App\Services\Cms\ArticleSeoService;
use App\Services\Cms\ContentReleasePathPlanner;
use App\Support\ArticleSourceTargetSnapshot;
use App\Support\SevenSinsArticleScope as Scope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

final class SevenSinsArticleLocaleTest extends TestCase
{
    public function test_staging_and_production_have_distinct_source_bindings(): void
    {
        $base = ['slug' => Scope::SLUG, 'translation_group_id' => Scope::SLUG, 'locale' => 'zh-CN'];
        $previous = app()->environment();
        try {
            foreach (['staging' => [293, 973], 'production' => [298, 2620]] as $env => [$id, $revision]) {
                app()->instance('env', $env);
                $source = $base + ['article_id' => $id, 'published_revision_id' => $revision];
                $this->assertTrue(Scope::accepts($source, 'es'));
                $this->assertFalse(Scope::accepts(array_replace($source, ['article_id' => $id === 293 ? 298 : 293]), 'es'));
                $this->assertFalse(Scope::accepts(array_replace($source, ['published_revision_id' => $revision - 1]), 'es'));
                $this->assertFalse(Scope::accepts($source, 'ja-JP'));
            }
        } finally {
            app()->instance('env', $previous);
        }
    }

    public function test_local_publication_receipts_are_environment_specific(): void
    {
        $previous = app()->environment();
        try {
            foreach (['staging', 'production', 'testing'] as $env) {
                app()->instance('env', $env);
                foreach (array_slice(Scope::LOCALES, 0, 8) as $index => $locale) {
                    $row = (new Article)->forceFill([
                        'org_id' => 0, 'slug' => Scope::SLUG, 'translation_group_id' => Scope::SLUG,
                        'source_article_id' => Scope::sourceId(), 'source_locale' => 'zh-CN',
                        'locale' => $locale, 'id' => 417 + $index, 'published_revision_id' => 974 + $index,
                    ]);
                    $this->assertSame($env === 'staging', Scope::pinned($row));
                    $origin = $env === 'staging' ? 'https://staging.fermatmind.com' : 'https://fermatmind.com';
                    $this->assertSame($origin.'/'.$locale.'/articles/'.Scope::SLUG, app(ArticleReviewedCounterpartService::class)->canonical($row));
                    $row->published_revision_id = 975 + $index;
                    $this->assertFalse(Scope::pinned($row));
                    $row->published_revision_id = 974 + $index;
                    $row->id = 890 + $index;
                    $this->assertFalse(Scope::pinned($row));
                    $row->published_revision_id = 2674 + $index;
                    $this->assertSame($env === 'production', Scope::pinned($row));
                    $row->published_revision_id = 2675 + $index;
                    $this->assertFalse(Scope::pinned($row));
                }
            }
        } finally {
            app()->instance('env', $previous);
        }
    }

    public function test_new_languages_require_exact_environment_receipts(): void
    {
        $previous = app()->environment();
        try {
            foreach (['staging', 'production', 'testing'] as $env) {
                app()->instance('env', $env);
                foreach (['ja', 'ko', 'th', 'vi', 'ru', 'ar'] as $locale) {
                    $this->assertContains($locale, Scope::LOCALES);
                    $row = (new Article)->forceFill([
                        'org_id' => 0, 'slug' => Scope::SLUG, 'translation_group_id' => Scope::SLUG,
                        'source_article_id' => Scope::sourceId(), 'source_locale' => 'zh-CN',
                        'locale' => $locale, 'id' => 1, 'published_revision_id' => 1,
                    ]);
                    $this->assertTrue(Scope::target($row));
                    $this->assertFalse(Scope::pinned($row));
                    [$row->id, $row->published_revision_id] = [
                        'ja' => [425, 982],
                        'ko' => [426, 983],
                        'th' => [427, 984],
                        'vi' => [428, 985],
                        'ru' => [429, 986],
                        'ar' => [430, 987],
                    ][$locale];
                    $this->assertSame($env === 'staging', Scope::pinned($row));
                    $row->published_revision_id = (int) $row->published_revision_id + 1;
                    $this->assertFalse(Scope::pinned($row));
                    [$row->id, $row->published_revision_id] = [
                        'ja' => [898, 2682],
                        'ko' => [899, 2683],
                        'th' => [900, 2684],
                        'vi' => [901, 2685],
                        'ru' => [902, 2686],
                        'ar' => [903, 2687],
                    ][$locale];
                    $this->assertSame($env === 'production', Scope::pinned($row));
                    $row->published_revision_id = (int) $row->published_revision_id + 1;
                    $this->assertFalse(Scope::pinned($row));
                }
            }
        } finally {
            app()->instance('env', $previous);
        }
    }

    public function test_group_snapshot_is_exact_and_excludes_unpublished_rows(): void
    {
        $path = '/api/v0.5/articles/'.Scope::SLUG;
        $query = '?seven_sins=translations-v1&locale=zh-CN&org_id=0';
        $this->getJson($path.$query)->assertOk()->assertExactJson(['seven_sins_v1' => []]);
        foreach (['org_id=9', 'locale=ar', 'seven_sins=invalid'] as $mismatch) {
            $this->getJson($path.$query.'&'.$mismatch)->assertNotFound();
        }
        $this->getJson('/api/v0.5/articles/other'.$query)->assertNotFound();
    }

    public function test_unbound_public_records_cannot_enter_detail_seo_or_sitemap(): void
    {
        $previous = app()->environment();
        try {
            foreach (['staging', 'production'] as $env) {
                app()->instance('env', $env);
                $row = $this->createArticle(['slug' => Scope::SLUG, 'translation_group_id' => Scope::SLUG, 'source_locale' => 'zh-CN',
                    'locale' => 'es', 'source_article_id' => Scope::sourceId(), 'translation_status' => Article::TRANSLATION_STATUS_PUBLISHED]);
                $this->assertTrue(Scope::target($row));
                foreach (['', '/seo'] as $suffix) {
                    $this->getJson('/api/v0.5/articles/'.Scope::SLUG.$suffix.'?locale=es&org_id=0')->assertNotFound();
                }
                $this->assertSame([], Scope::discoverable());
                $row->forceDelete();
            }
        } finally {
            app()->instance('env', $previous);
        }
    }

    public function test_strict_membership_canonical_and_receipt(): void
    {
        $this->assertSame(['en', 'zh-CN', 'zh-TW'], ArticleSourceTargetSnapshot::TRANSLATION_TARGET_LOCALES);
        $source = ['article_id' => 298, 'published_revision_id' => 2620, 'slug' => Scope::SLUG, 'translation_group_id' => Scope::SLUG, 'locale' => 'zh-CN'];
        $planner = app(ContentReleasePathPlanner::class);
        foreach (Scope::LOCALES as $locale) {
            $this->assertTrue(Scope::accepts($source, $locale));
            foreach (array_keys($source) as $key) {
                $this->assertFalse(Scope::accepts(array_replace($source, [$key => 'other']), $locale));
            }
            $row = (new Article)->forceFill(['org_id' => 0, 'locale' => $locale, 'slug' => Scope::SLUG,
                'source_article_id' => 298, 'source_locale' => 'zh-CN', 'translation_group_id' => Scope::SLUG]);
            $this->assertTrue(Scope::target($row));
            $bundle = (new \ReflectionMethod(ArticleController::class, 'publicArticleCtaBundle'))
                ->invoke(app(ArticleController::class), $row, $locale);
            $this->assertSame('start_test', $bundle[0]['key']);
            $this->assertSame(Scope::testPath($locale), $bundle[0]['href']);
            $this->assertNotEmpty($bundle[0]['label']);
            $path = '/'.$locale.'/articles/'.Scope::SLUG;
            $this->assertSame([$path], $planner->paths('article', $row));
            $this->assertSame([$path, '/sitemap.xml'], $planner->expectedArticleReceiptPaths($row, [$path, '/sitemap.xml']));
            $this->assertStringEndsWith($path, app(ArticleSeoService::class)->buildCanonicalUrl(Scope::SLUG, $locale));
            $row->org_id = 1;
            $this->assertFalse(Scope::target($row));
        }
        foreach (['zh', 'xx', 'ar-SA', 'ES', null] as $bad) {
            $this->assertFalse(Scope::accepts($source, $bad));
        }
    }

    use RefreshDatabase;

    public function test_scope_is_applied_before_counting_and_paging(): void
    {
        $this->checkListScope(298);
    }

    public function test_staging_list_stays_stable_across_pages(): void
    {
        $previous = app()->environment();
        try {
            app()->instance('env', 'staging');
            $this->checkListScope(293);
        } finally {
            app()->instance('env', $previous);
        }
    }

    private function checkListScope(int $sourceId): void
    {
        $read = static function (?string $locale = null, int $org = 0, int $page = 1): array {
            $rows = app(ArticlePublicListQuery::class)->paginate([
                'locale' => $locale, 'org_id' => $org, 'page' => $page, 'per_page' => 2,
                'related_test_slug' => null, 'voice' => null,
            ]);

            return [$rows->total(), $rows->getCollection()->modelKeys()];
        };
        $base = ['slug' => Scope::SLUG, 'translation_group_id' => Scope::SLUG, 'source_locale' => 'zh-CN'];
        Article::unguarded(fn () => $this->createArticle($base + ['locale' => 'zh-CN', 'id' => $sourceId]));
        $target = $base + ['source_article_id' => $sourceId, 'translation_status' => Article::TRANSLATION_STATUS_PUBLISHED];
        foreach (['en', 'zh-TW'] as $locale) {
            $this->createArticle($target + ['locale' => $locale]);
        }
        $this->createArticle(['slug' => 'unrelated', 'locale' => 'es']);
        $snapshot = static fn () => [$read(), $read(null, 0, 2), $read('en'), $read('zh-CN'), $read('zh-TW')];
        $before = $snapshot();
        $this->assertSame(4, $before[0][0]);
        foreach (Scope::LOCALES as $locale) {
            $this->createArticle($target + ['locale' => $locale]);
        }
        $this->assertSame($before, $snapshot());
        $this->assertSame(2, $read('es')[0]);
        $this->createArticle($target + ['locale' => 'es', 'org_id' => 9]);
        $this->assertSame(1, $read(null, 9)[0]);
    }

    private function createArticle(
        array $overrides = [],
        array $revisionOverrides = [],
        bool $withPublishedRevision = true
    ): Article {
        /** @var Article */
        $article = Article::query()->create(array_merge([
            'org_id' => 0,
            'category_id' => null,
            'author_admin_user_id' => null,
            'slug' => 'article-slug',
            'locale' => 'en',
            'title' => 'Article Title',
            'excerpt' => 'Article excerpt.',
            'content_md' => '# Article body',
            'content_html' => null,
            'cover_image_url' => null,
            'status' => 'published',
            'is_public' => true,
            'is_indexable' => true,
            'published_at' => Carbon::create(2026, 3, 9, 8, 0, 0, 'UTC'),
            'scheduled_at' => null,
            'created_at' => Carbon::create(2026, 3, 9, 8, 0, 0, 'UTC'),
            'updated_at' => Carbon::create(2026, 3, 9, 9, 0, 0, 'UTC'),
        ], $overrides));

        if ($withPublishedRevision) {
            $revision = $this->createRevision($article, $revisionOverrides);
            $article->forceFill(['published_revision_id' => $revision->id])->save();
        }

        return $article->fresh(['publishedRevision']) ?? $article;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createRevision(Article $article, array $overrides = []): ArticleTranslationRevision
    {
        /** @var ArticleTranslationRevision */
        return ArticleTranslationRevision::query()->create(array_merge([
            'org_id' => (int) $article->org_id,
            'article_id' => (int) $article->id,
            'source_article_id' => (int) ($article->source_article_id ?: $article->translated_from_article_id ?: $article->id),
            'translation_group_id' => (string) $article->translation_group_id,
            'locale' => (string) $article->locale,
            'source_locale' => (string) ($article->source_locale ?: $article->locale),
            'revision_number' => 1,
            'revision_status' => ArticleTranslationRevision::STATUS_PUBLISHED,
            'source_version_hash' => $article->source_version_hash,
            'translated_from_version_hash' => $article->translated_from_version_hash ?: $article->source_version_hash,
            'supersedes_revision_id' => null,
            'title' => (string) $article->title,
            'excerpt' => $article->excerpt,
            'content_md' => (string) $article->content_md,
            'seo_title' => null,
            'seo_description' => null,
            'published_at' => $article->published_at,
        ], $overrides));
    }
}
