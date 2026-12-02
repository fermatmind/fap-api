<?php

declare(strict_types=1);

namespace App\Services\ContentPromotion;

use App\Events\PublicAuthorityChanged;
use App\Filament\Ops\Resources\ArticleResource;
use App\Models\Article;
use App\Models\ArticleSeoMeta;
use App\Models\ArticleTranslationRevision;
use App\Models\MediaAsset;
use App\Services\Cms\ArticleMaterialDecisionService;
use App\Services\Cms\ArticlePublishService;
use App\Services\Cms\ArticleSeoGateRollout;
use App\Services\Cms\ArticleSeoService;
use App\Services\Cms\EditorialPackage\EditorialPackageDraftImporter;
use App\Support\PublicMediaUrlGuard;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/** First publication of independently reviewed, signed trilingual blog packages. @review-surface article */
final class ReviewedBlogPublication
{
    public const SCHEMA = 'fermatmind.reviewed_blog_publication.v1';

    private const LOCALES = ['en', 'zh-CN', 'zh-TW'];

    public static function package(string $bytes, string $evidence, string $sha, string $environment = 'production'): array
    {
        $package = json_decode($bytes, true, 64, JSON_THROW_ON_ERROR);
        $review = json_decode($evidence, true, 64, JSON_THROW_ON_ERROR);
        $themes = $package['themes'] ?? null;
        if (($package['schema'] ?? null) !== self::SCHEMA || ! is_array($themes) || ! array_is_list($themes)
            || count($themes) < 1 || count($themes) > 3
            || ($review['schema'] ?? null) !== self::SCHEMA.'.review'
            || ($review['candidate_sha256'] ?? null) !== hash('sha256', $bytes)
            || ($review['verdict'] ?? null) !== 'PASS'
            || ! is_array($review['pages'] ?? null) || count($review['pages']) !== 3 * count($themes)) {
            throw new DomainException('reviewed_blog_package_or_review_invalid');
        }

        $rows = $slugs = $groups = [];
        foreach ($themes as $theme) {
            $slug = $theme['slug'] ?? '';
            $group = $theme['translation_group_id'] ?? '';
            $asset = $theme['media_asset_key'] ?? '';
            $source = $theme['source_locale'] ?? '';
            $stagingMedia = $theme['staging_media'] ?? null;
            $mediaHash = $theme['media_sha256'] ?? '';
            $pages = $theme['pages'] ?? [];
            $locales = array_keys($pages);
            sort($locales);
            if (! preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', $slug) || strlen($slug) > 127
                || ! preg_match('/\A[a-zA-Z0-9_-]{1,64}\z/', $group)
                || ! preg_match('/\Aarticle\.'.preg_quote($slug, '/').'\.cover\.v[1-9][0-9]*\z/', $asset)
                || ! preg_match('/\A[a-f0-9]{64}\z/', $mediaHash)
                || ! in_array($source, self::LOCALES, true) || $locales !== self::LOCALES
                || isset($slugs[$slug]) || isset($groups[$group])) {
                throw new DomainException('reviewed_blog_group_invalid');
            }
            $slugs[$slug] = $groups[$group] = true;
            foreach (array_unique([$source, ...self::LOCALES]) as $locale) {
                $item = $pages[$locale];
                $p = $item['editorial_package'] ?? [];
                $key = 'BLOG-'.$slug.'-'.$locale;
                $proof = $review['pages'][$key] ?? [];
                $segment = $locale === 'zh-CN' ? 'zh' : $locale;
                if (($p['slug'] ?? null) !== $slug || ($p['locale'] ?? null) !== $locale
                    || ($p['translation_group_id'] ?? null) !== $group || ($p['intended_status'] ?? null) !== 'review_pending'
                    || ($p['content_track'] ?? null) !== 'editorial_journal' || ($p['sensitivity_level'] ?? null) !== 'normal'
                    || ($p['indexability'] ?? null) !== false
                    || ($p['canonical'] ?? null) !== "https://fermatmind.com/$segment/articles/$slug"
                    || ! is_int($item['category_id'] ?? null) || $item['category_id'] < 1
                    || ($proof['verdict'] ?? null) !== 'PASS' || ($proof['preview'] ?? null) !== 'PASS'
                    || ! is_string($p['body_markdown'] ?? null)
                    || ($proof['body_sha256'] ?? null) !== hash('sha256', $p['body_markdown'])) {
                    throw new DomainException('reviewed_blog_candidate_invalid');
                }
                $baseline = $item['production_draft'] ?? null;
                if ($baseline !== null && (! is_array($baseline) || $source !== $locale
                    || ! is_int($baseline['article_id'] ?? null) || $baseline['article_id'] < 1
                    || ! is_int($baseline['revision_id'] ?? null) || $baseline['revision_id'] < 1)) {
                    throw new DomainException('reviewed_blog_baseline_invalid');
                }
                if ($environment === 'staging' && isset($item['staging'])) {
                    $stage = $item['staging'];
                    if (! is_int($stage['category_id'] ?? null) || $stage['category_id'] < 1
                        || ! is_string($stage['category'] ?? null) || ! is_string($stage['cover_image'] ?? null)) {
                        throw new DomainException('reviewed_blog_staging_metadata_invalid');
                    }
                    $item['category_id'] = $stage['category_id'];
                    $p['category'] = $stage['category'];
                    $p['cover_image'] = $stage['cover_image'];
                }
                $rows[] = [
                    'page_id' => $key, 'kind' => 'article', 'new_article' => true, 'reviewed_blog' => true,
                    'identity' => ['org_id' => 0, 'slug' => $slug, 'locale' => $locale],
                    'source_identity' => ['source_locale' => $source, 'translation_group_id' => $group],
                    'package' => $p, 'category_id' => $item['category_id'], 'media_asset_key' => $asset, 'package_sha256' => $sha,
                    'media_sha256' => $mediaHash, 'staging_media' => $environment === 'staging' ? $stagingMedia : null, 'production_draft' => $environment === 'production' ? $baseline : null,
                    'before' => [], 'staging_before' => [],
                    'snapshot' => [
                        'title' => $p['title'], 'excerpt' => $p['excerpt'], 'content_md' => $p['body_markdown'],
                        'cover_image_url' => $p['cover_image'], 'cover_image_alt' => $p['cover_image_alt'],
                        'seo_text' => [
                            'seo_title' => $p['seo_title'], 'seo_description' => $p['meta_description'],
                            'og_title' => $p['seo_title'], 'og_description' => $p['meta_description'],
                        ],
                    ],
                ];
            }
        }

        return ['candidates' => $rows, 'package_sha256' => $sha];
    }

