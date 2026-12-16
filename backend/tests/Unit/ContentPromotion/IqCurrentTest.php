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

final class IqCurrentTest extends TestCase
{
    use RefreshDatabase;

    private const SHA = '0c65b82d9a1cbe75c4ee70779de28ae6cf0be0035e59f349bacc6c91f86fc96f';

    public function test_current_iq_copy_preserves_historical_source_and_index(): void
    {
        config(['content_promotion.public_content_53_environment' => 'production']);
        $rows = app(PublicContent53Package::class)->read(base_path(), self::SHA)['candidates'];
        $pages = ComparisonArticlePeers::pages();
        $historic = str_repeat('e', 64);
        foreach ([297, 425] as $id) {
            $p = $pages[$id];
            $body = $id === 297 ? 'New source' : collect($rows)->firstWhere('page_id', 'IQ-'.$id)['before']['content_md'];
            $copy = ['org_id' => 0, 'locale' => $p['locale'], 'translation_group_id' => $p['original_group'], 'source_locale' => 'zh-CN', 'title' => 'Test '.$id, 'excerpt' => 'Summary', 'content_md' => $body, 'source_version_hash' => $id === 297 ? str_repeat('a', 64) : $historic, 'translated_from_version_hash' => $historic, 'published_at' => now()->subDay()];
            $a = new Article;
            $a->forceFill($copy + ['id' => $id, 'slug' => $p['slug'], 'source_article_id' => $p['source'], 'translated_from_article_id' => $p['source'], 'is_indexable' => $p['index'], 'is_public' => true, 'sitemap_eligible' => $p['sitemap'], 'status' => 'published'])->saveQuietly();
            $r = new ArticleTranslationRevision;
            $r->forceFill($copy + ['article_id' => $id, 'source_article_id' => 297, 'id' => $p['revision'], 'revision_number' => 1, 'revision_status' => 'published', 'authority_source_package' => PublicContent53Package::PACKAGE])->saveQuietly();
            $a->forceFill(['published_revision_id' => $r->id, 'working_revision_id' => $r->id])->saveQuietly();
            ArticleSeoMeta::query()->create(['org_id' => 0, 'article_id' => $id, 'locale' => $p['locale'], 'is_indexable' => $p['index'], 'canonical_url' => app(ArticleReviewedCounterpartService::class)->canonical($a)]);
        }
        $states = app(PublicContent53State::class);
        $before = $states->read(self::SHA);
        $states->assertBaseline($rows);
        $ctx = new PromotionContext(base_path(PublicContent53Package::PACKAGE), self::SHA, 'W3', 'PUBLIC-CONTENT-53', str_repeat('a', 40), str_repeat('b', 64), str_repeat('c', 64), '12345', 1, str_repeat('d', 64), 1, str_repeat('e', 64));
        $writer = app(PublicContent53Writer::class);
        $after = DB::transaction(fn () => $writer->publish($ctx, $before));
        self::assertSame(1, $after['written_count']);
        $states->assertPublished($rows, $after['state']);
        $id = 425;
        $a = Article::withoutGlobalScopes()->findOrFail($id);
        self::assertTrue(ComparisonArticlePeers::matches($a, $pages[$id]));
        self::assertSame($historic, $a->publishedRevision->translated_from_version_hash);
        self::assertSame($pages[$id]['index'], $a->is_indexable);
        self::assertSame($pages[$id]['sitemap'], $a->sitemap_eligible);
        $r = $a->publishedRevision;
        $r->content_md .= 'unreviewed';
        self::assertFalse(ComparisonArticlePeers::matches($a, $pages[$id]));
        $r->content_md = $rows[0]['before']['content_md'];
        self::assertFalse(ComparisonArticlePeers::matches($a, $pages[$id]));
        $r->id = $pages[$id]['revision'];
        self::assertTrue(ComparisonArticlePeers::matches($a, $pages[$id]));
    }
}
