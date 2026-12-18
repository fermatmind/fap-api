<?php

declare(strict_types=1);

namespace App\Services\Cms;

use App\Models\Article;
use App\Models\ArticleTranslationRevision as Revision;
use App\Support\ArticleSourceTargetSnapshot;
use DomainException;

/** A body-only amendment to the translation of r1175. The live source is a drift lock only. */
final class ComparisonTranslationAmendment
{
    public const TARGET = 411;

    public const BASE = 2747;

    public const BODY = '4123ccb777fac83bb5bd5d2af54193d60dc77a8c9b90fbac95394dee51c41171';

    public const HISTORY = ['revision_id' => 1175, 'hash' => '81222914690449a7eb3de7617ed8ab76ed06a672180f05e7c52cb7c3c9bbbb34'];

    public const CURRENT = ['revision_id' => 2749, 'hash' => 'd3a4f20100f01175237fabdf22390bfc76cbfbd55ed61564bbc6d1ce7013b53c'];

    private const ORIGINAL_FIELDS = 'a72362fac4d97c49d40e3257fbc8c2653ce54dad991240619b6d08314220d76a';

    public static function metadata(): array
    {
        return ['historical_translation_source_v1' => self::HISTORY, 'comparison_source_lock_v1' => self::CURRENT];
    }

    public static function matchesRevision(Revision $revision): bool
    {
        $meta = $revision->authority_metadata_json;

        return $revision->article_id === self::TARGET && $revision->id > self::BASE
            && (int) $revision->supersedes_revision_id === self::BASE
            && $revision->source_article_id === 283 && $revision->source_locale === 'en'
            && $revision->source_version_hash === self::HISTORY['hash']
            && $revision->translated_from_version_hash === self::HISTORY['hash']
            && is_array($meta) && count($meta) === 2
            && self::matchesGuard($meta['historical_translation_source_v1'] ?? null, self::HISTORY)
            && self::matchesGuard($meta['comparison_source_lock_v1'] ?? null, self::CURRENT)
            && hash('sha256', (string) $revision->content_md) === self::BODY;
    }

    private static function matchesGuard(mixed $actual, array $expected): bool
    {
        // JSON storage can reorder keys. Types and both values must remain exact.
        return is_array($actual) && count($actual) === 2
            && ($actual['revision_id'] ?? null) === $expected['revision_id']
            && ($actual['hash'] ?? null) === $expected['hash'];
    }

    public static function eligible(Article $article, array $current, string $body, bool $lock): bool
    {
        if ($article->source_article_id !== 283 || $article->locale !== 'zh-TW'
            || $article->id !== self::TARGET || $article->org_id !== 0 || $article->published_revision_id !== self::BASE
            || $article->translated_from_version_hash !== self::HISTORY['hash']
            || $current !== self::CURRENT || hash('sha256', $body) !== self::BODY
            || ! ArticleSourceTargetSnapshot::matchesPublishedSource($article, $current, $lock)
            || ! ComparisonArticlePeers::members($article)) {
            return false;
        }

        $prior = $article->publishedRevision;
        if (! $prior || $prior->source_version_hash !== self::HISTORY['hash']
            || $prior->translated_from_version_hash !== self::HISTORY['hash']
            || $prior->source_article_id !== 283 || $prior->source_locale !== 'en') {
            return false;
        }

        $original = Revision::withoutGlobalScopes()->where('org_id', 0)->where('article_id', 283)
            ->whereKey(self::HISTORY['revision_id'])->when($lock, fn ($q) => $q->lockForUpdate())->first();

        return $original && $original->source_article_id === 283 && $original->locale === 'en'
            && $original->translation_group_id === $article->translation_group_id
            && $original->revision_status === Revision::STATUS_STALE && $original->published_at !== null
            && $original->source_version_hash === self::HISTORY['hash']
            && hash('sha256', json_encode([$original->title, $original->excerpt, $original->content_md], JSON_THROW_ON_ERROR)) === self::ORIGINAL_FIELDS;
    }

    public static function assertPublication(Article $article, Revision $revision, array $row, bool $lock): void
    {
        if ($row['fields'] !== ['content_md'] || ! self::matchesRevision($revision)
            || ($row['source'] ?? null) !== self::HISTORY + ['current' => self::CURRENT]
            || ! self::eligible($article, self::CURRENT, $revision->content_md, $lock)
            || $revision->only(['title', 'excerpt', 'seo_title', 'seo_description']) !== $article->publishedRevision->only(['title', 'excerpt', 'seo_title', 'seo_description'])) {
            throw new DomainException('comparison_translation_amendment_mismatch');
        }
    }
}
