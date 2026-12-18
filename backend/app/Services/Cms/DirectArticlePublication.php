<?php

declare(strict_types=1);

namespace App\Services\Cms;

use App\Console\Commands\WarmSitemapSourceCacheCommand;
use App\Filament\Ops\Resources\ArticleResource;
use App\Filament\Ops\Support\ContentReleaseFollowUp;
use App\Models\Article;
use App\Models\ArticleSeoMeta;
use App\Models\ArticleTranslationRevision;
use App\Models\AuditLog;
use App\Models\MediaAsset;
use App\Support\ArticleSourceTargetSnapshot;
use App\Support\SevenSinsArticleScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

final class DirectArticlePublication
{
    private const SOURCE = ArticlePublicationRequest::AUDIT_ACTION;

    public function __construct(private readonly ArticlePublishService $publisher) {}

    public function run(ArticlePublicationRequest $request, bool $apply): array
    {
        $results = [];
        foreach ($request->articles as $id => $row) {
            try {
                $result = DB::transaction(fn () => $this->publish($request, $id, $row, $apply));
            } catch (\DomainException $exception) {
                $result = ['status' => 'blocked', 'reason' => $exception->getMessage()];
            } catch (Throwable $exception) {
                report($exception);
                $result = $this->committed($request, $id, $row['working_revision_id'])
                    ? ['status' => $apply ? 'already_published' : 'already_published_read_only', 'revision_id' => $row['working_revision_id']]
                    : ['status' => 'blocked', 'reason' => 'article_publication_transaction_failed'];
            }

            if (in_array($result['status'], ['published', 'already_published'], true)) {
                // The signed detail-only retry must not expand its cache scope.
                if (! isset($row['cache_request_sha256'])) {
                    $result['sitemap'] = WarmSitemapSourceCacheCommand::refreshAfterPublication() ? 'success' : 'pending';
                }
                try {
                    $article = Article::withoutGlobalScopes()->findOrFail($id);
                    if (isset($row['cache_request_sha256']) && $article->locale === 'zh-TW') {
                        $this->closeTraditionalArticleCache($article, $row);
                    } else {
                        ContentReleaseFollowUp::dispatchArticlePathsStrict($article, self::SOURCE, includeDiscoverability: true);
                    }
                    $result['cache'] = 'success';
                } catch (Throwable $exception) {
                    report($exception);
                    $result['cache'] = 'pending';
                }
            }
            $results[] = ['article_id' => $id, ...$result];
        }

        return ['ok' => collect($results)->every(fn ($row) => $row['status'] !== 'blocked' && ($row['cache'] ?? null) !== 'pending' && ($row['sitemap'] ?? null) !== 'pending'),
            'dry_run' => ! $apply, 'articles' => $results];
    }

    private function closeTraditionalArticleCache(Article $article, array $row): void
    {
        $article->load(['publishedRevision', 'seoMeta']);
        $revision = $article->publishedRevision;
        $path = '/zh-TW/articles/'.$article->slug;
        $canonical = $article->seoMeta?->canonical_url;

        if (! $revision || (int) $revision->id !== $row['published_revision_id']
            || ! $revision->isPubliclyReadableForArticle($article)
            || ! preg_match('/\A[a-z0-9][a-z0-9-]*\z/', $article->slug)
            || ! in_array($canonical, [$path, 'https://fermatmind.com'.$path], true)
            || ! hash_equals($row['published_body_sha256'], hash('sha256', (string) $article->content_md))) {
            throw new \DomainException('article_cache_retry_publication_changed');
        }

        ContentReleaseFollowUp::dispatchArticleDetailStrict(
            $article, $path, $row['published_body_sha256'], self::SOURCE,
            Request::create('/ops/articles/controlled-publication', 'POST'),
        );
    }

