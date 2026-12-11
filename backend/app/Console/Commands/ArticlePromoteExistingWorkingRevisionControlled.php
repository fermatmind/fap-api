<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Filament\Ops\Support\ContentReleaseFollowUp;
use App\Models\Article;
use App\Models\ArticleEditorialPackageImport;
use App\Models\ArticleSeoMeta;
use App\Models\ArticleTestEdge;
use App\Models\ArticleTranslationRevision;
use App\Services\Audit\AuditLogger;
use App\Services\Cms\ArticleBodyHeadingGuard;
use App\Services\Cms\ArticleEditorialCompletenessGate;
use App\Services\Cms\ArticlePublishService;
use App\Services\Cms\ArticleReviewedCounterpartService;
use App\Services\Cms\ArticleSeoService;
use App\Services\Cms\ArticleTranslationWorkflowService;
use App\Services\Cms\CmsEditorialReviewAttestationService;
use App\Services\Cms\ContentReleasePathPlanner;
use App\Services\Cms\DelegatedBlogReview;
use App\Support\ArticleSourceTargetSnapshot;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * @review-surface article
 */
final class ArticlePromoteExistingWorkingRevisionControlled extends Command
{
    private const SEO13_BATCH = 'seo13-20260726';

    private const SEO13_TARGET_COUNT = 13;

    private const SEO13_CONTENT_SET_SHA256 = 'b58959e613d6abdf1123da09811f7c78c87c73f1e26b70ef3d542506d089432e';

    private const SEO13_TARGET_SET_SHA256 = '67ecf80ba9a7ec3fc730bba43242005ffd84c5cedb328b62a1aa2dde2d4f934c';

    private const SEO13_COHORT_LOCK_FILE_SHA256 = '212b4b298244ba3ed89a1a999d5ea2019332d33694e67e73093b45f275a56166';

    private const SEO13_COHORT_PATH = 'docs/seo/import-packages/seo-13-article-refresh-2026-07-26';

    private const SEO13_PREVIEW_EVIDENCE_PATH = 'docs/seo/evidence/seo-13-authenticated-preview-qa-2026-07-27.json';

    private const SEO13_PREVIEW_EVIDENCE_SHA256 = 'd8ec2e4ba7bbc3c920cadcddfb7dabf5c632a006bb168c7ce51fee8b888f1fa9';

    private const SEO13_PREVIEW_REVISION_SET_SHA256 = 'ffbfd7f0396a7adce52e050642bb05050e25693e092b078cd67d75efe2d7ca95';

    protected $signature = 'articles:promote-existing-working-revision
        {--blog-v1-file= : Exact frozen B4 blog cohort package; separate fixed-cohort lane}
        {--blog-v1-sha256= : Exact frozen B4 package SHA-256}
        {--admin-user-id= : Active configured solo owner for the fixed blog lane}
        {--deployed-sha= : Exact active production release for the fixed blog lane}
        {--batch= : Fixed controlled batch name; supported value: seo13-20260726}
        {--expected-target-count= : Exact batch target count lock}
        {--expected-state-sha256= : Execute-only immutable preflight state lock}
        {--expected-revision-set-sha256= : Execute-only immutable revision-set lock}
        {--article-id= : Exact already-published article id}
        {--expected-article-state-sha256= : Optional single-article editor snapshot, rechecked under the native transaction lock}
        {--working-revision-id= : Exact approved working revision id to promote}
        {--preserve-reviewed-counterpart : Legacy compatibility flag; existing reviewed language bindings are always protected}
        {--preserve-og-title : Keep the existing Open Graph title when promoting a new SEO title}
        {--remove-related-test-cta= : Remove the exact legacy test slug and its matching editorial CTA}
        {--current-published-revision-id= : Exact currently-published revision id lock}
        {--translation-group-id= : Expected translation group lock}
        {--expected-slug= : Expected existing slug lock}
        {--expected-canonical= : Expected canonical path or URL lock}
        {--confirm= : Exact user confirmation phrase}
        {--ack-claim-warning= : Legacy article id or exact blog candidate claim acknowledgement token}
        {--preview-approved : Acknowledge authenticated preview QA passed for this exact working revision}
        {--schema-hold : Confirm schema generation/enqueue stays held}
        {--hreflang-hold : Confirm hreflang enablement stays held}
        {--search-hold : Confirm search enqueue stays held}
        {--revalidate-after-commit : Refresh only the committed single-article paths through the existing transport}
        {--no-revalidation : Confirm no frontend/API revalidation will be triggered}
        {--no-sitemap : Confirm sitemap eligibility will not be changed}
        {--no-llms : Confirm llms eligibility will not be changed}
        {--dry-run : Validate and plan without writing}
        {--execute : Promote after exact confirmation and preflight}
        {--json : Emit a JSON summary}';

    protected $description = 'Promote an approved working revision for an already-published existing article through a controlled fail-closed runtime.';

    public function __construct(
        private readonly ArticleEditorialCompletenessGate $editorialCompletenessGate,
    ) {
        parent::__construct();
    }

