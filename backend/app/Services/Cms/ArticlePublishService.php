<?php

declare(strict_types=1);

namespace App\Services\Cms;

use App\Events\PublicAuthorityChanged;
use App\Filament\Ops\Support\ContentReleaseAudit;
use App\Filament\Ops\Support\ContentReleaseFollowUp;
use App\Models\Article;
use App\Models\ArticleEditorialPackageImport;
use App\Models\ArticleSeoMeta;
use App\Models\ArticleTranslationRevision;
use App\Services\SEO\SeoDiscoverabilityCacheInvalidator;
use App\Support\ArticleSourceTargetSnapshot;
use Closure;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

final class ArticlePublishService
{
    public const AGENT_INVOCABLE = false;

    private const SEO13_ATOMIC_PROMOTION_SOURCE = 'seo13_atomic_existing_article_working_revision_promotion';

    private const ARTICLE15_ATOMIC_PROMOTION_SOURCE = 'article15_exact_package_revision_bound_promotion';

    public function __construct(
        private readonly SeoDiscoverabilityCacheInvalidator $seoDiscoverabilityCacheInvalidator,
        private readonly ArticleBodyHeadingGuard $articleBodyHeadingGuard,
        private readonly ArticleMaterialDecisionService $materialDecisions,
    ) {}

    /** Recognize an exact body-only import; approval and publication remain separate. */
    public function isBodyOnlyUpdate(
        Article $article,
        ?ArticleTranslationRevision $working,
        ?ArticleEditorialPackageImport $import,
        int $publishedRevisionId,
        bool $allowBoundSourceRefresh = false,
    ): bool {
        if ((string) $article->status !== 'published' || ! (bool) $article->is_public
            || ! $working instanceof ArticleTranslationRevision
            || ! $import instanceof ArticleEditorialPackageImport) {
            return false;
        }
        if ((int) $article->working_revision_id !== (int) $working->id
            || (int) $working->id === $publishedRevisionId
            || (int) $working->org_id !== (int) $article->org_id
            || (int) $working->article_id !== (int) $article->id
            || (string) $working->locale !== (string) $article->locale
            || (string) $working->translation_group_id !== (string) $article->translation_group_id
            || trim((string) $working->content_md) === '') {
            return false;
        }
        $bodyHash = static fn (string $body): string => hash('sha256', preg_replace("/\r\n?/", "\n", trim($body)));
        // Use the supplied old revision even during post-promotion acceptance.
        $published = ArticleTranslationRevision::query()->withoutGlobalScopes()
            ->where('org_id', (int) $article->org_id)->where('article_id', (int) $article->id)
            ->find($publishedRevisionId);
        if (! $published instanceof ArticleTranslationRevision
            || $bodyHash((string) $working->content_md) === $bodyHash((string) $published->content_md)) {
            return false;
        }
        $fields = ['title', 'excerpt', 'seo_title', 'seo_description', 'source_article_id', 'source_locale', 'translation_group_id'];
        if (! $allowBoundSourceRefresh || ! $this->hasVerifiedSourceRefresh($article, $working)) {
            $fields = [...$fields, 'source_version_hash', 'translated_from_version_hash'];
        }
        foreach ($fields as $field) {
            if ($working->getRawOriginal($field) !== $published->getRawOriginal($field)) {
                return false;
            }
        }

        return in_array((string) $import->status, [ArticleEditorialPackageImport::STATUS_IMPORTED, ArticleEditorialPackageImport::STATUS_WARNING], true)
            && (string) $import->intended_status === 'working_revision_human_review'
            && data_get($import->exactness_json, 'status') === 'passed'
            && (int) $import->org_id === (int) $article->org_id
            && (string) $import->locale === (string) $article->locale
            && (string) $import->content_track === 'seo_content_package_existing_article_update'
            && (int) data_get($import->exactness_json, 'article_id') === (int) $article->id
            && (string) data_get($import->exactness_json, 'translation_group_id') === (string) $article->translation_group_id
            && (string) data_get($import->exactness_json, 'slug') === (string) $article->slug
            && hash_equals((string) data_get($import->exactness_json, 'body_hash'), $bodyHash((string) $working->content_md))
            && (string) data_get($import->validation_summary_json, 'operation') === 'update_existing_article_working_revision'
            && (int) data_get($import->validation_summary_json, 'article_id') === (int) $article->id
            && (int) data_get($import->validation_summary_json, 'working_revision_id') === (int) $working->id
            && (int) data_get($import->validation_summary_json, 'published_revision_id') === $publishedRevisionId
            && data_get($import->validation_summary_json, 'schema_hreflang_search_hold') === true
            && data_get($import->media_json, 'status') === 'unchanged_hold'
            && data_get($import->graph_json, 'status') === 'unchanged_hold'
            && hash_equals((string) $import->body_hash, $bodyHash((string) $working->content_md));
    }