    private function publish(ArticlePublicationRequest $request, int $id, array $row, bool $apply): array
    {
        $article = Article::withoutGlobalScopes()->where('org_id', 0)->whereKey($id)
            ->when($apply, fn ($query) => $query->lockForUpdate())->firstOrFail();
        $revision = ArticleTranslationRevision::withoutGlobalScopes()->where('article_id', $id)
            ->where('org_id', 0)->whereKey($row['working_revision_id'])
            ->when($apply, fn ($query) => $query->lockForUpdate())->firstOrFail();

        if (isset($row['cache_request_sha256'])) {
            ArticleSourceTargetSnapshot::assertPublicationHash($article, $row['state_sha256'], $apply);
            if (! hash_equals($row['published_body_sha256'], hash('sha256', (string) $revision->content_md))
                || ! $this->committed($request, $id, (int) $revision->id, $row['cache_request_sha256'], $row['published_body_sha256'])) {
                throw new \DomainException('article_cache_retry_publication_changed');
            }

            return ['status' => $apply ? 'already_published' : 'already_published_read_only', 'revision_id' => $revision->id];
        }
        if ($this->committed($request, $id, (int) $revision->id)) {
            return ['status' => $apply ? 'already_published' : 'already_published_read_only', 'revision_id' => $revision->id];
        }
        $request->assertTarget($article, $revision, $apply);
        $cover = $this->coverPayload($row['cover'] ?? null, $apply);
        if ($article->published_revision_id === null && $cover === []) {
            throw new \DomainException('article_first_publication_cover_required');
        }
        if (! $apply) {
            return ['status' => 'ready', 'revision_id' => $revision->id];
        }

        $published = $article->published_revision_id === null
            ? $this->publisher->publishArticle($id, self::SOURCE, dispatchFollowUp: false, direct: $request)
            : $this->publisher->promoteExistingWorkingRevision($id, $revision->id, $article->published_revision_id,
                self::SOURCE, dispatchFollowUp: false, preserveOgTitle: true, direct: $request);

        if ($cover !== []) {
            $published->forceFill($cover)->save();
            if ($published->isSourceArticle()) {
                $revision->fresh()->forceFill(['source_version_hash' => $published->source_version_hash])->save();
            }
        }

        $seo = array_filter($revision->only(['seo_title', 'seo_description']), static fn ($value) => filled($value));
        if ($article->published_revision_id === null) {
            if (($row['index_new_article'] ?? false) === true) {
                $published->forceFill(['is_indexable' => true, 'sitemap_eligible' => true])->saveQuietly();
                $seo['robots'] = 'index,follow';
                $seo['is_indexable'] = true;
            }
            $seo['og_title'] = $seo['seo_title'] ?? $published->title;
            $seo['og_description'] = $seo['seo_description'] ?? $published->excerpt;
            $meta = ArticleSeoMeta::withoutGlobalScopes()->where('org_id', 0)->where('article_id', $id)
                ->where('locale', $article->locale)->firstOrFail();
            if (($row['index_new_article'] ?? false) === true && blank($meta->canonical_url)) {
                $seo['canonical_url'] = app(ArticleSeoService::class)->buildCanonicalUrl($published->slug, $published->locale);
                if (blank($seo['canonical_url'])) {
                    throw new \DomainException('article_canonical_unavailable');
                }
            }
            if ($published->is_indexable && ($seo['is_indexable'] ?? $meta->is_indexable)) {
                $schema = $meta->schema_json ?? [];
                $editorial = data_get($schema, 'editorial_package_v1', []);
                $schema['editorial_package_v1'] = $editorial + ['article_schema_enabled' => true, 'breadcrumb_schema_enabled' => true];
                if (($article->locale === 'zh-TW' || SevenSinsArticleScope::target($article)) && ! ($editorial['hreflang_hold'] ?? false)
                    && ! isset($editorial['hreflang_gate_v1'])) {
                    $schema['editorial_package_v1']['hreflang_gate_v1'] = ['enabled' => true];
                }
                $seo['schema_json'] = $schema;
            }
            $meta->forceFill($seo)->save();
        }

        $continuity = CareerComparisonLinkRevision::publicationEvidence($published, (int) $row['published_revision_id']);

        AuditLog::withoutGlobalScopes()->create([
            'org_id' => 0, 'actor_admin_id' => $request->actorId, 'action' => self::SOURCE,
            'target_type' => 'article', 'target_id' => (string) $id, 'reason' => 'article_service_publication',
            'result' => 'success', 'created_at' => now(),
            'meta_json' => [
                'request_sha256' => $request->requestHash,
                ...$continuity,
                'previous_revision_id' => $row['published_revision_id'],
                'published_revision_id' => $revision->id,
                'fields' => $row['fields'],
                'body_sha256' => hash('sha256', (string) $revision->content_md),
                'source' => $row['source'] ?? null,
                'previous_cover' => $cover === [] ? null : $article->only(array_keys($cover)),
            ],
        ]);

        return ['status' => 'published', 'revision_id' => $revision->id];
    }

    private function committed(ArticlePublicationRequest $request, int $id, int $revisionId, ?string $priorRequestHash = null, ?string $publishedBody = null): bool
    {
        return Article::withoutGlobalScopes()->where('org_id', 0)->whereKey($id)
            ->where('is_public', true)->where('published_revision_id', $revisionId)->exists()
            && AuditLog::withoutGlobalScopes()->where('org_id', 0)->where('actor_admin_id', $request->actorId)
                ->where('action', self::SOURCE)->where('result', 'success')
                ->where('target_type', 'article')->where('target_id', (string) $id)
                ->where('meta_json->published_revision_id', $revisionId)
                ->when($publishedBody !== null, fn ($query) => $query->where('meta_json->body_sha256', $publishedBody))
                ->where('meta_json->request_sha256', $priorRequestHash ?? $request->requestHash)->exists();
    }

    private function coverPayload(?array $cover, bool $apply): array
    {
        if ($cover === null) {
            return [];
        }
        if (! is_int($cover['asset_id'] ?? null) || ! is_string($cover['alt'] ?? null)
            || ! filled($cover['alt']) || mb_strlen($cover['alt']) > 255
            || ! is_string($cover['expected_path'] ?? null)) {
            throw new \DomainException('article_cover_binding_invalid');
        }
        $asset = MediaAsset::withoutGlobalScopes()->where('org_id', 0)->whereKey($cover['asset_id'])
            ->when($apply, fn ($query) => $query->lockForUpdate())->firstOrFail();
        if ($asset->path !== $cover['expected_path']) {
            throw new \DomainException('article_cover_changed');
        }
        if ($asset->status === MediaAsset::STATUS_VERIFIED && $apply) {
            $asset = app(MediaAssetPromotionService::class)->promote($asset);
        } elseif ($asset->status === MediaAsset::STATUS_VERIFIED && ! $apply) {
            $asset->forceFill(['status' => MediaAsset::STATUS_PUBLISHED, 'is_public' => true]);
        }
        $payload = ArticleResource::articleCoverPayload($asset);
        if (! filled($payload['cover_image_url'])) {
            throw new \DomainException('article_cover_not_verified');
        }
        $payload['cover_image_alt'] = $cover['alt'];

        return $payload;
    }
}
