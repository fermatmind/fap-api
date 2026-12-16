<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Filament\Ops\Support\ContentReleaseFollowUp;
use App\Models\Article;
use App\Models\ArticleEditorialPackageImport;
use App\Models\ArticleSeoMeta;
use App\Models\ArticleTranslationRevision;
use App\Services\Audit\AuditLogger;
use App\Services\Cms\ArticleEditorialCompletenessGate;
use App\Services\Cms\ArticlePublicationRequest;
use App\Services\Cms\ArticlePublishService;
use App\Services\Cms\CmsEditorialReviewAttestationService;
use App\Services\Cms\DirectArticlePublication;
use App\Services\Cms\EditorialPackage\EditorialPackageDraftImporter;
use App\Services\Cms\ReviewedTranslationPublication;
use App\Support\ArticleSourceTargetSnapshot;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * @review-surface article
 */
final class ArticlePublishControlled extends Command
{
    protected $signature = 'articles:publish-controlled
        {--publication-request= : Exact service-authenticated Article publication request file}
        {--publication-signature= : Detached request authentication signature file}
        {--article=* : Article id to publish}
        {--expected-article-state-sha256= : Optional single-article editor snapshot, rechecked under the native transaction lock}
        {--revalidate-after-commit : Require strict cache closeout for one native article publication}
        {--translation-locks= : Exact reviewed translation publication package}
        {--translation-sha256= : Exact translation package digest}
        {--preview-approved : Authenticated preview passed for the locked translation revision}
        {--confirm= : Exact user confirmation phrase}
        {--ack-claim-warning=* : Article id whose boundary-context claim warnings are acknowledged}
        {--make-indexable : Mark the article and SEO meta indexable during publish}
        {--dry-run : Run preflight without publishing}
        {--json : Emit a JSON summary}';

    protected $description = 'Publish reviewed article drafts only behind an explicit controlled Codex-assisted publish confirmation.';

    public function __construct(
        private readonly ArticleEditorialCompletenessGate $editorialCompletenessGate,
    ) {
        parent::__construct();
    }

