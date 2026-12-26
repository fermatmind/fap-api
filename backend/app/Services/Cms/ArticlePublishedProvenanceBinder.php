<?php

declare(strict_types=1);

namespace App\Services\Cms;

use App\Models\AdminUser;
use App\Models\Article;
use App\Models\ArticleEditorialPackageImport;
use App\Models\ArticleTranslationRevision;
use App\Models\AuditLog;
use App\Models\ReviewAttestationTargetEvidence;
use App\Services\ReviewGovernance\ReviewAttestationSchema;
use App\Support\ArticleBrandByline;
use App\Support\CanonicalTranslationPayloadHash as Hash;
use DOMDocument;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Bind existing published editorial records; never create a historical review or a text revision.
 *
 * @review-surface article
 * @review-surface article_translation_revision
 */
final class ArticlePublishedProvenanceBinder
{
    /**
     * Resolve a body-only translation rebound from its exact approval and prior
     * published provenance. The editorial author is inherited, not recorded as
     * the actor who created the new working revision.
     */
    public function delegatedReboundProvenance(Article $article, ArticleTranslationRevision $revision): ?array
    {
        $source = data_get($revision->authority_metadata_json, 'published_translation_source_v1');
        $actor = (int) $revision->reviewed_by;
        if ($article->isSourceArticle() || (int) $article->org_id !== 0 || ! is_array($source)
            || ! is_int($source['revision_id'] ?? null) || $source['revision_id'] <= 0
            || ! is_string($source['hash'] ?? null) || ! preg_match('/\A[a-f0-9]{64}\z/', $source['hash'])
            || $revision->source_version_hash !== $source['hash']
            || $revision->translated_from_version_hash !== $source['hash']
            || $actor <= 0
            || ! $revision->reviewed_at || ! $revision->approved_at || ! $revision->published_at
            || $revision->reviewed_at->gt($revision->published_at) || $revision->approved_at->gt($revision->published_at)) {
            return null;
        }

        $target = app(CmsEditorialReviewAttestationService::class)->targets([
            ['surface_id' => 'article_translation_revision', 'record' => $revision],
        ])[0];
        $audit = AuditLog::withoutGlobalScopes()->where('org_id', 0)->where('target_type', 'article')
            ->where('target_id', (string) $article->id)->where('actor_admin_id', $actor)
            ->where('action', 'editorial_review_approved')->where('reason', 'delegated_blog_review')->where('result', 'success')
            ->where('meta_json->revision_id', $revision->id)->where('meta_json->published_revision_id', $revision->supersedes_revision_id)
            ->where('meta_json->source_revision_id', $source['revision_id'])
            ->where('created_at', '>=', $revision->reviewed_at)->where('created_at', '<=', $revision->published_at)
            ->latest('id')->first();
        $owner = (int) data_get($audit?->meta_json, 'granting_admin_id');
        if (! $audit || $owner <= 0 || $owner === $actor || ! hash_equals((string) data_get($audit->meta_json, 'frozen_sha256'), hash('sha256', (string) $revision->content_md))
            || ! preg_match('/\A[a-f0-9]{64}\z/', (string) data_get($audit->meta_json, 'independent_artifact_sha256'))) {
            return null;
        }

        $approved = ReviewAttestationTargetEvidence::query()
            ->where('review_attestation_id', data_get($audit->meta_json, 'review_attestation_id'))
            ->where('target_identity', $target['target_identity'])->where('target_sha256', $target['target_sha256'])
            ->where('target_decision', 'approved')
            ->whereHas('attestation', fn ($q) => $q
                ->where('scope_type', ReviewAttestationSchema::DELEGATED_BLOG_SCOPE)
                ->where('scope_identity', 'article:'.$article->id.':revision:'.$revision->id.':grantor:'.$owner)
                ->where('review_mode', ReviewAttestationSchema::DELEGATED_BLOG_MODE)
                ->where('review_source', ReviewAttestationSchema::DELEGATED_BLOG_SOURCE)->where('decision', 'approved_all')
                ->where('attested_by_admin_user_id', $actor)->where('target_count', 2)
                ->where('package_sha256', data_get($audit->meta_json, 'review_packet_sha256')))
            ->first();
        if (! $approved) {
            return null;
        }

        $previous = $this->publishedPredecessor($revision, false);
        try {
            $ancestor = $previous ? $this->provenanceAncestor($previous, false) : null;
            $citations = $ancestor ? $this->inheritedCitations($ancestor, false) : [];
        } catch (RuntimeException) {
            return null;
        }
        $author = data_get($ancestor?->authority_metadata_json, 'visible_provenance.author');
        $sources = data_get($ancestor?->authority_metadata_json, 'visible_provenance.sources', []);
        if (! is_array($author) || ! $ancestor->created_by || ($author['identity'] ?? null) !== 'admin_user:'.$ancestor->created_by
            || ($author['label'] ?? null) !== $article->author_name || ! AdminUser::query()->whereKey($ancestor->created_by)->exists()
            || ! AdminUser::query()->whereKey($actor)->exists() || $citations === []) {
            return null;
        }

        $dom = new DOMDocument;
        $html = Str::markdown((string) $revision->content_md, ['html_input' => 'strip', 'allow_unsafe_links' => false]);
        if (! $dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            return null;
        }
        $links = [];
        foreach ($dom->getElementsByTagName('a') as $link) {
            $links[$link->getAttribute('href')] = true;
        }
        foreach ($sources as $index => &$item) {
            $citation = $citations[$index];
            $prefix = $this->citationAuthorityPrefix($citation['category']);
            $suffix = ':'.$item['source_id'];
            if ($prefix === null || ($item['label'] ?? null) !== $citation['label']
                || ($item['category'] ?? null) !== $citation['category']
                || ($item['authority_ref'] ?? null) !== $prefix.'article-revision:'.$ancestor->id.$suffix
                || ! isset($links[$citation['url']])
                || ! str_contains((string) $revision->content_md, $citation['body_quote'])) {
                return null;
            }
            $item['authority_ref'] = $prefix.'article-revision:'.$revision->id.$suffix;
        }
        unset($item);

        return [
            'author' => [...$author, 'authority_ref' => 'author-ledger:article-revision:'.$revision->id.':inherited-from:'.$ancestor->id],
            'reviewer' => ['identity' => 'admin_user:'.$actor,
                'label' => filled($article->reviewer_name) ? trim((string) $article->reviewer_name) : ArticleBrandByline::editorialName((string) $article->locale),
                'role' => 'editorial_reviewer',
                'authority_ref' => 'review-ledger:attestation:'.$approved->review_attestation_id.':target:'.$approved->id,
                'review_state' => $revision->revision_status, 'reviewed_at' => $revision->reviewed_at->toIso8601String()],
            'sources' => $sources,
        ];
    }

