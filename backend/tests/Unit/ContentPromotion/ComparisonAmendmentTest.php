<?php

declare(strict_types=1);

namespace Tests\Unit\ContentPromotion;

use App\Models\Article;
use App\Models\ArticleSeoMeta;
use App\Models\ArticleTranslationRevision;
use App\Services\Cms\ArticleReviewedCounterpartService;
use App\Services\Cms\ComparisonArticlePeers;
use App\Services\ContentPromotion\PromotionContext;
use App\Services\ContentPromotion\PublicContent53Package;
use App\Services\ContentPromotion\PublicContent53State;
use App\Services\ContentPromotion\PublicContent53Writer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ComparisonAmendmentTest extends TestCase
{
    use RefreshDatabase;

    private const SHA = 'c7d9c984ca417507641a096104b685800004f94fe53ba4922ebc95e130760779';

    public function test_published_anchor_only_preserves_historical_source_and_index(): void
    {
        config(['content_promotion.public_content_53_environment' => 'production']);
        $rows = app(PublicContent53Package::class)->read(base_path(), self::SHA)['candidates'];
        $pages = ComparisonArticlePeers::pages();
        $historic = str_repeat('e', 64);
        foreach ([283, 411, 422] as $id) {
            $p = $pages[$id];
            $body = $id === 283 ? 'New source' : collect($rows)->firstWhere('page_id', 'IQ-'.$id)['before']['content_md'];
            $copy = ['org_id' => 0, 'locale' => $p['locale'], 'translation_group_id' => $p['original_group'], 'source_locale' => 'en', 'title' => 'Test '.$id, 'excerpt' => 'Summary', 'content_md' => $body, 'source_version_hash' => $id === 283 ? str_repeat('a', 64) : $historic, 'translated_from_version_hash' => $historic, 'published_at' => now()->subDay()];
            $a = new Article;
            $a->forceFill($copy + ['id' => $id, 'slug' => $p['slug'], 'source_article_id' => $p['source'], 'translated_from_article_id' => $p['source'], 'is_indexable' => $p['index'], 'is_public' => true, 'sitemap_eligible' => $p['sitemap'], 'status' => 'published'])->saveQuietly();
            $r = new ArticleTranslationRevision;
            $r->forceFill($copy + ['article_id' => $id, 'source_article_id' => 283, 'id' => $p['revision'], 'revision_number' => 1, 'revision_status' => 'published', 'authority_source_package' => PublicContent53Package::PACKAGE])->saveQuietly();
            $a->forceFill(['published_revision_id' => $r->id, 'working_revision_id' => $r->id])->saveQuietly();
            ArticleSeoMeta::query()->create(['org_id' => 0, 'article_id' => $id, 'locale' => $p['locale'], 'is_indexable' => $p['index'], 'canonical_url' => app(ArticleReviewedCounterpartService::class)->canonical($a)]);
        }
        $states = app(PublicContent53State::class);
        $before = $states->read(self::SHA);
        $states->assertBaseline($rows);
        $ctx = new PromotionContext(base_path(PublicContent53Package::PACKAGE), self::SHA, 'W3', 'PUBLIC-CONTENT-53', str_repeat('a', 40), str_repeat('b', 64), str_repeat('c', 64), '12345', 1, str_repeat('d', 64), 2, str_repeat('e', 64));
        $writer = app(PublicContent53Writer::class);
        $after = DB::transaction(fn () => $writer->publish($ctx, $before));
        self::assertSame(2, $after['written_count']);
        $states->assertPublished($rows, $after['state']);
        foreach ([411, 422] as $id) {
            $a = Article::withoutGlobalScopes()->findOrFail($id);
            self::assertTrue(ComparisonArticlePeers::matches($a, $pages[$id]));
            self::assertSame($historic, $a->publishedRevision->translated_from_version_hash);
            self::assertSame($pages[$id]['index'], $a->is_indexable);
            self::assertSame($pages[$id]['sitemap'], $a->sitemap_eligible);
        }
    }
}
