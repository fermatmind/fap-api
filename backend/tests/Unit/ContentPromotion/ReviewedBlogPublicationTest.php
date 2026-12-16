<?php

declare(strict_types=1);

namespace Tests\Unit\ContentPromotion;

use App\Models\Article;
use App\Models\ArticleCategory;
use App\Models\MediaAsset;
use App\Services\Cms\ArticleReviewedCounterpartService;
use App\Services\Cms\ArticleSeoService;
use App\Services\Cms\MediaVariantGenerator;
use App\Services\ContentPromotion\PromotionContext;
use App\Services\ContentPromotion\PublicContent53FrontendRevalidator;
use App\Services\ContentPromotion\PublicContent53State;
use App\Services\ContentPromotion\ReviewedBlogPublication;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Fixtures\Seo\WithArticleSitemapAuthority;
use Tests\TestCase;

final class ReviewedBlogPublicationTest extends TestCase
{
    use RefreshDatabase;
    use WithArticleSitemapAuthority;

    public function test_frozen_review_cannot_be_reused_for_changed_cover_or_missing_locale(): void
    {
        [$bytes, $review] = $this->input(1);
        $this->assertCount(3, ReviewedBlogPublication::package($bytes, $review, str_repeat('a', 64))['candidates']);
        $this->expectExceptionMessage('reviewed_blog_package_or_review_invalid');
        ReviewedBlogPublication::package(str_replace('Cover illustration', 'Different cover', $bytes), $review, str_repeat('a', 64));
    }

    public function test_public_cover_readback_checks_shared_image_once_and_rejects_html(): void
    {
        $cover = 'https://assets.fermatmind.com/storage/media-library/signed-cover.webp';
        $rows = array_fill(0, 3, ['snapshot' => ['cover_image_url' => $cover]]);
        Http::preventStrayRequests();
        Http::fake([$cover => Http::sequence()
            ->push('webp-image', 200, ['Content-Type' => 'image/webp'])
            ->push('<html>Unavailable</html>', 200, ['Content-Type' => 'text/html'])]);

        $publisher = app(ReviewedBlogPublication::class);
        $publisher->assertPublicCovers($rows);
        Http::assertSentCount(1);
        $this->expectExceptionMessage('reviewed_blog_public_cover_unavailable');
        $publisher->assertPublicCovers($rows);
    }

    public function test_three_revisions_publish_and_can_be_restored_without_personal_attestation(): void
    {
        $category = ArticleCategory::withoutGlobalScopes()->create(['org_id' => 0, 'name' => 'Career Development', 'slug' => 'career-development', 'is_active' => true]);
        $this->media();
        [$bytes, $review] = $this->input($category->id);
        $sha = str_repeat('a', 64);
        $rows = ReviewedBlogPublication::package($bytes, $review, $sha)['candidates'];
        $context = new PromotionContext('/irrelevant-in-unit-test', $sha, 'W3', 'PUBLIC-CONTENT-53', str_repeat('b', 40),
            $sha, $sha, '1', 1, $sha, 3, $sha);
        $publisher = app(ReviewedBlogPublication::class);

        DB::transaction(function () use ($rows, $publisher, $context): void {
            foreach ($rows as $row) {
                $this->assertTrue($publisher->create($row, $context));
            }
            $publisher->enableGates($rows);
        });

        $articles = Article::withoutGlobalScopes()->where('slug', 'reviewed-blog-example')->get()->keyBy('locale');
        $this->assertCount(3, $articles);
        foreach ($articles as $locale => $article) {
            $this->assertTrue($article->is_public);
            $this->assertSame($locale === 'en' ? null : $articles['en']->id, $article->source_article_id);
            $this->assertSame($sha, $article->publishedRevision->authority_package_sha256);
            $this->assertNull($article->publishedRevision->reviewed_by);
            $this->assertNull($article->publishedRevision->reviewed_at);
            $this->assertSame('verified_automated_exact_package', $article->publishedRevision->authority_metadata_json['approval_kind']);
            $this->assertCount(4, app(ArticleSeoService::class)->buildAlternates($article));
        }
        $this->assertDatabaseCount('review_attestations', 0);

        config(['ops.content_release_observability.hmac_revalidation_url' => 'https://example.test/api/content-release/revalidate',
            'ops.content_release_observability.hmac_revalidation_secret' => 'fixture-only-key']);
        $paths = [];
        Http::fake(['*' => function ($request) use (&$paths) {
            $data = $request->data();
            $content = $data['content'];
            $requested = $data['cache_signal']['paths'];
            array_push($paths, ...$requested);
            $tags = $content['type'] === 'article' ? [
                'article-detail:'.$content['locale'].':'.$content['slug'],
                'article-seo:'.$content['locale'].':'.$content['slug'],
            ] : [];

            return Http::response(['ok' => true, 'revalidated_paths' => $requested, 'rejected_paths' => [], 'invalidated_tags' => $tags]);
        }]);
        app(PublicContent53FrontendRevalidator::class)->revalidate($rows);
        $this->assertContains('/en/articles/reviewed-blog-example', $paths);
        $this->assertContains('/zh/articles/reviewed-blog-example', $paths);
        $this->assertFalse(collect($paths)->contains(fn ($p) => str_starts_with($p, '/zh-TW/')));

        try {
            DB::transaction(fn () => $publisher->create($rows[0], $context));
            $this->fail('A public collision must not be overwritten.');
        } catch (DomainException $e) {
            $this->assertSame('reviewed_blog_article_collision', $e->getMessage());
        }

        DB::transaction(function () use ($articles, $publisher, $context): void {
            foreach ($articles as $article) {
                $publisher->unpublish(['values' => ['id' => $article->id]], $context);
                $this->assertTrue($publisher->isRestored($article->fresh(), $context->packageSha256));
            }
        });
    }