    private function hasVerifiedSourceRefresh(Article $article, ArticleTranslationRevision $working): bool
    {
        if (! $article->isSourceArticle()) {
            return is_array(data_get($working->authority_metadata_json, 'published_translation_source_v1'))
                && ArticleSourceTargetSnapshot::boundPublishedSourceIsCurrent($article, $working);
        }

        $projected = (clone $article)->forceFill([
            'title' => $working->title, 'excerpt' => $working->excerpt,
            'content_md' => $working->content_md, 'content_html' => null,
        ]);
        $hash = $projected->computeSourceVersionHash();

        return hash_equals($hash, (string) $working->source_version_hash)
            && hash_equals($hash, (string) $working->translated_from_version_hash);
    }

    public function publishArticle(
        int $articleId,
        string $source = 'article_publish_service',
        bool $dispatchFollowUp = true,
        bool $invalidateDiscoverability = true,
        ?ArticlePublicationRequest $direct = null,
    ): Article {
        if ($articleId <= 0) {
            throw new InvalidArgumentException('article_id must be positive.');
        }

        $article = DB::transaction(function () use ($articleId, $direct): Article {
            $article = Article::query()
                ->withoutGlobalScopes()
                ->where('id', $articleId)
                ->lockForUpdate()
                ->first();

            if (! $article instanceof Article) {
                throw new RuntimeException('article not found.');
            }

            if ($direct === null) {
                $this->assertPublishable($article);
                $publishedRevision = $this->resolvePublishableRevision($article);
            } else {
                if ($article->is_public || $article->published_revision_id !== null
                    || ! in_array($article->status, ['draft', 'review_pending'], true)) {
                    throw new InvalidArgumentException('article_first_publication_state_invalid');
                }
                $publishedRevision = ArticleTranslationRevision::withoutGlobalScopes()
                    ->whereKey($article->working_revision_id)->lockForUpdate()->firstOrFail();
                $direct->assertTarget($article, $publishedRevision, true);
                $this->assertPublishableArticleProjection($article);
                $this->articleBodyHeadingGuard->assertNoBodyH1((string) $publishedRevision->content_md);
                $article->forceFill([
                    'title' => $publishedRevision->title,
                    'excerpt' => $publishedRevision->excerpt,
                    'content_md' => $publishedRevision->content_md,
                    'content_html' => null,
                ]);
                if (! $article->isSourceArticle()) {
                    $article->translation_status = Article::TRANSLATION_STATUS_PUBLISHED;
                    $article->translated_from_version_hash = $publishedRevision->translated_from_version_hash;
                }
            }
            if ($article->published_revision_id !== null && $article->published_revision_id !== $publishedRevision->id
                && app(CmsEditorialReviewAttestationService::class)->requiresDelegatedArticleApproval($publishedRevision)) {
                throw new RuntimeException('delegated_existing_review_requires_controlled_promotion');
            }
            if ($article->published_revision_id !== null && $article->published_revision_id !== $publishedRevision->id
                && app(ArticleReviewedCounterpartService::class)->publicationAnchor($article) !== null) {
                throw new RuntimeException('reviewed_counterpart_requires_controlled_promotion');
            }

            $publishedAt = now();
            $article->status = 'published';
            $article->is_public = true;
            $article->published_at = $publishedAt;
            $article->published_revision_id = $publishedRevision->id;
            $article->save();
            if ($direct !== null && $article->isSourceArticle()) {
                $publishedRevision->source_version_hash = $article->source_version_hash;
            }

            $publishedRevision->forceFill([
                'revision_status' => ArticleTranslationRevision::STATUS_PUBLISHED,
                'published_at' => $publishedRevision->published_at ?? $article->published_at,
            ])->save();

            $this->materialDecisions->recordPublished(
                $article,
                $publishedRevision,
                $publishedAt,
            );

            return $article->fresh(['publishedRevision']) ?? $article;
        });

        // Keep the database audit inside a possible outer bilingual transaction.
        // Only its external follow-up and reader side effects wait for commit.
        ContentReleaseAudit::log('article', $article, $source, dispatchFollowUp: false);
        DB::afterCommit(function () use ($article, $source, $dispatchFollowUp, $invalidateDiscoverability): void {
            if ($dispatchFollowUp) {
                ContentReleaseFollowUp::dispatch('article', $article, $source);
            }
            if ($invalidateDiscoverability) {
                $this->seoDiscoverabilityCacheInvalidator->flushArticleDiscoverabilityCaches();
            }
            $this->dispatchUrlTruthChange($article, 'publish');
        });

        return $article;
    }