    public function handle(ArticlePublishService $publisher, AuditLogger $auditLogger): int
    {
        $removeTestSlug = $this->option('remove-related-test-cta');
        $preserveOgTitle = (bool) $this->option('preserve-og-title');
        $preserveReviewedCounterpart = (bool) $this->option('preserve-reviewed-counterpart');
        if ($preserveReviewedCounterpart) {
            $guard = (string) config('admin.guard', 'admin');
            if (! \App\Filament\Ops\Support\ContentAccess::canRelease()
                || ((bool) config('admin.totp.enabled', true)
                    && (int) session('ops_admin_totp_verified_user_id', 0) !== (int) auth($guard)->id())) {
                $this->emitSummary(['ok' => false, 'errors' => [
                    $this->issue('hreflang', 'authenticated_release_required', 'Pair preservation requires the existing authenticated Ops release action.'),
                ]]);

                return self::FAILURE;
            }
        }
        if (($removeTestSlug !== null || $preserveOgTitle || $preserveReviewedCounterpart)
            && (! filled($this->option('expected-article-state-sha256'))
                || filled($this->option('batch')) || filled($this->option('blog-v1-file')))) {
            $this->emitSummary(['ok' => false, 'errors' => [
                $this->issue('metadata', 'single_target_snapshot_required', 'Scoped metadata requires a locked single-article snapshot.'),
            ]]);

            return self::FAILURE;
        }

        if ((bool) $this->option('revalidate-after-commit')
            && ((string) $this->option('blog-v1-file') !== '' || trim((string) $this->option('batch')) !== '')) {
            $this->emitSummary(['ok' => false, 'errors' => [$this->issue('mode', 'single_target_mode_required', 'Revalidation is restricted to the existing single-target lane.')]]);

            return self::FAILURE;
        }
        if ((string) $this->option('blog-v1-file') !== '') {
            return $this->handleBlogV1();
        }
        $batch = trim((string) $this->option('batch'));
        if ($batch !== '') {
            return $this->handleBatch($publisher, $auditLogger, $batch);
        }

        $articleId = $this->positiveIntOption('article-id');
        $workingRevisionId = $this->positiveIntOption('working-revision-id');
        $currentPublishedRevisionId = $this->positiveIntOption('current-published-revision-id');
        $dryRun = (bool) $this->option('dry-run');
        $execute = (bool) $this->option('execute');
        $expectedConfirmation = $this->expectedConfirmation($articleId, $workingRevisionId);
        $confirmation = trim((string) $this->option('confirm'));

        $errors = [];
        $revalidate = (bool) $this->option('revalidate-after-commit');
        $endpoints = array_values(array_filter(array_map('trim', (array) config('ops.content_release_observability.cache_invalidation_urls', []))));
        if ($revalidate && (bool) $this->option('no-revalidation')) {
            $errors[] = $this->issue('mode', 'revalidation_mode_conflict', 'Choose one revalidation mode.');
        }
        $effectiveSecret = trim((string) config('ops.content_release_observability.hmac_revalidation_secret', ''))
            ?: trim((string) config('ops.content_release_observability.cache_invalidation_secret', ''));
        if ($revalidate && ($endpoints === [] || $effectiveSecret === '')) {
            $errors[] = $this->issue('revalidation', 'revalidation_configuration_missing', 'The existing cache transport must be configured before promotion.');
        }

        if ($dryRun && $execute) {
            $errors[] = $this->issue('mode', 'dry_run_execute_conflict', 'Choose either --dry-run or --execute, not both.');
        }

        if (! $dryRun && ! $execute) {
            $errors[] = $this->issue('mode', 'mode_required', 'Choose --dry-run or --execute.');
        }

        foreach ([
            'article-id' => $articleId,
            'working-revision-id' => $workingRevisionId,
            'current-published-revision-id' => $currentPublishedRevisionId,
        ] as $option => $value) {
            if ($value <= 0) {
                $errors[] = $this->issue($option, 'positive_integer_required', "Option --{$option} must be a positive integer.");
            }
        }

        if ($execute && ! hash_equals($expectedConfirmation, $confirmation)) {
            $errors[] = $this->issue(
                'confirm',
                'confirmation_mismatch',
                'Exact confirmation phrase is required before existing-article promotion.',
                ['expected_confirmation' => $expectedConfirmation]
            );
        }

        if ($execute && ! (bool) $this->option('preview-approved')) {
            $errors[] = $this->issue('preview-approved', 'preview_approval_required', 'Authenticated preview QA acknowledgement is required before execute.');
        }

        if ($execute) {
            foreach ($this->requiredHoldOptions() as $option) {
                if (! (bool) $this->option($option)) {
                    $errors[] = $this->issue($option, 'required_hold_flag_missing', "Execute requires --{$option}.");
                }
            }
        }

        $plan = $articleId > 0 && $workingRevisionId > 0 && $currentPublishedRevisionId > 0
            ? $this->preflight($articleId, $workingRevisionId, $currentPublishedRevisionId)
            : [
                'article_id' => $articleId,
                'working_revision_id' => $workingRevisionId,
                'current_published_revision_id' => $currentPublishedRevisionId,
                'ok' => false,
                'errors' => [],
            ];

        foreach ((array) ($plan['errors'] ?? []) as $error) {
            if (is_array($error)) {
                $errors[] = $error;
            }
        }

        if ($removeTestSlug !== null && $errors === []) {
            try {
                $this->planTestCtaRemoval(Article::withoutGlobalScopes()->findOrFail($articleId), (string) $removeTestSlug);
            } catch (RuntimeException $exception) {
                $errors[] = $this->issue('related_test_slug', 'related_test_cta_lock_mismatch', $exception->getMessage());
            }
        }

        $summary = [
            'ok' => $errors === [],
            'dry_run' => $dryRun,
            'execute' => $execute,
            'action' => $execute ? 'promote_existing_working_revision' : 'would_promote_existing_working_revision',
            'expected_confirmation' => $expectedConfirmation,
            'article_id' => $articleId,
            'working_revision_id' => $workingRevisionId,
            'current_published_revision_id' => $currentPublishedRevisionId,
            'preview_approved' => (bool) $this->option('preview-approved'),
            'hold_flags' => $this->holdFlags(),
            'plan' => $plan,
            'errors' => $errors,
            'promoted_article_id' => null,
            'publication' => 'not_committed',
            'cache_closeout' => $revalidate ? 'pending' : 'held',
        ];

        if ($errors === [] && $execute) {
            try {
                $article = $publisher->promoteExistingWorkingRevision(
                    $articleId,
                    $workingRevisionId,
                    $currentPublishedRevisionId,
                    'controlled_existing_article_working_revision_promotion',
                    dispatchFollowUp: false,
                    transactionGuard: function (Article $lockedArticle, ArticleTranslationRevision $lockedRevision) use ($removeTestSlug): void {
                        if ($this->option('expected-article-state-sha256') !== null) {
                            ArticleSourceTargetSnapshot::assertPublicationHash($lockedArticle, (string) $this->option('expected-article-state-sha256'), true);
                        }
                        if (! ArticleSourceTargetSnapshot::boundPublishedSourceIsCurrent($lockedArticle, $lockedRevision, lock: true)) {
                            throw new RuntimeException('published_translation_source_drift');
                        }
                        if (($blocker = $this->delegatedExistingReviewBlocker($lockedArticle, $lockedRevision, lock: true)) !== null) {
                            throw new RuntimeException($blocker);
                        }
                        $this->assertEditorialCompleteness(
                            $lockedArticle,
                            $lockedRevision,
                            $this->hasPublishedSummaryRepairLock() ? (int) $lockedArticle->published_revision_id : null,
                        );
                        if ($removeTestSlug !== null) {
                            [$seo, $schema] = $this->planTestCtaRemoval($lockedArticle, (string) $removeTestSlug, true);
                            $seo->forceFill(['schema_json' => $schema])->save();
                            $lockedArticle->related_test_slug = null;
                            if ($lockedArticle->isSourceArticle()) {
                                $projected = clone $lockedArticle;
                                $projected->forceFill([
                                    'title' => (string) $lockedRevision->title,
                                    'excerpt' => $lockedRevision->excerpt,
                                    'content_md' => (string) $lockedRevision->content_md,
                                    'content_html' => null,
                                ]);
                                $sourceHash = $projected->computeSourceVersionHash();
                                $lockedRevision->source_version_hash = $sourceHash;
                                $lockedRevision->translated_from_version_hash = $sourceHash;
                            }
                        }
                    },
                    onCommitted: function (Article $committed) use (&$summary): void {
                        $summary['publication'] = 'committed';
                        $summary['promoted_article_id'] = (int) $committed->id;
                    },
                    preserveOgTitle: $preserveOgTitle,
                );

                $this->logPromotion($auditLogger, $article, $plan, $confirmation);
                if ($revalidate) {
                    DB::afterCommit(function () use ($article, $endpoints, &$summary): void {
                        try {
                            $record = $article->fresh(['publishedRevision', 'seoMeta']);
                            $paths = app(ContentReleasePathPlanner::class)->paths('article', $record);
                            if ($paths === []) {
                                throw new RuntimeException('No committed article paths were resolved.');
                            }
                            // The existing frontend article consumer appends both
                            // locale list/detail defaults. Match that exact native
                            // response, rather than accepting an arbitrary superset.
                            $receiptPaths = array_values(array_unique([
                                ...$paths, '/zh/articles', '/en/articles',
                                '/zh/articles/'.$record->slug, '/en/articles/'.$record->slug,
                                '/llms.txt', '/llms-full.txt',
                            ]));
                            $receipts = ContentReleaseFollowUp::dispatchExplicitPaths(
                                'article', $record, $paths, 'controlled_existing_article_working_revision_promotion',
                                Request::create('/ops/articles/controlled-promotion', 'POST'),
                                broadcast: false, throwOnFailure: true,
                                expectedCacheReceipt: [
                                    'revalidated_paths' => $receiptPaths,
                                    'rejected_paths' => [],
                                    'invalidated_tags' => [
                                        'article-detail:'.$record->locale.':'.$record->slug,
                                        'article-seo:'.$record->locale.':'.$record->slug,
                                    ],
                                ],
                            );
                            if (count($receipts) !== count($endpoints)) {
                                throw new RuntimeException('Cache endpoint acknowledgement is missing.');
                            }
                            $summary['cache_closeout'] = 'success';
                        } catch (Throwable) {
                            $summary['ok'] = false;
                            $summary['cache_closeout'] = 'failed';
                            $summary['errors'][] = $this->issue('revalidation', 'committed_cache_closeout_failed', 'Publication committed; cache closeout failed. Do not repeat promotion.');
                        }
                    });
                }

                $summary['promoted_article_id'] = (int) $article->id;
                $summary['plan'] = $this->preflight(
                    $articleId,
                    $workingRevisionId,
                    $currentPublishedRevisionId,
                    afterPromotion: true
                );
            } catch (Throwable $exception) {
                $committed = $summary['publication'] === 'committed';
                $summary['ok'] = false;
                if ($committed && $revalidate) {
                    $summary['cache_closeout'] = 'failed';
                }
                $summary['errors'][] = $this->issue(
                    'promotion',
                    $committed ? 'committed_promotion_closeout_failed' : 'promotion_failed',
                    $committed ? 'Publication committed; native closeout failed. Do not repeat promotion.' : $exception->getMessage(),
                    ['article_id' => $articleId, 'working_revision_id' => $workingRevisionId]
                );
            }
        }

        if ($execute && $revalidate && $summary['cache_closeout'] === 'pending') {
            $summary['ok'] = false;
        }
        $this->emitSummary($summary);

        return ($summary['ok'] ?? false) ? self::SUCCESS : self::FAILURE;
    }

    /** @review-surface article_translation_revision */
    /** @return array{ArticleSeoMeta, array} */
    private function planTestCtaRemoval(Article $article, string $slug, bool $lock = false): array
    {
        $locale = match ($article->locale) {
            'zh-CN' => 'zh',
            'en' => 'en',
            default => null,
        };
        if ($locale === null || preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', $slug) !== 1
            || $article->related_test_slug !== $slug) {
            throw new RuntimeException('The current related test does not match the removal lock.');
        }

        $href = '/'.$locale.'/tests/'.$slug;
        $matches = static fn (mixed $slot): bool => is_array($slot) && ($slot['href'] ?? $slot['url'] ?? null) === $href;
        $rows = ArticleSeoMeta::withoutGlobalScopes()->where('article_id', $article->id)
            ->when($lock, fn ($query) => $query->lockForUpdate())->get();
        $seo = $rows->sole();
        $schema = $seo->schema_json;
        $slots = data_get($schema, 'editorial_package_v1.cta_slots');
        $variantSlots = (array) data_get($article->cover_image_variants, 'editorial_package_v1.cta_slots', []);
        $edgeExists = $article->testEdges()->where('org_id', $article->org_id)->where('locale', $article->locale)
            ->where('visibility', ArticleTestEdge::VISIBILITY_PUBLIC)->where('test_slug', $slug)->exists();
        if ((int) $seo->org_id !== (int) $article->org_id || $seo->locale !== $article->locale
            || ! is_array($slots) || ! array_is_list($slots) || count(array_filter($slots, $matches)) !== 1
            || $variantSlots !== [] || $edgeExists) {
            throw new RuntimeException('The test must have exactly one matching schema CTA and no alternate test edge or variant CTA.');
        }

        $schema['editorial_package_v1']['cta_slots'] = array_values(array_filter($slots, static fn (mixed $slot): bool => ! $matches($slot)));

        return [$seo, $schema];
    }

