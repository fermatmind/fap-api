<?php

declare(strict_types=1);

namespace App\Services\Cms;

use App\Models\Article;
use App\Models\ArticleTranslationRevision as Revision;
use DomainException;
use Illuminate\Database\Eloquent\Collection;

/** Published translation compatibility for one English navigation correction.
 * Never changes translation provenance or authorizes a draft.
 */
final class CareerComparisonLinkRevision
{
    public const SOURCE = 42;

    public const BASE = 844;

    private const GROUP = 'ef7444ca-d060-41f0-a130-188e3bb53d4b';

    private const OLD_VERSION = 'b89a93d025d8683c0aed0515337739b86ff7d6112f39368622d86414454236f5';

    private const NEW_VERSION = 'b67c60733a05c9ccbdb41da3939be7ecea4c1c7925e0d6202ac9f728db300821';

    private const OLD_BODY = '3be4eaa0c7bb68ee827293685afe6220d9f681b6532959bb5beceb59fbee35f7';

    private const NEW_BODY = '90da93e54e07e2ead3a62b53bbe59d715f4c5103f2dcd290fb4f06d16fee8d11';

    private const TRANSLATIONS = [
        308 => [2813, 'zh-TW', true, 'd3671e447d62ad5ac92bb4d3c262f5e0ba9a274ec97965d1c14f4f5acafaaf65'],
        424 => [1305, 'zh-CN', false, 'db831d8895ad8a8c2e897fb6b88504783193775e838a2b2eefab0cb96c860a2e'],
    ];

    public static function assertCandidate(Article $source, Revision $candidate, array $fields, bool $lock): void
    {
        if ($source->id !== self::SOURCE || $source->published_revision_id !== self::BASE) {
            return;
        }
        if ($fields !== ['content_md'] || $source->computeSourceVersionHash() !== self::OLD_VERSION
            || $source->source_version_hash !== self::NEW_VERSION || ! self::sourceMatches($source, $candidate, false)) {
            throw new DomainException('career_comparison_source_drift');
        }

        self::assertTranslations($lock);
    }

    public static function publicationEvidence(Article $source, int $previous): array
    {
        if ($source->id !== self::SOURCE || $previous !== self::BASE) {
            return [];
        }
        $source->refresh();
        if (! $source->publishedRevision || ! self::sourceMatches($source, $source->publishedRevision, true)
            || $source->source_version_hash !== self::NEW_VERSION || $source->computeSourceVersionHash() !== self::NEW_VERSION) {
            throw new DomainException('career_comparison_publication_drift');
        }
        self::assertTranslations(true);

        return ['published_translation_continuity_v1' => [
            'source_revision' => $source->published_revision_id,
            'source_version' => self::NEW_VERSION,
            'historical_revision' => self::BASE,
            'historical_version' => self::OLD_VERSION,
            'translations' => self::TRANSLATIONS,
        ]];
    }

