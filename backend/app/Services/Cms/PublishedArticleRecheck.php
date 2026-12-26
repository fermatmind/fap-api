<?php

declare(strict_types=1);

namespace App\Services\Cms;

use App\Filament\Ops\Support\ContentAccess;
use App\Models\Article;
use App\Models\ArticleTranslationRevision;
use App\Models\AuditLog;
use App\Models\ReviewAttestation;
use App\Services\Audit\AuditLogger;
use App\Support\ArticleBrandByline;
use App\Support\CanonicalTranslationPayloadHash as Hash;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Independent, post-publication responsibility. Never changes revision or pre-release approval.
 *
 * @review-surface article
 * @review-surface article_translation_revision
 */
final class PublishedArticleRecheck
{
    private const SCOPE = 'cms_article_public_recheck';

    public function __construct(private readonly CmsEditorialReviewAttestationService $adapter) {}

    private function actor(): int
    {
        $id = (int) auth((string) config('admin.guard', 'admin'))->id();
        abort_unless(ContentAccess::canReview() && ContentAccess::canRelease() && $this->adapter->isConfiguredSoloOwner($id), 403);
        abort_if(config('admin.totp.enabled', true) && (int) session('ops_admin_totp_verified_user_id', 0) !== $id, 403);

        return $id;
    }

    public function eligible(Article $a): bool
    {
        return $a->org_id === 0 && $a->is_public && $a->is_indexable && $a->status === 'published'
            && str_starts_with($a->slug, 'big-five-') && $a->published_revision_id
            && $a->author_name === ArticleBrandByline::editorialName($a->locale) && blank($a->reviewer_name);
    }

    private function packet(Article $a, ArticleTranslationRevision $r, bool $lock): array
    {
        if (! $this->eligible($a) || $r->id !== $a->published_revision_id || $r->article_id !== $a->id || $r->org_id !== $a->org_id
          || $r->locale !== $a->locale || $r->translation_group_id !== $a->translation_group_id || $r->revision_status !== 'published'
          || ! $r->published_at || $r->published_at->isFuture() || $r->created_by || $r->reviewed_by || $r->approved_at || $r->reviewed_at
          || data_get($r->authority_metadata_json, 'visible_provenance') !== null || $r->content_md !== $a->content_md) {
            throw ValidationException::withMessages(['accepted' => '当前公开版本不符合补充复核条件。']);
        }
        if (! $a->isSourceArticle()) {
            $source = $a->sourceCanonical()->where('org_id', $a->org_id)->where('translation_group_id', $a->translation_group_id)
                ->where('status', 'published')->when($lock, fn ($q) => $q->lockForUpdate())->firstOrFail();
            $origin = $source->publishedRevision()->when($lock, fn ($q) => $q->lockForUpdate())->firstOrFail();
            $binding = data_get($r->authority_metadata_json, 'published_translation_source_v1');
            if (! $source->isSourceArticle() || $origin->article_id !== $source->id || $origin->revision_status !== 'published'
                || ! $origin->source_version_hash || $origin->source_version_hash !== $r->translated_from_version_hash
                || $origin->id !== ($binding['revision_id'] ?? null) || $origin->source_version_hash !== ($binding['hash'] ?? null)) {
                throw ValidationException::withMessages(['accepted' => '译文和已发布来源不匹配。']);
            }
        }
        $citations = app(ArticlePublishedProvenanceBinder::class)->currentCitations($r, $lock);
        $resources = [['surface_id' => 'article', 'record' => $a], ['surface_id' => 'article_translation_revision', 'record' => $r]];
        $hash = Hash::hash([self::SCOPE, $a->id, $a->locale, $a->slug, $r->id, $r->published_at->toIso8601String(), $a->author_name, $r->title, $r->excerpt, hash('sha256', $r->content_md), $citations, $this->adapter->targets($resources)]);

        return [$resources, $hash, $citations, 'article:'.$a->id.':published:'.$r->id];
    }

    public function available(Article $a): bool
    {
        if (! $this->eligible($a) || $a->working_revision_id !== $a->published_revision_id) {
            return false;
        }
        try {
            $this->prepare($a);

            return $this->verified($a, $a->publishedRevision) === null;
        } catch (Throwable) {
            return false;
        }
    }

