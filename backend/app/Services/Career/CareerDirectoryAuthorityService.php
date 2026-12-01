<?php

declare(strict_types=1);

namespace App\Services\Career;

use App\Domain\Career\Display\CareerContentV3CanonicalReader;
use App\Domain\Career\Display\CareerCurrentIdentity;

final class CareerDirectoryAuthorityService
{
    public const AUTHORITY_VERSION = 'career.directory_authority.v1';

    private const EXCLUDED_SLUGS = [
        'software-developers',
        'digital-forensics-analysts',
        'computer-occupations-all-other',
    ];

    public function __construct(
        private readonly PublicCareerAuthorityResponseCache $responseCache,
        private readonly CareerContentV3CanonicalReader $content,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function payload(
        string $locale,
        int $page = 1,
        int $perPage = 50,
        ?string $family = null,
        ?string $query = null,
        bool $recordCacheState = true,
    ): array {
        $publicLocale = $this->normalizePublicLocale($locale);
        $page = max(1, $page);
        $perPage = min(100, max(1, $perPage));

        $queryNormalized = $this->normalizeFilter($query);
        $items = $this->directoryItems($publicLocale, $recordCacheState, $queryNormalized !== '');
        $publicDetailIndexableCount = count(array_filter($items, static fn (array $item): bool => $item['indexable']));
        $familyNormalized = $this->normalizeFilter($family);

        $queryFilteredItems = $queryNormalized === ''
            ? $items
            : array_values(array_filter(
                $items,
                fn (array $item): bool => $this->matchesQuery($item, $queryNormalized),
            ));
        $facets = $this->familyFacets($queryFilteredItems);

        $filteredItems = $familyNormalized === ''
            ? $queryFilteredItems
            : array_values(array_filter(
                $queryFilteredItems,
                fn (array $item): bool => $this->matchesFamily($item, $familyNormalized),
            ));

        $total = count($filteredItems);
        $offset = ($page - 1) * $perPage;
        $pagedItems = array_slice($filteredItems, $offset, $perPage);
        if ($queryNormalized === '') {
            $pagedItems = app(CareerCurrentIdentity::class)->projectPayload($pagedItems, $publicLocale);
        }
        $pagedItems = array_map(
            fn (array $item): array => $this->publicItem($item),
            $pagedItems,
        );

        return [
            'authority_version' => self::AUTHORITY_VERSION,
            'bundle_kind' => 'career_directory',
            'bundle_version' => 'career.directory.v1',
            'public_truth' => [
                'public_detail_indexable_count' => $publicDetailIndexableCount,
                'directory_member_count' => count($items),
                'future_scale_ready' => true,
                'excluded_slugs' => self::EXCLUDED_SLUGS,
            ],
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => $perPage > 0 ? (int) ceil($total / $perPage) : 0,
                'has_next_page' => $offset + count($pagedItems) < $total,
                'has_previous_page' => $page > 1,
            ],
            'filters' => [
                'locale' => $publicLocale,
                'family' => $familyNormalized !== '' ? $familyNormalized : null,
                'q' => $queryNormalized !== '' ? $queryNormalized : null,
            ],
            'facets' => [
                'families' => $facets,
            ],
            'items' => $pagedItems,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function indexableItems(string $locale, bool $recordCacheState = true): array
    {
        if (strtolower(trim($locale)) === 'zh-tw') {
            return $this->traditionalIndexableItems($recordCacheState);
        }

        $publicLocale = $this->normalizePublicLocale($locale);
        $items = array_values(array_filter($this->browseItems($publicLocale, $recordCacheState), static fn (array $item): bool => $item['indexable']));

        return array_map(fn (array $item): array => $this->publicItem($item), $items);
    }

    /** @return list<array<string, mixed>> */
    private function traditionalIndexableItems(bool $recordCacheState): array
    {
        $items = array_values(array_filter(
            $this->indexableItems('zh-CN', $recordCacheState),
            fn (array $item): bool => $this->content->hasPublicBody((string) $item['slug'], 'zh-TW'),
        ));

        return array_map(function (array $item): array {
            $slug = (string) $item['slug'];
            $item['locale'] = 'zh-TW';
            $item['canonical_path'] = '/zh-TW/career/jobs/'.$slug;

            return $item;
        }, $items);
    }

    /** @return list<array<string, mixed>> */
    public function browseItems(string $locale, bool $recordCacheState = true): array
    {
        return $this->directoryItems($locale, $recordCacheState, true);
    }

    /** Qualify only the requested identity against the existing directory and publication projection. */
    public function indexableItem(string $slug, string $locale): ?array
    {
        $publicLocale = $this->normalizePublicLocale($locale);
        $payload = $this->responseCache->directoryReadModelPayload($publicLocale, false);
        $items = array_values(array_filter((array) ($payload['items'] ?? []), static fn ($item): bool => is_array($item) && ($item['slug'] ?? null) === $slug));
        $items = $this->readyIndexableItems($items);
        if ($items === [] || ! isset($this->responseCache->directoryPublishedSlugs([$slug], $publicLocale, true)[$slug])) {
            return null;
        }
        if (count($items) !== 1) {
            throw new \RuntimeException('PUBLIC_AUTHORITY_CAREER_IDENTITY_AMBIGUOUS');
        }

        return $this->content->hasPublicBody($slug, $publicLocale) ? $this->publicItem($items[0]) : null;
    }

    /** Keep full membership qualification before pagination; resolve visible names only when needed. */
    private function directoryItems(string $locale, bool $recordCacheState, bool $projectIdentity): array
    {
        $publicLocale = $this->normalizePublicLocale($locale);
        $readModel = $this->responseCache->directoryReadModelPayload($publicLocale, $recordCacheState);
        $items = is_array($readModel['items'] ?? null) ? $readModel['items'] : [];
        if ($projectIdentity) {
            $identity = app(CareerCurrentIdentity::class);
            $items = array_map(static function (mixed $item) use ($identity, $publicLocale): mixed {
                if (! is_array($item)) {
                    return $item;
                }
                $projected = $identity->projectPayload($item, $publicLocale);
                // An activated directory title is also the title returned by search.
                if (($item['current_zh_title'] ?? false) === true && is_string($item['title_zh'] ?? null)) {
                    $projected['title_zh'] = $item['title_zh'];
                    if ($publicLocale === 'zh-CN' && $item['title_zh'] !== '') {
                        $projected['title'] = $item['title_zh'];
                    }
                }

                return $projected;
            }, $items);
        }
        $items = $this->readyIndexableItems($items);
        $published = $this->responseCache->directoryPublishedSlugs(array_column($items, 'slug'), $publicLocale);
        $items = array_values(array_filter($items, static fn (array $item): bool => isset($published[$item['slug']])));

        return array_map(fn (array $item): array => $this->publicItem($item), $this->withBodyEligibility($items, $publicLocale));
    }

    /** Keep published identities browsable; detail_ready retains its route-readiness meaning. */
    private function withBodyEligibility(array $items, string $locale): array
    {
        return array_map(function (array $item) use ($locale): array {
            $slug = (string) $item['slug'];
            $item['indexable'] = $this->content->hasPublicBody($slug, $locale);
            $item['indexability_state'] = $item['indexable'] ? 'indexable' : 'noindex';
            $item['robots_policy'] = $item['indexable'] ? 'index,follow' : 'noindex,follow';

            return $item;
        }, $items);
    }

    /**
     * @return list<string>
     */
    public static function excludedSlugs(): array
    {
        return array_values(array_unique([...self::EXCLUDED_SLUGS, ...array_keys(app(CareerCurrentIdentity::class)->aliases())]));
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function familyFacets(array $items): array
    {
        $facets = [];

        foreach ($items as $item) {
            $slug = $this->normalizeFilter($item['family']['slug'] ?? null);
            if ($slug === '') {
                continue;
            }

            $facets[$slug] ??= [
                'slug' => $slug,
                'title_en' => $this->normalizeText($item['family']['title_en'] ?? null),
                'title_zh' => $this->normalizeText($item['family']['title_zh'] ?? null),
                'count' => 0,
            ];
            $facets[$slug]['count']++;
        }

        $values = array_values($facets);
        usort($values, static fn (array $left, array $right): int => strcmp((string) $left['slug'], (string) $right['slug']));

        return $values;
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function matchesQuery(array $item, string $query): bool
    {
        $haystack = is_string($item['search_text'] ?? null)
            ? $item['search_text']
            : strtolower(implode(' ', [
                $item['slug'] ?? '',
                $item['title'] ?? '',
                $item['title_en'] ?? '',
                $item['title_zh'] ?? '',
            ]));

        $haystack .= ' '.implode(' ', app(CareerCurrentIdentity::class)->searchTerms((string) ($item['slug'] ?? '')));

        return str_contains(mb_strtolower($haystack), mb_strtolower($query));
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function matchesFamily(array $item, string $family): bool
    {
        return $this->normalizeFilter($item['family']['slug'] ?? null) === $family;
    }

    /** @param array<string, mixed> $item @return array<string, mixed> */
    private function publicItem(array $item): array
    {
        unset($item['search_text'], $item['current_zh_title']);

        return $item;
    }

    /** @param list<mixed> $items @return list<array<string, mixed>> */
    private function readyIndexableItems(array $items): array
    {
        return array_values(array_filter(
            $items,
            static fn (mixed $item): bool => is_array($item)
                && ! app(CareerCurrentIdentity::class)->isAlias((string) ($item['slug'] ?? ''))
                && ($item['indexable'] ?? false) === true
                && ($item['detail_ready'] ?? false) === true,
        ));
    }

    private function normalizePublicLocale(string $locale): string
    {
        $normalized = strtolower(trim($locale));

        return in_array($normalized, ['en', 'en-us'], true) ? 'en' : 'zh-CN';
    }

    private function normalizeFilter(mixed $value): string
    {
        return strtolower($this->normalizeText($value));
    }

    private function normalizeText(mixed $value): string
    {
        if (! is_scalar($value)) {
            return '';
        }

        return trim((string) $value);
    }
}
