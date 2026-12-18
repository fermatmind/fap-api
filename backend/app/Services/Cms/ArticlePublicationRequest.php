<?php

declare(strict_types=1);

namespace App\Services\Cms;

use App\Models\AdminUser;
use App\Models\Article;
use App\Models\ArticleTranslationRevision;
use App\Services\Cms\EditorialPackage\EditorialPackageDraftImporter;
use App\Support\ArticleSourceTargetSnapshot;
use App\Support\SevenSinsArticleScope;
use DomainException;

final readonly class ArticlePublicationRequest
{
    public const SCHEMA = 'fermatmind.cms_article_publication.v1';

    public const PERMISSION = 'admin.article.automation.publish';

    public const AUDIT_ACTION = 'codex_article_direct_publication';

    private const FIELDS = ['content_md', 'title', 'excerpt', 'seo_title', 'seo_description', 'cover'];

    private function __construct(
        public int $actorId,
        public string $requestHash,
        public array $articles,
    ) {}

    public static function authenticate(string $bytes, string $encodedSignature): self
    {
        $key = base64_decode((string) config('review_governance.delegated_blog.public_key'), true);
        $actor = (int) config('review_governance.delegated_blog.admin_user_id');
        $owner = (int) config('review_governance.solo_owner_admin_user_id');
        $signature = base64_decode(trim($encodedSignature), true);
        if ($actor <= 0 || $actor === $owner || ! is_string($key)
            || strlen($key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || ! is_string($signature)
            || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES
            || ! sodium_crypto_sign_verify_detached($signature, $bytes, $key)
            || ! AdminUser::query()->whereKey($actor)->where('is_active', 1)->first()?->hasPermission(self::PERMISSION)) {
            throw new DomainException('article_publisher_authentication_failed');
        }

        $request = json_decode($bytes, true, 16, JSON_THROW_ON_ERROR);
        if (! is_array($request) || ($request['schema'] ?? null) !== self::SCHEMA
            || ($request['environment'] ?? null) !== app()->environment()
            || ($request['actor_id'] ?? null) !== $actor
            || ! is_int($request['expires_at'] ?? null) || $request['expires_at'] < now()->timestamp
            || $request['expires_at'] > now()->timestamp + 1800
            || ! is_array($request['articles'] ?? null) || ! array_is_list($request['articles'])
            || $request['articles'] === [] || count($request['articles']) > 30) {
            throw new DomainException('article_publication_request_invalid');
        }

        $articles = [];
        foreach ($request['articles'] as $row) {
            if (! is_array($row) || ! is_int($row['id'] ?? null) || $row['id'] <= 0 || isset($articles[$row['id']])
                || ! is_int($row['working_revision_id'] ?? null) || $row['working_revision_id'] <= 0
                || ! array_key_exists('published_revision_id', $row)
                || ($row['published_revision_id'] !== null && (! is_int($row['published_revision_id']) || $row['published_revision_id'] <= 0))
                || ($row['published_revision_id'] !== null
                    && (! is_string($row['published_body_sha256'] ?? null) || preg_match('/\A[a-f0-9]{64}\z/', $row['published_body_sha256']) !== 1))
                || (array_key_exists('cache_request_sha256', $row) && (
                    ! is_string($row['cache_request_sha256']) || preg_match('/\A[a-f0-9]{64}\z/', $row['cache_request_sha256']) !== 1
                    || $row['published_revision_id'] !== $row['working_revision_id'] || ($row['fields'] ?? null) !== []
                ))
                || ($row['protection_cleared'] ?? null) !== true
                || (array_key_exists('index_new_article', $row) && (! is_bool($row['index_new_article']) || $row['published_revision_id'] !== null))
                || ! is_string($row['state_sha256'] ?? null) || preg_match('/\A[a-f0-9]{64}\z/', $row['state_sha256']) !== 1
                || ! is_array($row['fields'] ?? null) || ! array_is_list($row['fields'])
                || ! collect($row['fields'])->every(fn ($field) => in_array($field, self::FIELDS, true)) || count(array_unique($row['fields'])) !== count($row['fields'])) {
                throw new DomainException('article_publication_target_invalid');
            }
            $articles[$row['id']] = $row;
        }

        return new self($actor, hash('sha256', $bytes), $articles);
    }

    public function assertTarget(Article $article, ArticleTranslationRevision $revision, bool $lock): void
    {
        $row = $this->articles[$article->id] ?? null;
        if ($row === null || $article->org_id !== 0 || $article->trashed()
            || in_array($article->lifecycle_state, [Article::LIFECYCLE_ARCHIVED, Article::LIFECYCLE_SOFT_DELETED], true)
            || $article->working_revision_id !== $row['working_revision_id']
            || $article->published_revision_id !== $row['published_revision_id']
            || (int) $revision->id !== $row['working_revision_id']
            || (int) $revision->article_id !== (int) $article->id || $revision->org_id !== 0
            || (! in_array($article->locale, ArticleSourceTargetSnapshot::TRANSLATION_TARGET_LOCALES, true)
                && ! (SevenSinsArticleScope::target($article) && is_array(data_get($revision->authority_metadata_json, 'published_translation_source_v1'))))
            || $revision->locale !== $article->locale || $revision->translation_group_id !== $article->translation_group_id
            || ! in_array($revision->revision_status, [
                ArticleTranslationRevision::STATUS_SOURCE, ArticleTranslationRevision::STATUS_MACHINE_DRAFT,
                ArticleTranslationRevision::STATUS_HUMAN_REVIEW, ArticleTranslationRevision::STATUS_APPROVED,
            ], true)
            || ! filled($article->slug) || ! filled($revision->title) || ! filled($revision->content_md)) {
            throw new DomainException('article_publication_target_changed');
        }

        ArticleSourceTargetSnapshot::assertPublicationHash($article, $row['state_sha256'], $lock);
        if (app(ArticleReviewedCounterpartService::class)->publicationAnchor($article) !== null
            || Seo13WorkingRevisions::owns((int) $article->id, (int) $revision->id)
            || filled($revision->authority_source_package)
            || filled($revision->authority_asset_key)
            || filled($revision->authority_package_sha256)
            || (bool) data_get($article->seoMeta?->schema_json, 'editorial_package_v1.publication_hold')
            || data_get($article->seoMeta?->schema_json, 'editorial_package_v1.publish_allowed') === false
            || data_get($article->seoMeta?->schema_json, 'editorial_package_v1.review_required_before_publish') === true
            || in_array(data_get($article->seoMeta?->schema_json, 'editorial_package_v1.sensitivity_level'),
                ['health_sensitive', 'ability_sensitive'], true)) {
            throw new DomainException('article_publication_protected');
        }

        if (count(Article::withoutGlobalScopes()->where('org_id', 0)
            ->where('translation_group_id', $article->translation_group_id)->where('locale', $article->locale)
            ->when($lock, fn ($query) => $query->lockForUpdate())->limit(2)->get(['id'])) !== 1) {
            throw new DomainException('article_publication_locale_conflict');
        }
        $this->assertFields($article, $revision, $row, $lock);
        CareerComparisonLinkRevision::assertCandidate($article, $revision, $row['fields'], $lock);

        if (! $article->isSourceArticle()) {
            $source = $row['source'] ?? null;
            $current = $source;
            if ($article->id === ComparisonTranslationAmendment::TARGET) {
                ComparisonTranslationAmendment::assertPublication($article, $revision, $row, $lock);
                $current = $source['current'];
            }
            if (! is_array($source) || ! is_int($source['revision_id'] ?? null) || ! is_string($source['hash'] ?? null)
                || (int) $revision->source_article_id !== (int) $article->source_article_id
                || $revision->source_locale !== $article->source_locale
                || $revision->source_version_hash !== $source['hash']
                || $revision->translated_from_version_hash !== $source['hash']
                || ! $this->matchesPublishedSource($article, $current, $lock)
                || (($bound = data_get($revision->authority_metadata_json, 'published_translation_source_v1')) !== null
                    && (! is_array($bound) || ($bound['revision_id'] ?? null) !== $source['revision_id'] || ($bound['hash'] ?? null) !== $source['hash']))) {
                throw new DomainException('article_publication_source_changed');
            }
        } elseif (isset($row['source']) || (int) $revision->source_article_id !== (int) $article->id) {
            throw new DomainException('article_publication_source_changed');
        }
    }

    private function matchesPublishedSource(Article $target, array $expected, bool $lock): bool
    {
        if ((int) $target->source_article_id !== (int) $target->translated_from_article_id) {
            return false;
        }
        $source = Article::withoutGlobalScopes()->where('org_id', 0)->whereKey($target->source_article_id)
            ->when($lock, fn ($query) => $query->lockForUpdate())->first();
        if ($source === null || (SevenSinsArticleScope::target($target) && ! SevenSinsArticleScope::member($source)) || ! $source->isSourceArticle() || $source->trashed()
            || ! $source->is_public || $source->status !== 'published' || $source->locale === $target->locale
            || $source->locale !== $target->source_locale || $source->translation_group_id !== $target->translation_group_id
            || (int) $source->published_revision_id !== $expected['revision_id']) {
            return false;
        }
        $revision = ArticleTranslationRevision::withoutGlobalScopes()->where('org_id', 0)
            ->where('article_id', $source->id)->whereKey($source->published_revision_id)
            ->when($lock, fn ($query) => $query->lockForUpdate())->first();

        return $revision !== null
            && $revision->isPubliclyReadableForArticle($source)
            && (int) $revision->source_article_id === (int) $source->id
            && $revision->locale === $source->locale
            && $revision->translation_group_id === $source->translation_group_id
            && hash_equals((string) $revision->source_version_hash, $expected['hash'])
            && $revision->title === $source->title
            && $revision->excerpt === $source->excerpt
            && $revision->content_md === $source->content_md;
    }

    private function assertFields(Article $article, ArticleTranslationRevision $revision, array $row, bool $lock): void
    {
        $fields = $revision->only(['title', 'excerpt', 'content_md', 'seo_title', 'seo_description']);
        if (app(EditorialPackageDraftImporter::class)->inspectCandidateClaims(array_map(
            static fn ($value) => (string) $value, $fields
        ))['status'] === 'blocked') {
            throw new DomainException('article_claim_boundary_failed');
        }

        $text = rawurldecode(html_entity_decode(implode("\n", $fields)));
        if (preg_match(ArticleBodyHeadingGuard::PRIVATE_ROUTE_PATTERN, $text) === 1
            || preg_match(ArticleBodyHeadingGuard::SENSITIVE_QUERY_PATTERN, $text) === 1) {
            throw new DomainException('article_private_link_found');
        }
        app(ArticleBodyHeadingGuard::class)->assertNoBodyH1((string) $revision->content_md);

        $previous = $article->published_revision_id === null ? null : ArticleTranslationRevision::withoutGlobalScopes()
            ->where('article_id', $article->id)->where('org_id', 0)->whereKey($article->published_revision_id)
            ->when($lock, fn ($query) => $query->lockForUpdate())->firstOrFail();
        if ($previous !== null) {
            if (! hash_equals($row['published_body_sha256'], hash('sha256', (string) $previous->content_md))) {
                throw new DomainException('article_publication_published_body_changed');
            }
            foreach ($fields as $key => $value) {
                if (str_starts_with($key, 'seo_') && ! filled($value)) {
                    continue;
                }
                if ($value !== $previous->getAttribute($key) && ! in_array($key, $row['fields'], true)) {
                    throw new DomainException('article_publication_field_not_selected');
                }
            }
        }
        if (isset($row['cover']) !== in_array('cover', $row['fields'], true)) {
            throw new DomainException('article_publication_cover_scope_invalid');
        }
    }
}