    /** Revalidate inherited citations against the published candidate and its own Ops approval. */
    public function inheritForPromotion(Article $article, ArticleTranslationRevision $previous): void
    {
        $revision = $article->publishedRevision;
        if (! $revision->reviewed_by || ! $revision->reviewed_at || ! $revision->approved_at
            || $revision->reviewed_at->gt($revision->published_at) || $revision->approved_at->gt($revision->published_at)) {
            throw new RuntimeException('published_provenance_review_record_missing');
        }
        $auditId = AuditLog::withoutGlobalScopes()->where('target_type', 'article')->where('target_id', (string) $article->id)
            ->where('action', 'editorial_review_approved')->where('reason', 'cms_editorial_review')->where('result', 'success')
            ->where('actor_admin_id', $revision->reviewed_by)->where('created_at', '>=', $revision->reviewed_at)
            ->whereNotNull('meta_json->review_attestation_id')->latest('id')->value('id');
        $gates = data_get($article->seoMeta?->schema_json, 'editorial_package_v1', []);
        $requiredTypes = [];
        if (str_starts_with((string) $article->slug, 'big-five-')) {
            foreach (['article_schema_enabled' => 'Article', 'breadcrumb_schema_enabled' => 'BreadcrumbList'] as $gate => $type) {
                if (($gates[$gate] ?? null) === true) {
                    $requiredTypes[] = $type;
                }
            }
        }
        if ($requiredTypes === []) {
            $this->reviewEvidence($article, $revision, $auditId, true);

            return;
        }

        $plan = $this->bindingPlan($article, [
            'body_sha256' => hash('sha256', (string) $revision->content_md),
            'editorial_review_audit_id' => $auditId,
            'citations' => $this->promotionCitations($revision, $previous, true),
            'preview_qa_acknowledged' => true, // The existing Ops promotion requires approval of the exact preview.
        ], lock: true, previous: $previous);
        $this->apply($plan);

        $jsonld = app(ArticleSeoService::class)->generateJsonLd($article, $plan['revision']);
        if (array_diff($requiredTypes, array_column($jsonld['@graph'] ?? ($jsonld ? [$jsonld] : []), '@type')) !== []) {
            throw new RuntimeException('published_provenance_schema_readback_failed');
        }
    }

