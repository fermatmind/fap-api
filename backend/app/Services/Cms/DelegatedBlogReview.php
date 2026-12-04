<?php

declare(strict_types=1);

namespace App\Services\Cms;

use App\Filament\Ops\Support\EditorialReviewAudit;
use App\Filament\Ops\Support\EditorialReviewChecklist;
use App\Models\AdminUser;
use App\Models\Article;
use App\Models\ArticleTranslationRevision;
use App\Models\AuditLog;
use App\Models\EditorialReview;
use App\Services\ReviewGovernance\ReviewAttestationFactory;
use App\Services\ReviewGovernance\ReviewAttestationSchema;
use App\Services\ReviewGovernance\ReviewAttestationService;
use App\Support\ArticleSourceTargetSnapshot;
use DomainException;
use Illuminate\Support\Facades\DB;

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
        private ReviewAttestationService $attestations,
    ) {}

    /**
     * The registered key authenticates the delegate, whose signature covers the exact
     * reviewed inputs. This endpoint approves first-publication drafts only.
     */
    public function run(string $bytes, string $signature, bool $apply): array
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
        if (! is_array($packet) || ($packet['schema'] ?? null) !== 'fermatmind.cms_delegated_blog_review.v1'
            || ($packet['environment'] ?? null) !== app()->environment()
            || ($packet['delegated_admin_id'] ?? null) !== $delegate
            || ($packet['granting_admin_id'] ?? null) !== $owner
            || ! is_array($packet['pages'] ?? null) || ! array_is_list($packet['pages'])
            || count($packet['pages']) < 1 || count($packet['pages']) > 30) {
            throw new DomainException('delegated_blog_review_packet_invalid');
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
            $rows[$id] = $page;
        }
        ksort($rows);

        return DB::transaction(function () use ($rows, $owner, $delegate, $bytes, $key, $apply): array {
            $active = AdminUser::query()->whereIn('id', [$owner, $delegate])->where('is_active', 1)
                ->orderBy('id')->when($apply, fn ($query) => $query->lockForUpdate())->get(['id'])->count();
            if ($active !== 2) {
                throw new DomainException('delegated_blog_review_actor_inactive');
            }

            $targets = [];
            foreach ($rows as $id => $row) {
                $targets[$id] = $this->target($row, $owner, $delegate, $apply);
            }

            $result = [];
            foreach ($targets as $id => [$article, $revision, $review]) {
                if ($apply) {
                    $this->record($rows[$id], $article, $revision, $review, $owner, $delegate, hash('sha256', $bytes), hash('sha256', $key));
                }
                $result[] = ['article_id' => $id, 'revision_id' => (int) $revision->id, 'approved' => $apply];
            }

            return $result;
        }, 3);
    }

    private function target(array $row, int $owner, int $delegate, bool $lock): array
    {
        $article = Article::withoutGlobalScopes()->where('org_id', 0)->whereKey($row['article_id'])
            ->when($lock, fn ($query) => $query->lockForUpdate())->first();
        if (! $article || $article->trashed() || $article->is_public || $article->published_revision_id
            || ! in_array($article->status, ['draft', 'review_pending'], true)
            || $article->locale !== $row['locale'] || $article->slug !== $row['slug']
            || (int) $article->working_revision_id !== $row['revision_id']) {
            throw new DomainException('delegated_blog_review_draft_drift');
        }
        ArticleSourceTargetSnapshot::assertPublicationHash($article, $row['publication_state_sha256'], $lock);
        $article->load(['workingRevision', 'seoMeta', 'sourceCanonical.publishedRevision']);
        $revision = $article->workingRevision;
        $meta = data_get($article->seoMeta?->schema_json, 'editorial_package_v1', []);
        if (! $revision instanceof ArticleTranslationRevision || $revision->revision_status !== ArticleTranslationRevision::STATUS_HUMAN_REVIEW
            || (int) $revision->org_id !== 0 || (int) $revision->article_id !== (int) $article->id
            || ($revision->reviewed_by && (int) $revision->reviewed_by !== $delegate)
            || ($meta['content_track'] ?? null) !== 'editorial_journal'
            || ($meta['sensitivity_level'] ?? null) !== 'normal'
            || ! hash_equals($row['body_sha256'], hash('sha256', (string) $revision->content_md))
            || EditorialReviewChecklist::missing('article', $article) !== []) {
            throw new DomainException('delegated_blog_review_ineligible');
        }
        if ($article->isSourceArticle() ? $row['source_revision_id'] !== 0
            : ((int) $article->sourceCanonical?->published_revision_id !== $row['source_revision_id']
                || ! ArticleSourceTargetSnapshot::boundPublishedSourceIsCurrent($article, $revision, $lock)
                || ! $this->workflow->preflight($article)['ok'])) {
            throw new DomainException('delegated_blog_review_source_drift');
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

    private function record(array $row, Article $article, ArticleTranslationRevision $revision, ?EditorialReview $review, int $owner, int $delegate, string $packetHash, string $keyHash): void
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
                'frozen_sha256' => $row['frozen_sha256'],
                'independent_evidence_sha256' => $row['independent_evidence_sha256'],
                'source_revision_id' => $row['source_revision_id'],
            ],
            'created_at' => $now,
        ]);
    }
}