    public function test_signed_traditional_root_preserves_exact_lineage_and_reciprocal_readers(): void
    {
        $category = ArticleCategory::withoutGlobalScopes()->create(['org_id' => 0, 'name' => 'Career Development', 'slug' => 'career-development', 'is_active' => true]);
        $this->media();
        [$bytes, $review] = $this->input($category->id, 'zh-TW');
        $sha = str_repeat('a', 64);
        $rows = ReviewedBlogPublication::package($bytes, $review, $sha)['candidates'];
        $this->assertSame('zh-TW', $rows[0]['identity']['locale']);
        $context = new PromotionContext('/irrelevant-in-unit-test', $sha, 'W3', 'PUBLIC-CONTENT-53', str_repeat('b', 40),
            $sha, $sha, '1', 1, $sha, 3, $sha);
        $publisher = app(ReviewedBlogPublication::class);
        DB::transaction(function () use ($publisher, $rows, $context): void {
            foreach ($rows as $row) {
                $this->assertTrue($publisher->create($row, $context));
            }
            $publisher->enableGates($rows);
        });
        $articles = Article::withoutGlobalScopes()->where('slug', 'reviewed-blog-example')->get()->keyBy('locale');
        $counterparts = app(ArticleReviewedCounterpartService::class);
        $seo = app(ArticleSeoService::class);
        $source = $articles['zh-TW'];
        $this->assertTrue($source->isSourceArticle());
        foreach ($articles as $locale => $article) {
            $this->assertSame('zh-TW', $article->source_locale);
            $this->assertTrue($article->is_indexable);
            $this->assertTrue($article->sitemap_eligible);
            $this->assertSame($locale !== 'zh-TW', $article->llms_eligible);
            $this->assertSame($locale === 'zh-TW' ? null : $source->id, $article->source_article_id);
            $this->assertEqualsCanonicalizing(['en', 'zh-CN', 'zh-TW'], array_keys($counterparts->readerLanguageSlugs($article)));
            $this->assertCount(4, $seo->buildAlternates($article));
        }
        $state = app(PublicContent53State::class);
        $locked = [];
        foreach ($rows as $row) {
            $article = $articles[$row['identity']['locale']];
            $locked[$row['page_id']] = ['values' => $article->getRawOriginal(),
                'published' => $article->publishedRevision->getRawOriginal(),
                'relations' => ['article_seo_meta' => [$article->seoMeta->getRawOriginal()]]];
            $this->assertFalse($publisher->matchesStagedPublication($row, $article));
        }
        config(['content_promotion.public_content_53_environment' => 'staging']);
        $state->assertBaseline($rows);
        $state->assertLockedBaseline($rows, $locked);
        $this->assertTrue($publisher->matchesStagedPublication($rows[0], $source->fresh()));

        $articles['en']->publishedRevision->forceFill(['authority_package_sha256' => str_repeat('c', 64)])->save();
        $this->assertFalse($publisher->matchesStagedPublication($rows[1], $articles['en']->fresh()));
        $this->assertSame([], $counterparts->readerLanguageSlugs($source->fresh()));
        $this->assertSame([], $seo->buildAlternates($source->fresh()));
        $this->assertArrayNotHasKey('zh-TW', $seo->buildAlternates($articles['en']->fresh()));
    }