    public function currentCitations(ArticleTranslationRevision $revision, bool $lock): array
    {
        $parent = $this->publishedPredecessor($revision, $lock) ?? throw new RuntimeException('published_predecessor_missing');
        $items = $this->inheritedCitations($parent, $lock);
        if (! $items || count($items) > 20) {
            throw new RuntimeException('published_provenance_citations_invalid');
        }
        foreach ($items as &$item) {
            $prefix = $this->citationAuthorityPrefix($item['category']);
            $url = $item['url'];
            $quote = $item['body_quote'];
            if (! $prefix || ! $this->publicCitationUrl($url) || blank($item['label']) || mb_strlen($item['label']) > 1000 || strlen($quote) > 15000
                || ! str_contains($quote, ']('.$url.')') || ! str_contains($quote, $item['label']) || ! str_contains((string) $revision->content_md, $quote)) {
                throw new RuntimeException('published_provenance_citation_not_in_body');
            }
            $item['source_id'] = hash('sha256', $url);
            $item['authority_ref'] = $prefix.'article-revision:'.$revision->id.':'.$item['source_id'];
        }

        return $items;
    }

    private function itemCountCorrection(ArticleTranslationRevision $revision, ArticleTranslationRevision $previous): bool
    {
        if ($revision->locale !== 'en') {
            return false;
        }
        $body = trim((string) $previous->content_md);
        foreach (['Take the 93- or 144-item MBTI-style test and read the axis percentages, not just four letters →', 'MBTI-style test (93 or 144 items)'] as $text) {
            $anchor = '['.$text.'](https://fermatmind.com/en/tests/mbti-personality-test-16-personality-types)';
            if (substr_count($body, $anchor) !== 1) {
                return false;
            }
            $body = str_replace($anchor, str_replace('93', '36', $anchor), $body);
        }

        return $body === trim((string) $revision->content_md);
    }

    private function promotionCitations(ArticleTranslationRevision $revision, ArticleTranslationRevision $previous, bool $lock): array
    {
        $items = $this->inheritedCitations($previous, $lock);
        if ($this->itemCountCorrection($revision, $previous)) {
            foreach ($items as &$item) {
                if ($item['category'] === 'product_authority' && $item['url'] === 'https://fermatmind.com/en/tests/mbti-personality-test-16-personality-types') {
                    foreach (['label', 'body_quote'] as $key) {
                        $item[$key] = str_replace('MBTI-style test (93 or 144 items)', 'MBTI-style test (36 or 144 items)', $item[$key]);
                    }
                }
            }
        }

        return $items;
    }