    private function handleBlogV1(): int
    {
        $execute = (bool) $this->option('execute');
        try {
            if ($execute && $this->option('dry-run')) {
                throw new RuntimeException('blog_mutually_exclusive_modes');
            }
            foreach (['batch', 'article-id', 'working-revision-id', 'current-published-revision-id', 'translation-group-id',
                'expected-slug', 'expected-canonical', 'expected-target-count', 'expected-revision-set-sha256'] as $option) {
                if ((string) $this->option($option) !== '') {
                    throw new RuntimeException('blog_mixed_promotion_lane_forbidden');
                }
            }
            $workspace = app(\App\Services\Cms\BlogV1RevisionWorkspace::class);
            $sha = (string) $this->option('blog-v1-sha256');
            $package = $workspace->loadSource((string) $this->option('blog-v1-file'), $sha);
            $ack = (string) $this->option('ack-claim-warning');
            $plan = $workspace->plan($package, true, $ack);
            $confirmation = BlogV1RevisionWorkspaceCommand::confirmation('promote', $sha, $plan['state_sha256']);
            if (! $plan['ok']) {
                $this->line(json_encode([...$plan, 'expected_confirmation' => $confirmation], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

                return self::FAILURE;
            }
            if ($execute) {
                if (! $this->option('preview-approved')) {
                    throw new RuntimeException('blog_preview_missing');
                }
                foreach ($this->requiredHoldOptions() as $hold) {
                    if (! $this->option($hold)) {
                        throw new RuntimeException('blog_downstream_hold_missing');
                    }
                }
                $actor = BlogV1RevisionWorkspaceCommand::executionActor($confirmation, (string) $this->option('confirm'),
                    (int) $this->option('admin-user-id'), (string) $this->option('deployed-sha'));
                $result = $workspace->promote($package, (string) $this->option('expected-state-sha256'), $actor, $ack);
            } else {
                $result = $plan;
            }
            $this->line(json_encode([...$result, 'expected_confirmation' => $confirmation], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        } catch (Throwable $error) {
            $code = $error instanceof RuntimeException && preg_match('/\A[a-z_]+\z/', $error->getMessage()) === 1
                ? $error->getMessage() : 'blog_controlled_promotion_failed';
            $this->line(json_encode(['ok' => false, 'readonly' => ! $execute, 'error' => $code], JSON_THROW_ON_ERROR));

            return self::FAILURE;
        }
    }

    private function handleBatch(
        ArticlePublishService $publisher,
        AuditLogger $auditLogger,
        string $batch,
    ): int {
        $dryRun = (bool) $this->option('dry-run');
        $execute = (bool) $this->option('execute');
        $expectedTargetCount = $this->positiveIntOption('expected-target-count');
        $expectedState = trim((string) $this->option('expected-state-sha256'));
        $expectedRevisionSet = trim((string) $this->option('expected-revision-set-sha256'));
        $confirmation = trim((string) $this->option('confirm'));
        $errors = [];

        if ($batch !== self::SEO13_BATCH) {
            $errors[] = $this->issue('batch', 'unsupported_batch', 'Only the locked SEO 13 batch is supported.');
        }
        if ($expectedTargetCount !== self::SEO13_TARGET_COUNT) {
            $errors[] = $this->issue(
                'expected-target-count',
                'target_count_lock_mismatch',
                'The SEO 13 batch requires an exact target count of 13.',
            );
        }
        if ($dryRun === $execute) {
            $errors[] = $this->issue('mode', 'exactly_one_mode_required', 'Choose exactly one of --dry-run or --execute.');
        }
        foreach ([
            'article-id',
            'working-revision-id',
            'current-published-revision-id',
            'translation-group-id',
            'expected-slug',
            'expected-canonical',
            'ack-claim-warning',
        ] as $singleOption) {
            if (trim((string) $this->option($singleOption)) !== '') {
                $errors[] = $this->issue(
                    $singleOption,
                    'single_target_option_forbidden_in_batch',
                    'Single-target identity options cannot be combined with --batch.',
                );
            }
        }

        if ($execute) {
            foreach ($this->requiredHoldOptions() as $option) {
                if (! (bool) $this->option($option)) {
                    $errors[] = $this->issue($option, 'required_hold_flag_missing', "Execute requires --{$option}.");
                }
            }
            if (! (bool) $this->option('preview-approved')) {
                $errors[] = $this->issue(
                    'preview-approved',
                    'preview_approval_required',
                    'Authenticated preview QA acknowledgement is required before batch execute.',
                );
            }
            foreach ([
                'expected-state-sha256' => $expectedState,
                'expected-revision-set-sha256' => $expectedRevisionSet,
            ] as $field => $hash) {
                if (preg_match('/^[0-9a-f]{64}$/', $hash) !== 1) {
                    $errors[] = $this->issue($field, 'sha256_lock_required', "Execute requires a valid --{$field}.");
                }
            }
        } elseif ($expectedState !== '' || $expectedRevisionSet !== '' || $confirmation !== '') {
            $errors[] = $this->issue(
                'preflight-locks',
                'execute_only_lock_supplied',
                'Dry-run must discover state and cannot accept execute-only state, revision-set, or confirmation locks.',
            );
        }

        $snapshot = $batch === self::SEO13_BATCH
            ? $this->batchSnapshot()
            : $this->emptyBatchSnapshot();
        $errors = array_merge($errors, $snapshot['errors']);
        $stateSha = (string) $snapshot['preflight_state_sha256'];
        $revisionSetSha = (string) $snapshot['revision_set_sha256'];
        $expectedConfirmation = $this->expectedBatchConfirmation($stateSha, $revisionSetSha);

        if ($execute && $errors === []) {
            if (! hash_equals($expectedState, $stateSha)) {
                $errors[] = $this->issue('expected-state-sha256', 'preflight_state_drift', 'Live batch state no longer matches the approved preflight.');
            }
            if (! hash_equals($expectedRevisionSet, $revisionSetSha)) {
                $errors[] = $this->issue(
                    'expected-revision-set-sha256',
                    'revision_set_drift',
                    'Live batch revision set no longer matches the approved preflight.',
                );
            }
            if (! hash_equals($expectedConfirmation, $confirmation)) {
                $errors[] = $this->issue(
                    'confirm',
                    'confirmation_mismatch',
                    'Exact batch confirmation phrase is required before atomic promotion.',
                    ['expected_confirmation' => $expectedConfirmation],
                );
            }
        }

        $summary = $this->batchSummary(
            ok: $errors === [],
            dryRun: $dryRun,
            execute: $execute,
            snapshot: $snapshot,
            errors: $errors,
            expectedConfirmation: $expectedConfirmation,
        );

        if ($execute && $errors === []) {
            try {
                $summary = $publisher->promoteExistingWorkingRevisionsAtomically(
                    self::seo13Targets(),
                    validateLockedBatch: function () use ($expectedState, $expectedRevisionSet): array {
                        $lockedSnapshot = $this->batchSnapshot();
                        if ($lockedSnapshot['errors'] !== []) {
                            throw new RuntimeException('locked_preflight_failed');
                        }
                        if (! hash_equals($expectedState, (string) $lockedSnapshot['preflight_state_sha256'])) {
                            throw new RuntimeException('locked_preflight_state_drift');
                        }
                        if (! hash_equals($expectedRevisionSet, (string) $lockedSnapshot['revision_set_sha256'])) {
                            throw new RuntimeException('locked_revision_set_drift');
                        }

                        return $lockedSnapshot;
                    },
                    transactionGuard: fn (
                        Article $lockedArticle,
                        ArticleTranslationRevision $lockedRevision,
                    ) => $this->assertEditorialCompleteness($lockedArticle, $lockedRevision),
                    validateReadback: function (array $lockedSnapshot) use (
                        $auditLogger,
                        $confirmation,
                        $expectedState,
                        $expectedRevisionSet,
                    ): array {
                        $readback = $this->batchSnapshot(afterPromotion: true);
                        $this->assertBatchPromotionReadback($lockedSnapshot, $readback);
                        $this->logBatchPromotion($auditLogger, $lockedSnapshot, $readback, $confirmation);

                        return $this->batchSummary(
                            ok: true,
                            dryRun: false,
                            execute: true,
                            snapshot: $readback,
                            errors: [],
                            expectedConfirmation: $this->expectedBatchConfirmation(
                                $expectedState,
                                $expectedRevisionSet,
                            ),
                            beforeSnapshot: $lockedSnapshot,
                        );
                    },
                );
            } catch (Throwable $exception) {
                $failureCategory = $this->safeBatchFailure($exception);
                $errors[] = $this->issue(
                    'promotion',
                    'atomic_batch_promotion_failed',
                    $failureCategory,
                    ['failure_category' => $failureCategory],
                );
                $summary = $this->batchSummary(
                    ok: false,
                    dryRun: false,
                    execute: true,
                    snapshot: $snapshot,
                    errors: $errors,
                    expectedConfirmation: $expectedConfirmation,
                );
            }
        }

        $this->emitSummary($summary);

        return ($summary['ok'] ?? false) ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @return array{
     *   rows:list<array<string,mixed>>,
     *   errors:list<array<string,mixed>>,
     *   preflight_state_sha256:string,
     *   revision_set_sha256:string
     * }
     */
    private function batchSnapshot(bool $afterPromotion = false): array
    {
        $rows = [];
        $errors = [];

        try {
            $contentLocks = $this->lockedContentTargets();
            $previewLocks = $this->lockedPreviewTargets();
        } catch (Throwable) {
            $snapshot = $this->emptyBatchSnapshot();
            $snapshot['errors'][] = $this->issue(
                'content_set',
                'content_set_lock_invalid',
                'The committed SEO 13 content cohort is missing, malformed, or has drifted.',
            );

            return $snapshot;
        }

        foreach (self::seo13Targets() as $target) {
            $row = $this->preflight(
                $target['article_id'],
                $target['working_revision_id'],
                $target['current_published_revision_id'],
                afterPromotion: $afterPromotion,
                identityLock: $target,
                claimWarningAcknowledged: false,
            );
            foreach ($this->contentLockErrors($row, $contentLocks[$target['article_id']] ?? null) as $error) {
                $row['errors'][] = $error;
                $row['ok'] = false;
            }
            foreach ($this->previewLockErrors($row, $previewLocks[$target['article_id']] ?? null) as $error) {
                $row['errors'][] = $error;
                $row['ok'] = false;
            }
            $rows[] = $row;
            foreach ((array) ($row['errors'] ?? []) as $error) {
                if (is_array($error)) {
                    $errors[] = ['article_id' => $target['article_id']] + $error;
                }
            }
        }

        $revisionSet = array_map(
            static fn (array $row): array => [
                'article_id' => (int) ($row['article_id'] ?? 0),
                'working_revision_id' => (int) ($row['working_revision_id'] ?? 0),
                'current_published_revision_id' => (int) ($row['current_published_revision_id'] ?? 0),
            ],
            $rows,
        );
        $stateRows = array_map(fn (array $row): array => $this->batchStateRow($row), $rows);

        return [
            'rows' => $rows,
            'errors' => $errors,
            'preflight_state_sha256' => $this->deterministicHash($stateRows),
            'revision_set_sha256' => $this->deterministicHash($revisionSet),
        ];
    }

    /**
     * @return array{
     *   rows:list<array<string,mixed>>,
     *   errors:list<array<string,mixed>>,
     *   preflight_state_sha256:string,
     *   revision_set_sha256:string
     * }
     */
    private function emptyBatchSnapshot(): array
    {
        return [
            'rows' => [],
            'errors' => [],
            'preflight_state_sha256' => str_repeat('0', 64),
            'revision_set_sha256' => str_repeat('0', 64),
        ];
    }

    /**
     * @param  array<string,mixed>  $row
     * @return array<string,mixed>
     */
    private function batchStateRow(array $row): array
    {
        return [
            'article_id' => (int) ($row['article_id'] ?? 0),
            'locale' => (string) ($row['locale'] ?? ''),
            'slug' => (string) ($row['slug'] ?? ''),
            'translation_group_id' => (string) ($row['translation_group_id'] ?? ''),
            'canonical_url' => (string) ($row['canonical_url'] ?? ''),
            'status' => (string) ($row['status'] ?? ''),
            'is_public' => (bool) ($row['is_public'] ?? false),
            'is_indexable' => (bool) ($row['is_indexable'] ?? false),
            'sitemap_eligible' => (bool) ($row['sitemap_eligible'] ?? false),
            'llms_eligible' => (bool) ($row['llms_eligible'] ?? false),
            'published_revision_id' => (int) ($row['published_revision_id'] ?? 0),
            'working_revision_id' => (int) ($row['working_revision_id'] ?? 0),
            'working_revision_status' => (string) ($row['working_revision_status'] ?? ''),
            'working_revision_body_hash' => (string) ($row['working_revision_body_hash'] ?? ''),
            'working_revision_title_hash' => (string) ($row['working_revision_title_hash'] ?? ''),
            'working_revision_excerpt_hash' => (string) ($row['working_revision_excerpt_hash'] ?? ''),
            'working_revision_seo_title_hash' => (string) ($row['working_revision_seo_title_hash'] ?? ''),
            'working_revision_seo_description_hash' => (string) ($row['working_revision_seo_description_hash'] ?? ''),
            'seo_title_hash' => (string) ($row['seo_title_hash'] ?? ''),
            'seo_description_hash' => (string) ($row['seo_description_hash'] ?? ''),
            'seo_schema_hash' => (string) ($row['seo_schema_hash'] ?? ''),
            'seo_robots' => (string) ($row['seo_robots'] ?? ''),
            'import_id' => (int) ($row['import_id'] ?? 0),
            'import_status' => (string) ($row['import_status'] ?? ''),
            'claim_status' => (string) ($row['claim_status'] ?? ''),
            'han_character_count' => (int) data_get($row, 'editorial_completeness.actual_han_characters', 0),
        ];
    }

    /**
     * @param  array<string,mixed>  $before
     * @param  array<string,mixed>  $after
     */
    private function assertBatchPromotionReadback(array $before, array $after): void
    {
        if ($after['errors'] !== [] || count($after['rows']) !== self::SEO13_TARGET_COUNT) {
            throw new RuntimeException('post_promotion_preflight_failed');
        }

        $beforeById = collect($before['rows'])->keyBy('article_id');
        foreach ($after['rows'] as $row) {
            $articleId = (int) ($row['article_id'] ?? 0);
            $previous = $beforeById->get($articleId);
            if (! is_array($previous)) {
                throw new RuntimeException('post_promotion_target_set_drift');
            }
            if ((int) ($row['published_revision_id'] ?? 0) !== (int) ($row['working_revision_id'] ?? 0)
                || (string) ($row['working_revision_status'] ?? '') !== ArticleTranslationRevision::STATUS_PUBLISHED) {
                throw new RuntimeException('post_promotion_revision_readback_failed');
            }
            foreach ([
                'slug',
                'translation_group_id',
                'canonical_url',
                'is_public',
                'is_indexable',
                'sitemap_eligible',
                'llms_eligible',
                'seo_schema_hold_hash',
                'seo_robots',
            ] as $heldField) {
                if (($row[$heldField] ?? null) !== ($previous[$heldField] ?? null)) {
                    throw new RuntimeException('post_promotion_hold_drift');
                }
            }
            if ((string) ($row['seo_title_hash'] ?? '') !== (string) ($previous['working_revision_seo_title_hash'] ?? '')
                || (string) ($row['seo_description_hash'] ?? '') !== (string) ($previous['working_revision_seo_description_hash'] ?? '')) {
                throw new RuntimeException('post_promotion_seo_readback_failed');
            }

            $oldRevision = ArticleTranslationRevision::query()
                ->withoutGlobalScopes()
                ->find((int) ($previous['current_published_revision_id'] ?? 0));
            if (! $oldRevision instanceof ArticleTranslationRevision
                || (string) $oldRevision->revision_status !== ArticleTranslationRevision::STATUS_STALE) {
                throw new RuntimeException('previous_revision_not_stale');
            }
        }
    }

    /**
     * @param  array<string,mixed>  $snapshot
     * @param  list<array<string,mixed>>  $errors
     * @param  array<string,mixed>|null  $beforeSnapshot
     * @return array<string,mixed>
     */
    private function batchSummary(
        bool $ok,
        bool $dryRun,
        bool $execute,
        array $snapshot,
        array $errors,
        string $expectedConfirmation,
        ?array $beforeSnapshot = null,
    ): array {
        return [
            'contract_version' => 'seo13.article_atomic_promotion.v1',
            'ok' => $ok,
            'dry_run' => $dryRun,
            'execute' => $execute,
            'action' => $execute ? 'promote_seo13_atomic_batch' : 'would_promote_seo13_atomic_batch',
            'batch' => self::SEO13_BATCH,
            'target_count' => count($snapshot['rows']),
            'content_set_sha256' => self::SEO13_CONTENT_SET_SHA256,
            'target_set_sha256' => self::SEO13_TARGET_SET_SHA256,
            'preview_evidence_sha256' => self::SEO13_PREVIEW_EVIDENCE_SHA256,
            'preview_revision_set_sha256' => self::SEO13_PREVIEW_REVISION_SET_SHA256,
            'preflight_state_sha256' => $beforeSnapshot['preflight_state_sha256']
                ?? $snapshot['preflight_state_sha256'],
            'revision_set_sha256' => $beforeSnapshot['revision_set_sha256']
                ?? $snapshot['revision_set_sha256'],
            'expected_confirmation' => $expectedConfirmation,
            'preview_approved' => (bool) $this->option('preview-approved'),
            'hold_flags' => $this->holdFlags(),
            'rows' => $snapshot['rows'],
            'errors' => $errors,
            'production_write_execution' => $ok && $execute,
            'publish_count' => $ok && $execute ? self::SEO13_TARGET_COUNT : 0,
            'schema_write_count' => 0,
            'hreflang_write_count' => 0,
            'search_submission_count' => 0,
            'revalidation_count' => 0,
            'sitemap_eligibility_write_count' => 0,
            'llms_eligibility_write_count' => 0,
            'queue_dispatch_count' => 0,
            'gsc_request_count' => 0,
            'url_inspection_count' => 0,
            'deploy_count' => 0,
        ];
    }

    /**
     * @param  array<string,mixed>  $before
     * @param  array<string,mixed>  $after
     */
    private function logBatchPromotion(
        AuditLogger $auditLogger,
        array $before,
        array $after,
        string $confirmation,
    ): void {
        $auditLogger->log(
            Request::create('/ops/articles/promote-existing-working-revision/batch', 'POST'),
            'codex_controlled_seo13_atomic_working_revision_promotion',
            'article_batch',
            self::SEO13_BATCH,
            [
                'confirmation_sha256' => hash('sha256', $confirmation),
                'target_count' => self::SEO13_TARGET_COUNT,
                'content_set_sha256' => self::SEO13_CONTENT_SET_SHA256,
                'target_set_sha256' => self::SEO13_TARGET_SET_SHA256,
                'preview_evidence_sha256' => self::SEO13_PREVIEW_EVIDENCE_SHA256,
                'preview_revision_set_sha256' => self::SEO13_PREVIEW_REVISION_SET_SHA256,
                'preflight_state_sha256' => (string) $before['preflight_state_sha256'],
                'revision_set_sha256' => (string) $before['revision_set_sha256'],
                'published_revision_set_sha256' => $this->deterministicHash(array_map(
                    static fn (array $row): array => [
                        'article_id' => (int) ($row['article_id'] ?? 0),
                        'published_revision_id' => (int) ($row['published_revision_id'] ?? 0),
                    ],
                    $after['rows'],
                )),
                'hold_flags' => $this->holdFlags(),
                'preview_approved' => true,
                'follow_up_dispatch' => false,
                'discoverability_cache_invalidation' => false,
            ],
            reason: 'seo13_atomic_existing_article_working_revision_promotion',
            result: 'success',
        );
    }

    private function expectedBatchConfirmation(string $stateSha, string $revisionSetSha): string
    {
        return 'I explicitly approve Codex to atomically promote SEO 13 batch '
            .self::SEO13_BATCH
            .' state '.$stateSha
            .' revision set '.$revisionSetSha
            .' content set '.self::SEO13_CONTENT_SET_SHA256
            .' after preflight passes.';
    }

    public static function ownsSeo13WorkingRevision(int $articleId, int $revisionId): bool
    {
        foreach (self::seo13Targets() as $target) {
            if ($target['article_id'] === $articleId && $target['working_revision_id'] === $revisionId) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<array{
     *   article_id:int,
     *   working_revision_id:int,
     *   current_published_revision_id:int,
     *   translation_group_id:string,
     *   locale:string,
     *   slug:string,
     *   canonical:string
     * }>
     */
    private static function seo13Targets(): array
    {
        $targets = [
            [1, 446, 341, 'big-five-growth-guide', 'big5-v2-f29331ce54d2f28a7051702932c39aaf69d2bf61'],
            [2, 445, 347, 'big-five-narrative-portrait', 'big5-v2-8381cc150e7180b365a397ce3e3a25e2626b8970'],
            [5, 444, 5, 'iq-test-growth-guide', 'article-5'],
            [6, 443, 6, 'iq-test-narrative-portrait', 'article-6'],
            [7, 442, 7, 'iq-test-tool-guide', 'article-7'],
            [9, 441, 9, 'mbti-growth-guide', 'article-9'],
            [10, 440, 10, 'mbti-narrative-portrait', 'article-10'],
            [11, 436, 30, 'are-infj-men-rare-or-socially-silenced', 'article-11'],
            [12, 437, 31, 'best-valentines-date-by-personality-and-relationship-science', 'article-12'],
            [13, 439, 32, 'childhood-dream-job-still-shapes-career-choice', 'article-13'],
            [14, 438, 33, 'how-16-personality-types-talk-to-an-ai-coach', 'article-14'],
            [15, 434, 34, 'how-personality-shapes-attitude-toward-ai', 'article-15'],
            [16, 435, 35, 'which-love-script-fits-you-best', 'article-16'],
        ];

        return array_map(
            static fn (array $target): array => [
                'article_id' => $target[0],
                'working_revision_id' => $target[1],
                'current_published_revision_id' => $target[2],
                'translation_group_id' => $target[4],
                'locale' => 'zh-CN',
                'slug' => $target[3],
                'canonical' => 'https://fermatmind.com/zh/articles/'.$target[3],
            ],
            $targets,
        );
    }

    /**
     * @return array<int,array{
     *   article_id:int,
     *   slug:string,
     *   translation_group_id:string,
     *   locale:string,
     *   canonical:string,
     *   working_revision_body_hash:string,
     *   working_revision_title_hash:string,
     *   working_revision_excerpt_hash:string,
     *   working_revision_seo_title_hash:string,
     *   working_revision_seo_description_hash:string
     * }>
     */
    private function lockedContentTargets(): array
    {
        $root = realpath(base_path(self::SEO13_COHORT_PATH));
        if (! is_string($root)) {
            throw new RuntimeException('content_set_root_missing');
        }

        $lockPath = $root.DIRECTORY_SEPARATOR.'cohort.lock.json';
        $lockFileHash = hash_file('sha256', $lockPath);
        if (! is_string($lockFileHash) || ! hash_equals(self::SEO13_COHORT_LOCK_FILE_SHA256, $lockFileHash)) {
            throw new RuntimeException('content_set_lock_file_drift');
        }

        $lockContents = file_get_contents($lockPath);
        if (! is_string($lockContents)) {
            throw new RuntimeException('content_set_lock_unreadable');
        }
        $cohort = json_decode($lockContents, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($cohort)
            || (int) ($cohort['target_count'] ?? 0) !== self::SEO13_TARGET_COUNT
            || ! hash_equals(self::SEO13_CONTENT_SET_SHA256, (string) ($cohort['content_set_sha256'] ?? ''))
            || ! hash_equals(self::SEO13_TARGET_SET_SHA256, (string) ($cohort['target_set_sha256'] ?? ''))
            || count((array) ($cohort['packages'] ?? [])) !== self::SEO13_TARGET_COUNT) {
            throw new RuntimeException('content_set_contract_mismatch');
        }

        $targets = [];
        foreach ((array) $cohort['packages'] as $package) {
            if (! is_array($package)) {
                throw new RuntimeException('content_set_package_invalid');
            }

            $cmsPath = null;
            foreach ((array) ($package['files'] ?? []) as $file) {
                if (! is_array($file)) {
                    throw new RuntimeException('content_set_file_invalid');
                }
                $relativePath = (string) ($file['path'] ?? '');
                $expectedHash = (string) ($file['sha256'] ?? '');
                $resolvedPath = realpath($root.DIRECTORY_SEPARATOR.$relativePath);
                if (! is_string($resolvedPath)
                    || ! str_starts_with($resolvedPath, $root.DIRECTORY_SEPARATOR)
                    || preg_match('/^[0-9a-f]{64}$/', $expectedHash) !== 1) {
                    throw new RuntimeException('content_set_file_path_invalid');
                }
                $actualHash = hash_file('sha256', $resolvedPath);
                if (! is_string($actualHash) || ! hash_equals($expectedHash, $actualHash)) {
                    throw new RuntimeException('content_set_file_hash_drift');
                }
                if (str_contains($relativePath, '/cms/CMS_FIELDS_UPDATE_')) {
                    $cmsPath = $resolvedPath;
                }
            }

            if (! is_string($cmsPath)) {
                throw new RuntimeException('content_set_cms_fields_missing');
            }
            $cmsContents = file_get_contents($cmsPath);
            if (! is_string($cmsContents)) {
                throw new RuntimeException('content_set_cms_fields_unreadable');
            }
            $cms = json_decode($cmsContents, true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($cms)) {
                throw new RuntimeException('content_set_cms_fields_invalid');
            }

            $articleId = (int) ($package['article_id'] ?? 0);
            $slug = (string) ($package['slug'] ?? '');
            $bodyRelativePath = $slug.DIRECTORY_SEPARATOR.(string) ($cms['body_markdown_file'] ?? '');
            $bodyPath = realpath($root.DIRECTORY_SEPARATOR.$bodyRelativePath);
            if ($articleId <= 0
                || isset($targets[$articleId])
                || (int) ($cms['target_article_id'] ?? 0) !== $articleId
                || (string) ($cms['slug'] ?? '') !== $slug
                || (string) ($cms['translation_group_id'] ?? '') !== (string) ($package['translation_group_id'] ?? '')
                || (string) ($cms['locale'] ?? '') !== 'zh-CN'
                || ! is_string($bodyPath)
                || ! str_starts_with($bodyPath, $root.DIRECTORY_SEPARATOR)) {
                throw new RuntimeException('content_set_identity_mismatch');
            }
            $body = file_get_contents($bodyPath);
            if (! is_string($body)) {
                throw new RuntimeException('content_set_body_unreadable');
            }
            $normalizedBody = preg_replace("/\r\n?/", "\n", $body);
            if (preg_match('/\A---\n.*?\n---\n(.*)\z/s', $normalizedBody, $matches) === 1) {
                $body = (string) $matches[1];
            }

            $targets[$articleId] = [
                'article_id' => $articleId,
                'slug' => $slug,
                'translation_group_id' => (string) $package['translation_group_id'],
                'locale' => 'zh-CN',
                'canonical' => (string) ($cms['canonical_url'] ?? ''),
                'working_revision_body_hash' => $this->bodyHash($body),
                'working_revision_title_hash' => $this->textHash((string) ($cms['title'] ?? '')),
                'working_revision_excerpt_hash' => $this->textHash((string) ($cms['excerpt'] ?? '')),
                'working_revision_seo_title_hash' => $this->textHash((string) ($cms['meta_title'] ?? '')),
                'working_revision_seo_description_hash' => $this->textHash((string) ($cms['meta_description'] ?? '')),
            ];
        }

        ksort($targets);

        return $targets;
    }

    /**
     * @param  array<string,mixed>  $row
     * @param  array<string,mixed>|null  $lock
     * @return list<array<string,mixed>>
     */
    private function contentLockErrors(array $row, ?array $lock): array
    {
        if ($lock === null) {
            return [$this->issue('content_set', 'content_set_target_missing', 'Article is missing from the locked content cohort.')];
        }

        $errors = [];
        foreach ([
            'article_id',
            'locale',
            'slug',
            'translation_group_id',
            'canonical_url' => 'canonical',
            'working_revision_body_hash',
            'working_revision_title_hash',
            'working_revision_excerpt_hash',
            'working_revision_seo_title_hash',
            'working_revision_seo_description_hash',
        ] as $rowField => $lockField) {
            if (is_int($rowField)) {
                $rowField = $lockField;
            }
            $actual = (string) ($row[$rowField] ?? '');
            $expected = (string) ($lock[$lockField] ?? '');
            if ($actual !== $expected) {
                $errors[] = $this->issue(
                    "content_set.{$rowField}",
                    "content_set_{$rowField}_mismatch",
                    "Live {$rowField} does not match the committed SEO 13 content cohort.",
                );
            }
        }

        return $errors;
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function lockedPreviewTargets(): array
    {
        $path = base_path(self::SEO13_PREVIEW_EVIDENCE_PATH);
        $fileHash = hash_file('sha256', $path);
        if (! is_string($fileHash) || ! hash_equals(self::SEO13_PREVIEW_EVIDENCE_SHA256, $fileHash)) {
            throw new RuntimeException('preview_evidence_file_drift');
        }
        $contents = file_get_contents($path);
        if (! is_string($contents)) {
            throw new RuntimeException('preview_evidence_unreadable');
        }
        $evidence = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($evidence)
            || (string) ($evidence['contract_version'] ?? '') !== 'seo13.authenticated_preview_qa.v1'
            || (string) ($evidence['status'] ?? '') !== 'PASS'
            || (string) ($evidence['evidence_source'] ?? '') !== 'solo_owner_authenticated_cms_preview'
            || (string) ($evidence['attestation_source_commit_sha'] ?? '') !== '320601d73f8726046ef4ee662f9025cb97334db5'
            || (string) ($evidence['attestation_source_file_sha256'] ?? '') !== '217d6bb81fdf7229df471b4aadbf3a9a2dec8fbda8d5b0fe20ab6cfdfda29e6d'
            || (int) ($evidence['identity_source_review_approval_run_id'] ?? 0) !== 30231516428
            || (int) ($evidence['identity_source_review_approval_run_attempt'] ?? 0) !== 1
            || (string) ($evidence['source_release_sha'] ?? '') !== 'de9865c8cdde21a6359b60052f426f867abe0ead'
            || (int) ($evidence['draft_apply_run_id'] ?? 0) !== 30228428454
            || (int) ($evidence['draft_apply_run_attempt'] ?? 0) !== 1
            || ! hash_equals(self::SEO13_CONTENT_SET_SHA256, (string) ($evidence['content_set_sha256'] ?? ''))
            || ! hash_equals(self::SEO13_TARGET_SET_SHA256, (string) ($evidence['target_set_sha256'] ?? ''))
            || ! hash_equals(self::SEO13_PREVIEW_REVISION_SET_SHA256, (string) ($evidence['preview_revision_set_sha256'] ?? ''))
            || (int) ($evidence['target_count'] ?? 0) !== self::SEO13_TARGET_COUNT
            || (string) data_get($evidence, 'preview_boundary.robots') !== 'noindex,noarchive,nosnippet'
            || (string) data_get($evidence, 'preview_boundary.banner') !== 'Draft preview only'
            || (string) data_get($evidence, 'preview_boundary.cache_control') !== 'no-store'
            || (int) ($evidence['forbidden_marker_count'] ?? -1) !== 0
            || (int) ($evidence['private_url_finding_count'] ?? -1) !== 0
            || (int) ($evidence['missing_image_alt_count'] ?? -1) !== 0
            || count((array) ($evidence['rows'] ?? [])) !== self::SEO13_TARGET_COUNT) {
            throw new RuntimeException('preview_evidence_contract_mismatch');
        }

        $targets = [];
        foreach ((array) $evidence['rows'] as $row) {
            if (! is_array($row)
                || (string) ($row['authenticated_preview_status'] ?? '') !== 'passed'
                || (int) ($row['rendered_h1_count'] ?? 0) !== 1
                || ($row['visible_quick_answer'] ?? false) !== true
                || ($row['visible_faq'] ?? false) !== true
                || ($row['visible_references'] ?? false) !== true) {
                throw new RuntimeException('preview_evidence_row_failed');
            }
            $articleId = (int) ($row['article_id'] ?? 0);
            if ($articleId <= 0 || isset($targets[$articleId])) {
                throw new RuntimeException('preview_evidence_target_invalid');
            }
            $targets[$articleId] = $row;
        }
        ksort($targets);

        return $targets;
    }

    /**
     * @param  array<string,mixed>  $row
     * @param  array<string,mixed>|null  $lock
     * @return list<array<string,mixed>>
     */
    private function previewLockErrors(array $row, ?array $lock): array
    {
        if ($lock === null) {
            return [$this->issue('preview_evidence', 'preview_evidence_target_missing', 'Article is missing from the authenticated-preview evidence.')];
        }

        $errors = [];
        foreach ([
            'article_id' => 'article_id',
            'locale' => 'locale',
            'slug' => 'slug',
            'working_revision_id' => 'working_revision_id',
            'working_revision_title_hash' => 'title_sha256',
            'working_revision_body_hash' => 'body_sha256',
        ] as $rowField => $lockField) {
            if ((string) ($row[$rowField] ?? '') !== (string) ($lock[$lockField] ?? '')) {
                $errors[] = $this->issue(
                    "preview_evidence.{$rowField}",
                    "preview_evidence_{$rowField}_mismatch",
                    "Live {$rowField} does not match the authenticated-preview evidence.",
                );
            }
        }

        return $errors;
    }

    private function deterministicHash(mixed $value): string
    {
        return hash(
            'sha256',
            (string) json_encode(
                $this->sortRecursively($value),
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
            )
        );
    }

    private function sortRecursively(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map(fn (mixed $item): mixed => $this->sortRecursively($item), $value);
        }

        ksort($value);
        foreach ($value as $key => $item) {
            $value[$key] = $this->sortRecursively($item);
        }

        return $value;
    }

    private function safeBatchFailure(Throwable $exception): string
    {
        $knownFailure = match ($exception->getMessage()) {
            'locked_preflight_failed',
            'locked_preflight_state_drift',
            'locked_revision_set_drift',
            'post_promotion_preflight_failed',
            'post_promotion_target_set_drift',
            'post_promotion_revision_readback_failed',
            'post_promotion_hold_drift',
            'post_promotion_seo_readback_failed',
            'previous_revision_not_stale',
            'published_provenance_review_record_missing',
            'published_provenance_exact_review_evidence_missing',
            'reviewed_counterpart_not_current',
            'reviewed_counterpart_requires_body_only' => $exception->getMessage(),
            default => null,
        };

        if (is_string($knownFailure)) {
            return $knownFailure;
        }

        return match (true) {
            $exception instanceof QueryException => 'atomic_batch_database_failed',
            $exception instanceof \InvalidArgumentException => 'atomic_batch_validation_failed',
            default => 'atomic_batch_runtime_failed',
        };
    }

    private function positiveIntOption(string $option): int
    {
        $value = $this->option($option);

        return is_numeric($value) ? max(0, (int) $value) : 0;
    }

    private function delegatedExistingReviewBlocker(Article $article, ArticleTranslationRevision $revision, bool $lock = false): ?string
    {
        $attestations = app(CmsEditorialReviewAttestationService::class);
        if (! $attestations->requiresDelegatedArticleApproval($revision)) {
            return null;
        }
        if ($this->option('remove-related-test-cta') !== null) {
            return 'delegated_existing_review_body_only_option_conflict';
        }
        if ($this->option('expected-article-state-sha256') === null || ! $attestations->hasCurrentDelegatedApproval($article, $revision)) {
            return 'delegated_existing_review_snapshot_or_evidence_missing';
        }
        try {
            app(DelegatedBlogReview::class)->assertCurrentExistingApproval($article, $revision, $lock);
        } catch (\DomainException $exception) {
            return $exception->getMessage();
        }
        if (! $article->isSourceArticle()) {
            $preflight = app(ArticleTranslationWorkflowService::class)->preflight($article);
            if (! $preflight['ok']) {
                return 'delegated_existing_review_source_ineligible: '.implode(', ', $preflight['blockers']);
            }
        }

        return null;
    }

    private function expectedConfirmation(int $articleId, int $workingRevisionId): string
    {
        return "I explicitly approve Codex to promote article id {$articleId} working revision {$workingRevisionId} after preflight passes.";
    }

    /**
     * @return array<string,mixed>
     */
    /** Body-only publication still requires the native editor state snapshot. */
    private function isLockedBodyOnlyUpdate(
        Article $article,
        ?ArticleTranslationRevision $working,
        ?ArticleEditorialPackageImport $import,
        int $publishedRevisionId,
    ): bool {
        return preg_match('/^[a-f0-9]{64}$/D', (string) $this->option('expected-article-state-sha256')) === 1
            && app(ArticlePublishService::class)->isBodyOnlyUpdate($article, $working, $import, $publishedRevisionId);
    }

    private function preflight(
        int $articleId,
        int $workingRevisionId,
        int $currentPublishedRevisionId,
        bool $afterPromotion = false,
        ?array $identityLock = null,
        bool $claimWarningAcknowledged = false,
    ): array {
        $article = Article::query()
            ->withoutGlobalScopes()
            ->with(['workingRevision', 'publishedRevision', 'seoMeta'])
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

        $workingRevision = ArticleTranslationRevision::query()
            ->withoutGlobalScopes()
            ->whereKey($workingRevisionId)
            ->first();
        $seoMeta = $article->seoMeta instanceof ArticleSeoMeta ? $article->seoMeta : null;
        $import = ArticleEditorialPackageImport::query()
            ->withoutGlobalScopes()
            ->where('article_id', $articleId)
            ->latest('id')
            ->first();

        $expectedTranslationGroupId = trim((string) ($identityLock['translation_group_id'] ?? $this->option('translation-group-id')));
        $expectedLocale = trim((string) ($identityLock['locale'] ?? ''));
        $expectedSlug = trim((string) ($identityLock['slug'] ?? $this->option('expected-slug')));
        $expectedCanonical = trim((string) ($identityLock['canonical'] ?? $this->option('expected-canonical')));
        $bodyHash = $workingRevision instanceof ArticleTranslationRevision
            ? $this->bodyHash((string) $workingRevision->content_md)
            : '';
        $claimStatus = (string) data_get($import?->claim_result_json, 'status', '');
        $claimMatches = is_array(data_get($import?->claim_result_json, 'matches'))
            ? (array) data_get($import?->claim_result_json, 'matches')
            : [];
        $mediaStatus = (string) data_get($import?->media_json, 'status', '');
        $referencesStatus = (string) data_get($import?->references_json, 'status', '');
        $graphStatus = (string) data_get($import?->graph_json, 'status', '');
        $answerSurfaceStatus = (string) data_get($import?->answer_surface_json, 'status', '');

        $errors = [];
        $warnings = [];
        $bodyOnly = $this->isLockedBodyOnlyUpdate($article, $workingRevision, $import, $currentPublishedRevisionId);
        if (! $afterPromotion && $workingRevision instanceof ArticleTranslationRevision
            && ! ArticleSourceTargetSnapshot::boundPublishedSourceIsCurrent($article, $workingRevision)) {
            $errors[] = $this->issue('source_guard', 'published_translation_source_drift', 'The bound published source changed before promotion.');
        }
        if (! $afterPromotion && $workingRevision instanceof ArticleTranslationRevision
            && ($blocker = $this->delegatedExistingReviewBlocker($article, $workingRevision)) !== null) {
            $errors[] = $this->issue('working_revision.review', 'delegated_existing_review_blocked', $blocker);
        }
        if (! $afterPromotion && $this->option('expected-article-state-sha256') !== null) {
            try {
                ArticleSourceTargetSnapshot::assertPublicationHash($article, (string) $this->option('expected-article-state-sha256'));
            } catch (Throwable $exception) {
                $errors[] = $this->issue('article', 'article_state_snapshot_mismatch', $exception->getMessage());
            }
        }

        if ((string) $article->status !== 'published' || ! (bool) $article->is_public) {
            $errors[] = $this->issue('article.status', 'article_not_published_public', 'Existing-article promotion requires an already-published public article.');
        }

        if ((string) $article->lifecycle_state !== '' && in_array((string) $article->lifecycle_state, [
            Article::LIFECYCLE_ARCHIVED,
            Article::LIFECYCLE_SOFT_DELETED,
        ], true)) {
            $errors[] = $this->issue('article.lifecycle_state', 'article_lifecycle_not_publishable', 'Archived or soft-deleted articles cannot be promoted.');
        }

        if (method_exists($article, 'trashed') && $article->trashed()) {
            $errors[] = $this->issue('article.deleted_at', 'article_soft_deleted', 'Soft-deleted articles cannot be promoted.');
        }

        if ((int) ($article->published_revision_id ?? 0) !== $currentPublishedRevisionId && ! $afterPromotion) {
            $errors[] = $this->issue('published_revision_id', 'published_revision_lock_mismatch', 'Current published revision lock does not match article state.');
        }

        if ((int) ($article->working_revision_id ?? 0) !== $workingRevisionId) {
            $errors[] = $this->issue('working_revision_id', 'working_revision_lock_mismatch', 'Working revision lock does not match article state.');
        }

        if ($workingRevisionId === $currentPublishedRevisionId && ! $afterPromotion) {
            $errors[] = $this->issue('working_revision_id', 'working_revision_not_isolated', 'Working revision must be isolated from the current published revision.');
        }

        if ($expectedTranslationGroupId === '') {
            $errors[] = $this->issue('translation-group-id', 'translation_group_lock_required', 'Expected translation group lock is required.');
        } elseif ((string) $article->translation_group_id !== $expectedTranslationGroupId) {
            $errors[] = $this->issue('translation_group_id', 'translation_group_mismatch', 'Article translation group does not match expected lock.');
        }

        if ($identityLock !== null && (
            $expectedLocale === ''
            || (string) $article->locale !== $expectedLocale
            || ! $workingRevision instanceof ArticleTranslationRevision
            || (string) $workingRevision->locale !== $expectedLocale
            || ! $import instanceof ArticleEditorialPackageImport
            || (string) $import->locale !== $expectedLocale
            || ! $seoMeta instanceof ArticleSeoMeta
            || (string) $seoMeta->locale !== $expectedLocale
        )) {
            $errors[] = $this->issue('locale', 'locale_lock_mismatch', 'Article locale does not match the exact batch locale lock.');
        }

        if ($expectedSlug === '') {
            $errors[] = $this->issue('expected-slug', 'slug_lock_required', 'Expected slug lock is required.');
        } elseif ((string) $article->slug !== $expectedSlug) {
            $errors[] = $this->issue('slug', 'slug_lock_mismatch', 'Article slug does not match expected lock.');
        }

        if ($expectedCanonical === '') {
            $errors[] = $this->issue('expected-canonical', 'canonical_lock_required', 'Expected canonical lock is required.');
        } elseif (filled($seoMeta?->canonical_url)
            ? $this->canonicalPath((string) $seoMeta->canonical_url) !== $this->canonicalPath($expectedCanonical)
            : (! $bodyOnly || $expectedCanonical !== app(ArticleSeoService::class)->buildCanonicalUrl((string) $article->slug, (string) $article->locale))) {
            $errors[] = $this->issue('canonical_url', 'canonical_lock_mismatch', 'SEO canonical does not match expected lock.');
        }

        if (! $workingRevision instanceof ArticleTranslationRevision) {
            $errors[] = $this->issue('working_revision', 'working_revision_not_found', 'Working revision not found.');
        } else {
            if ((int) $workingRevision->article_id !== (int) $article->id
                || (int) $workingRevision->org_id !== (int) $article->org_id
                || (string) $workingRevision->locale !== (string) $article->locale) {
                $errors[] = $this->issue('working_revision', 'working_revision_identity_mismatch', 'Working revision does not match article identity.');
            }

            if ((string) $workingRevision->translation_group_id !== (string) $article->translation_group_id) {
                $errors[] = $this->issue('working_revision.translation_group_id', 'working_revision_translation_group_mismatch', 'Working revision translation group does not match article.');
            }

            if (! $afterPromotion && (string) $workingRevision->revision_status !== ArticleTranslationRevision::STATUS_APPROVED) {
                $errors[] = $this->issue('working_revision.revision_status', 'revision_not_editorially_approved', 'Working revision must be editorially approved before promotion.');
            }

            if ($afterPromotion && (string) $workingRevision->revision_status !== ArticleTranslationRevision::STATUS_PUBLISHED) {
                $errors[] = $this->issue('working_revision.revision_status', 'revision_not_published_after_promotion', 'Working revision should be published after promotion.');
            }

            if (! $afterPromotion && ((int) ($workingRevision->reviewed_by ?? 0) <= 0 || $workingRevision->reviewed_at === null)) {
                $errors[] = $this->issue('working_revision.review', 'revision_review_missing', 'Approved working revision must include review actor and timestamp.');
            }

            if (! $afterPromotion && $workingRevision->approved_at === null) {
                $errors[] = $this->issue('working_revision.approved_at', 'revision_approval_missing', 'Approved working revision must include approval timestamp.');
            }

            if (trim((string) $workingRevision->title) === '') {
                $errors[] = $this->issue('working_revision.title', 'revision_title_missing', 'Working revision title must be present.');
            }

            if (trim((string) $workingRevision->content_md) === '') {
                $errors[] = $this->issue('working_revision.content_md', 'revision_body_missing', 'Working revision body must be present.');
            }
        }

        if (! $import instanceof ArticleEditorialPackageImport) {
            $errors[] = $this->issue('import', 'missing_existing_update_import_gate', 'Existing-article promotion requires a latest import gate record.');
        } else {
            if ((string) $import->content_track !== 'seo_content_package_existing_article_update') {
                $errors[] = $this->issue('import.content_track', 'invalid_existing_update_content_track', 'Latest import must come from the existing-article SEO update writer.');
            }

            if (! in_array((string) $import->status, [
                ArticleEditorialPackageImport::STATUS_IMPORTED,
                ArticleEditorialPackageImport::STATUS_WARNING,
            ], true)) {
                $errors[] = $this->issue('import.status', 'invalid_import_status', 'Import gate status must be imported or warning.');
            }

            if ((string) $import->intended_status !== 'working_revision_human_review') {
                $errors[] = $this->issue('import.intended_status', 'invalid_import_intended_status', 'Existing update import must target a human-review working revision.');
            }

            if ((string) data_get($import->validation_summary_json, 'operation') !== 'update_existing_article_working_revision') {
                $errors[] = $this->issue('import.validation_summary_json.operation', 'invalid_import_operation', 'Existing update import operation does not match promotion lane.');
            }

            if (! (bool) data_get($import->validation_summary_json, 'schema_hreflang_search_hold')) {
                $errors[] = $this->issue('import.validation_summary_json.schema_hreflang_search_hold', 'missing_downstream_hold_record', 'Import gate must record schema/hreflang/search holds.');
            }

            if ($bodyHash !== '' && ! hash_equals((string) $import->body_hash, $bodyHash)) {
                $errors[] = $this->issue('body_hash', 'body_hash_mismatch', 'Working revision body hash does not match latest import gate hash.');
            }

            if ((string) data_get($import->exactness_json, 'status') !== 'passed') {
                $errors[] = $this->issue('import.exactness_json.status', 'exactness_not_passed', 'Import exactness gate must be passed.');
            }

            if ($expectedSlug !== '' && (string) $import->slug !== $expectedSlug) {
                $errors[] = $this->issue('import.slug', 'import_slug_lock_mismatch', 'Import slug does not match expected slug lock.');
            }

            if ($expectedCanonical !== ''
                && (string) data_get($import->exactness_json, 'canonical_url', $expectedCanonical) !== ''
                && $this->canonicalPath((string) data_get($import->exactness_json, 'canonical_url')) !== $this->canonicalPath($expectedCanonical)) {
                $errors[] = $this->issue('import.exactness_json.canonical_url', 'import_canonical_lock_mismatch', 'Import canonical lock does not match expected canonical.');
            }

            if (! in_array($mediaStatus, ['complete', 'unchanged_hold'], true)) {
                $errors[] = $this->issue('import.media_json.status', 'media_gate_not_acceptable', 'Existing update media status must be complete or unchanged_hold.');
            }

            if ($referencesStatus !== 'complete' && (int) $import->references_count <= 0) {
                $warnings[] = $this->issue('import.references_json.status', 'references_operator_review_hold', 'References remain under existing-article operator-review hold.');
            }

            if (! in_array($graphStatus, ['complete', 'unchanged_hold'], true)) {
                $warnings[] = $this->issue('import.graph_json.status', 'graph_operator_review_hold', 'Graph metadata remains unchanged for existing article promotion.');
            }

            if (! in_array($answerSurfaceStatus, ['complete', 'visible_only'], true)) {
                $warnings[] = $this->issue('import.answer_surface_json.status', 'answer_surface_visible_only_hold', 'Answer surface remains visible-only for existing article promotion.');
            }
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

            if (! $claimWarningAcknowledged && (int) $this->positiveIntOption('ack-claim-warning') !== $articleId) {
                $errors[] = $this->issue('claim', 'claim_warning_ack_required', 'Boundary-context claim warnings must be explicitly acknowledged for this article.');
            }
        }

        if (! $bodyOnly && (trim((string) $article->cover_image_url) === '' || trim((string) $article->cover_image_alt) === '')) {
            $errors[] = $this->issue('cover_image', 'cover_image_or_alt_missing', 'Article cover image URL and alt text must be present.');
        }

        if (! $article->category) {
            $errors[] = $this->issue('category', 'category_missing', 'Article category must be present.');
        }

        if (! $bodyOnly && $article->tags->count() <= 0) {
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

        if (! $bodyOnly && ! $seoMeta instanceof ArticleSeoMeta) {
            $errors[] = $this->issue('seo', 'seo_meta_missing', 'SEO meta must be present.');
        } elseif (! $bodyOnly) {
            foreach (['seo_title', 'seo_description', 'canonical_url', 'og_image_url'] as $field) {
                if (trim((string) $seoMeta->{$field}) === '') {
                    $errors[] = $this->issue("seo.{$field}", 'seo_field_missing', "SEO field {$field} must be present.");
                }
            }

            $preservesHeldNoindex = $identityLock === null
                && filled($this->option('expected-article-state-sha256'))
                && ! (bool) $article->is_indexable
                && ! (bool) $seoMeta->is_indexable
                && ! (bool) $article->sitemap_eligible
                && ! (bool) $article->llms_eligible
                && in_array((string) $seoMeta->robots, ['noindex,follow', 'noindex,nofollow'], true);
            if ((! (bool) $article->is_indexable || (string) $seoMeta->robots !== 'index,follow') && ! $preservesHeldNoindex) {
                $errors[] = $this->issue('indexability', 'existing_article_not_indexable', 'Existing SEO article must already be indexable before promotion.');
            }
        }

        try {
            app(ArticlePublishService::class)->assertIndependentCandidateTags($article, $workingRevision);
        } catch (RuntimeException $exception) {
            $errors[] = $this->issue('tags', 'independent_candidate_tags_drift', $exception->getMessage());
        }

        $editorialCompleteness = $this->editorialCompleteness(
            $article,
            $workingRevision,
            $this->hasPublishedSummaryRepairLock() ? $currentPublishedRevisionId : null,
            $afterPromotion,
        );
        foreach ((array) $editorialCompleteness['issues'] as $issue) {
            if (is_array($issue)) {
                $errors[] = $issue;
            }
        }
        $readerFacingText = implode("\n", [
            (string) ($workingRevision?->title ?? ''),
            (string) ($workingRevision?->excerpt ?? ''),
            (string) ($workingRevision?->content_md ?? ''),
            (string) ($workingRevision?->seo_title ?? ''),
            (string) ($workingRevision?->seo_description ?? ''),
        ]);
        if (preg_match(ArticleBodyHeadingGuard::PRIVATE_ROUTE_PATTERN, $readerFacingText) === 1) {
            $errors[] = $this->issue(
                'working_revision.private_url_guard',
                'private_route_found_in_working_revision',
                'Private routes are forbidden in the promoted working revision.',
            );
        }
        if (preg_match(ArticleBodyHeadingGuard::SENSITIVE_QUERY_PATTERN, $readerFacingText) === 1) {
            $errors[] = $this->issue(
                'working_revision.private_url_guard',
                'sensitive_query_key_found_in_working_revision',
                'Sensitive query keys are forbidden in the promoted working revision.',
            );
        }

        return [
            'article_id' => (int) $article->id,
            'locale' => (string) $article->locale,
            'slug' => (string) $article->slug,
            'translation_group_id' => (string) $article->translation_group_id,
            'canonical_url' => (string) ($seoMeta?->canonical_url ?? ''),
            'status' => (string) $article->status,
            'is_public' => (bool) $article->is_public,
            'is_indexable' => (bool) $article->is_indexable,
            'sitemap_eligible' => (bool) $article->sitemap_eligible,
            'llms_eligible' => (bool) $article->llms_eligible,
            'published_revision_id' => $article->published_revision_id !== null ? (int) $article->published_revision_id : null,
            'current_published_revision_id' => $currentPublishedRevisionId,
            'working_revision_id' => $workingRevisionId,
            'working_revision_status' => $workingRevision?->revision_status,
            'working_revision_body_hash' => $bodyHash,
            'working_revision_title_hash' => $this->textHash((string) ($workingRevision?->title ?? '')),
            'working_revision_excerpt_hash' => $this->textHash((string) ($workingRevision?->excerpt ?? '')),
            'working_revision_seo_title_hash' => $this->textHash((string) ($workingRevision?->seo_title ?? '')),
            'working_revision_seo_description_hash' => $this->textHash((string) ($workingRevision?->seo_description ?? '')),
            'seo_title_hash' => $this->textHash((string) ($seoMeta?->seo_title ?? '')),
            'seo_description_hash' => $this->textHash((string) ($seoMeta?->seo_description ?? '')),
            'seo_schema_hash' => $this->jsonHash($seoMeta?->schema_json),
            'seo_schema_hold_hash' => $this->jsonHash(ArticleReviewedCounterpartService::withoutBinding($seoMeta?->schema_json)),
            'seo_robots' => (string) ($seoMeta?->robots ?? ''),
            'import_id' => $import?->id,
            'import_status' => $import?->status,
            'import_content_track' => $import?->content_track,
            'claim_status' => $claimStatus,
            'claim_warning_acknowledged' => $claimWarningAcknowledged
                || (int) $this->positiveIntOption('ack-claim-warning') === $articleId,
            'media_status' => $mediaStatus,
            'references_status' => $referencesStatus,
            'references_count' => (int) ($import?->references_count ?? 0),
            'graph_status' => $graphStatus,
            'answer_surface_status' => $answerSurfaceStatus,
            'editorial_completeness' => $editorialCompleteness,
            'after_promotion' => $afterPromotion,
            'ok' => $errors === [],
            'warnings' => $warnings,
            'errors' => $errors,
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function editorialCompleteness(
        Article $article,
        ?ArticleTranslationRevision $workingRevision,
        ?int $publishedSummaryBaselineId = null,
        bool $afterPromotion = false,
    ): array {
        return $this->editorialCompletenessGate->inspect(
            (string) $article->locale,
            (string) ($workingRevision?->content_md ?? ''),
            [
                'working_revision.title' => (string) ($workingRevision?->title ?? ''),
                'working_revision.excerpt' => (string) ($workingRevision?->excerpt ?? ''),
                'working_revision.content_md' => (string) ($workingRevision?->content_md ?? ''),
                'working_revision.seo_title' => (string) ($workingRevision?->seo_title ?? ''),
                'working_revision.seo_description' => (string) ($workingRevision?->seo_description ?? ''),
            ],
            $this->publishedSummariesForRepair($article, $workingRevision, $publishedSummaryBaselineId, $afterPromotion),
        );
    }

    private function hasPublishedSummaryRepairLock(): bool
    {
        return preg_match('/^[a-f0-9]{64}$/D', (string) $this->option('expected-article-state-sha256')) === 1
            && ! filled($this->option('batch'))
            && ! filled($this->option('blog-v1-file'))
            && $this->option('remove-related-test-cta') === null;
    }

    /**
     * @return array<string,string|null>
     */
    private function publishedSummariesForRepair(
        Article $article,
        ?ArticleTranslationRevision $working,
        ?int $publishedSummaryBaselineId,
        bool $afterPromotion,
    ): array {
        if (! $working instanceof ArticleTranslationRevision || $publishedSummaryBaselineId === null) {
            return [];
        }

        // Closeout uses the original publication because the pointer has already advanced.
        $published = $afterPromotion
            ? ArticleTranslationRevision::query()->withoutGlobalScopes()->find($publishedSummaryBaselineId)
            : $article->publishedRevision;

        if (! $published instanceof ArticleTranslationRevision
            || (int) $published->id !== $publishedSummaryBaselineId
            || (int) $published->article_id !== (int) $article->id
            || (int) $published->org_id !== (int) $article->org_id
            || $published->locale !== $article->locale
            || $published->translation_group_id !== $article->translation_group_id) {
            return [];
        }

        $validPublication = ! $afterPromotion
            ? $published->isPubliclyReadableForArticle($article)
            : $published->revision_status === ArticleTranslationRevision::STATUS_STALE
                && (int) $article->published_revision_id === (int) $working->id;
        if (! $validPublication
            || $published->only(['title', 'content_md', 'seo_title']) !== $working->only(['title', 'content_md', 'seo_title'])) {
            return [];
        }

        return [
            'working_revision.excerpt' => $published->excerpt,
            'working_revision.seo_description' => $published->seo_description,
        ];
    }

    private function assertEditorialCompleteness(
        Article $article,
        ArticleTranslationRevision $workingRevision,
        ?int $publishedSummaryBaselineId = null,
    ): void {
        $result = $this->editorialCompleteness($article, $workingRevision, $publishedSummaryBaselineId);
        if ((bool) $result['ok']) {
            return;
        }

        $codes = array_values(array_filter(array_column((array) $result['issues'], 'code'), 'is_string'));

        throw new RuntimeException('editorial completeness failed: '.implode(',', $codes));
    }

    /**
     * @return list<string>
     */
    private function requiredHoldOptions(): array
    {
        $options = ['schema-hold', 'hreflang-hold', 'search-hold', 'no-revalidation', 'no-sitemap', 'no-llms'];

        return (bool) $this->option('revalidate-after-commit')
            ? array_values(array_diff($options, ['no-revalidation'])) : $options;
    }

    /**
     * @return array<string,bool>
     */
    private function holdFlags(): array
    {
        $flags = [];
        foreach ($this->requiredHoldOptions() as $option) {
            $flags[$option] = (bool) $this->option($option);
        }

        return $flags;
    }

    private function bodyHash(string $body): string
    {
        return hash('sha256', preg_replace("/\r\n?/", "\n", trim($body)));
    }

    private function textHash(string $value): string
    {
        return hash('sha256', preg_replace("/\r\n?/", "\n", trim($value)));
    }

    private function jsonHash(mixed $value): string
    {
        return hash(
            'sha256',
            (string) json_encode(
                $value,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
            )
        );
    }

    private function canonicalPath(string $canonical): string
    {
        $canonical = trim($canonical);
        if ($canonical === '') {
            return '';
        }

        $path = (string) (parse_url($canonical, PHP_URL_PATH) ?: $canonical);
        $path = '/'.ltrim($path, '/');

        return $path === '/' ? $path : rtrim($path, '/');
    }

    /**
     * @param  array<string,mixed>  $plan
     */
    private function logPromotion(AuditLogger $auditLogger, Article $article, array $plan, string $confirmation): void
    {
        $auditLogger->log(
            Request::create('/ops/articles/promote-existing-working-revision', 'POST'),
            'codex_controlled_existing_article_working_revision_promotion',
            'article',
            (string) $article->id,
            [
                'confirmation_sha256' => hash('sha256', $confirmation),
                'article_id' => (int) $article->id,
                'slug' => (string) $article->slug,
                'locale' => (string) $article->locale,
                'working_revision_id' => (int) ($plan['working_revision_id'] ?? 0),
                'previous_published_revision_id' => (int) ($plan['current_published_revision_id'] ?? 0),
                'new_published_revision_id' => (int) ($article->published_revision_id ?? 0),
                'body_hash' => (string) ($plan['working_revision_body_hash'] ?? ''),
                'import_id' => (int) ($plan['import_id'] ?? 0),
                'claim_status' => (string) ($plan['claim_status'] ?? ''),
                'hold_flags' => $this->holdFlags(),
                'preview_approved' => (bool) $this->option('preview-approved'),
                'preserved_og_title' => (bool) $this->option('preserve-og-title'),
                'removed_related_test_cta' => $this->option('remove-related-test-cta'),
                'source' => 'controlled_existing_article_working_revision_promotion',
            ],
            reason: 'controlled_existing_article_working_revision_promotion',
            result: 'success',
        );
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
        $this->line('execute='.(($summary['execute'] ?? false) ? '1' : '0'));
        $this->line('action='.(string) ($summary['action'] ?? ''));
        $this->line('article_id='.(string) ($summary['article_id'] ?? ''));
        $this->line('working_revision_id='.(string) ($summary['working_revision_id'] ?? ''));
        $this->line('current_published_revision_id='.(string) ($summary['current_published_revision_id'] ?? ''));
        $this->line('expected_confirmation='.(string) ($summary['expected_confirmation'] ?? ''));
        $this->line('promoted_article_id='.(string) ($summary['promoted_article_id'] ?? ''));
        $this->line('errors_count='.(string) count((array) ($summary['errors'] ?? [])));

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