    private function input(int $category, string $sourceLocale = 'en'): array
    {
        $slug = 'reviewed-blog-example';
        $pages = $proof = [];
        foreach (['en' => 'en', 'zh-CN' => 'zh', 'zh-TW' => 'zh-TW'] as $locale => $segment) {
            $en = $locale === 'en';
            $title = $en ? 'How to Explore a Career Move' : '怎樣看清新的工作選擇？';
            $prose = $en ? 'Ask what people in the role make and how the team shares decisions. That gives you a way to compare two working days.' : '先問每天會交付什麼，再問團隊怎麼決定工作優先順序。看清日常工作，才有辦法比較兩個職位實際差在哪裡。';
            $test = 'career-planning-and-work-style-test';
            $href = "/$segment/tests/$test";
            $label = $en ? 'Explore career interests' : '探索職涯興趣';
            $body = "$prose\n\n## $title\n\n$prose\n\n[$label]($href)";
            $pages[$locale] = ['category_id' => $category, 'editorial_package' => [
                'package_version' => 'editorial_package.v1', 'slug' => $slug, 'locale' => $locale,
                'translation_group_id' => 'article_reviewed_blog_example', 'intended_status' => 'review_pending',
                'canonical' => "https://fermatmind.com/$segment/articles/$slug", 'title' => $title,
                'seo_title' => $title, 'excerpt' => $prose, 'meta_description' => $prose, 'body_markdown' => $body,
                'author' => $en ? 'FermatMind Editorial' : '費馬測試編輯部', 'category' => 'Career Development',
                'tags' => ['Career'], 'content_track' => 'editorial_journal', 'sensitivity_level' => 'normal',
                'indexability' => false, 'audience_intent' => 'career_decision', 'signal_source' => 'Career',
                'signal_type' => 'career_evidence', 'decision_domains' => ['career'], 'claim_level' => 'evidence_supported',
                'claim_boundary_notes' => ['Career interests help readers explore work preferences.'],
                'references' => ['https://www.onetonline.org/'], 'target_tests' => [$test], 'internal_links' => [$href],
                'cover_image' => 'https://assets.fermatmind.com/storage/media-library/fixture/hero.jpg',
                'cover_image_alt' => $en ? 'Cover illustration' : '工作桌上的兩張筆記',
                'cover_image_prompt' => 'Two notes on a table', 'cover_image_style_tag' => 'editorial',
                'cta_slots' => [['slot' => 'primary', 'label' => $label, 'href' => $href, 'type' => 'test']],
                'primary_cta' => $label,
            ]];
            $proof["BLOG-$slug-$locale"] = ['verdict' => 'PASS', 'preview' => 'PASS', 'body_sha256' => hash('sha256', $body)];
        }
        $bytes = json_encode(['schema' => ReviewedBlogPublication::SCHEMA, 'themes' => [[
            'slug' => $slug, 'translation_group_id' => 'article_reviewed_blog_example', 'source_locale' => $sourceLocale,
            'media_asset_key' => "article.$slug.cover.v1", 'media_sha256' => hash('sha256', 'fixture only'), 'pages' => $pages,
        ]]], JSON_THROW_ON_ERROR);

        return [$bytes, json_encode(['schema' => ReviewedBlogPublication::SCHEMA.'.review',
            'verdict' => 'PASS', 'candidate_sha256' => hash('sha256', $bytes), 'pages' => $proof], JSON_THROW_ON_ERROR)];
    }

    private function media(): void
    {
        Storage::fake('public')->put('media-library/fixture/original.jpg', 'fixture only');
        $a = MediaAsset::withoutGlobalScopes()->create(['org_id' => 0, 'asset_key' => 'article.reviewed-blog-example.cover.v1',
            'status' => 'published', 'is_public' => true, 'cdn_status' => 'verified', 'disk' => 'public',
            'path' => 'media-library/fixture/original.jpg', 'mime_type' => 'image/jpeg', 'width' => 1600, 'height' => 900]);
        foreach (MediaVariantGenerator::DEFAULT_VARIANTS as $key => $size) {
            $a->variants()->create(['variant_key' => $key, 'path' => "media-library/fixture/$key.jpg",
                'width' => $size['width'], 'height' => $size['height'], 'mime_type' => 'image/jpeg', 'cdn_status' => 'verified']);
        }
    }
}