    private function inheritedCitations(ArticleTranslationRevision $revision, bool $lock = true): array
    {
        $revision = $this->provenanceAncestor($revision, $lock);
        $binding = data_get($revision->authority_metadata_json, 'published_provenance_binding_v1');
        $ledger = $binding['citations'] ?? [];
        $sources = data_get($revision->authority_metadata_json, 'visible_provenance.sources');
        if (! is_array($sources) || ! array_is_list($sources) || collect($sources)->contains(
            static fn ($item) => ! is_array($item) || ! is_string($item['source_id'] ?? null)
                || ! preg_match('/\A[a-f0-9]{64}\z/', $item['source_id']),
        )) {
            throw new RuntimeException('published_provenance_ancestor_drift');
        }
        $order = array_column($sources, 'source_id');
        if (($binding['revision_id'] ?? null) !== $revision->id
            || ($binding['body_sha256'] ?? null) !== hash('sha256', (string) $revision->content_md)
            || ! is_array($ledger) || count($order) !== count($ledger) || count(array_unique($order)) !== count($order)
            || array_diff($order, array_keys($ledger)) !== []) {
            throw new RuntimeException('published_provenance_ancestor_drift');
        }

        return array_map(function (string $sourceId) use ($ledger, $revision): array {
            $citation = $ledger[$sourceId];
            if (! is_array($citation) || ! is_string($citation['url'] ?? null) || ! is_string($citation['label'] ?? null)
                || ! is_string($citation['category'] ?? null) || ! is_string($citation['body_quote'] ?? null)
                || ($citation['quote_sha256'] ?? null) !== hash('sha256', (string) ($citation['body_quote'] ?? ''))
                || ! str_contains((string) $revision->content_md, (string) ($citation['body_quote'] ?? ''))
                || $sourceId !== hash('sha256', (string) ($citation['url'] ?? ''))) {
                throw new RuntimeException('published_provenance_ancestor_drift');
            }

            return Arr::only($citation, ['url', 'label', 'category', 'body_quote']);
        }, $order);
    }

    private function provenanceAncestor(ArticleTranslationRevision $revision, bool $lock): ArticleTranslationRevision
    {
        while (! is_array(data_get($revision->authority_metadata_json, 'published_provenance_binding_v1'))) {
            $revision = $this->publishedPredecessor($revision, $lock)
                ?? throw new RuntimeException('published_provenance_ancestor_required');
        }

        return $revision;
    }

    private function publishedPredecessor(ArticleTranslationRevision $revision, bool $lock): ?ArticleTranslationRevision
    {
        return ArticleTranslationRevision::withoutGlobalScopes()->whereKey($revision->supersedes_revision_id)
            ->where('id', '<', $revision->id)->where('article_id', $revision->article_id)
            ->where('org_id', $revision->org_id)->where('locale', $revision->locale)
            ->where('translation_group_id', $revision->translation_group_id)->whereNotNull('published_at')
            ->whereIn('revision_status', [ArticleTranslationRevision::STATUS_PUBLISHED, ArticleTranslationRevision::STATUS_STALE])
            ->when($lock, fn ($query) => $query->lockForUpdate())->first();
    }