    public function handle(ArticlePublishService $publisher, AuditLogger $auditLogger): int
    {
        if ($this->option('publication-request') !== null || $this->option('publication-signature') !== null) {
            return $this->publishDirect();
        }

        if ($this->option('translation-locks') !== null && ($this->option('revalidate-after-commit') || $this->option('expected-article-state-sha256') !== null)) {
            $this->line(json_encode(['ok' => false, 'errors' => ['single_article_mode_required']], JSON_THROW_ON_ERROR));

            return self::FAILURE;
        }
        if ($this->option('translation-locks') !== null) {
            try {
                $file = (string) $this->option('translation-locks');
                if (! is_file($file) || filesize($file) > 32768) {
                    throw new RuntimeException('translation_package_unavailable');
                }
                $bytes = file_get_contents($file);
                if (! hash_equals(hash('sha256', $bytes), (string) $this->option('translation-sha256'))) {
                    throw new RuntimeException('translation_package_digest_mismatch');
                }
                $package = json_decode($bytes, true, 16, JSON_THROW_ON_ERROR);
                if ($this->articleIds() !== [(int) ($package['target_id'] ?? 0)]) {
                    throw new RuntimeException('translation_article_lock_mismatch');
                }
                $summary = app(ReviewedTranslationPublication::class)->run(
                    $package, ! (bool) $this->option('dry-run'), (bool) $this->option('preview-approved'),
                    (string) $this->option('confirm'), (bool) $this->option('make-indexable'),
                );
                if ($summary['published_article_ids'] !== []) {
                    $summary['sitemap'] = WarmSitemapSourceCacheCommand::refreshAfterPublication() ? 'success' : 'pending';
                    if ($summary['sitemap'] === 'pending') {
                        $summary['ok'] = false;
                        $summary['errors'][] = $this->issue('sitemap', 'committed_sitemap_refresh_failed', 'Publication committed. Retry only the sitemap refresh.');
                    }
                }
            } catch (\Throwable $exception) {
                $summary = ['ok' => false, 'dry_run' => (bool) $this->option('dry-run'), 'published_article_ids' => [],
                    'errors' => [$this->issue('translation', 'translation_publication_rejected', $exception instanceof RuntimeException
                        ? $exception->getMessage() : 'native_translation_publication_failed')]];
            }
            $this->line(json_encode($summary, JSON_THROW_ON_ERROR));

            return $summary['ok'] ? self::SUCCESS : self::FAILURE;
        }
        if ($this->option('translation-sha256') !== null || $this->option('preview-approved')) {
            $this->line(json_encode(['ok' => false, 'errors' => ['translation_package_required']], JSON_THROW_ON_ERROR));

            return self::FAILURE;
        }

        $articleIds = $this->articleIds();
        $acknowledgedWarnings = $this->acknowledgedWarningIds();
        $dryRun = (bool) $this->option('dry-run');
        $makeIndexable = (bool) $this->option('make-indexable');
        $strictCloseout = (bool) $this->option('revalidate-after-commit');
        $expectedConfirmation = $this->expectedConfirmation($articleIds);
        $confirmation = trim((string) $this->option('confirm'));

        $plans = [];
        $errors = [];

        if ($articleIds === []) {
            $errors[] = $this->issue('article', 'missing_article', 'At least one --article id is required.');
        }

        if ($this->option('expected-article-state-sha256') !== null && count($articleIds) !== 1) {
            $errors[] = $this->issue('state', 'single_article_state_required', 'An editor snapshot must bind exactly one article.');
        }
        if ($strictCloseout && (count($articleIds) !== 1 || ! ContentReleaseFollowUp::articleCacheConfigured())) {
            $errors[] = $this->issue('revalidation', 'single_article_cache_configuration_required', 'Strict closeout requires one article and the existing configured cache transport.');
        }

        if (! $dryRun && ! hash_equals($expectedConfirmation, $confirmation)) {
            $errors[] = $this->issue(
                'confirm',
                'confirmation_mismatch',
                'Exact confirmation phrase is required before controlled publish.',
                ['expected_confirmation' => $expectedConfirmation]
            );
        }

        foreach ($articleIds as $articleId) {
            $plan = $this->preflightArticle($articleId, $acknowledgedWarnings, $makeIndexable);
            $plans[] = $plan;

            foreach ($plan['errors'] as $error) {
                $errors[] = $error;
            }
        }

        $summary = [
            'ok' => $errors === [],
            'dry_run' => $dryRun,
            'expected_confirmation' => $expectedConfirmation,
            'make_indexable' => $makeIndexable,
            'article_ids' => $articleIds,
            'articles' => $plans,
            'errors' => $errors,
            'published_article_ids' => [],
            'publication' => 'not_committed',
            'cache_closeout' => $strictCloseout ? 'pending' : 'legacy',
        ];

        if ($errors === [] && ! $dryRun) {
            $publishedIds = [];
            foreach ($plans as $plan) {
                $currentTargetCommitted = false;
                try {
                    $publishedIds[] = $this->publishPlannedArticle($plan, $publisher, $auditLogger, $expectedConfirmation, $makeIndexable, $this->option('expected-article-state-sha256'), $strictCloseout,
                        function (int $id) use (&$summary, &$publishedIds, &$currentTargetCommitted): void {
                            $currentTargetCommitted = true;
                            $summary['publication'] = 'committed';
                            $publishedIds[] = $id;
                        });
                    // An enclosing publication transaction owns its own closeout.
                    $summary['sitemap'] = 'deferred';
                    DB::afterCommit(function () use (&$summary, &$errors): void {
                        $summary['sitemap'] = WarmSitemapSourceCacheCommand::refreshAfterPublication() ? 'success' : 'pending';
                        if ($summary['sitemap'] === 'pending') {
                            $errors[] = $this->issue('sitemap', 'committed_sitemap_refresh_failed', 'Publication committed. Retry only the sitemap refresh.');
                        }
                    });
                    if ($strictCloseout) {
                        ContentReleaseFollowUp::dispatchArticlePathsStrict(Article::withoutGlobalScopes()->with(['publishedRevision', 'seoMeta'])->findOrFail((int) $plan['article_id']), 'controlled_codex_publish');
                        $summary['cache_closeout'] = 'success';
                    }
                    if ($summary['sitemap'] === 'pending') {
                        break;
                    }
                } catch (\Throwable $exception) {
                    if (! $strictCloseout && ! $exception instanceof RuntimeException) {
                        throw $exception;
                    }
                    $committed = $currentTargetCommitted;
                    if ($strictCloseout && $committed) {
                        $summary['cache_closeout'] = 'failed';
                    }
                    $errors[] = $this->issue(
                        'publish',
                        $committed ? 'committed_publication_closeout_failed' : 'publish_preflight_failed',
                        $committed ? 'Publication committed; native closeout failed. Do not repeat publication.' : $exception->getMessage(),
                        ['article_id' => (int) ($plan['article_id'] ?? 0)]
                    );
                    break;
                }
            }

            $summary['published_article_ids'] = array_values(array_unique($publishedIds));
            $summary['errors'] = $errors;
            $summary['ok'] = $errors === [];
        }

        $this->emitSummary($summary);

        return $summary['ok'] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @return list<int>
     */
    private function publishDirect(): int
    {
        try {
            foreach (['article', 'confirm', 'preview-approved', 'ack-claim-warning', 'make-indexable',
                'translation-locks', 'translation-sha256', 'expected-article-state-sha256', 'revalidate-after-commit'] as $option) {
                if ($this->option($option)) {
                    throw new \DomainException('article_publication_options_conflict');
                }
            }
            $requestFile = (string) $this->option('publication-request');
            $signatureFile = (string) $this->option('publication-signature');
            if (! is_file($requestFile) || ! is_file($signatureFile) || filesize($requestFile) > 65536
                || filesize($signatureFile) > 256) {
                throw new \DomainException('article_publication_request_unavailable');
            }
            $request = ArticlePublicationRequest::authenticate(file_get_contents($requestFile), file_get_contents($signatureFile));
            $result = app(DirectArticlePublication::class)->run($request, ! (bool) $this->option('dry-run'));
        } catch (\DomainException $exception) {
            $result = ['ok' => false, 'reason' => $exception->getMessage()];
        } catch (\Throwable $exception) {
            report($exception);
            $result = ['ok' => false, 'reason' => 'article_publication_request_failed'];
        }
        $this->line(json_encode($result, JSON_THROW_ON_ERROR));

        return $result['ok'] ? self::SUCCESS : self::FAILURE;
    }

    private function articleIds(): array
    {
        $ids = [];
        foreach ((array) $this->option('article') as $value) {
            if (! is_numeric($value)) {
                continue;
            }

            $id = (int) $value;
            if ($id > 0) {
                $ids[] = $id;
            }
        }

        sort($ids);

        return array_values(array_unique($ids));
    }

    /**
     * @return list<int>
     */
    private function acknowledgedWarningIds(): array
    {
        $ids = [];
        foreach ((array) $this->option('ack-claim-warning') as $value) {
            if (! is_numeric($value)) {
                continue;
            }

            $id = (int) $value;
            if ($id > 0) {
                $ids[] = $id;
            }
        }

        sort($ids);

        return array_values(array_unique($ids));
    }

    /**
     * @param  list<int>  $articleIds
     */
    private function expectedConfirmation(array $articleIds): string
    {
        $idList = implode(',', $articleIds);
        $label = count($articleIds) === 1 ? 'article id' : 'article ids';

        return "I explicitly approve Codex to publish {$label} {$idList} after preflight passes.";
    }

    /**
     * @param  list<int>  $acknowledgedWarnings
     * @return array<string,mixed>
     */
    private function preflightArticle(int $articleId, array $acknowledgedWarnings, bool $makeIndexable, bool $lockForUpdate = false): array
    {
        $article = Article::query()
            ->withoutGlobalScopes()
            ->with(['workingRevision', 'seoMeta'])
            ->when($lockForUpdate, static fn ($query) => $query->lockForUpdate())
            ->find($articleId);

        if (! $article instanceof Article) {
            return [
                'article_id' => $articleId,
                'ok' => false,
                'errors' => [$this->issue('article', 'article_not_found', 'Article not found.', ['article_id' => $articleId])],
            ];
        }

        // Article authority is independent of the operator's active tenant.
        // Keep every taxonomy row and pivot bound to the selected article org.
        $article->load([
            'category' => fn ($query) => $query->withoutGlobalScopes()->where('article_categories.org_id', (int) $article->org_id),
            'tags' => fn ($query) => $query->withoutGlobalScopes()
                ->where('article_tags.org_id', (int) $article->org_id)
                ->where('article_tag_map.org_id', (int) $article->org_id),
        ]);

        if ($lockForUpdate && $article->working_revision_id !== null) {
            $revision = ArticleTranslationRevision::query()
                ->withoutGlobalScopes()
                ->whereKey((int) $article->working_revision_id)
                ->lockForUpdate()
                ->first();

            $article->setRelation('workingRevision', $revision);
        }

        $import = ArticleEditorialPackageImport::query()
            ->withoutGlobalScopes()
            ->where('article_id', $articleId)
            ->latest('id')
            ->when($lockForUpdate, static fn ($query) => $query->lockForUpdate())
            ->first();

        $seoMeta = $article->seoMeta instanceof ArticleSeoMeta ? $article->seoMeta : null;
        $revision = $article->workingRevision instanceof ArticleTranslationRevision ? $article->workingRevision : null;
        $editorialPackage = is_array($seoMeta?->schema_json)
            ? (array) data_get($seoMeta->schema_json, 'editorial_package_v1', [])
            : [];
        $bodyHash = $revision instanceof ArticleTranslationRevision
            ? app(EditorialPackageDraftImporter::class)->normalizedBodyHash((string) $revision->content_md)
            : '';
        $claimStatus = (string) data_get($import?->claim_result_json, 'status', '');
        $claimMatches = is_array(data_get($import?->claim_result_json, 'matches'))
            ? (array) data_get($import?->claim_result_json, 'matches')
            : [];
        $sensitivityLevel = (string) data_get($editorialPackage, 'sensitivity_level', '');

        $errors = [];

        if ((string) $article->status === 'published' || $article->published_revision_id !== null) {
            $errors[] = $this->issue('article', 'already_published', 'Article is already published.');
        }

        if ((string) $article->lifecycle_state !== '' && in_array((string) $article->lifecycle_state, [
            Article::LIFECYCLE_ARCHIVED,
            Article::LIFECYCLE_SOFT_DELETED,
        ], true)) {
            $errors[] = $this->issue('article.lifecycle_state', 'article_lifecycle_not_publishable', 'Archived or soft-deleted articles cannot be controlled-published.');
        }

        if (method_exists($article, 'trashed') && $article->trashed()) {
            $errors[] = $this->issue('article.deleted_at', 'article_soft_deleted', 'Soft-deleted articles cannot be controlled-published.');
        }

        if (! in_array((string) $article->status, ['draft', 'review_pending'], true)) {
            $errors[] = $this->issue('article.status', 'invalid_status', 'Controlled publish only accepts draft or review_pending articles.');
        }

        if ((bool) $article->is_public) {
            $errors[] = $this->issue('article.is_public', 'already_public', 'Article is already public before controlled publish.');
        }

        if (! $revision instanceof ArticleTranslationRevision) {
            $errors[] = $this->issue('working_revision', 'missing_working_revision', 'Article must have a working revision.');
        } elseif (in_array((string) $revision->revision_status, [
            ArticleTranslationRevision::STATUS_STALE,
            ArticleTranslationRevision::STATUS_ARCHIVED,
            ArticleTranslationRevision::STATUS_PUBLISHED,
        ], true)) {
            $errors[] = $this->issue('working_revision.revision_status', 'invalid_revision_status', 'Working revision status is not publishable.');
        } elseif ((string) $revision->revision_status !== ArticleTranslationRevision::STATUS_APPROVED) {
            $errors[] = $this->issue('working_revision.revision_status', 'revision_not_editorially_approved', 'Working revision must be editorially approved before controlled publish.');
        }

        if ($revision instanceof ArticleTranslationRevision && (string) $revision->revision_status === ArticleTranslationRevision::STATUS_APPROVED) {
            $reviewEvidence = app(CmsEditorialReviewAttestationService::class);
            if ($reviewEvidence->requiresDelegatedArticleApproval($revision)
                && ! $reviewEvidence->hasFormalArticleApproval($article, $revision)) {
                $errors[] = $this->issue('working_revision.review', 'delegated_review_evidence_stale', 'Delegated review must still match the exact article and working revision.');
            }

            if ((int) ($revision->reviewed_by ?? 0) <= 0 || $revision->reviewed_at === null) {
                $errors[] = $this->issue('working_revision.review', 'revision_review_missing', 'Approved working revision must include review actor and timestamp.');
            }

            if ($revision->approved_at === null) {
                $errors[] = $this->issue('working_revision.approved_at', 'revision_approval_missing', 'Approved working revision must include approval timestamp.');
            }
        }

        if (! $import instanceof ArticleEditorialPackageImport) {
            $errors[] = $this->issue('import', 'missing_import_gate', 'Controlled publish requires an editorial package import gate record.');
        } elseif (! in_array((string) $import->status, [
            ArticleEditorialPackageImport::STATUS_IMPORTED,
            ArticleEditorialPackageImport::STATUS_WARNING,
        ], true)) {
            $errors[] = $this->issue('import.status', 'invalid_import_status', 'Import gate status must be imported or warning.');
        }

        if ($import instanceof ArticleEditorialPackageImport && $bodyHash !== '' && ! hash_equals((string) $import->body_hash, $bodyHash)) {
            $errors[] = $this->issue('body_hash', 'body_hash_mismatch', 'Working revision body hash does not match latest import gate hash.');
        }

        if ($claimStatus === 'blocked') {
            $errors[] = $this->issue('claim', 'claim_blocked', 'Claim linter blocked this article.');
        }

        if ($claimStatus === 'warning') {
            $allBoundaryContext = $claimMatches !== [] && collect($claimMatches)->every(
                static fn (mixed $match): bool => is_array($match) && (bool) ($match['boundary_context'] ?? false)
            );

            if (! $allBoundaryContext) {
                $errors[] = $this->issue('claim', 'claim_warning_not_boundary_context', 'Claim warnings include non-boundary context matches.');
            }

            if (! in_array($articleId, $acknowledgedWarnings, true)) {
                $errors[] = $this->issue('claim', 'claim_warning_ack_required', 'Boundary-context claim warnings must be explicitly acknowledged for this article.');
            }
        }

        if (in_array($sensitivityLevel, ['health_sensitive', 'ability_sensitive'], true)) {
            $errors[] = $this->issue('sensitivity_level', 'sensitive_publish_not_allowed', 'Controlled Codex publish does not allow health_sensitive or ability_sensitive content.');
        }

        if ((string) data_get($import?->media_json, 'status') !== 'complete') {
            $errors[] = $this->issue('media', 'media_incomplete', 'Cover image, alt, prompt, and style tag must be complete.');
        }

        if ((int) ($import?->references_count ?? 0) <= 0) {
            $errors[] = $this->issue('references', 'references_missing', 'References must be present before controlled publish.');
        }

        if ((string) data_get($import?->graph_json, 'status') !== 'complete') {
            $errors[] = $this->issue('graph', 'graph_incomplete', 'Graph metadata must be complete before controlled publish.');
        }

        if (trim((string) $article->cover_image_alt) === '') {
            $errors[] = $this->issue('cover_image_alt', 'cover_alt_missing', 'Cover image alt text must be present.');
        }

        if (! $article->category) {
            $errors[] = $this->issue('category', 'category_missing', 'Article category must be present.');
        }

        if ($article->tags->count() <= 0) {
            $errors[] = $this->issue('tags', 'tags_missing', 'Article tags must be present.');
        }

        $invalidTagBinding = DB::table('article_tag_map as tag_links')
            ->leftJoin('article_tags as tag_rows', 'tag_rows.id', '=', 'tag_links.tag_id')
            ->where('tag_links.article_id', (int) $article->id)
            ->where(function ($query) use ($article): void {
                $query->where('tag_links.org_id', '!=', (int) $article->org_id)
                    ->orWhereNull('tag_links.org_id')
                    ->orWhereNull('tag_rows.id')
                    ->orWhere('tag_rows.org_id', '!=', (int) $article->org_id)
                    ->orWhereNull('tag_rows.org_id');
            })->exists();
        if ($invalidTagBinding) {
            $errors[] = $this->issue('tags', 'tag_binding_invalid', 'Every article tag association must reference an existing tag in the article organization.');
        }

        if (! $seoMeta instanceof ArticleSeoMeta) {
            $errors[] = $this->issue('seo', 'seo_meta_missing', 'SEO meta must be present.');
        } else {
            foreach (['seo_title', 'seo_description', 'canonical_url', 'og_image_url'] as $field) {
                if (trim((string) $seoMeta->{$field}) === '') {
                    $errors[] = $this->issue("seo.{$field}", 'seo_field_missing', "SEO field {$field} must be present.");
                }
            }
        }

        if (! $makeIndexable && (! (bool) $article->is_indexable || (string) ($seoMeta?->robots ?? '') !== 'index,follow')) {
            $errors[] = $this->issue('indexability', 'make_indexable_required', 'Use --make-indexable to publish SEO articles that are currently noindex drafts.');
        }

        $ctaSlots = data_get($editorialPackage, 'cta_slots', []);
        if (! is_array($ctaSlots) || count($ctaSlots) <= 0) {
            $errors[] = $this->issue('cta_slots', 'cta_slots_missing', 'Editorial package CTA slots must be present.');
        }

        $faqItems = data_get($editorialPackage, 'answer_surface_v1.faq_items', []);
        // The native importer supports editorials whose answer is entirely in
        // the body. Preserve that explicit contract without relaxing other tracks.
        $bodyOnlyEditorial = $import?->content_track === 'editorial_journal'
            && data_get($editorialPackage, 'content_track') === 'editorial_journal'
            && data_get($editorialPackage, 'answer_surface_policy') === 'none'
            && data_get($editorialPackage, 'answer_surface_visibility') === 'disabled'
            && data_get($editorialPackage, 'answer_surface_v1') === [];
        if (! $bodyOnlyEditorial && (! is_array($faqItems) || count($faqItems) <= 0)) {
            $errors[] = $this->issue('faq_items', 'faq_items_missing', 'FAQ items must be present for controlled SEO article publish.');
        }

        $editorialCompleteness = $this->editorialCompletenessGate->inspect(
            (string) $article->locale,
            (string) ($revision?->content_md ?? ''),
            [
                'working_revision.title' => (string) ($revision?->title ?? ''),
                'working_revision.excerpt' => (string) ($revision?->excerpt ?? ''),
                'working_revision.content_md' => (string) ($revision?->content_md ?? ''),
                'working_revision.seo_title' => (string) ($revision?->seo_title ?? ''),
                'working_revision.seo_description' => (string) ($revision?->seo_description ?? ''),
            ],
        );
        foreach ((array) $editorialCompleteness['issues'] as $issue) {
            if (is_array($issue)) {
                $errors[] = $issue;
            }
        }

        return [
            'article_id' => $articleId,
            'slug' => (string) $article->slug,
            'locale' => (string) $article->locale,
            'title' => (string) $article->title,
            'status' => (string) $article->status,
            'working_revision_id' => $revision?->id,
            'working_revision_status' => $revision?->revision_status,
            'import_id' => $import?->id,
            'import_status' => $import?->status,
            'claim_status' => $claimStatus,
            'claim_warning_acknowledged' => in_array($articleId, $acknowledgedWarnings, true),
            'claim_matches_count' => count($claimMatches),
            'body_hash' => $bodyHash,
            'references_count' => (int) ($import?->references_count ?? 0),
            'media_status' => (string) data_get($import?->media_json, 'status', ''),
            'graph_status' => (string) data_get($import?->graph_json, 'status', ''),
            'cta_count' => is_array($ctaSlots) ? count($ctaSlots) : 0,
            'faq_count' => is_array($faqItems) ? count($faqItems) : 0,
            'editorial_completeness' => $editorialCompleteness,
            'make_indexable' => $makeIndexable,
            'ok' => $errors === [],
            'errors' => $errors,
        ];
    }

    /**
     * @param  array<string,mixed>  $plan
     */
    private function publishPlannedArticle(
        array $plan,
        ArticlePublishService $publisher,
        AuditLogger $auditLogger,
        string $confirmation,
        bool $makeIndexable,
        ?string $expectedArticleState = null,
        bool $strictCloseout = false,
        ?\Closure $onCommitted = null,
    ): int {
        $articleId = (int) $plan['article_id'];

        $article = DB::transaction(function () use ($articleId, $plan, $publisher, $makeIndexable, $expectedArticleState, $strictCloseout, $onCommitted): Article {
            if ($expectedArticleState !== null) {
                ArticleSourceTargetSnapshot::assertPublicationHash(
                    Article::withoutGlobalScopes()->findOrFail($articleId),
                    $expectedArticleState, true,
                );
            }
            $acknowledgedWarnings = ((bool) ($plan['claim_warning_acknowledged'] ?? false)) ? [$articleId] : [];
            $revalidatedPlan = $this->preflightArticle($articleId, $acknowledgedWarnings, $makeIndexable, lockForUpdate: true);

            if (($revalidatedPlan['errors'] ?? []) !== []) {
                $codes = collect((array) $revalidatedPlan['errors'])
                    ->map(static fn (mixed $error): string => is_array($error) ? (string) ($error['code'] ?? '') : '')
                    ->filter()
                    ->implode(',');

                throw new RuntimeException('controlled publish preflight failed before publish: '.$codes);
            }

            $article = Article::query()
                ->withoutGlobalScopes()
                ->with('workingRevision')
                ->whereKey($articleId)
                ->lockForUpdate()
                ->first();

            if (! $article instanceof Article || ! $article->workingRevision instanceof ArticleTranslationRevision) {
                throw new RuntimeException('planned article disappeared before publish.');
            }

            if ($makeIndexable) {
                $article->forceFill(['is_indexable' => true])->save();

                ArticleSeoMeta::query()
                    ->withoutGlobalScopes()
                    ->where('article_id', $articleId)
                    ->update([
                        'robots' => 'index,follow',
                        'is_indexable' => true,
                    ]);
            }

            if ($onCommitted !== null) {
                DB::afterCommit(fn () => $onCommitted($articleId));
            }

            return $publisher->publishArticle($articleId, 'controlled_codex_publish', dispatchFollowUp: ! $strictCloseout);
        });

        $auditLogger->log(
            Request::create('/ops/articles/publish-controlled', 'POST'),
            'codex_controlled_article_publish',
            'article',
            (string) $articleId,
            [
                'confirmation_sha256' => hash('sha256', $confirmation),
                'article_id' => $articleId,
                'slug' => (string) $article->slug,
                'locale' => (string) $article->locale,
                'body_hash' => (string) ($plan['body_hash'] ?? ''),
                'import_id' => (int) ($plan['import_id'] ?? 0),
                'claim_status' => (string) ($plan['claim_status'] ?? ''),
                'make_indexable' => $makeIndexable,
                'source' => 'controlled_codex_publish',
            ],
            reason: 'controlled_codex_article_publish',
            result: 'success',
        );

        return $articleId;
    }

    /**
     * @return array<string,mixed>
     */
    private function issue(string $field, string $code, string $message, array $extra = []): array
    {
        return array_merge([
            'field' => $field,
            'code' => $code,
            'message' => $message,
        ], $extra);
    }

    /**
     * @param  array<string,mixed>  $summary
     */
    private function emitSummary(array $summary): void
    {
        if ((bool) $this->option('json')) {
            $this->line(json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return;
        }

        $this->line('ok='.(($summary['ok'] ?? false) ? '1' : '0'));
        $this->line('dry_run='.(($summary['dry_run'] ?? false) ? '1' : '0'));
        $this->line('expected_confirmation='.(string) ($summary['expected_confirmation'] ?? ''));
        $this->line('make_indexable='.(($summary['make_indexable'] ?? false) ? '1' : '0'));
        $this->line('articles='.implode(',', (array) ($summary['article_ids'] ?? [])));
        $this->line('published_article_ids='.implode(',', (array) ($summary['published_article_ids'] ?? [])));
        $this->line('errors_count='.(string) count((array) ($summary['errors'] ?? [])));

        foreach ((array) ($summary['articles'] ?? []) as $article) {
            if (! is_array($article)) {
                continue;
            }

            $this->line(sprintf(
                'article=%s locale=%s slug=%s ok=%s import_status=%s claim_status=%s media=%s references=%s graph=%s cta=%s faq=%s revision_status=%s',
                (string) ($article['article_id'] ?? ''),
                (string) ($article['locale'] ?? ''),
                (string) ($article['slug'] ?? ''),
                ($article['ok'] ?? false) ? '1' : '0',
                (string) ($article['import_status'] ?? ''),
                (string) ($article['claim_status'] ?? ''),
                (string) ($article['media_status'] ?? ''),
                (string) ($article['references_count'] ?? ''),
                (string) ($article['graph_status'] ?? ''),
                (string) ($article['cta_count'] ?? ''),
                (string) ($article['faq_count'] ?? ''),
                (string) ($article['working_revision_status'] ?? '')
            ));

            foreach ((array) ($article['errors'] ?? []) as $error) {
                if (is_array($error)) {
                    $this->line('article_error='.$this->issueLine($error));
                }
            }
        }

        foreach ((array) ($summary['errors'] ?? []) as $error) {
            if (is_array($error)) {
                $this->line('error='.$this->issueLine($error));
            }
        }
    }

    /**
     * @param  array<string,mixed>  $issue
     */
    private function issueLine(array $issue): string
    {
        return implode('|', array_filter([
            'field='.(string) ($issue['field'] ?? ''),
            'code='.(string) ($issue['code'] ?? ''),
            'message='.(string) ($issue['message'] ?? ''),
        ]));
    }
}