    private static function members(bool $lock): Collection
    {
        return Article::withoutGlobalScopes()->where('org_id', 0)->where('translation_group_id', self::GROUP)
            ->whereNull('deleted_at')->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())->get();
    }

    private static function assertTranslations(bool $lock): void
    {
        $members = self::members($lock);
        if ($members->modelKeys() !== [42, 308, 424]) {
            throw new DomainException('career_comparison_group_drift');
        }
        foreach ($members as $member) {
            if ($member->id === self::SOURCE) {
                continue;
            }
            $published = $member->publishedRevision()->withoutGlobalScopes()->when($lock, fn ($q) => $q->lockForUpdate())->first();
            if (! $published || ! self::translationMatches($member, $published)) {
                throw new DomainException('career_comparison_translation_drift');
            }
        }
    }

    /** Validate the published base even when the isolated working revision already exists. */
    public static function canAmendChineseLinks(Article $article, bool $lock): bool
    {
        if ($article->id !== 424 || $article->published_revision_id !== self::TRANSLATIONS[424][0]
            || ! $article->publishedRevision || ! self::translationMatches($article, $article->publishedRevision, true)) {
            return false;
        }

        $members = self::members($lock);
        if ($members->modelKeys() !== [42, 308, 424]) {
            return false;
        }
        $sibling = $members->find(308);
        $revision = $sibling->publishedRevision()->withoutGlobalScopes()->when($lock, fn ($q) => $q->lockForUpdate())->first();

        return $revision && self::compatible($sibling, $revision, self::NEW_VERSION);
    }

    public static function compatible(Article $target, Revision $revision, ?string $version): bool
    {
        if ($version !== self::NEW_VERSION || ! self::translationMatches($target, $revision)) {
            return false;
        }

        $source = $target->sourceArticle();

        return $source && $source->published_revision_id === $source->working_revision_id
            && $source->source_version_hash === self::NEW_VERSION && $source->computeSourceVersionHash() === self::NEW_VERSION
            && $source->publishedRevision && self::sourceMatches($source, $source->publishedRevision, true);
    }

    private static function translationMatches(Article $a, Revision $r, bool $checkingBase = false): bool
    {
        if (! isset(self::TRANSLATIONS[$a->id])) {
            return false;
        }
        [$id,$locale,$index,$body] = self::TRANSLATIONS[$a->id];

        if ($a->id === 424 && $r->id !== $id) {
            $rule = ComparisonTranslationAmendment::forArticle(424);
            if (! $rule->matchesRevision($r)) {
                return false;
            }
            $id = $r->id;
            $body = $rule->body;
        }

        return $a->org_id === 0 && ($a->working_revision_id === $id
            || ($checkingBase && $a->id === 424 && $a->workingRevision
                && ComparisonTranslationAmendment::forArticle(424)->matchesRevision($a->workingRevision))) && $a->published_revision_id === $id
            && $a->is_indexable === $index && $a->is_public && $a->status === 'published' && ! $a->trashed()
            && $a->translation_group_id === self::GROUP && $a->locale === $locale && $a->source_locale === 'en'
            && $a->source_article_id === self::SOURCE && $a->translated_from_article_id === self::SOURCE
            && $a->translated_from_version_hash === self::OLD_VERSION
            && $r->id === $id && $r->org_id === 0 && $r->article_id === $a->id && $r->locale === $locale
            && $r->translation_group_id === self::GROUP && $r->source_article_id === self::SOURCE && $r->source_locale === 'en'
            && $r->revision_status === Revision::STATUS_PUBLISHED && $r->source_version_hash === self::OLD_VERSION
            && $r->translated_from_version_hash === self::OLD_VERSION && hash('sha256', (string) $r->content_md) === $body
            && $a->content_md === $r->content_md;
    }

    private static function sourceMatches(Article $source, Revision $next, bool $published): bool
    {
        $old = $next->supersedes;
        $fixed = ['title', 'excerpt', 'seo_title', 'seo_description', 'locale', 'source_locale', 'translation_group_id', 'source_article_id'];

        return $source->id === self::SOURCE && $source->org_id === 0 && $source->isSourceArticle()
            && $source->is_public && $source->status === 'published' && ! $source->trashed()
            && $source->translation_group_id === self::GROUP && $source->locale === 'en'
            && $old && $old->id === self::BASE && $old->org_id === 0 && $old->article_id === self::SOURCE
            && $old->revision_status === ($published ? Revision::STATUS_STALE : Revision::STATUS_PUBLISHED)
            && $old->source_version_hash === self::OLD_VERSION && hash('sha256', (string) $old->content_md) === self::OLD_BODY
            && $next->id === $source->working_revision_id && $next->article_id === self::SOURCE && $next->org_id === 0
            && $next->locale === 'en' && $next->source_article_id === self::SOURCE && $next->translation_group_id === self::GROUP
            && (! $published || $next->revision_status === Revision::STATUS_PUBLISHED)
            && $next->source_version_hash === self::NEW_VERSION && hash('sha256', (string) $next->content_md) === self::NEW_BODY
            && $old->only($fixed) === $next->only($fixed);
    }
}
