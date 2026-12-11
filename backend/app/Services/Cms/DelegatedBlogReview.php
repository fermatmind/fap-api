<?php

declare(strict_types=1);

namespace App\Services\Cms;

use App\Filament\Ops\Support\EditorialReviewAudit;
use App\Filament\Ops\Support\EditorialReviewChecklist;
use App\Models\AdminUser;
use App\Models\Article;
use App\Models\ArticleEditorialPackageImport;
use App\Models\ArticleTranslationRevision;
use App\Models\AuditLog;
use App\Models\EditorialReview;
use App\Services\ReviewGovernance\ReviewAttestationCanonicalizer;
use App\Services\ReviewGovernance\ReviewAttestationFactory;
use App\Services\ReviewGovernance\ReviewAttestationSchema;
use App\Services\ReviewGovernance\ReviewAttestationService;
use App\Support\ArticleSourceTargetSnapshot;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * @review-surface article
 * @review-surface editorial_review
 */
final readonly class DelegatedBlogReview
{
    public function __construct(
        private ArticleTranslationWorkflowService $workflow,
        private CmsEditorialReviewAttestationService $cmsAttestations,
        private ReviewAttestationFactory $factory,
        private ReviewAttestationCanonicalizer $canonicalizer,
        private ReviewAttestationService $attestations,
    ) {}

    /**
     * The registered key authenticates the delegate, whose signature covers the exact
     * reviewed inputs. The packet schema selects first publication or a locked body update.
     */
    public function run(string $bytes, string $signature, bool $apply, ?string $operatorEvidence = null): array
    {
        $delegate = (int) config('review_governance.delegated_blog.admin_user_id');
        $owner = (int) config('review_governance.solo_owner_admin_user_id');
        $key = base64_decode((string) config('review_governance.delegated_blog.public_key'), true);
        $signature = base64_decode(trim($signature), true);
        if (! $this->cmsAttestations->usesSoloOwnerMode() || $owner <= 0 || $delegate <= 0 || $delegate === $owner
            || ! is_string($key) || strlen($key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            || ! is_string($signature) || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES
            || ! sodium_crypto_sign_verify_detached($signature, $bytes, $key)) {
            throw new DomainException('delegated_blog_review_signature_or_grant_invalid');
        }

        $packet = json_decode($bytes, true, 32, JSON_THROW_ON_ERROR);
        $existing = ($packet['schema'] ?? null) === 'fermatmind.cms_delegated_existing_blog_review.v1';
        if (! is_array($packet) || (! $existing && ($packet['schema'] ?? null) !== 'fermatmind.cms_delegated_blog_review.v1')
            || ($packet['environment'] ?? null) !== app()->environment()
            || ($packet['delegated_admin_id'] ?? null) !== $delegate
            || ($packet['granting_admin_id'] ?? null) !== $owner
            || ! is_array($packet['pages'] ?? null) || ! array_is_list($packet['pages'])
            || count($packet['pages']) < 1 || count($packet['pages']) > 30) {
            throw new DomainException('delegated_blog_review_packet_invalid');
        }

        if ($existing && ($operatorEvidence === null || $operatorEvidence === '')) {
            throw new DomainException('delegated_existing_blog_review_operator_evidence_required');
        }
        $rows = [];
        foreach ($packet['pages'] as $page) {
            $id = $page['article_id'] ?? null;
            if (! is_array($page) || ! is_int($id) || $id <= 0 || isset($rows[$id])
                || ! is_int($page['revision_id'] ?? null) || $page['revision_id'] <= 0
                || ! is_int($page['source_revision_id'] ?? null) || $page['source_revision_id'] < 0
                || ! is_string($page['slug'] ?? null)
                || ! in_array($page['locale'] ?? null, ArticleSourceTargetSnapshot::TRANSLATION_TARGET_LOCALES, true)
                || ($page['independent_verdict'] ?? null) !== 'GO') {
                throw new DomainException('delegated_blog_review_target_invalid');
            }
            foreach (['frozen_sha256', 'independent_evidence_sha256', 'body_sha256', 'publication_state_sha256'] as $field) {
                if (! is_string($page[$field] ?? null) || preg_match('/\A[a-f0-9]{64}\z/', $page[$field]) !== 1) {
                    throw new DomainException('delegated_blog_review_digest_invalid');
                }
            }
            if ($existing && (! is_int($page['published_revision_id'] ?? null) || $page['published_revision_id'] <= 0
                || ! is_string($page['review_state_sha256'] ?? null)
                || preg_match('/\A[a-f0-9]{64}\z/', $page['review_state_sha256']) !== 1
                || ($page['protection_verdict'] ?? null) !== 'CLEARED'
                || ! hash_equals($page['body_sha256'], $page['frozen_sha256']))) {
                throw new DomainException('delegated_existing_blog_review_scope_invalid');
            }
            if ($existing) {
                $this->assertIndependentReview($page, $operatorEvidence);
            }
            $rows[$id] = $page;
        }
        ksort($rows);

        return DB::transaction(function () use ($rows, $owner, $delegate, $bytes, $key, $apply, $existing): array {
            $active = AdminUser::query()->whereIn('id', [$owner, $delegate])->where('is_active', 1)
                ->orderBy('id')->when($apply, fn ($query) => $query->lockForUpdate())->get(['id'])->count();
            if ($active !== 2) {
                throw new DomainException('delegated_blog_review_actor_inactive');
            }

            $targets = [];
            foreach ($rows as $id => $row) {
                $targets[$id] = $this->target($row, $owner, $delegate, $apply, $existing);
            }

            $result = [];
            foreach ($targets as $id => [$article, $revision, $review]) {
                if ($apply) {
                    $this->record($rows[$id], $article, $revision, $review, $owner, $delegate, hash('sha256', $bytes), hash('sha256', $key), $existing);
                }
                $result[] = ['article_id' => $id, 'revision_id' => (int) $revision->id, 'approved' => $apply];
            }

            return $result;
        }, 3);
    }

    private function target(array $row, int $owner, int $delegate, bool $lock, bool $existing): array
    {
        $article = Article::withoutGlobalScopes()->where('org_id', 0)->whereKey($row['article_id'])
            ->when($lock, fn ($query) => $query->lockForUpdate())->first();
        if (! $article || $article->trashed()
            || ($existing
                ? (! $article->is_public || $article->status !== 'published'
                    || (int) $article->published_revision_id !== $row['published_revision_id'])
                : ($article->is_public || $article->published_revision_id
                    || ! in_array($article->status, ['draft', 'review_pending'], true)))
            || $article->locale !== $row['locale'] || $article->slug !== $row['slug']
            || (int) $article->working_revision_id !== $row['revision_id']) {
            throw new DomainException($existing ? 'delegated_existing_blog_review_revision_drift' : 'delegated_blog_review_draft_drift');
        }
        ArticleSourceTargetSnapshot::assertPublicationHash($article, $row['publication_state_sha256'], $lock);
        $article->load(['workingRevision', 'seoMeta', 'sourceCanonical.publishedRevision']);
        $revision = $article->workingRevision;
        $meta = data_get($article->seoMeta?->schema_json, 'editorial_package_v1', []);
        if (! $revision instanceof ArticleTranslationRevision || $revision->revision_status !== ArticleTranslationRevision::STATUS_HUMAN_REVIEW
            || (int) $revision->org_id !== 0 || (int) $revision->article_id !== (int) $article->id
            || ($revision->reviewed_by && (int) $revision->reviewed_by !== $delegate)
            || (! $existing && (($meta['content_track'] ?? null) !== 'editorial_journal'
                || ($meta['sensitivity_level'] ?? null) !== 'normal'))
            || ! hash_equals($row['body_sha256'], hash('sha256', (string) $revision->content_md))
            || EditorialReviewChecklist::missing('article', $article) !== []) {
            throw new DomainException('delegated_blog_review_ineligible');
        }
        if ($existing) {
            if (! hash_equals($row['review_state_sha256'], ArticleSourceTargetSnapshot::publicationHash($article, $lock, delegatedBodyReview: true))) {
                throw new DomainException('delegated_existing_blog_review_state_drift');
            }
            $this->assertExistingBodyUpdate($article, $revision, $meta, $lock);
        }
        if ($existing && ! $article->isSourceArticle()) {
            $guard = data_get($revision->authority_metadata_json, 'published_translation_source_v1');
            if (! is_array($guard)) {
                throw new DomainException('delegated_existing_blog_review_source_binding_missing');
            }
            if (($row['independent_review']['source_version_hash'] ?? null) !== ($guard['hash'] ?? null)) {
                throw new DomainException('delegated_existing_blog_review_independent_source_mismatch');
            }
        }
        if ($article->isSourceArticle() ? $row['source_revision_id'] !== 0
            : ((int) $article->sourceCanonical?->published_revision_id !== $row['source_revision_id']
                || ! ArticleSourceTargetSnapshot::boundPublishedSourceIsCurrent($article, $revision, $lock))) {
            throw new DomainException('delegated_blog_review_source_drift');
        }

        if (! $article->isSourceArticle()) {
            $workflow = $this->workflow->preflight($article);
            if (! $workflow['ok']) {
                throw new DomainException($existing
                    ? 'delegated_existing_blog_review_source_ineligible: '.implode(', ', $workflow['blockers'])
                    : 'delegated_blog_review_source_drift');
            }
        }

        $review = EditorialReview::withoutGlobalScopes()->where('org_id', 0)->where('content_type', 'article')
            ->where('content_id', $article->id)->when($lock, fn ($query) => $query->lockForUpdate())->first();
        if ($review && (
            ! in_array($review->workflow_state, [EditorialReviewAudit::STATE_READY, EditorialReviewAudit::STATE_IN_REVIEW], true)
            || ! in_array((int) $review->owner_admin_user_id, [0, $owner], true)
            || ! in_array((int) $review->reviewer_admin_user_id, [0, $owner, $delegate], true)
            || ($review->workflow_state === EditorialReviewAudit::STATE_IN_REVIEW
                && ($review->last_transition_at === null || $review->last_transition_at < $article->updated_at))
        )) {
            throw new DomainException('delegated_blog_review_workflow_not_current');
        }

        return [$article, $revision, $review];
    }

    private function assertIndependentReview(array $row, string $operatorEvidence): void
    {
        $review = $row['independent_review'] ?? null;
        $artifact = is_string($row['independent_artifact_base64'] ?? null)
            ? base64_decode($row['independent_artifact_base64'], true) : false;
        $record = json_decode($operatorEvidence, true, 16);
        $exactTarget = collect(is_array($record['targets'] ?? null) ? $record['targets'] : [])
            ->contains(static fn ($target) => is_array($target)
                && ($target['article_id'] ?? null) === $row['article_id']
                && ($target['revision_id'] ?? null) === $row['revision_id']
                && ($target['published_revision_id'] ?? null) === $row['published_revision_id']
                && ($target['source_revision_id'] ?? null) === $row['source_revision_id']
                && ($target['source_version_hash'] ?? null) === ($review['source_version_hash'] ?? null)
                && ($target['body_sha256'] ?? null) === $row['body_sha256']
                && ($target['verdict'] ?? null) === 'GO');
        if (! is_array($review) || ! $exactTarget || ($record['reviewer'] ?? null) !== ($review['reviewer'] ?? null)
            || ($review['article_id'] ?? null) !== $row['article_id']
            || ($review['revision_id'] ?? null) !== $row['revision_id']
            || ($review['published_revision_id'] ?? null) !== $row['published_revision_id']
            || ($review['body_sha256'] ?? null) !== $row['body_sha256']
            || ($review['source_revision_id'] ?? null) !== $row['source_revision_id']
            || ($review['verdict'] ?? null) !== 'GO'
            || ! is_string($review['reviewer'] ?? null) || trim($review['reviewer']) === ''
            || ! is_string($review['artifact_sha256'] ?? null)
            || $artifact === false || ! hash_equals($operatorEvidence, $artifact)
            || ! hash_equals($review['artifact_sha256'], hash('sha256', $operatorEvidence))
            || ! hash_equals($row['independent_evidence_sha256'], hash('sha256', $this->canonicalizer->encode($review)))) {
            throw new DomainException('delegated_existing_blog_review_independent_evidence_mismatch');
        }
    }

    public function assertCurrentExistingApproval(Article $article, ArticleTranslationRevision $revision, bool $lock = false): void
    {
        $review = AuditLog::withoutGlobalScopes()
            ->where('org_id', $article->org_id)->where('actor_admin_id', $revision->reviewed_by)
            ->where('reason', 'delegated_blog_review')->where('result', 'success')
            ->where('target_type', 'article')->where('target_id', (string) $article->id)
            ->where('meta_json->revision_id', (int) $revision->id)
            ->where('meta_json->published_revision_id', (int) $article->published_revision_id)
            ->latest('id')->first();
        if (! $review
            || ! hash_equals((string) data_get($review->meta_json, 'frozen_sha256'), hash('sha256', (string) $revision->content_md))
            || ! hash_equals((string) data_get($review->meta_json, 'review_state_sha256'), ArticleSourceTargetSnapshot::publicationHash($article, $lock, delegatedBodyReview: true))) {
            throw new DomainException('delegated_existing_blog_review_approval_baseline_drift');
        }

        $workflow = EditorialReview::withoutGlobalScopes()->where('org_id', $article->org_id)
            ->where('content_type', 'article')->where('content_id', $article->id)
            ->when($lock, fn ($query) => $query->lockForUpdate())->first();
        if ($workflow?->workflow_state !== EditorialReviewAudit::STATE_APPROVED
            || (int) $workflow->reviewed_by_admin_user_id !== (int) $revision->reviewed_by) {
            throw new DomainException('delegated_existing_blog_review_workflow_not_approved');
        }

        $this->assertExistingBodyUpdate($article, $revision, (array) data_get($article->seoMeta?->schema_json, 'editorial_package_v1', []), $lock);
    }

    private function assertExistingBodyUpdate(Article $article, ArticleTranslationRevision $revision, array $meta, bool $lock): void
    {
        $seo = $article->seoMeta;
        if (! $article->is_indexable || ! $seo?->is_indexable
            || preg_match('/(?:^|[\s,;])(?:noindex|none)(?:$|[\s,;])/i', (string) $seo->robots) === 1
            || in_array($article->lifecycle_state, [Article::LIFECYCLE_ARCHIVED, Article::LIFECYCLE_SOFT_DELETED], true)
            || ($meta['legal_review_required'] ?? false) || ($meta['science_review_required'] ?? false)
            || app(ArticleReviewedCounterpartService::class)->publicationAnchor($article) !== null) {
            throw new DomainException('delegated_existing_blog_review_protected');
        }

        if (($meta['sensitivity_level'] ?? 'normal') !== 'normal'
            || ($meta['content_track'] ?? 'editorial_journal') !== 'editorial_journal') {
            $published = ArticleTranslationRevision::withoutGlobalScopes()
                ->where('org_id', $article->org_id)->where('article_id', $article->id)
                ->when($lock, fn ($query) => $query->lockForUpdate())->find($article->published_revision_id);
            $limitedGovernance = [
                ['evergreen_knowledge', 'career_sensitive'],
                ['editorial_journal', 'career_guidance_non_diagnostic'],
            ];
            if (! in_array([$meta['content_track'] ?? 'editorial_journal', $meta['sensitivity_level'] ?? 'normal'], $limitedGovernance, true)
                || ! $published
                || ! $this->isWorksheetReferralOnly($article->locale, (string) $published->content_md, (string) $revision->content_md)) {
                throw new DomainException('delegated_existing_blog_review_protected');
            }
        }

        $import = ArticleEditorialPackageImport::withoutGlobalScopes()->where('article_id', $article->id)
            ->latest('id')->when($lock, fn ($query) => $query->lockForUpdate())->first();
        if (! app(ArticlePublishService::class)->isBodyOnlyUpdate(
            $article, $revision, $import, (int) $article->published_revision_id, allowBoundSourceRefresh: true,
        ) || data_get($import?->claim_result_json, 'status') !== 'passed') {
            throw new DomainException('delegated_existing_blog_review_body_only_import_required');
        }
    }

    private function isWorksheetReferralOnly(string $locale, string $published, string $working): bool
    {
        // These localized navigation sentences add no claims. The gate also runs at promotion.
        $referrals = match ($locale) {
            'en' => [
                'After trying one course activity, use the [career exploration worksheet](https://fermatmind.com/en/career/interest-worksheet#my-worksheet) to record what you did and whether you would do it again.',
                'Use the [career exploration worksheet](https://fermatmind.com/en/career/interest-worksheet#my-worksheet) to record the small task you chose for this week and whether you would do it again.',
            ],
            'zh-TW' => [
                '試做一項課程活動後，用[職涯探索工作表](https://fermatmind.com/zh-TW/career/interest-worksheet#my-worksheet)記下做了什麼、願不願意再做一次。',
                '把本週選的小任務填進[職涯探索工作表](https://fermatmind.com/zh-TW/career/interest-worksheet#my-worksheet)，做完再記下自己願不願意重做。',
            ],
            'zh-CN' => [
                '试过一项课程活动后，用[职业探索工作表](https://fermatmind.com/zh/career/interest-worksheet#my-worksheet)记下做了什么、愿不愿意再做一次。',
                '把本周选的小任务填进[职业探索工作表](https://fermatmind.com/zh/career/interest-worksheet#my-worksheet)，做完再记下自己愿不愿意重做。',
            ],
            default => [],
        };

        $options = ['html_input' => 'strip', 'allow_unsafe_links' => false];
        $workingParts = explode("\n\n", $working);
        foreach ($referrals as $referral) {
            if (substr_count($working, $referral) !== 1 || str_contains($published, $referral)) {
                continue;
            }
            $index = array_search($referral, $workingParts, true);
            if ($index === false) {
                continue;
            }
            $restored = $workingParts;
            array_splice($restored, $index, 1);
            if (implode("\n\n", $restored) !== $published) {
                continue;
            }
            // An exact text insertion must also render as a standalone linked paragraph.
            $renderedReferral = Str::markdown($referral, $options);
            $renderedWorking = Str::markdown($working, $options);

            return substr_count($renderedWorking, $renderedReferral) === 1
                && str_replace($renderedReferral, '', $renderedWorking) === Str::markdown($published, $options);
        }

        return false;
    }

    private function record(array $row, Article $article, ArticleTranslationRevision $revision, ?EditorialReview $review, int $owner, int $delegate, string $packetHash, string $keyHash, bool $existing): void
    {
        $targets = $this->cmsAttestations->targets([
            ['surface_id' => 'article', 'record' => $article],
            ['surface_id' => 'article_translation_revision', 'record' => $revision],
        ]);
        $attestation = $this->factory->make(
            scopeType: ReviewAttestationSchema::DELEGATED_BLOG_SCOPE,
            scopeIdentity: 'article:'.$article->id.':revision:'.$revision->id.':grantor:'.$owner,
            decision: 'approved_all',
            targets: $targets,
            packageSha256: $packetHash,
            adminUserId: $delegate,
            delegatedBlog: true,
        );
        $bound = $this->attestations->bindDelegatedBlog($attestation, $targets, $packetHash);
        $this->workflow->approveEditorialWorkingRevision($article, $delegate, bindAttestation: false);
        $now = now();
        $review ??= new EditorialReview(['org_id' => 0, 'content_type' => 'article', 'content_id' => $article->id]);
        $review->forceFill([
            'owner_admin_user_id' => $owner,
            'reviewer_admin_user_id' => $delegate,
            'submitted_by_admin_user_id' => $review->submitted_by_admin_user_id ?? $delegate,
            'submitted_at' => $review->submitted_at ?? $now,
            'workflow_state' => EditorialReviewAudit::STATE_APPROVED,
            'reviewed_by_admin_user_id' => $delegate,
            'reviewed_at' => $now,
            'last_transition_at' => $now,
        ])->save();

        AuditLog::withoutGlobalScopes()->create([
            'org_id' => 0,
            'actor_admin_id' => $delegate,
            'action' => 'editorial_review_approved',
            'target_type' => 'article',
            'target_id' => (string) $article->id,
            'reason' => 'delegated_blog_review',
            'result' => 'success',
            'meta_json' => [
                'decision' => EditorialReviewAudit::STATE_APPROVED,
                'review_attestation_id' => $bound->id,
                'granting_admin_id' => $owner,
                'delegate_key_sha256' => $keyHash,
                'review_packet_sha256' => $packetHash,
                'revision_id' => (int) $revision->id,
                ...($existing ? [
                    'published_revision_id' => $row['published_revision_id'],
                    'review_state_sha256' => $row['review_state_sha256'],
                ] : []),
                'frozen_sha256' => $row['frozen_sha256'],
                'independent_evidence_sha256' => $row['independent_evidence_sha256'],
                ...($existing ? ['independent_artifact_sha256' => $row['independent_review']['artifact_sha256']] : []),
                'source_revision_id' => $row['source_revision_id'],
            ],
            'created_at' => $now,
        ]);
    }
}