    public function unpublishArticle(int $articleId): Article
    {
        if ($articleId <= 0) {
            throw new InvalidArgumentException('article_id must be positive.');
        }

        $article = DB::transaction(function () use ($articleId): Article {
            $article = Article::query()
                ->withoutGlobalScopes()
                ->where('id', $articleId)
                ->lockForUpdate()
                ->first();

            if (! $article instanceof Article) {
                throw new RuntimeException('article not found.');
            }

            $unpublishedAt = now();
            $article->status = 'draft';
            $article->is_public = false;
            $article->save();

            $this->materialDecisions->recordUnpublished($article, $unpublishedAt);

            return $article->fresh() ?? $article;
        });

        $this->seoDiscoverabilityCacheInvalidator->flushArticleDiscoverabilityCaches(false);
        $this->dispatchUrlTruthChange($article, 'unpublish');

        return $article;
    }

    public function promoteExistingWorkingRevision(
        int $articleId,
        int $workingRevisionId,
        int $currentPublishedRevisionId,
        string $source = 'existing_article_controlled_promotion',
        bool $dispatchFollowUp = true,
        ?Closure $transactionGuard = null,
        bool $recordReleaseAudit = true,
        bool $invalidateDiscoverabilityCaches = true,
        ?Closure $onCommitted = null,
        bool $preserveOgTitle = false,
        ?ArticlePublicationRequest $direct = null,
    ): Article {
        if ($articleId <= 0) {
            throw new InvalidArgumentException('article_id must be positive.');
        }

        if ($workingRevisionId <= 0) {
            throw new InvalidArgumentException('working_revision_id must be positive.');
        }

        if ($currentPublishedRevisionId <= 0) {
            throw new InvalidArgumentException('current_published_revision_id must be positive.');
        }

        $suppressesDefaultSideEffects = ! $recordReleaseAudit || ! $invalidateDiscoverabilityCaches;
        if ($suppressesDefaultSideEffects
            && ! in_array($source, [self::SEO13_ATOMIC_PROMOTION_SOURCE, self::ARTICLE15_ATOMIC_PROMOTION_SOURCE], true)) {
            throw new InvalidArgumentException('promotion side effects may be held only by the locked SEO 13 atomic lane or Article15 atomic lane.');
        }
        if (! $recordReleaseAudit && $dispatchFollowUp) {
            throw new InvalidArgumentException('follow-up dispatch cannot run when release audit is held.');
        }

        $article = DB::transaction(function () use ($articleId, $workingRevisionId, $currentPublishedRevisionId, $transactionGuard, $preserveOgTitle, $source, $direct): Article {
            $article = Article::query()
                ->withoutGlobalScopes()
                ->where('id', $articleId)
                ->lockForUpdate()
                ->first();

            if (! $article instanceof Article) {
                throw new RuntimeException('article not found.');
            }

            if ((string) $article->status !== 'published' || ! (bool) $article->is_public) {
                throw new InvalidArgumentException('existing article promotion requires an already-published public article.');
            }

            if ((int) ($article->published_revision_id ?? 0) !== $currentPublishedRevisionId) {
                throw new InvalidArgumentException('current published revision lock no longer matches.');
            }

            if ((int) ($article->working_revision_id ?? 0) !== $workingRevisionId) {
                throw new InvalidArgumentException('working revision lock no longer matches.');
            }

            if ($workingRevisionId === $currentPublishedRevisionId) {
                throw new InvalidArgumentException('working revision must be isolated from the current published revision.');
            }

            $previousPublishedRevision = ArticleTranslationRevision::query()
                ->withoutGlobalScopes()
                ->where('id', $currentPublishedRevisionId)
                ->where('article_id', $articleId)
                ->lockForUpdate()
                ->first();
            if (! $previousPublishedRevision instanceof ArticleTranslationRevision) {
                throw new RuntimeException('current published revision not found.');
            }

            $this->assertPublishableArticleProjection($article);

            $workingRevision = ArticleTranslationRevision::query()
                ->withoutGlobalScopes()
                ->where('id', $workingRevisionId)
                ->where('article_id', $articleId)
                ->lockForUpdate()
                ->first();

            if (! $workingRevision instanceof ArticleTranslationRevision) {
                throw new RuntimeException('working revision not found.');
            }

            $direct?->assertTarget($article, $workingRevision, true);
            $attestations = app(CmsEditorialReviewAttestationService::class);
            $delegated = $direct === null && $attestations->requiresDelegatedArticleApproval($workingRevision);
            if ($delegated) {
                if ($source !== 'controlled_existing_article_working_revision_promotion' || $transactionGuard === null) {
                    throw new RuntimeException('delegated_existing_review_requires_controlled_promotion');
                }
                if (! $attestations->hasCurrentDelegatedApproval($article, $workingRevision)) {
                    throw new RuntimeException('delegated_existing_review_evidence_missing');
                }
                app(DelegatedBlogReview::class)->assertCurrentExistingApproval($article, $workingRevision, lock: true);
                if (! $article->isSourceArticle()
                    && (! ArticleSourceTargetSnapshot::boundPublishedSourceIsCurrent($article, $workingRevision, lock: true)
                        || ! app(ArticleTranslationWorkflowService::class)->preflight($article)['ok'])) {
                    throw new RuntimeException('delegated_existing_review_source_ineligible');
                }
            }

            if ($direct === null && (string) $workingRevision->revision_status !== ArticleTranslationRevision::STATUS_APPROVED) {
                throw new InvalidArgumentException('working revision must be approved before promotion.');
            }

            if ($direct === null && ! $workingRevision->isPublishableForArticle($article)) {
                throw new InvalidArgumentException('working revision is not publishable for this article.');
            }

            if ((int) $workingRevision->article_id !== (int) $article->id
                || (int) $workingRevision->org_id !== (int) $article->org_id
                || (string) $workingRevision->locale !== (string) $article->locale) {
                throw new InvalidArgumentException('working revision does not match article identity.');
            }

            if ((string) $workingRevision->translation_group_id !== (string) $article->translation_group_id) {
                throw new InvalidArgumentException('working revision translation group does not match article.');
            }

            if (trim((string) $workingRevision->title) === '') {
                throw new InvalidArgumentException('revision title must exist before promotion.');
            }

            if (trim((string) $workingRevision->content_md) === '') {
                throw new InvalidArgumentException('revision content_md must exist before promotion.');
            }

            $resolver = app(ArticleReviewedCounterpartService::class);
            $bindingAnchor = $resolver->publicationAnchor($article);
            $counterpartProjection = $bindingAnchor === null ? null : $resolver->lockForRevisionPublication($bindingAnchor);
            if ($counterpartProjection !== null && ! array_key_exists($article->id, $counterpartProjection)) {
                throw new RuntimeException('reviewed_counterpart_not_current');
            }

            if ($transactionGuard instanceof Closure) {
                $transactionGuard($article, $workingRevision);
            }

            $this->assertIndependentCandidateTags($article, $workingRevision, true);
            $this->articleBodyHeadingGuard->assertNoBodyH1((string) $workingRevision->content_md);

            if ($counterpartProjection !== null) {
                foreach (['title', 'excerpt', 'seo_title', 'seo_description'] as $attribute) {
                    if (($workingRevision->getAttributes()[$attribute] ?? null) !== $previousPublishedRevision->getRawOriginal($attribute)) {
                        throw new RuntimeException('reviewed_counterpart_requires_body_only');
                    }
                }
            }

            $retainedSchemaTypes = [];
            if ($counterpartProjection === null && $delegated && ! $article->isSourceArticle()
                && str_starts_with((string) $article->slug, 'big-five-')
                && is_array(data_get($workingRevision->authority_metadata_json, 'published_translation_source_v1'))) {
                $priorSchema = app(ArticleSeoService::class)->generateJsonLd($article, $previousPublishedRevision);
                $retainedSchemaTypes = array_intersect(
                    ['Article', 'BreadcrumbList'],
                    array_column($priorSchema['@graph'] ?? ($priorSchema ? [$priorSchema] : []), '@type'),
                );
            }

            $publishedAt = now();

            $article->forceFill([
                'title' => (string) $workingRevision->title,
                'excerpt' => $workingRevision->excerpt,
                'content_md' => (string) $workingRevision->content_md,
                'content_html' => null,
                'status' => 'published',
                'is_public' => true,
                'published_at' => $article->published_at ?? $publishedAt,
                'published_revision_id' => $workingRevisionId,
            ])->save();

            if ($direct !== null && $article->isSourceArticle()) {
                $workingRevision->source_version_hash = $article->source_version_hash;
            }
            $reviewedTranslation = $counterpartProjection !== null && $direct === null
                && $article->slug === 'big-five-emotional-stability-stress-recovery-communication'
                && $article->locale === 'zh-TW' && $article->source_locale === 'zh-CN';
            if ($reviewedTranslation && (! is_array(data_get($workingRevision->authority_metadata_json, 'published_translation_source_v1'))
                || ! ArticleSourceTargetSnapshot::boundPublishedSourceIsCurrent($article, $workingRevision, lock: true))) {
                throw new RuntimeException('published_translation_source_drift');
            }
            if (($direct !== null || $reviewedTranslation) && ! $article->isSourceArticle()) {
                $article->forceFill([
                    'translation_status' => Article::TRANSLATION_STATUS_PUBLISHED,
                    'translated_from_version_hash' => $workingRevision->translated_from_version_hash,
                ])->saveQuietly();
            }

            $workingRevision->forceFill([
                'revision_status' => ArticleTranslationRevision::STATUS_PUBLISHED,
                'published_at' => $publishedAt,
            ])->save();

            $previousPublishedRevision->forceFill([
                'revision_status' => ArticleTranslationRevision::STATUS_STALE,
            ])->saveQuietly();

            $seoUpdates = [];
            if (filled($workingRevision->seo_title)
                && $workingRevision->getRawOriginal('seo_title') !== $previousPublishedRevision->getRawOriginal('seo_title')) {
                $seoUpdates['seo_title'] = (string) $workingRevision->seo_title;
                if (! $preserveOgTitle) {
                    $seoUpdates['og_title'] = (string) $workingRevision->seo_title;
                }
            }
            if (filled($workingRevision->seo_description)
                && $workingRevision->getRawOriginal('seo_description') !== $previousPublishedRevision->getRawOriginal('seo_description')) {
                $seoUpdates['seo_description'] = (string) $workingRevision->seo_description;
                $seoUpdates['og_description'] = (string) $workingRevision->seo_description;
            }

            if ($seoUpdates !== []) {
                ArticleSeoMeta::query()
                    ->withoutGlobalScopes()
                    ->where('article_id', $articleId)
                    ->where('org_id', $article->org_id)
                    ->where('locale', $article->locale)
                    ->update($seoUpdates);
            }

            $this->assertIndependentCandidateTags($article, $workingRevision, true);

            $this->materialDecisions->recordPublished(
                $article,
                $workingRevision,
                $publishedAt,
            );

            if ($counterpartProjection !== null) {
                $article = $article->fresh(['publishedRevision', 'seoMeta']);
                app(ArticlePublishedProvenanceBinder::class)->inheritForPromotion($article, $previousPublishedRevision);
                // Bind only after the last revision write. Provenance is part of the fingerprint.
                $resolver->rebindAfterRevisionPublication($bindingAnchor, $counterpartProjection);
            }

            if ($retainedSchemaTypes !== []) {
                $current = $article->fresh(['publishedRevision', 'seoMeta']);
                $schema = app(ArticleSeoService::class)->generateJsonLd($current, $current->publishedRevision);
                if (array_diff($retainedSchemaTypes, array_column($schema['@graph'] ?? ($schema ? [$schema] : []), '@type')) !== []) {
                    throw new RuntimeException('published_provenance_schema_readback_failed');
                }
            }

            return $article->fresh(['publishedRevision', 'workingRevision', 'seoMeta']) ?? $article;
        });

        // Record the commit before any audit/cache/event side effect can fail.
        // An enclosing controlled cohort still owns the real commit boundary.
        if ($onCommitted !== null) {
            DB::afterCommit(fn () => $onCommitted($article));
        }

        if ($recordReleaseAudit) {
            ContentReleaseAudit::log('article', $article, $source, $dispatchFollowUp);
        }

        if ($invalidateDiscoverabilityCaches) {
            // Promotion may be enclosed by a controlled cohort transaction.
            // A later guard or audit failure must preserve the public cache.
            DB::afterCommit(fn () => $this->seoDiscoverabilityCacheInvalidator->flushArticleDiscoverabilityCaches());
        }
        // The locked Article15 lane's prepared SEO meta already notifies after
        // commit; ordinary and SEO13 promotions retain their existing dispatch.
        if ($source !== self::ARTICLE15_ATOMIC_PROMOTION_SOURCE || $recordReleaseAudit || $invalidateDiscoverabilityCaches) {
            $this->dispatchUrlTruthChange($article, 'authority_revision');
        }

        return $article;
    }