    public function validate(array $row, bool $lock): array
    {
        $asset = MediaAsset::withoutGlobalScopes()->where('org_id', 0)->where('asset_key', $row['media_asset_key'])
            ->when($lock, fn ($q) => $q->lockForUpdate())->first();
        $cover = $asset ? ArticleResource::articleCoverPayload($asset) : [];
        $staging = $row['staging_media'];
        if ($staging !== null) {
            $cover = $this->stagingCover($staging, $row['media_sha256']);
        }
        $p = $row['package'];
        $plan = app(EditorialPackageDraftImporter::class)->plan($p);
        $category = DB::table('article_categories')->where('org_id', 0)->where('id', $row['category_id'])
            ->when($lock, fn ($q) => $q->lockForUpdate())->first();
        $stream = $asset && $cover['cover_image_url'] ? Storage::disk($asset->disk)->readStream($asset->path) : null;
        $digest = hash_init('sha256');
        if (is_resource($stream)) {
            try {
                hash_update_stream($digest, $stream);
            } finally {
                fclose($stream);
            }
        }
        $storedHash = hash_final($digest);
        if (($staging === null && ! hash_equals($row['media_sha256'], $storedHash)) || ! $category?->is_active || $category->name !== $p['category']
            || ($cover['cover_image_url'] ?? null) !== $p['cover_image']
            || empty($cover['cover_image_variants']['og']['url'])
            || ! $plan['ok'] || $plan['warnings'] !== [] || ! in_array($plan['action'], ['will_create', 'will_update'], true)
            || $plan['body_hash'] !== hash('sha256', $p['body_markdown'])) {
            throw new DomainException('reviewed_blog_native_preflight_failed');
        }
        foreach (['title', 'excerpt', 'seo_title', 'meta_description', 'cover_image_alt', 'canonical', 'category', 'author', 'locale', 'slug'] as $field) {
            if ($p[$field] !== $plan['package'][$field]) {
                throw new DomainException('reviewed_blog_field_drift');
            }
        }

        return $cover;
    }