    // An authenticated reviewer is not the creator of a CLI import. Only the
    // exact contextual addition may retain the previous editorial authorship.
    private function importAuthor(Article $article, ArticleTranslationRevision $revision, ArticleTranslationRevision $previous, bool $lock): ?array
    {
        $correction = $article->slug === 'big-five-personality-test-vs-mbti' && $this->itemCountCorrection($revision, $previous);
        if ((! $correction && $article->slug !== 'big-five-emotional-stability-stress-recovery-communication')
            || (int) $article->org_id !== 0 || $revision->created_by !== null
            || $revision->supersedes_revision_id !== $previous->id
            || ! $previous->created_by || $previous->revision_status !== ArticleTranslationRevision::STATUS_STALE) {
            return null;
        }
        $paragraph = match ($article->locale) {
            'zh-CN' => '读报告时，先看[神经质和压力敏感度的关系](https://fermatmind.com/zh/personality/big-five/neuroticism)，再回想当天的具体情境。',
            'en' => 'When reading a report, check [how neuroticism relates to stress sensitivity](https://fermatmind.com/en/personality/big-five/neuroticism) before interpreting one difficult day.',
            'zh-TW' => '解讀報告時，可先看[神經質與壓力敏感度的關係](https://fermatmind.com/zh-TW/personality/big-five/neuroticism)，再回想那天的情境。',
            default => null,
        };
        $body = trim((string) $revision->content_md);
        if (! $correction && (! $paragraph || substr_count($body, "\n\n".$paragraph."\n\n") !== 1
            || str_replace($paragraph."\n\n", '', $body) !== trim((string) $previous->content_md))) {
            return null;
        }
        $author = data_get($previous->authority_metadata_json, 'visible_provenance.author');
        if (($author['identity'] ?? null) !== 'admin_user:'.$previous->created_by
            || ($author['authority_ref'] ?? null) !== 'revision-author:'.$previous->id
            || ($author['role'] ?? null) !== 'editorial_author'
            || ($author['label'] ?? null) !== $article->author_name) {
            return null;
        }
        $import = ArticleEditorialPackageImport::withoutGlobalScopes()->where('article_id', $article->id)
            ->where('org_id', 0)->where('validation_summary_json->working_revision_id', $revision->id)
            ->when($lock, fn ($q) => $q->lockForUpdate())->latest('id')->first();
        // Read the published import independently of any future private draft.
        $snapshot = (clone $article)->forceFill(['working_revision_id' => $revision->id]);
        if (! app(ArticlePublishService::class)->isBodyOnlyUpdate($snapshot, $revision, $import, $previous->id, true)) {
            return null;
        }

        return [...$author, 'authority_ref' => 'author-ledger:article-revision:'.$revision->id.':inherited-from:'.$previous->id];
    }

    public function verifiedImportAuthor(Article $article, ArticleTranslationRevision $revision): ?array
    {
        $binding = data_get($revision->authority_metadata_json, 'published_provenance_binding_v1');
        if (($binding['revision_id'] ?? null) !== $revision->id
            || ($binding['body_sha256'] ?? null) !== hash('sha256', (string) $revision->content_md)
            || ! $revision->reviewed_at || ! $revision->approved_at || ! $revision->published_at
            || $revision->approved_at->gt($revision->published_at) || $revision->reviewed_at->gt($revision->published_at)) {
            return null;
        }
        $previous = $this->publishedPredecessor($revision, false);
        $author = $previous ? $this->importAuthor($article, $revision, $previous, false) : null;
        if (! $author || ! AdminUser::query()->whereKey($previous->created_by)->exists()
            || ! AdminUser::query()->whereKey($revision->reviewed_by)->exists()) {
            return null;
        }
        try {
            [, , $evidence] = $this->reviewEvidence($article, $revision, $binding['editorial_review_audit_id'] ?? null, false);
            if (($binding['review_target_evidence_id'] ?? null) !== $evidence->id
                || ($binding['review_attestation_id'] ?? null) !== $evidence->review_attestation_id
                || ! Hash::sameValue($this->promotionCitations($revision, $previous, false), $this->inheritedCitations($revision, false))) {
                return null;
            }
        } catch (RuntimeException) {
            return null;
        }

        return $author;
    }

    public function plan(Article $article, array $input, bool $lock): array
    {
        return $this->bindingPlan($article, $input, $lock);
    }