    public function assertIndependentCandidateTags(Article $article, ArticleTranslationRevision $revision, bool $lock = false): void
    {
        $metadata = $revision->authority_metadata_json ?? [];
        if (($metadata['draft_origin'] ?? null) !== 'published_english_editorial_adaptation') {
            return;
        }
        $expected = $metadata['target_tags_sha256'] ?? null;
        if (! is_string($expected) || ! preg_match('/^[a-f0-9]{64}$/', $expected)
            || ! hash_equals($expected, ArticleSourceTargetSnapshot::tagsHash($article, $lock))) {
            throw new RuntimeException('independent_candidate_tags_drift');
        }
    }

    /**
     * @param  list<array{
     *   article_id:int,
     *   working_revision_id:int,
     *   current_published_revision_id:int
     * }>  $targets
     * @return array<string,mixed>
     */
    public function promoteExistingWorkingRevisionsAtomically(
        array $targets,
        Closure $validateLockedBatch,
        Closure $transactionGuard,
        Closure $validateReadback,
    ): array {
        if (count($targets) !== 13) {
            throw new InvalidArgumentException('SEO 13 atomic promotion requires exactly 13 targets.');
        }

        $articleIds = [];
        $revisionIds = [];
        foreach ($targets as $target) {
            $articleId = (int) ($target['article_id'] ?? 0);
            $workingRevisionId = (int) ($target['working_revision_id'] ?? 0);
            $publishedRevisionId = (int) ($target['current_published_revision_id'] ?? 0);
            if ($articleId <= 0 || $workingRevisionId <= 0 || $publishedRevisionId <= 0) {
                throw new InvalidArgumentException('SEO 13 atomic promotion target identities must be positive.');
            }
            if ($workingRevisionId === $publishedRevisionId) {
                throw new InvalidArgumentException('SEO 13 atomic promotion revisions must be isolated.');
            }

            $articleIds[] = $articleId;
            $revisionIds[] = $workingRevisionId;
            $revisionIds[] = $publishedRevisionId;
        }

        if (count(array_unique($articleIds)) !== 13 || count(array_unique($revisionIds)) !== 26) {
            throw new InvalidArgumentException('SEO 13 atomic promotion target identities must be unique.');
        }

        sort($articleIds, SORT_NUMERIC);
        sort($revisionIds, SORT_NUMERIC);

        return DB::transaction(function () use (
            $targets,
            $articleIds,
            $revisionIds,
            $validateLockedBatch,
            $transactionGuard,
            $validateReadback,
        ): array {
            $lockedArticleCount = Article::query()
                ->withoutGlobalScopes()
                ->whereIn('id', $articleIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->count();
            $lockedRevisionCount = ArticleTranslationRevision::query()
                ->withoutGlobalScopes()
                ->whereIn('id', $revisionIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->count();
            $lockedSeoCount = ArticleSeoMeta::query()
                ->withoutGlobalScopes()
                ->whereIn('article_id', $articleIds)
                ->orderBy('article_id')
                ->lockForUpdate()
                ->get()
                ->count();
            ArticleEditorialPackageImport::query()
                ->withoutGlobalScopes()
                ->whereIn('article_id', $articleIds)
                ->orderBy('article_id')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($lockedArticleCount !== 13 || $lockedRevisionCount !== 26 || $lockedSeoCount !== 13) {
                throw new RuntimeException('SEO 13 atomic promotion locked identity set is incomplete.');
            }

            $lockedState = $validateLockedBatch();
            if (! is_array($lockedState)) {
                throw new RuntimeException('SEO 13 atomic promotion locked validation returned invalid state.');
            }

            foreach ($targets as $target) {
                $this->promoteExistingWorkingRevision(
                    (int) $target['article_id'],
                    (int) $target['working_revision_id'],
                    (int) $target['current_published_revision_id'],
                    self::SEO13_ATOMIC_PROMOTION_SOURCE,
                    dispatchFollowUp: false,
                    transactionGuard: $transactionGuard,
                    recordReleaseAudit: false,
                    invalidateDiscoverabilityCaches: false,
                );
            }

            $readback = $validateReadback($lockedState);
            if (! is_array($readback)) {
                throw new RuntimeException('SEO 13 atomic promotion readback returned invalid state.');
            }

            return $readback;
        }, 1);
    }

    /**
     * @param  list<array{article_id:int,working_revision_id:int,current_published_revision_id:int}>  $targets
     * @return array<string,mixed>
     */
    public function promoteArticle15WorkingRevisionsAtomically(
        array $targets,
        Closure $validateLockedBatch,
        Closure $prepareTarget,
        Closure $validateReadback,
    ): array {
        if (count($targets) !== 5) {
            throw new InvalidArgumentException('Article15 atomic promotion requires exactly one five-target batch.');
        }

        $articleIds = array_map(static fn (array $target): int => (int) ($target['article_id'] ?? 0), $targets);
        $bodyWriteTargets = array_values(array_filter(
            $targets,
            static fn (array $target): bool => ($target['body_write'] ?? true) === true
        ));
        $workingRevisionIds = array_map(static fn (array $target): int => (int) ($target['working_revision_id'] ?? 0), $bodyWriteTargets);
        $publishedRevisionIds = array_map(static fn (array $target): int => (int) ($target['current_published_revision_id'] ?? 0), $targets);
        if (in_array(0, $articleIds, true) || in_array(0, $workingRevisionIds, true) || in_array(0, $publishedRevisionIds, true)
            || count(array_unique($articleIds)) !== 5
            || count(array_unique($workingRevisionIds)) !== count($workingRevisionIds)
            || count(array_unique($publishedRevisionIds)) !== 5
            || array_intersect($workingRevisionIds, $publishedRevisionIds) !== []) {
            throw new InvalidArgumentException('Article15 atomic promotion identities must be positive, isolated, and unique.');
        }

        $readback = DB::transaction(function () use (
            $targets,
            $articleIds,
            $workingRevisionIds,
            $publishedRevisionIds,
            $validateLockedBatch,
            $prepareTarget,
            $validateReadback,
        ): array {
            $articleCount = Article::query()->withoutGlobalScopes()->whereIn('id', $articleIds)
                ->orderBy('id')->lockForUpdate()->get()->count();
            $revisionCount = ArticleTranslationRevision::query()->withoutGlobalScopes()
                ->whereIn('id', [...$workingRevisionIds, ...$publishedRevisionIds])
                ->orderBy('id')->lockForUpdate()->get()->count();
            $seoCount = ArticleSeoMeta::query()->withoutGlobalScopes()->whereIn('article_id', $articleIds)
                ->orderBy('article_id')->lockForUpdate()->get()->count();
            ArticleEditorialPackageImport::query()->withoutGlobalScopes()->whereIn('article_id', $articleIds)
                ->orderBy('article_id')->orderBy('id')->lockForUpdate()->get();
            if ($articleCount !== 5 || $revisionCount !== 5 + count($workingRevisionIds) || $seoCount !== 5) {
                throw new RuntimeException('Article15 atomic promotion locked identity set is incomplete.');
            }

            $lockedState = $validateLockedBatch();
            if (! is_array($lockedState)) {
                throw new RuntimeException('Article15 atomic promotion locked validation returned invalid state.');
            }

            foreach ($targets as $target) {
                if (($target['body_write'] ?? true) !== true) {
                    $article = Article::query()->withoutGlobalScopes()->findOrFail((int) $target['article_id']);
                    $published = ArticleTranslationRevision::query()->withoutGlobalScopes()
                        ->findOrFail((int) $target['current_published_revision_id']);
                    $prepareTarget($article, $published);
                    $this->materialDecisions->recordPublished(
                        $article,
                        $published,
                        now(),
                    );

                    continue;
                }
                ArticleTranslationRevision::query()->withoutGlobalScopes()
                    ->whereKey((int) $target['working_revision_id'])
                    ->update(['revision_status' => ArticleTranslationRevision::STATUS_APPROVED]);
                $this->promoteExistingWorkingRevision(
                    (int) $target['article_id'],
                    (int) $target['working_revision_id'],
                    (int) $target['current_published_revision_id'],
                    self::ARTICLE15_ATOMIC_PROMOTION_SOURCE,
                    dispatchFollowUp: false,
                    transactionGuard: $prepareTarget,
                    recordReleaseAudit: false,
                    invalidateDiscoverabilityCaches: false,
                );
            }

            $result = $validateReadback($lockedState);
            if (! is_array($result)) {
                throw new RuntimeException('Article15 atomic promotion readback returned invalid state.');
            }

            return $result;
        }, 1);

        foreach ($targets as $target) {
            $article = Article::query()->withoutGlobalScopes()->findOrFail((int) $target['article_id']);
            ContentReleaseAudit::log('article', $article, self::ARTICLE15_ATOMIC_PROMOTION_SOURCE, false);
        }
        // Each prepared SEO meta emits its authority notification after commit;
        // Targets must not publish a second notification here.
        $this->seoDiscoverabilityCacheInvalidator->flushArticleDiscoverabilityCaches();

        return $readback;
    }

    private function assertPublishable(Article $article): void
    {
        $this->assertPublishableArticleProjection($article);
        $this->articleBodyHeadingGuard->assertNoBodyH1(
            (string) $article->content_md,
            (string) ($article->content_html ?? '')
        );
    }

    private function dispatchUrlTruthChange(Article $article, string $change): void
    {
        event(new PublicAuthorityChanged(
            pageEntityType: 'article',
            entityIdentity: (string) $article->id,
            locale: (string) $article->locale,
            revision: hash('sha256', json_encode([
                'article',
                (string) $article->id,
                (string) $article->locale,
                (string) $article->status,
                (bool) $article->is_public,
                (int) ($article->published_revision_id ?? 0),
                $article->updated_at?->toIso8601String(),
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)),
            change: $change,
        ));
    }

    private function assertPublishableArticleProjection(Article $article): void
    {
        if (in_array((string) $article->lifecycle_state, [
            Article::LIFECYCLE_ARCHIVED,
            Article::LIFECYCLE_SOFT_DELETED,
        ], true)) {
            throw new InvalidArgumentException('archived or soft-deleted articles cannot be published.');
        }

        if (method_exists($article, 'trashed') && $article->trashed()) {
            throw new InvalidArgumentException('soft-deleted articles cannot be published.');
        }

        if (trim((string) $article->slug) === '') {
            throw new InvalidArgumentException('slug must exist before publish.');
        }

        if (trim((string) $article->title) === '') {
            throw new InvalidArgumentException('title must exist before publish.');
        }

        if (trim((string) $article->content_md) === '') {
            throw new InvalidArgumentException('content_md must exist before publish.');
        }
    }

    private function resolvePublishableRevision(Article $article): ArticleTranslationRevision
    {
        $article->loadMissing('workingRevision');

        $revision = $article->workingRevision instanceof ArticleTranslationRevision
            ? $article->workingRevision
            : app(ArticleTranslationRevisionWorkspace::class)->resolveWorkingRevision($article);

        if (
            $revision->revision_status === ArticleTranslationRevision::STATUS_STALE
            || $revision->revision_status === ArticleTranslationRevision::STATUS_ARCHIVED
            || ! $revision->isPublishableForArticle($article)
        ) {
            throw new InvalidArgumentException('working revision is not publishable.');
        }

        if (trim((string) $revision->title) === '') {
            throw new InvalidArgumentException('revision title must exist before publish.');
        }

        if (trim((string) $revision->content_md) === '') {
            throw new InvalidArgumentException('revision content_md must exist before publish.');
        }

        $this->articleBodyHeadingGuard->assertNoBodyH1((string) $revision->content_md);

        return $revision;
    }
}
