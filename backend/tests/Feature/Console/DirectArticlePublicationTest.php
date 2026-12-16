<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Models\AdminUser;
use App\Models\Article;
use App\Models\ArticleSeoMeta;
use App\Models\ArticleTranslationRevision;
use App\Models\AuditLog;
use App\Models\MediaAsset;
use App\Services\Cms\ArticlePublicationRequest;
use App\Services\Cms\ArticleSeoService;
use App\Services\Cms\MediaVariantGenerator;
use App\Services\SEO\SitemapGenerator;
use App\Support\ArticleSourceTargetSnapshot;
use App\Support\PublicProjectionCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class DirectArticlePublicationTest extends TestCase
{
    use RefreshDatabase;

    private AdminUser $actor;

    private string $keypair;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.frontend_url' => 'https://fermatmind.com', 'app.url' => 'https://fermatmind.com']);
        $this->mock(SitemapGenerator::class)->shouldReceive('generateSitemapUrls')->andReturn([
            ['loc' => 'https://fermatmind.com/en/articles', 'lastmod' => '2026-10-05T00:00:00Z'],
        ]);
        $this->actor = AdminUser::create([
            'email' => 'publisher@example.test', 'name' => 'Blog publisher', 'password' => bcrypt('test'), 'is_active' => true,
        ]);
        $this->keypair = sodium_crypto_sign_keypair();
        config([
            'review_governance.delegated_blog.admin_user_id' => $this->actor->id,
            'review_governance.delegated_blog.public_key' => base64_encode(sodium_crypto_sign_publickey($this->keypair)),
            'review_governance.solo_owner_admin_user_id' => $this->actor->id + 1,
        ]);
        config(['ops.content_release_observability.cache_invalidation_urls' => ['https://cache.example.test/revalidate'],
            'ops.content_release_observability.cache_invalidation_secret' => 'test-cache-key']);
        (require database_path('migrations/2026_12_11_210000_grant_scoped_article_publication.php'))->up();
        Http::fake(function ($request) {
            $data = $request->data();
            $paths = data_get($data, 'cache_signal.paths', []);
            $article = Article::withoutGlobalScopes()->findOrFail(data_get($data, 'content.id'));

            if (data_get($data, 'content.path_scope') !== 'article_detail_only' && $article->locale !== 'zh-TW') {
                $paths = [...$paths, '/zh/articles', '/en/articles',
                    '/zh/articles/'.$article->slug, '/en/articles/'.$article->slug, '/llms.txt', '/llms-full.txt'];
            }

            return Http::response(['ok' => true, 'revalidated_paths' => array_values(array_unique($paths)),
                'rejected_paths' => [], 'invalidated_tags' => [
                    'article-detail:'.$article->locale.':'.$article->slug, 'article-seo:'.$article->locale.':'.$article->slug,
                ]]);
        });
    }

    public function test_failed_authority_rebuild_preserves_commit_and_same_request_can_finish_closeout(): void
    {
        $article = $this->draft('en');
        $row = $this->row($article);
        $this->mock(SitemapGenerator::class)->shouldReceive('generateSitemapUrls')->twice()
            ->andReturn([], [['loc' => 'https://fermatmind.com/en/articles', 'lastmod' => '2026-10-05T00:00:00Z']]);
        [, $dry] = $this->invoke([$row], dryRun: true);
        self::assertArrayNotHasKey('sitemap', $dry['articles'][0]);
        [$status, $result, $bytes] = $this->invoke([$row]);
        self::assertNotSame(0, $status);
        self::assertSame('published', $result['articles'][0]['status']);
        self::assertSame('pending', $result['articles'][0]['sitemap']);
        $revision = $article->fresh()->published_revision_id;
        self::assertNotNull($revision);
        [$retry, $receipt] = $this->invoke([], bytes: $bytes);
        self::assertSame(0, $retry, json_encode($receipt));
        self::assertSame('already_published', $receipt['articles'][0]['status']);
        self::assertSame('success', $receipt['articles'][0]['sitemap']);
        self::assertSame($revision, $article->fresh()->published_revision_id);
        self::assertSame('backend_sitemap_generator', PublicProjectionCache::get('seo:sitemap-source:v2:fresh')['source']);
    }

    public function test_existing_governed_body_and_retries_do_not_create_review_records(): void
    {
        $article = $this->draft('en');
        [, $first, $firstBytes] = $this->invoke([$this->row($article)]);
        $this->assertSame('published', $first['articles'][0]['status']);
        $article->refresh();
        $published = $article->published_revision_id;
        $body = 'A revised explanation of interest scores.';
        $this->revise($article, ['content_md' => $body]);
        $row = $this->row($article, ['content_md']);
        [, $test] = $this->invoke([$row], dryRun: true);
        $this->assertSame('ready', $test['articles'][0]['status']);
        $this->assertSame($published, $article->fresh()->published_revision_id);

        [$status, $result, $bytes] = $this->invoke([$row]);
        $this->assertSame(0, $status, json_encode($result));
        $this->assertSame('published', $result['articles'][0]['status']);
        $this->assertSame($body, $article->fresh()->content_md);
        $this->assertNull($article->fresh()->publishedRevision->reviewed_by);
        $this->assertSame('stale', ArticleTranslationRevision::findOrFail($published)->revision_status);
        [, $retry] = $this->invoke([], bytes: $bytes);
        $this->assertSame('already_published', $retry['articles'][0]['status']);
        $article->refresh();
        $cacheOnly = $this->row($article);
        $cacheOnly['cache_request_sha256'] = hash('sha256', $bytes);
        [$cacheExit, $cacheResult] = $this->invoke([$cacheOnly]);
        $this->assertSame(0, $cacheExit, json_encode($cacheResult));
        $this->assertSame('already_published', $cacheResult['articles'][0]['status']);
        self::assertArrayNotHasKey('sitemap', $cacheResult['articles'][0]);
        $this->assertSame('success', $cacheResult['articles'][0]['cache']);
        $cacheOnly['cache_request_sha256'] = hash('sha256', $firstBytes);
        [$rejected, $conflict] = $this->invoke([$cacheOnly]);
        $this->assertSame(1, $rejected);
        $this->assertSame('article_cache_retry_publication_changed', $conflict['articles'][0]['reason']);
        $this->assertSame(2, AuditLog::where('action', 'codex_article_direct_publication')->count());
        $this->assertDatabaseMissing('editorial_reviews', ['content_type' => 'article', 'content_id' => $article->id]);
    }

    public function test_traditional_cache_retry_refreshes_only_the_committed_detail_without_publishing(): void
    {
        $article = $this->draft('zh-TW');
        [$status, $result, $publicationRequest] = $this->invoke([$this->row($article)]);
        $this->assertSame(0, $status, json_encode($result));
        $article->refresh();
        $path = '/zh-TW/articles/'.$article->slug;
        $cacheOnly = $this->row($article);
        $cacheOnly['cache_request_sha256'] = hash('sha256', $publicationRequest);
        [$status, $result] = $this->invoke([$cacheOnly]);
        $this->assertSame(0, $status, json_encode($result));
        $this->assertSame('already_published', $result['articles'][0]['status']);
        $this->assertSame('success', $result['articles'][0]['cache']);
        $this->assertSame($cacheOnly['published_revision_id'], $article->fresh()->published_revision_id);
        $this->assertSame(1, AuditLog::where('action', ArticlePublicationRequest::AUDIT_ACTION)->count());
        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => data_get($request->data(), 'content.path_scope') === 'article_detail_only'
            && $request['content']['locale'] === 'zh-TW'
            && $request['content']['published_revision_id'] === $cacheOnly['published_revision_id']
            && $request['content']['content_sha256'] === $cacheOnly['published_body_sha256']
            && $request['cache_signal']['paths'] === [$path]
            && ! isset($request['cache_signal']['urls']));
    }

    #[DataProvider('sourceLocales')]
    public function test_new_source_and_two_translations_bind_exact_published_source(string $sourceLocale): void
    {
        $source = $this->draft($sourceLocale);
        [$status, $result] = $this->invoke([$this->row($source)]);
        $this->assertSame(0, $status, json_encode($result));
        $source->refresh();
        $en = $this->importTranslation('en', $source);
        $other = $this->importTranslation($sourceLocale === 'zh-CN' ? 'zh-TW' : 'zh-CN', $source);
        $this->revise($source, ['content_md' => 'An unpublished source draft.']);
        $targets = array_map(fn (Article $target) => [
            ...$this->row($target, source: $source), 'index_new_article' => true,
        ], [$en, $other]);
        [$status, $result] = $this->invoke($targets);
        $this->assertSame(0, $status, json_encode($result));
        foreach ([$en, $other, $source] as $article) {
            $article->refresh();
            $this->assertTrue($article->is_public);
            $this->assertNull($article->publishedRevision->approved_at);
            if (! $article->isSourceArticle()) {
                $this->assertSame($source->source_version_hash, $article->translated_from_version_hash);
                $this->assertTrue($article->is_indexable && $article->sitemap_eligible);
                $this->assertNotEmpty($article->seoMeta->canonical_url);
            }
            $alternates = app(ArticleSeoService::class)->buildAlternates($article);
            foreach (['en', 'zh-CN', 'zh-TW'] as $locale) {
                $this->assertArrayHasKey($locale, $alternates);
            }
        }
    }

    public static function sourceLocales(): array
    {
        return [['zh-CN'], ['zh-TW']];
    }

    public function test_existing_title_seo_and_cover_publish_as_one_transaction(): void
    {
        $article = $this->draft('en');
        $this->invoke([$this->row($article)]);
        $article->refresh();
        $this->revise($article, ['title' => 'Updated title', 'seo_title' => 'Updated search title', 'seo_description' => 'Updated search summary']);
        $asset = $this->cover();
        $row = $this->row($article, ['title', 'seo_title', 'seo_description', 'cover']);
        $row['cover'] = ['asset_id' => $asset->id, 'expected_path' => $asset->path, 'alt' => 'A teacher discussing career interests'];
        [$status, $result] = $this->invoke([$row]);
        $this->assertSame(0, $status, json_encode($result));
        $article->refresh();
        $this->assertSame('Updated title', $article->title);
        $this->assertSame('Updated search title', $article->seoMeta->seo_title);
        $this->assertSame('Updated search summary', $article->seoMeta->seo_description);
        $this->assertSame($row['cover']['alt'], $article->cover_image_alt);
        $this->assertSame(MediaAsset::STATUS_PUBLISHED, $asset->fresh()->status);
        $this->assertTrue($article->is_indexable);
        $this->assertSame('https://fermatmind.com/en/articles/'.$article->slug, $article->seoMeta->canonical_url);
    }

    public function test_invalid_identity_stale_source_field_conflicts_and_holds_are_fail_closed(): void
    {
        $source = $this->draft('zh-CN');
        $this->invoke([$this->row($source)]);
        $source->refresh();
        $protected = $this->draft('en');
        $protected->seoMeta->update(['schema_json' => ['editorial_package_v1' => ['publication_hold' => true]]]);
        $tw = $this->draft('zh-TW', $source);
        $row = $this->row($tw, source: $source);
        $row['source']['revision_id']++;
        $foreign = $this->draft('en');
        $foreignRow = $this->row($foreign);
        $foreign->forceFill(['org_id' => 4])->saveQuietly();
        $valid = $this->draft('en');
        $invalid = $this->draft('en');
        $stale = $this->row($invalid);
        $invalid->workingRevision->update(['title' => 'Changed during release']);
        [$exit] = $this->invoke([$this->row($valid)], validSignature: false);
        $this->assertSame(1, $exit);
        $this->assertFalse($valid->fresh()->is_public);
        $role = $this->actor->roles()->sole();
        $this->actor->roles()->detach($role->id);
        [$exit] = $this->invoke([$this->row($valid)]);
        $this->assertSame(1, $exit);
        $this->assertFalse($valid->fresh()->is_public);
        $this->actor->roles()->attach($role->id);
        $reserved = $this->draft('en');
        $reserved->workingRevision->update(['authority_source_package' => 'content-promotion/TOP100/frozen']);
        [$exit, $result] = $this->invoke([$this->row($protected), $row, $foreignRow, $stale, $this->row($reserved), $this->row($valid)]);
        $this->assertSame(1, $exit);
        $this->assertSame(['blocked', 'blocked', 'blocked', 'blocked', 'blocked', 'published'], array_column($result['articles'], 'status'));
        foreach ([$protected, $tw, $foreign, $invalid, $reserved] as $item) {
            $this->assertFalse($item->fresh()->is_public);
        }
        $valid->refresh();
        $this->revise($valid, ['title' => 'Outside the requested fields']);
        [$exit, $result] = $this->invoke([$this->row($valid, ['content_md'])]);
        $this->assertSame(1, $exit);
        $this->assertSame('article_publication_field_not_selected', $result['articles'][0]['reason']);
    }

    public function test_audit_failure_rolls_back_publication_and_original_revision_can_be_restored(): void
    {
        $article = $this->draft('en');
        $this->invoke([$this->row($article)]);
        $article->refresh();
        $original = $article->publishedRevision;
        $this->revise($article, ['content_md' => 'Reviewed source material, updated.']);
        $row = $this->row($article, ['content_md']);

        AuditLog::creating(static function (AuditLog $log): void {
            if ($log->action === 'codex_article_direct_publication') {
                throw new \RuntimeException('Synthetic audit store failure');
            }
        });
        [$failed] = $this->invoke([$row]);
        AuditLog::flushEventListeners();
        $this->assertSame(1, $failed);
        $this->assertSame($original->id, $article->fresh()->published_revision_id);
        $this->assertSame('published', $original->fresh()->revision_status);

        [$success] = $this->invoke([$row]);
        $this->assertSame(0, $success);
        $article->refresh();
        $copy = $original->replicate();
        $copy->forceFill([
            'revision_number' => 3, 'supersedes_revision_id' => $article->published_revision_id,
            'revision_status' => 'human_review', 'published_at' => null,
        ])->save();
        $article->forceFill(['working_revision_id' => $copy->id])->saveQuietly();
        [$restored] = $this->invoke([$this->row($article, ['content_md'])]);
        $this->assertSame(0, $restored);
        $this->assertSame($original->content_md, $article->fresh()->content_md);
        $this->assertSame($copy->id, $article->fresh()->published_revision_id);
        $this->assertSame('stale', $original->fresh()->revision_status);
    }

    private function draft(string $locale, ?Article $source = null): Article
    {
        $article = Article::withoutGlobalScopes()->create([
            'org_id' => 0, 'slug' => $source?->slug ?? 'direct-'.bin2hex(random_bytes(4)), 'locale' => $locale,
            'source_locale' => $source?->locale ?? $locale, 'translation_group_id' => $source?->translation_group_id,
            'source_article_id' => $source?->id, 'translated_from_article_id' => $source?->id,
            'translation_status' => $source ? 'human_review' : 'source',
            'title' => 'Article title', 'excerpt' => 'A practical guide.', 'content_md' => 'An introduction to career interests.',
            'status' => 'draft', 'is_public' => false, 'is_indexable' => true,
        ]);
        ArticleSeoMeta::withoutGlobalScopes()->create([
            'org_id' => 0, 'article_id' => $article->id, 'locale' => $locale,
            'seo_title' => 'Search title', 'seo_description' => 'Search summary', 'is_indexable' => true, 'robots' => 'index,follow',
            'canonical_url' => app(ArticleSeoService::class)->buildCanonicalUrl($article->slug, $locale),
            'schema_json' => ['editorial_package_v1' => ['sensitivity_level' => 'career_sensitive', 'content_track' => 'evergreen_knowledge']],
        ]);
        $this->revise($article, [], $source);

        return $article;
    }

    private function revise(Article $article, array $changes, ?Article $source = null): void
    {
        $previous = $article->working_revision_id;
        $revision = ArticleTranslationRevision::withoutGlobalScopes()->create(array_replace([
            'org_id' => 0, 'article_id' => $article->id,
            'source_article_id' => $source?->id ?? $article->id,
            'source_locale' => $article->source_locale, 'locale' => $article->locale,
            'translation_group_id' => $article->translation_group_id,
            'source_version_hash' => $source?->source_version_hash ?? $article->source_version_hash,
            'translated_from_version_hash' => $source?->source_version_hash,
            'revision_number' => $previous ? 2 : 1, 'supersedes_revision_id' => $previous,
            'revision_status' => 'human_review', 'title' => $article->title,
            'excerpt' => $article->excerpt, 'content_md' => $article->content_md,
            'seo_title' => 'Search title', 'seo_description' => 'Search summary',
        ], $changes));
        $article->forceFill(['working_revision_id' => $revision->id])->saveQuietly();
    }

    private function importTranslation(string $locale, Article $source): Article
    {
        $package = [
            'schema' => 'fermat_article_translation_draft_v1',
            'source' => [
                'article_id' => (int) $source->id, 'translation_group_id' => $source->translation_group_id,
                'slug' => $source->slug, 'locale' => $source->locale,
                'source_version_hash' => $source->source_version_hash,
                'content_sha256' => hash('sha256', $source->content_md), 'published_revision_id' => (int) $source->published_revision_id,
                'published_revision_content_sha256' => hash('sha256', $source->publishedRevision->content_md),
                'published_revision_updated_at' => (string) $source->publishedRevision->getRawOriginal('updated_at'),
                'updated_at' => (string) $source->getRawOriginal('updated_at'),
            ],
            'translation' => [
                'locale' => $locale, 'title' => 'Prepared title', 'excerpt' => 'A practical guide to tasks.',
                'content_md' => 'An introduction to work interests.', 'seo_title' => 'Work interests',
                'seo_description' => 'Explore a set of activities.',
            ],
        ];
        $file = tempnam(sys_get_temp_dir(), 'article-translation-');
        try {
            file_put_contents($file, json_encode($package, JSON_THROW_ON_ERROR));
            $arguments = ['--file' => $file, '--sha256' => hash_file('sha256', $file), '--json' => true];
            $dry = Artisan::call('articles:import-prepared-translation-draft', $arguments + ['--dry-run' => true]);
            $this->assertSame(0, $dry, Artisan::output());
            $label = $locale === 'en' ? 'English' : $locale;
            $this->assertSame(0, Artisan::call('articles:import-prepared-translation-draft', $arguments + [
                '--execute' => true,
                '--confirm' => sprintf('Import private %s draft for source %d in group %s with package %s.',
                    $label, $source->id, $source->translation_group_id, $arguments['--sha256']),
            ]), Artisan::output());
        } finally {
            unlink($file);
        }

        return Article::withoutGlobalScopes()->where('translation_group_id', $source->translation_group_id)
            ->where('locale', $locale)->firstOrFail();
    }

    private function cover(): MediaAsset
    {
        $asset = MediaAsset::withoutGlobalScopes()->create([
            'org_id' => 0, 'asset_key' => 'new-cover-'.bin2hex(random_bytes(4)), 'disk' => 'public', 'path' => 'media/cover.webp',
            'url' => 'https://assets.fermatmind.com/storage/media/cover.webp', 'mime_type' => 'image/webp',
            'status' => MediaAsset::STATUS_VERIFIED, 'is_public' => false,
            'sync_status' => MediaAsset::SYNC_SYNCED, 'cdn_status' => MediaAsset::CDN_VERIFIED,
        ]);
        foreach (['original', ...MediaVariantGenerator::variantKeys()] as $key) {
            $asset->variants()->create([
                'org_id' => 0, 'variant_key' => $key, 'path' => "media/cover-{$key}.webp",
                'url' => "https://assets.fermatmind.com/storage/media/cover-{$key}.webp",
                'sync_status' => MediaAsset::SYNC_SYNCED, 'cdn_status' => MediaAsset::CDN_VERIFIED,
                'width' => 1200, 'height' => 630, 'mime_type' => 'image/webp',
            ]);
        }

        return $asset;
    }

    private function row(Article $article, array $fields = [], ?Article $source = null): array
    {
        $cover = $article->published_revision_id === null ? $this->cover() : null;

        return [
            ...($cover ? ['cover' => ['asset_id' => $cover->id, 'expected_path' => $cover->path, 'alt' => 'Article cover']] : []),
            'id' => $article->id, 'working_revision_id' => $article->working_revision_id,
            'published_revision_id' => $article->published_revision_id, 'protection_cleared' => true,
            'published_body_sha256' => $article->publishedRevision
                ? hash('sha256', (string) $article->publishedRevision->content_md) : null,
            'state_sha256' => ArticleSourceTargetSnapshot::publicationHash($article), 'fields' => $cover ? [...$fields, 'cover'] : $fields,
            'source' => $source ? ['revision_id' => $source->published_revision_id, 'hash' => $source->source_version_hash] : null,
        ];
    }

    private function invoke(array $rows, bool $dryRun = false, bool $validSignature = true, ?string $bytes = null): array
    {
        $bytes ??= json_encode([
            'schema' => ArticlePublicationRequest::SCHEMA, 'environment' => app()->environment(),
            'actor_id' => $this->actor->id, 'expires_at' => now()->timestamp + 1200, 'articles' => $rows,
        ], JSON_THROW_ON_ERROR);
        $keypair = $validSignature ? $this->keypair : sodium_crypto_sign_keypair();
        $request = tempnam(sys_get_temp_dir(), 'fm-article-');
        $signature = tempnam(sys_get_temp_dir(), 'fm-signature-');
        try {
            file_put_contents($request, $bytes);
            file_put_contents($signature, base64_encode(sodium_crypto_sign_detached($bytes, sodium_crypto_sign_secretkey($keypair))));
            $exit = Artisan::call('articles:publish-controlled', [
                '--publication-request' => $request, '--publication-signature' => $signature, '--dry-run' => $dryRun,
            ]);

            return [$exit, json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR), $bytes];
        } finally {
            unlink($request);
            unlink($signature);
        }
    }
}