    private function stagingCover(array $media, string $expectedSha): array
    {
        $variants = $media['variants'] ?? [];
        $origin = PublicMediaUrlGuard::DEFAULT_ASSET_ORIGIN.'/storage/media-library/';
        $original = $media['original_url'] ?? '';
        if (config('content_promotion.public_content_53_environment') !== 'staging'
            || ! str_starts_with($original, $origin) || PublicMediaUrlGuard::sanitizeNullableUrl($original) !== $original
            || array_diff(['hero', 'card', 'thumbnail', 'og', 'preload'], array_keys($variants)) !== []) {
            throw new DomainException('reviewed_blog_staging_cover_invalid');
        }
        foreach ($variants as $variant) {
            $url = $variant['url'] ?? '';
            if (! str_starts_with($url, $origin) || PublicMediaUrlGuard::sanitizeNullableUrl($url) !== $url
                || (int) ($variant['width'] ?? 0) <= 0 || (int) ($variant['height'] ?? 0) <= 0) {
                throw new DomainException('reviewed_blog_staging_cover_invalid');
            }
        }
        $response = Http::connectTimeout(5)->timeout(12)->withoutRedirecting()->get($original);
        if (! $response->ok() || ! hash_equals($expectedSha, hash('sha256', $response->body()))) {
            throw new DomainException('reviewed_blog_staging_cover_digest_mismatch');
        }

        return [
            'cover_image_url' => $variants['hero']['url'],
            'cover_image_width' => $variants['hero']['width'],
            'cover_image_height' => $variants['hero']['height'],
            'cover_image_variants' => $variants,
        ];
    }

    public function assertPublicCovers(array $rows): void
    {
        $covers = array_unique(array_column(array_column($rows, 'snapshot'), 'cover_image_url'));
        foreach ($covers as $cover) {
            $origin = PublicMediaUrlGuard::DEFAULT_ASSET_ORIGIN.'/storage/media-library/';
            if (! str_starts_with($cover, $origin) || PublicMediaUrlGuard::sanitizeNullableUrl($cover) !== $cover) {
                throw new DomainException('reviewed_blog_public_cover_invalid');
            }
            $response = Http::connectTimeout(5)->timeout(12)->withoutRedirecting()->get($cover);
            if (! $response->ok() || ! str_starts_with((string) $response->header('Content-Type'), 'image/') || $response->body() === '') {
                throw new DomainException('reviewed_blog_public_cover_unavailable');
            }
        }
    }

    public static function packageDigest(string $bytes, string $evidence): string
    {
        return hash('sha256', self::SCHEMA."\nreviewed-blog.json\n".hash('sha256', $bytes)
            ."\nreviewed-blog-review.json\n".hash('sha256', $evidence)."\n");
    }