    private function bindingPlan(Article $article, array $input, bool $lock, ?ArticleTranslationRevision $previous = null): array
    {
        if (array_diff(array_keys($input), ['body_sha256', 'editorial_review_audit_id', 'citations', 'preview_qa_acknowledged']) !== []
            || ($input['preview_qa_acknowledged'] ?? null) !== true
            || ! str_starts_with((string) $article->slug, 'big-five-')
            || ! $article->is_indexable || $article->working_revision_id !== $article->published_revision_id
            || $article->author_name !== ArticleBrandByline::editorialName((string) $article->locale)) {
            throw new RuntimeException('published_provenance_scope_invalid');
        }
        $revision = ArticleTranslationRevision::withoutGlobalScopes()->whereKey($article->published_revision_id)
            ->when($lock, fn ($q) => $q->lockForUpdate())->first();
        $inherited = $revision && $previous ? $this->importAuthor($article, $revision, $previous, $lock) : null;
        if (! $revision instanceof ArticleTranslationRevision || $revision->article_id !== $article->id
            || $revision->org_id !== $article->org_id || $revision->locale !== $article->locale
            || $revision->translation_group_id !== $article->translation_group_id
            || $revision->revision_status !== ArticleTranslationRevision::STATUS_PUBLISHED
            || (! $revision->created_by && ! $inherited) || ! $revision->reviewed_by || ! $revision->reviewed_at
            || ! $revision->approved_at || ! $revision->published_at || $revision->published_at->isFuture()
            || $revision->reviewed_at->gt($revision->published_at)
            || $revision->approved_at->gt($revision->published_at)
            || ! hash_equals(hash('sha256', (string) $revision->content_md), (string) ($input['body_sha256'] ?? ''))) {
            throw new RuntimeException('published_provenance_revision_invalid');
        }
        foreach ([$revision->created_by ?? $previous?->created_by, $revision->reviewed_by] as $id) {
            if (! AdminUser::query()->whereKey($id)->exists()) {
                throw new RuntimeException('published_provenance_actor_missing');
            }
        }
        [$audit, $target, $evidence] = $this->reviewEvidence($article, $revision, $input['editorial_review_audit_id'] ?? null, $lock);
        $citations = $input['citations'] ?? null;
        if (! is_array($citations) || ! array_is_list($citations) || count($citations) < 1 || count($citations) > 20) {
            throw new RuntimeException('published_provenance_citations_invalid');
        }
        $sources = [];
        $ledger = [];
        foreach ($citations as $citation) {
            if (! is_array($citation) || array_diff(array_keys($citation), ['url', 'label', 'category', 'body_quote']) !== []) {
                throw new RuntimeException('published_provenance_citation_invalid');
            }
            $url = $citation['url'] ?? '';
            $label = $citation['label'] ?? '';
            $quote = $citation['body_quote'] ?? '';
            $category = $citation['category'] ?? '';
            $prefix = is_string($category) ? $this->citationAuthorityPrefix($category) : null;
            if (! is_string($url) || ! is_string($label) || ! is_string($quote) || $prefix === null
                || trim($label) === '' || mb_strlen($label) > 1000 || strlen($quote) > 15000
                || ! $this->publicCitationUrl($url) || ! str_contains($quote, ']('.$url.')')
                || ! str_contains($quote, $label) || ! str_contains((string) $revision->content_md, $quote)) {
                throw new RuntimeException('published_provenance_citation_not_in_body');
            }
            $id = hash('sha256', $url);
            if (isset($ledger[$id])) {
                throw new RuntimeException('published_provenance_duplicate_citation');
            }
            $sources[] = ['source_id' => $id, 'label' => $label, 'category' => $category,
                'authority_ref' => $prefix.'article-revision:'.$revision->id.':'.$id];
            $ledger[$id] = [...$citation, 'quote_sha256' => hash('sha256', $quote)];
        }
        $reviewerLabel = filled($article->reviewer_name)
            ? trim((string) $article->reviewer_name) : ArticleBrandByline::editorialName((string) $article->locale);
        $provenance = [
            'author' => $inherited ?? ['identity' => 'admin_user:'.$revision->created_by, 'label' => $article->author_name,
                'role' => 'editorial_author', 'authority_ref' => 'revision-author:'.$revision->id],
            'reviewer' => ['identity' => 'admin_user:'.$revision->reviewed_by, 'label' => $reviewerLabel,
                'role' => 'editorial_reviewer', 'authority_ref' => 'review-ledger:attestation:'.$evidence->review_attestation_id.':target:'.$evidence->id,
                'review_state' => $revision->revision_status, 'reviewed_at' => $revision->reviewed_at->toIso8601String()],
            'sources' => $sources,
        ];
        $beforeMetadata = $revision->authority_metadata_json;
        $metadata = $beforeMetadata ?? [];
        $record = ['revision_id' => $revision->id, 'body_sha256' => $input['body_sha256'],
            'editorial_review_audit_id' => $audit->id, 'editorial_review_audit_org_id' => (int) $audit->org_id,
            'original_approved_target' => $target,
            'review_attestation_id' => $evidence->review_attestation_id, 'review_target_evidence_id' => $evidence->id,
            'citations' => $ledger];
        foreach (['visible_provenance' => $provenance, 'published_provenance_binding_v1' => $record] as $key => $value) {
            if (array_key_exists($key, $metadata) && ! Hash::sameValue($metadata[$key], $value)) {
                throw new RuntimeException('published_provenance_existing_binding_conflict');
            }
            $metadata[$key] = $value;
        }
        $candidate = clone $article;
        $candidateRevision = clone $revision;
        $candidateRevision->authority_metadata_json = $metadata;
        $candidate->setRelation('publishedRevision', $candidateRevision);
        $jsonld = app(ArticleSeoService::class)->generateJsonLdForGateRollout($candidate, $candidateRevision,
            ['article_schema_enabled' => true, 'breadcrumb_schema_enabled' => true, 'faq_schema_enabled' => false]);
        $fragments = $jsonld['@graph'] ?? ($jsonld ? [$jsonld] : []);
        $types = array_column($fragments, '@type');
        $articleFragment = collect($fragments)->firstWhere('@type', 'Article');
        if (! in_array('Article', $types, true) || ! in_array('BreadcrumbList', $types, true)
            || in_array('FAQPage', $types, true) || data_get($articleFragment, 'author.@type') !== 'Organization'
            || data_get($articleFragment, 'author.name') !== $article->author_name) {
            throw new RuntimeException('published_provenance_schema_preview_failed');
        }

        return ['revision' => $revision, 'metadata' => $metadata, 'before_metadata' => $beforeMetadata,
            'jsonld' => $jsonld, 'record' => $record];
    }

