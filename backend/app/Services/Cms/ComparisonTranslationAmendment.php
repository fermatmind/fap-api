<?php

declare(strict_types=1);

namespace App\Services\Cms;

use App\Models\Article;
use App\Models\ArticleTranslationRevision as Revision;
use App\Support\ArticleSourceTargetSnapshot;
use DomainException;

/** Body-only amendments. The current source locks drift, never historical attribution. */
final readonly class ComparisonTranslationAmendment
{
    private function __construct(
        public int $target,
        public int $base,
        public string $body,
        private int $source,
        private string $sourceLocale,
        private string $locale,
        public array $history,
        public array $current,
        private string $originalFields,
    ) {}

    public static function forArticle(int $id): ?self
    {
        return match ($id) {
            411 => new self(411, 2747, '4123ccb777fac83bb5bd5d2af54193d60dc77a8c9b90fbac95394dee51c41171',
                283, 'en', 'zh-TW',
                ['revision_id' => 1175, 'hash' => '81222914690449a7eb3de7617ed8ab76ed06a672180f05e7c52cb7c3c9bbbb34'],
                ['revision_id' => 2749, 'hash' => 'd3a4f20100f01175237fabdf22390bfc76cbfbd55ed61564bbc6d1ce7013b53c'],
                'a72362fac4d97c49d40e3257fbc8c2653ce54dad991240619b6d08314220d76a'),
            422 => new self(422, 2746, '9dedcfaca121b2d1460d5a82c4265bd6d11f70abd8f7ae8bb769e8fc59588afe',
                283, 'en', 'zh-CN',
                ['revision_id' => 1175, 'hash' => '81222914690449a7eb3de7617ed8ab76ed06a672180f05e7c52cb7c3c9bbbb34'],
                ['revision_id' => 2749, 'hash' => 'd3a4f20100f01175237fabdf22390bfc76cbfbd55ed61564bbc6d1ce7013b53c'],
                'a72362fac4d97c49d40e3257fbc8c2653ce54dad991240619b6d08314220d76a'),
            424 => new self(424, 1305, '1122f3c27520d44e00aec49cd6aa9d6c26bba6edcb7eb879d27d0b50a89d0b78',
                42, 'en', 'zh-CN',
                ['revision_id' => 844, 'hash' => 'b89a93d025d8683c0aed0515337739b86ff7d6112f39368622d86414454236f5'],
                ['revision_id' => 2861, 'hash' => 'b67c60733a05c9ccbdb41da3939be7ecea4c1c7925e0d6202ac9f728db300821'],
                '7d30fa25948d01afb8991596566f6670ce7e0226af3eac85413f11c9cf51ba11'),
            425 => new self(425, 2748, '3e357c8efc9331b2716c83fd2dbfbdb895abfe65fb914c957424ae86f96feed2',
                297, 'zh-CN', 'en',
                ['revision_id' => 1176, 'hash' => '45bada6fe26fa0dfa18304213d987cdad930a9b99509bc19b98432f192b52176'],
                ['revision_id' => 2750, 'hash' => '330e2c9a9a1d874c46bb6c936ff45cf9d0bc5ae2bf933bfc527515658c6fc40d'],
                '836cc2b04830b55cf95ea3808780c4ac3729d8ef7ada025565704cc98cdd15b9'),
            default => null,
        };
    }

    public function metadata(): array
    {
        return ['historical_translation_source_v1' => $this->history, 'comparison_source_lock_v1' => $this->current];
    }

    public function matchesRevision(Revision $revision): bool
    {
        $meta = $revision->authority_metadata_json;

        return $revision->locale === $this->locale && $revision->article_id === $this->target && $revision->id > $this->base
            && (int) $revision->supersedes_revision_id === $this->base
            && $revision->source_article_id === $this->source && $revision->source_locale === $this->sourceLocale
            && $revision->source_version_hash === $this->history['hash']
            && $revision->translated_from_version_hash === $this->history['hash']
            && is_array($meta) && count($meta) === 2
            && self::matchesGuard($meta['historical_translation_source_v1'] ?? null, $this->history)
            && self::matchesGuard($meta['comparison_source_lock_v1'] ?? null, $this->current)
            && hash('sha256', (string) $revision->content_md) === $this->body;
    }

    private static function matchesGuard(mixed $actual, array $expected): bool
    {
        // JSON storage can reorder keys. Types and both values must remain exact.
        return is_array($actual) && count($actual) === 2
            && ($actual['revision_id'] ?? null) === $expected['revision_id']
            && ($actual['hash'] ?? null) === $expected['hash'];
    }

    public function eligible(Article $article, array $current, string $body, bool $lock): bool
    {
        if ($article->source_article_id !== $this->source || $article->locale !== $this->locale
            || $article->id !== $this->target || $article->org_id !== 0 || $article->published_revision_id !== $this->base
            || $article->translated_from_version_hash !== $this->history['hash']
            || $current !== $this->current || hash('sha256', $body) !== $this->body
            || ! ArticleSourceTargetSnapshot::matchesPublishedSource($article, $current, $lock)
            || ! ($this->target === 424
                ? CareerComparisonLinkRevision::canAmendChineseLinks($article, $lock)
                : ComparisonArticlePeers::members($article))) {
            return false;
        }

        $prior = $article->publishedRevision;
        if (! $prior || $prior->source_version_hash !== $this->history['hash']
            || $prior->translated_from_version_hash !== $this->history['hash']
            || $prior->source_article_id !== $this->source || $prior->source_locale !== $this->sourceLocale) {
            return false;
        }

        $original = Revision::withoutGlobalScopes()->where('org_id', 0)->where('article_id', $this->source)
            ->whereKey($this->history['revision_id'])->when($lock, fn ($q) => $q->lockForUpdate())->first();

        return $original && $original->source_article_id === $this->source && $original->locale === $this->sourceLocale
            && $original->translation_group_id === $article->translation_group_id
            && $original->revision_status === Revision::STATUS_STALE && $original->published_at !== null
            && $original->source_version_hash === $this->history['hash']
            && hash('sha256', json_encode([$original->title, $original->excerpt, $original->content_md], JSON_THROW_ON_ERROR)) === $this->originalFields;
    }

    public function assertPublication(Article $article, Revision $revision, array $row, bool $lock): void
    {
        if ($row['fields'] !== ['content_md'] || ! $this->matchesRevision($revision)
            || ($row['source'] ?? null) !== $this->history + ['current' => $this->current]
            || ! $this->eligible($article, $this->current, $revision->content_md, $lock)
            || $revision->only(['title', 'excerpt', 'seo_title', 'seo_description']) !== $article->publishedRevision->only(['title', 'excerpt', 'seo_title', 'seo_description'])) {
            throw new DomainException('comparison_translation_amendment_mismatch');
        }
    }
}