    public function prepare(Article $a): array
    {
        $this->actor();
        [, $hash,$citations] = $this->packet($a, $a->publishedRevision, false);

        return ['version' => $hash, 'evidence' => json_encode(['revision' => $a->published_revision_id, 'source' => data_get($a->publishedRevision->authority_metadata_json, 'published_translation_source_v1'), 'citations' => $citations], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)];
    }

    public function confirm(Article $selected, array $data): void
    {
        $actor = $this->actor();
        DB::transaction(function () use ($selected, $data, $actor) {
            $a = Article::withoutGlobalScopes()->lockForUpdate()->findOrFail($selected->id);
            $r = $a->publishedRevision()->lockForUpdate()->firstOrFail();
            [$resources,$hash,,$identity] = $this->packet($a, $r, true);
            if ($a->working_revision_id !== $r->id || ($data['accepted'] ?? false) !== true || ! hash_equals($hash, (string) ($data['version'] ?? '')) || $this->verified($a, $r) !== null) {
                throw ValidationException::withMessages(['accepted' => '请重新核对版本、审核状态和来源。']);
            }
            $att = $this->adapter->bindOrCreateApproved(null, self::SCOPE, $identity, $resources, $actor, $hash);
            $req = Request::create('/ops/articles/published-recheck', 'POST');
            $req->attributes->set('org_id', 0);
            app(AuditLogger::class)->log($req, 'article_public_recheck', 'article', (string) $a->id, [
                'resource_org_id' => 0, 'revision_id' => $r->id, 'attestation_id' => $att->id, 'packet_sha256' => $hash, 'preview_approved' => true,
            ], reason: self::SCOPE, result: 'success');
            if (! $this->verified($a, $r)) {
                throw ValidationException::withMessages(['accepted' => '复核证据回读失败，未保存。']);
            }
        });
    }

    public function verified(Article $a, ArticleTranslationRevision $r): ?array
    {
        try {
            if (! $this->eligible($a) || $r->created_by || $r->reviewed_by) {
                return null;
            }
            $actor = (int) config('review_governance.solo_owner_admin_user_id');
            if (! $this->adapter->isConfiguredSoloOwner($actor)) {
                return null;
            }
            $audit = AuditLog::withoutGlobalScopes()->where('action', 'article_public_recheck')->where('reason', self::SCOPE)->where('result', 'success')
                ->where('actor_admin_id', $actor)->where('target_type', 'article')->where('target_id', (string) $a->id)
                ->where('meta_json->resource_org_id', 0)->where('meta_json->revision_id', $r->id)->latest('id')->first();
            if (! $audit || data_get($audit->meta_json, 'preview_approved') !== true) {
                return null;
            }
            [$resources,$hash,$citations,$identity] = $this->packet($a, $r, false);
            if (data_get($audit->meta_json, 'packet_sha256') !== $hash) {
                return null;
            }
            $att = ReviewAttestation::query()->where('scope_type', self::SCOPE)->where('scope_identity', $identity)->where('package_sha256', $hash)
                ->where('review_mode', 'solo_owner')->where('review_source', config('review_governance.attestation.review_source'))
                ->where('decision', 'approved_all')->where('target_count', 2)->where('attested_by_admin_user_id', $actor)
                ->where('created_at', '>=', $r->published_at)->findOrFail(data_get($audit->meta_json, 'attestation_id'));
            $this->adapter->preflight($att->canonical_evidence_json, $resources, $hash);
            if ($att->targetEvidences->count() !== 2) {
                return null;
            }
            foreach ($this->adapter->targets($resources) as $t) {
                if ($att->targetEvidences->where('target_identity', $t['target_identity'])->where('target_sha256', $t['target_sha256'])->where('target_decision', 'approved')->count() !== 1) {
                    return null;
                }
            }
            $person = ['identity' => 'admin_user:'.$actor, 'label' => $a->author_name];

            return ['author' => $person + ['role' => 'editorial_author', 'authority_ref' => 'author-ledger:attestation:'.$att->id],
                'reviewer' => $person + ['role' => 'editorial_reviewer', 'authority_ref' => 'review-ledger:attestation:'.$att->id, 'review_state' => 'human_reviewed', 'reviewed_at' => $att->created_at->toIso8601String()],
                'sources' => array_map(static fn ($c) => array_diff_key($c, ['url' => true, 'body_quote' => true]), $citations)];
        } catch (Throwable) {
            return null;
        }
    }
}
