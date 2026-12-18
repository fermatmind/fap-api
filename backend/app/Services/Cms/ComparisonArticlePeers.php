<?php

declare(strict_types=1);

namespace App\Services\Cms;

use App\Models\Article;
use DomainException;

/** Reader and search correspondence only. Never replace the source of a historical translation. */
final class ComparisonArticlePeers
{
    public const MANIFEST = '4b86e04a302d239aa1bf1279193f4c9f8ff3cba36d57be70ade6e58d30c1c83b';

    public const IQ_CURRENT = '94e918a8f38aa492f2fdbfcf722d8475eab6a27b56dffaf8f467d75d9de477fa';

    public const FIELD = 'comparison_peers_v1';

    public const IDS = [283, 297, 410, 411, 422, 425];

    public static function pages(): array
    {
        $path = base_path('content_assets/public_content_53/comparison.json');
        $raw = file_get_contents($path);
        if (hash('sha256', $raw) !== self::MANIFEST) {
            throw new DomainException('comparison_manifest_mismatch');
        }

        return array_column(json_decode($raw, true, 20, JSON_THROW_ON_ERROR)['pages'], null, 'id');
    }

    private static function matchesBody(int $revision, string $body, array $page): bool
    {
        // Keep the six-page binding stable during serial publication and rollback.
        $raw = file_get_contents(base_path('content_assets/public_content_53/iq-current.json'));
        if (hash('sha256', $raw) !== self::IQ_CURRENT) {
            throw new DomainException('iq_current_manifest_mismatch');
        }
        $manifest = json_decode($raw, true, 12, JSON_THROW_ON_ERROR);
        $update = $manifest['pages'][$page['id']] ?? null;
        $hash = hash('sha256', $body);
        if ($update === null) {
            return $hash === $page['candidate_sha256'];
        }

        return $manifest['binding'] === self::MANIFEST && $update['before'] === $page['candidate_sha256']
            && (($revision === $update['revision'] && $hash === $update['before'])
                || ($revision > $update['revision'] && $hash === $update['after']));
    }

    public static function matches(Article $article, array $page): bool
    {
        $r = $article->publishedRevision;

        return $article->org_id === 0 && $article->id === $page['id'] && $article->locale === $page['locale']
            && $article->slug === $page['slug'] && $article->translation_group_id === $page['original_group']
            && $article->source_article_id === $page['source'] && $r && $r->article_id === $article->id
            && $r->locale === $article->locale && $r->isPubliclyReadableForArticle($article)
            && $article->seoMeta?->org_id === 0 && $article->seoMeta->locale === $article->locale
            && (self::matchesBody($r->id, $r->content_md, $page)
                || ($article->id === ComparisonTranslationAmendment::TARGET && ComparisonTranslationAmendment::matchesRevision($r)));
    }

    /** Null means no binding. Drift fails closed instead of resurrecting the old cross-topic links. */
    public static function members(Article $article): ?array
    {
        if ((int) $article->org_id !== 0 || ! in_array($article->id, self::IDS, true)) {
            return null;
        }
        $binding = $article->seoMeta?->schema_json['editorial_package_v1'][self::FIELD] ?? null;
        if ($binding === null) {
            return null;
        }
        $pages = self::pages();
        $ids = $pages[$article->id]['public_peer_ids'];
        $members = Article::withoutGlobalScopes()->where('org_id', 0)->whereIn('id', $ids)
            ->publiclyReadable()->with('publishedRevision', 'seoMeta')->orderBy('id')->get();
        if ($binding !== self::MANIFEST || $members->count() !== count($ids)) {
            return [];
        }
        foreach ($members as $peer) {
            if (($peer->seoMeta?->schema_json['editorial_package_v1'][self::FIELD] ?? null) !== $binding || ! self::matches($peer, $pages[$peer->id])) {
                return [];
            }
        }

        return $members->all();
    }
}