    public static function matchesContext(PromotionContext $context): bool
    {
        $candidatePath = $context->packageDirectory.'/reviewed-blog.json';
        $evidencePath = $context->packageDirectory.'/reviewed-blog-review.json';
        if (! is_file($candidatePath) || ! is_file($evidencePath)) {
            return false;
        }
        $candidate = file_get_contents($candidatePath);
        $evidence = file_get_contents($evidencePath);
        if (! is_string($candidate) || ! is_string($evidence)
            || ! hash_equals($context->packageSha256, self::packageDigest($candidate, $evidence))) {
            return false;
        }

        $rows = app(PublicContent53Package::class)->read(base_path(), $context->packageSha256)['candidates'];

        return count($rows) === $context->expectedRowCount;
    }

    public function create(array $row, PromotionContext $context): bool
    {
        if (DB::transactionLevel() < 1 || $context->subscope !== 'PUBLIC-CONTENT-53') {
            throw new DomainException('reviewed_blog_context_invalid');
        }
        $p = $row['package'];
        $existing = Article::withoutGlobalScopes()->where($row['identity'])->lockForUpdate()->first();
        $sourceLocale = $row['source_identity']['source_locale'];
        $source = $p['locale'] === $sourceLocale ? null
            : Article::withoutGlobalScopes()->where(array_replace($row['identity'], ['locale' => $sourceLocale]))->lockForUpdate()->firstOrFail();
        $groupConflict = Article::withoutGlobalScopes()->withTrashed()->where('org_id', 0)
            ->where(function ($q) use ($p): void {
                $q->where('translation_group_id', $p['translation_group_id'])->where('slug', '!=', $p['slug']);
            })->lockForUpdate()->exists();
        if ($groupConflict || ($existing && ! $this->isRestored($existing, $context->packageSha256)
            && ! $this->matchesDraft($row, $existing))
            || (! $existing && $row['production_draft'] !== null)) {
            throw new DomainException('reviewed_blog_article_collision');
        }
        $cover = $this->validate($row, true);
        if (! $existing) {
            $file = tempnam(sys_get_temp_dir(), 'reviewed-blog-');
            if ($file === false) {
                throw new DomainException('reviewed_blog_import_unavailable');
            }
            try {
                if (file_put_contents($file, json_encode($p, JSON_THROW_ON_ERROR)) === false) {
                    throw new DomainException('reviewed_blog_import_unavailable');
                }
                $result = app(EditorialPackageDraftImporter::class)->importFromFile($file);
            } finally {
                unlink($file);
            }
            if (! ($result['ok'] ?? false) || ($result['action'] ?? '') !== 'will_create' || empty($result['article_id'])) {
                throw new DomainException('reviewed_blog_import_failed');
            }
        }
        $article = $existing ?? Article::withoutGlobalScopes()->findOrFail($result['article_id']);
        if ($article->category_id !== $row['category_id']) {
            throw new DomainException('reviewed_blog_category_resolution_drift');
        }
        $revision = $article->workingRevision()->withoutGlobalScopes()->lockForUpdate()->firstOrFail();
        $sourceHash = $source?->source_version_hash ?? $article->computeSourceVersionHash();
        $revision->forceFill([
            'source_article_id' => $source?->id ?? $article->id, 'source_locale' => $sourceLocale,
            'source_version_hash' => $sourceHash, 'translated_from_version_hash' => $source ? $sourceHash : null,
            'revision_status' => ArticleTranslationRevision::STATUS_APPROVED, 'approved_at' => now(),
            'authority_source_package' => PublicContent53Package::PACKAGE,
            'authority_source_hash' => hash('sha256', $p['body_markdown']),
            'authority_package_sha256' => $context->packageSha256,
            'authority_metadata_json' => ['approval_kind' => 'verified_automated_exact_package',
                'source_commit' => $context->sourceCommit, 'workflow_run_id' => $context->workflowRunId],
        ])->save();
        $article->forceFill([
            'source_article_id' => $source?->id, 'source_locale' => $sourceLocale,
            'source_version_hash' => $sourceHash, 'translated_from_article_id' => $source?->id,
            'translated_from_version_hash' => $source ? $sourceHash : null,
            'translation_status' => $source ? Article::TRANSLATION_STATUS_PUBLISHED : Article::TRANSLATION_STATUS_SOURCE,
            'cover_image_width' => $cover['cover_image_width'], 'cover_image_height' => $cover['cover_image_height'],
            'cover_image_variants' => array_replace($article->cover_image_variants, $cover['cover_image_variants']),
            'is_indexable' => true, 'sitemap_eligible' => true, 'llms_eligible' => $p['locale'] !== 'zh-TW',
        ])->saveQuietly();
        ArticleSeoMeta::withoutGlobalScopes()->where('article_id', $article->id)->firstOrFail()->forceFill([
            'og_image_url' => $cover['cover_image_variants']['og']['url'], 'is_indexable' => true, 'robots' => 'index,follow',
        ])->save();
        // The batch adapter invalidates the shared reader caches once after commit.
        $published = app(ArticlePublishService::class)->publishArticle(
            $article->id, 'verified_reviewed_blog_package', dispatchFollowUp: false, invalidateDiscoverability: false,
        );
        if ($published->published_revision_id !== $revision->id || $published->publishedRevision?->content_md !== $p['body_markdown']) {
            throw new DomainException('reviewed_blog_revision_readback_failed');
        }

        return $existing === null;
    }

