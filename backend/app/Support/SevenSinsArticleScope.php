<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Article;
use App\Services\Cms\ArticleReviewedCounterpartService;

final class SevenSinsArticleScope
{
    public const SLUG = 'seven-deadly-sins-and-seven-virtues';

    public static function sourceId(): int
    {
        return app()->environment('staging') ? 293 : 298;
    }

    public static function sourceRevision(): int
    {
        return app()->environment('staging') ? 973 : 2620;
    }

    private const STAGING = [
        'es' => [417, 974],
        'pt' => [418, 975],
        'de' => [419, 976],
        'fr' => [420, 977],
        'it' => [421, 978],
        'id' => [422, 979],
        'tr' => [423, 980],
        'pl' => [424, 981],
    ];

    private const PRODUCTION = [
        'es' => [890, 2674],
        'pt' => [891, 2675],
        'de' => [892, 2676],
        'fr' => [893, 2677],
        'it' => [894, 2678],
        'id' => [895, 2679],
        'tr' => [896, 2680],
        'pl' => [897, 2681],
    ];

    public static function pinned(Article $article): bool
    {
        $pins = match (app()->environment()) {
            'staging' => self::STAGING,
            'production' => self::PRODUCTION,
            default => [],
        };

        return self::target($article) && ($pins[$article->locale] ?? null) === [(int) $article->id, (int) $article->published_revision_id];
    }

    public const LOCALES = ['es', 'pt', 'de', 'fr', 'it', 'id', 'tr', 'pl'];

    // Bound to the reviewed first publication. A changed body must be reviewed again.
    public const BODIES = [
        'es' => '20e4f134cff8d188911dfa65697e66e87772f1b52024057d7e92c9eeb918945e',
        'pt' => '1432a59dfbd3a19a3761b1f53cd5973e70489e7042318308cb7c15ce463174ae',
        'de' => 'e90c2463084a1f7a4938bec117c97fa7fae2ba0f8d0c820fed7d5aae9906335e',
        'fr' => '7094e37d6792d78f02104e922fb28ce5a1d933726323f2e254762da35d40079a',
        'it' => 'e645122c464f1be57d9e32ad7b1a0660079901e1cbfacfa58053c5197ab91190',
        'id' => 'f7ffb236d01d8ef3059c958a84ff95ee0e87fbe61914e32340854a444e82472e',
        'tr' => '4cbb52506183a70dae42c600751a8e3b2d29ab4a67edac8764eb4c909f0042e3',
        'pl' => '77a1d964abc4c380943b6db03340120873d18594a86739b628c6c0dc47a8aace',
    ];

    public static function accepts(array $source, mixed $target): bool
    {
        return in_array($target, self::LOCALES, true)
            && ($source['article_id'] ?? null) === self::sourceId()
            && ($source['published_revision_id'] ?? null) === self::sourceRevision()
            && ($source['slug'] ?? null) === self::SLUG
            && ($source['translation_group_id'] ?? null) === self::SLUG
            && ($source['locale'] ?? null) === 'zh-CN';
    }

    public static function member(Article $article): bool
    {
        if ((int) $article->org_id !== 0 || $article->slug !== self::SLUG || $article->translation_group_id !== self::SLUG) {
            return false;
        }

        return $article->locale === 'zh-CN'
            ? (int) $article->id === self::sourceId() && $article->isSourceArticle()
            : (int) $article->source_article_id === self::sourceId() && $article->source_locale === 'zh-CN'
                && in_array($article->locale, ['en', 'zh-TW', ...self::LOCALES], true);
    }

    public static function target(Article $article): bool
    {
        return in_array($article->locale, self::LOCALES, true) && self::member($article);
    }

    public static function testPath(string $locale): string
    {
        return '/'.$locale.'/tests/explore/seven-sins-virtues-test';
    }

    // Existing CMS detail URLs predate Web activation. Validate them independently of discovery.
    public static function readable(Article $article, ?Article $source = null): bool
    {
        if (! self::pinned($article) || ! $article->publishedRevision) {
            return false;
        }
        $source ??= Article::withoutGlobalScopes()->where('org_id', 0)->publiclySitemapEligible()->find(self::sourceId());
        $bound = data_get($article->publishedRevision->authority_metadata_json, 'published_translation_source_v1');

        return $source && self::member($source) && (int) $source->id === self::sourceId()
            && (int) $source->published_revision_id === self::sourceRevision()
            && data_get($bound, 'revision_id') === self::sourceRevision()
            && filled($source->source_version_hash) && data_get($bound, 'hash') === $source->source_version_hash
            && hash_equals(self::BODIES[$article->locale], hash('sha256', (string) $article->publishedRevision->content_md));
    }

    /** Only native publications bound to the current source can enter discovery. */
    public static function discoverable(): array
    {
        if (! app()->environment('staging', 'production')) {
            return [];
        }
        $rows = Article::withoutGlobalScopes()->where('org_id', 0)->where('translation_group_id', self::SLUG)
            ->where('slug', self::SLUG)->publiclySitemapEligible()->with(['publishedRevision', 'seoMeta'])->get();
        $source = $rows->firstWhere('id', self::sourceId());
        if (! $source || ! self::member($source)
            || (int) $source->published_revision_id !== self::sourceRevision()) {
            return [];
        }
        $review = app(ArticleReviewedCounterpartService::class);
        $eligible = [];
        foreach ($rows as $row) {
            if (! self::member($row) || ! $review->eligible($row, true)) {
                continue;
            }
            $editorial = data_get($row->seoMeta->schema_json, 'editorial_package_v1', []);
            if (data_get($editorial, 'hreflang_hold') || data_get($editorial, 'hreflang_gate_v1.enabled') !== true) {
                continue;
            }
            if (self::target($row) && ! self::readable($row, $source)) {
                continue;
            }
            $eligible[$row->locale] = $row;
        }

        return isset($eligible['en'], $eligible['zh-CN'], $eligible['zh-TW']) ? $eligible : [];
    }
}