    public function apply(array $plan): void
    {
        $revision = $plan['revision'];
        $before = $revision->getAttributes();
        $revision->timestamps = false;
        $revision->authority_metadata_json = $plan['metadata'];
        $revision->saveQuietly();
        $revision->refresh();
        $after = $revision->getAttributes();
        unset($before['authority_metadata_json'], $after['authority_metadata_json']);
        if (! Hash::sameValue($before, $after) || ! Hash::sameValue($plan['metadata'], $revision->authority_metadata_json)) {
            throw new RuntimeException('published_provenance_readback_failed');
        }
    }

    private function reviewEvidence(Article $article, ArticleTranslationRevision $revision, mixed $auditId, bool $lock): array
    {
        $audit = AuditLog::withoutGlobalScopes()->whereKey($auditId ?? 0)
            ->when($lock, fn ($q) => $q->lockForUpdate())->first();
        if (! $audit instanceof AuditLog || $audit->target_type !== 'article'
            || (string) $audit->target_id !== (string) $article->id || $audit->action !== 'editorial_review_approved'
            || $audit->reason !== 'cms_editorial_review' || data_get($audit->meta_json, 'locale') !== $article->locale
            || $audit->result !== 'success' || (int) $audit->actor_admin_id !== $revision->reviewed_by
            || ! $audit->created_at || $audit->created_at->lt($revision->reviewed_at)) {
            throw new RuntimeException('published_provenance_review_record_missing');
        }
        // Audit org_id is the Ops session context, not the global Article tenant.
        // Resource org/locale/body are bound by the original exact content target below.
        // Preserve the original exact content approval. This is a derived metadata binding,
        // not a claim that its new metadata was present in that historical approval.
        $reviewRevision = clone $revision;
        $reviewMetadata = $revision->authority_metadata_json;
        if (is_array($reviewMetadata)) {
            unset($reviewMetadata['visible_provenance'], $reviewMetadata['published_provenance_binding_v1']);
        }
        $reviewRevision->authority_metadata_json = $reviewMetadata;
        $target = app(CmsEditorialReviewAttestationService::class)->targets([
            ['surface_id' => 'article_translation_revision', 'record' => $reviewRevision],
        ])[0];
        // Derived keys turn an originally null metadata value into an array. Only
        // the existing binding's exact approved target can justify restoring null.
        $originalTarget = data_get($revision->authority_metadata_json, 'published_provenance_binding_v1.original_approved_target');
        if ($reviewMetadata === [] && is_array($originalTarget) && ! Hash::sameValue($target, $originalTarget)) {
            $reviewRevision->authority_metadata_json = null;
            $nullTarget = app(CmsEditorialReviewAttestationService::class)->targets([
                ['surface_id' => 'article_translation_revision', 'record' => $reviewRevision],
            ])[0];
            if (Hash::sameValue($nullTarget, $originalTarget)) {
                $target = $nullTarget;
            }
        }
        $attestationId = data_get($audit->meta_json, 'review_attestation_id');
        $auditSecond = $audit->created_at->utc();
        $reviewSecond = $revision->reviewed_at->utc();
        $legacySeconds = [$auditSecond->format('Y-m-d H:i:s')];
        // Older Ops approvals saved the attestation and its audit in one transaction,
        // but each write obtained its own timestamp. Require the exact reviewed
        // second when accepting an audit that crossed the next second.
        if ($reviewSecond->copy()->addSecond()->equalTo($auditSecond)) {
            $legacySeconds[] = $reviewSecond->format('Y-m-d H:i:s');
        }
        $evidence = ReviewAttestationTargetEvidence::query()->with('attestation')
            ->where('target_identity', $target['target_identity'])->where('target_sha256', $target['target_sha256'])
            ->where('target_decision', 'approved')
            ->whereHas('attestation', function ($q) use ($article, $revision, $attestationId, $legacySeconds): void {
                $q->where('scope_type', 'cms_editorial_review')->where('scope_identity', 'like', 'article:'.$article->id.':workflow:%')
                    ->where('review_mode', 'solo_owner')->where('decision', 'approved_all')
                    ->where('review_source', (string) config('review_governance.attestation.review_source'))
                    ->where('attested_by_admin_user_id', $revision->reviewed_by);
                if ($attestationId !== null) {
                    $q->whereKey($attestationId);
                } else {
                    $q->whereIn('attested_at', $legacySeconds);
                }
            })->when($lock, fn ($q) => $q->lockForUpdate())->limit(2)->get();
        if ($evidence->count() !== 1) {
            throw new RuntimeException('published_provenance_exact_review_evidence_missing');
        }
        $evidence = $evidence->first();

        return [$audit, $target, $evidence];
    }

    private function citationAuthorityPrefix(string $category): ?string
    {
        return match ($category) {
            'academic_evidence' => 'source-ledger:academic:',
            'official_guidance' => 'source-ledger:official-guidance:',
            'product_authority' => 'product-contract:',
            default => null,
        };
    }

    private function publicCitationUrl(string $url): bool
    {
        if (preg_match('~\A/(en|zh)/(tests|personality|topics)/[a-z0-9/-]+\z~D', $url) === 1) {
            return true;
        }
        $parts = parse_url($url);
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https'
            || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment']) || isset($parts['port'])) {
            return false;
        }
        $host = $parts['host'] ?? '';

        return filter_var($url, FILTER_VALIDATE_URL) !== false && str_contains($host, '.')
            && ! filter_var($host, FILTER_VALIDATE_IP) && ! str_ends_with($host, '.local')
            && ! str_ends_with($host, '.internal');
    }
}