    public function matchesStagedPublication(array $row, Article $article): bool
    {
        if (PublicContent53Package::environment() !== 'staging') {
            return false;
        }
        $p = $row['package'];
        $revision = $article->publishedRevision;

        return $revision instanceof ArticleTranslationRevision && $revision->isPubliclyReadableForArticle($article)
            && $article->working_revision_id === $revision->id && ! $article->trashed()
            && (int) $article->org_id === 0 && $article->is_public && $article->is_indexable && $article->sitemap_eligible
            && $article->slug === $p['slug'] && $article->locale === $p['locale']
            && $article->translation_group_id === $p['translation_group_id'] && $revision->translation_group_id === $p['translation_group_id']
            && $article->source_locale === $row['source_identity']['source_locale'] && $revision->source_locale === $article->source_locale
            && $article->category_id === $row['category_id'] && $article->author_name === $p['author']
            && $article->cover_image_url === $p['cover_image'] && $article->cover_image_alt === $p['cover_image_alt']
            && $revision->authority_source_package === PublicContent53Package::PACKAGE
            && $revision->authority_package_sha256 === $row['package_sha256']
            && data_get($revision->authority_metadata_json, 'approval_kind') === 'verified_automated_exact_package'
            && $revision->authority_source_hash === hash('sha256', $p['body_markdown'])
            && $revision->content_md === $p['body_markdown'];
    }

    public function matchesDraft(array $row, Article $article): bool
    {
        $baseline = $row['production_draft'];
        if ($baseline === null || $article->id !== $baseline['article_id']
            || $article->working_revision_id !== $baseline['revision_id'] || $article->published_revision_id !== null
            || $article->published_at !== null || $article->scheduled_at !== null || $article->is_public || $article->is_indexable
            || $article->status !== 'draft' || $article->trashed() || ! $article->isSourceArticle()
            || ! in_array($article->lifecycle_state, [null, Article::LIFECYCLE_ACTIVE], true) || filled($article->lifecycle_note)) {
            return false;
        }
        $revision = $article->workingRevision()->withoutGlobalScopes()->first();
        $seo = $article->seoMeta()->withoutGlobalScopes()->first();
        $p = $row['package'];

        return $revision?->article_id === $article->id && $revision->revision_status === ArticleTranslationRevision::STATUS_HUMAN_REVIEW
            && $article->title === $revision->title && $revision->title === $p['title']
            && $article->excerpt === $revision->excerpt && $revision->excerpt === $p['excerpt']
            && $article->content_md === $revision->content_md && $revision->content_md === $p['body_markdown']
            && $revision->seo_title === $p['seo_title'] && $revision->seo_description === $p['meta_description']
            && $article->author_name === $p['author'] && $article->category_id === $row['category_id']
            && $article->translation_group_id === $p['translation_group_id']
            && $article->cover_image_url === $p['cover_image'] && $article->cover_image_alt === $p['cover_image_alt']
            && $seo?->canonical_url === $p['canonical'] && $seo->seo_title === $p['seo_title'] && $seo->seo_description === $p['meta_description']
            && ! data_get($seo->schema_json, 'editorial_package_v1.hreflang_hold')
            && ! data_get($seo->schema_json, 'editorial_package_v1.schema_hold')
            && ! DB::table('editorial_reviews')->where('org_id', 0)->where('content_type', 'article')->where('content_id', $article->id)
                ->whereIn('workflow_state', ['changes_requested', 'rejected'])->exists();
    }

    public function isRestored(Article $article, string $sha): bool
    {
        $revision = $article->workingRevision()->withoutGlobalScopes()->first();

        return $revision instanceof ArticleTranslationRevision && $article->status === 'draft' && ! $article->is_public && ! $article->is_indexable
            && $article->published_revision_id === null && ! $article->trashed()
            && $revision->article_id === $article->id
            && $revision->authority_package_sha256 === $sha
            && data_get($revision->authority_metadata_json, 'approval_kind') === 'verified_automated_exact_package';
    }

    public function unpublish(array $saved, PromotionContext $context): void
    {
        $article = Article::withoutGlobalScopes()->lockForUpdate()->findOrFail($saved['values']['id']);
        $revision = $article->publishedRevision()->withoutGlobalScopes()->lockForUpdate()->firstOrFail();
        if ($revision->authority_package_sha256 !== $context->packageSha256) {
            throw new DomainException('reviewed_blog_rollback_drift');
        }
        $revision->forceFill(['revision_status' => ArticleTranslationRevision::STATUS_APPROVED, 'published_at' => null])->saveQuietly();
        $article->forceFill(['status' => 'draft', 'is_public' => false, 'is_indexable' => false,
            'sitemap_eligible' => false, 'llms_eligible' => false, 'published_revision_id' => null, 'published_at' => null])->saveQuietly();
        ArticleSeoMeta::withoutGlobalScopes()->where('article_id', $article->id)->firstOrFail()
            ->forceFill(['is_indexable' => false, 'robots' => 'noindex,follow'])->saveQuietly();
        $decision = app(ArticleMaterialDecisionService::class)->recordUnpublished($article, now());
        event(new PublicAuthorityChanged('article', (string) $article->id, $article->locale, $decision->material_fingerprint, 'unpublish'));
    }

    public function enableGates(array $rows): void
    {
        $seo = app(ArticleSeoService::class);
        foreach (collect($rows)->where('reviewed_blog', true)->groupBy('identity.slug') as $slug => $group) {
            $articles = Article::withoutGlobalScopes()->where('org_id', 0)->where('slug', $slug)->whereIn('locale', self::LOCALES)->get();
            $options = [
                'article_ids' => implode(',', $articles->pluck('id')->all()),
                'expected_slugs' => implode(',', array_fill(0, 3, $slug)),
                'translation_group_id' => $group->first()['source_identity']['translation_group_id'],
                'enable_hreflang' => true, 'enable_article_schema' => true, 'enable_breadcrumb_schema' => true,
                'execute' => true, 'no_publish' => true, 'no_search' => true, 'no_sitemap_llms_change' => true,
                'no_content_change' => true, 'no_revalidation' => true,
            ];
            if ($articles->count() !== 3 || ! app(ArticleSeoGateRollout::class)->run($options, false)['ok']) {
                throw new DomainException('reviewed_blog_seo_gate_failed');
            }
            foreach ($articles as $article) {
                $alternates = $seo->buildAlternates($article->fresh());
                if (array_diff(self::LOCALES, array_keys($alternates)) !== []) {
                    throw new DomainException('reviewed_blog_hreflang_incomplete');
                }
            }
        }
    }
}
