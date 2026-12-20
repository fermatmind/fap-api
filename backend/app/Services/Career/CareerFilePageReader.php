<?php

declare(strict_types=1);

namespace App\Services\Career;

use App\Domain\Career\Display\CareerContentV3CanonicalReader;
use App\Domain\Career\Display\CareerCurrentAuthorityPackageFailure;
use App\Domain\Career\Display\CareerJobDetailCanonicalCacheReader;
use App\Domain\Career\Display\CareerPageOccupationCrosswalks;
use App\Domain\Career\Display\CareerPageProjector;
use App\Domain\Career\Display\CareerPublicGovernanceResolver;
use App\Models\Occupation;
use App\Models\OccupationAlias;
use App\Models\OccupationCrosswalk;
use App\Support\PublicProjectionCache;
use Illuminate\Support\Facades\Log;

/** Reader copy comes exclusively from locale files; publication and identity remain business authority. */
final class CareerFilePageReader
{
    public function __construct(
        private readonly CareerPageProjector $pages,
        private readonly PublicCareerAuthorityResponseCache $publication,
        private readonly CareerContentV3CanonicalReader $content,
        private readonly CareerJobDetailCanonicalCacheReader $codec,
        private readonly ?CareerPublicGovernanceResolver $governance = null,
    ) {}

    public function read(
        string $slug,
        string $locale,
        bool $cacheWrite = true,
        bool $presenceOnly = false,
        bool $includeAlternate = false,
        bool $lightweight = false,
    ): ?array {
        $locale = match (strtolower($locale)) {
            'zh', 'zh-cn' => 'zh-CN',
            'zh-tw' => 'zh-TW',
            default => $locale,
        };
        $traditional = $locale === 'zh-TW';
        // The installed locale file grants translated copy. The existing
        // publication projection still governs the canonical occupation.
        $projection = $this->publication->filePagePublication($slug, $traditional ? 'zh-CN' : $locale);
        if (! $this->publication->jobDetailProjectionItemIsPublished($projection)) {
            return null;
        }
        $authority = $this->content->authority();
        $hasTraditionalFile = isset($authority['entries'][$slug]['zh-TW']);
        if ($traditional && ! $hasTraditionalFile) {
            return null;
        }
        $entry = $this->checkedEntry($slug, $locale);
        // Route status probes need published identity, not a second copy of the
        // full page, business projection, or occupation relations. Keep the
        // same publication and authoritative-file checks as the full reader.
        if ($presenceOnly) {
            return [
                'bundle_kind' => 'career_job_presence',
                'bundle_version' => 'career.detail.presence.v1',
                'identity' => ['canonical_slug' => $slug],
            ];
        }
        $sourceHash = (string) $entry['source_content_sha256'];
        $contractVersion = $lightweight ? CareerPageProjector::LIGHTWEIGHT_VERSION : CareerPageProjector::VERSION;
        $key = self::cacheKeyFromIdentity($slug, $locale, $sourceHash, $contractVersion);
        try {
            $cached = $this->codec->decode(PublicProjectionCache::get($key));
        } catch (\Throwable) {
            $cached = null;
        }
        if ($this->validCachedPage($cached, $slug, $locale, $sourceHash, $contractVersion)) {
            $page = $cached;
        } else {
            // No pointer or legacy HTML can shadow the installed file contract.
            $basePage = null;
            if ($lightweight) {
                try {
                    $cachedV1 = $this->codec->decode(PublicProjectionCache::get(
                        self::cacheKeyFromIdentity($slug, $locale, $sourceHash, CareerPageProjector::VERSION),
                    ));
                    if ($this->validCachedPage($cachedV1, $slug, $locale, $sourceHash, CareerPageProjector::VERSION)) {
                        $basePage = $cachedV1;
                    }
                } catch (\Throwable) {
                    $basePage = null;
                }
            }
            $basePage ??= $this->pages->read($slug, $locale);
            $page = $lightweight ? $this->pages->projectLightweight($basePage) : $basePage;
            if ($cacheWrite) {
                // The cache key is content-addressed by source_content_sha256;
                // a new body produces a new key, so the old immutable value
                // does not need a time-based expiry.
                try {
                    PublicProjectionCache::forever($key, $this->codec->encode($page));
                } catch (\Throwable) {
                    // A full/unwritable derived store cannot suppress validated file copy.
                    // Publication/identity and file validation above still fail closed.
                    Log::notice('career_optional_page_cache_write_failed', [
                        'canonical_slug' => $slug,
                        'locale' => $locale,
                    ]);
                }
            }
        }
        // Older immutable caches use the same public schema; apply the same
        // idempotent link projection on hits without rewriting source or cache.
        $page = $this->pages->normalizeLinks($page);

        // Publisher assets may express a single boundary as prose. The display
        // component consumes a list; preserve the text and the cached source.
        $boundary = $page['display']['components']['boundary_notice'] ?? null;
        if (is_string($boundary) && trim($boundary) !== '') {
            $page['display']['components']['boundary_notice'] = [$boundary];
        }

        // Omit a salary component the file explicitly marks as unavailable.
        // Preserve the authority, cached projection and stable hero metric slots.
        if ($locale === 'en' && ($page['display']['components']['career_snapshot_primary_locale'] ?? null) === [
            'availability' => 'unavailable',
            'reason_code' => 'source_locale_unavailable',
        ]) {
            $metric = array_column($page['hero']['metrics'], null, 'key')['china_pay'] ?? null;
            $block = array_column($page['content']['blocks'], null, 'id')['china-salary'] ?? null;
            if (($metric['availability'] ?? null) === 'missing'
                && ($block['availability'] ?? null) === 'missing'
                && ($block['items'] ?? null) === []) {
                unset($page['display']['components']['career_snapshot_primary_locale']);
                $page['display']['component_order'] = array_values(array_diff(
                    $page['display']['component_order'],
                    ['career_snapshot_primary_locale'],
                ));
            }
        }
        [$occupation, $aliases, $compatibilityCrosswalks] = $this->occupationReferences($slug, ! $lightweight);
        // The lightweight response keeps the classification badges only in the top-level hero.
        $classificationContent = $page['content'];
        if ($lightweight) {
            $classificationContent['hero'] = $page['hero'];
        }
        $currentCrosswalks = CareerPageOccupationCrosswalks::resolve($classificationContent);
        $crosswalks = $currentCrosswalks === null ? $compatibilityCrosswalks : [
            ...array_filter($compatibilityCrosswalks, static fn (array $row): bool => ! in_array($row['source_system'], ['us_soc', 'onet_soc_2019'], true)),
            ...$currentCrosswalks,
        ];
        [$segment, $titleKey] = match ($locale) {
            'zh-CN' => ['zh', 'canonical_zh'],
            'zh-TW' => ['zh-TW', 'canonical_zh_tw'],
            default => ['en', 'canonical_en'],
        };
        $path = '/'.$segment.'/career/jobs/'.$slug;
        $indexable = $this->content->hasPublicBody($slug, $locale);
        $business = ($traditional || $lightweight) ? [] : $this->publication->filePageBusiness($slug, $locale);

        $governanceResolver = $this->governance ?? new CareerPublicGovernanceResolver;
        $governance = $governanceResolver->resolveForCareerPage(
            $slug,
            $locale,
            $contractVersion,
            $page,
            $projection,
            $indexable,
            ! $traditional || $hasTraditionalFile,
            $this->content,
            $this->publication,
        );

        $alternate = [];
        if ($includeAlternate && ! $traditional) {
            if ($lightweight) {
                $alternatePublicLocale = $locale === 'en' ? 'zh' : 'en';
                $alternate = ['alternate_index_v1' => $indexable && in_array($alternatePublicLocale, $governance['verified_locales'], true)];
            } else {
                $alternate = ['alternate_index_v1' => $indexable && $this->hasIndexableAlternate($slug, $locale)];
            }
        }

        return array_merge($business, $alternate, $governance, [
            'bundle_kind' => 'career_job_detail',
            'bundle_version' => $contractVersion,
            'identity' => [
                'occupation_uuid' => $occupation?->id ?? $projection['occupation_uuid'] ?? null,
                'canonical_slug' => $slug,
                'entity_level' => $occupation?->entity_level,
                'family_uuid' => $occupation?->family_id ?? $projection['family_uuid'] ?? null,
                'parent_uuid' => $occupation?->parent_id,
            ],
            'titles' => [$titleKey => $page['subject']['name']],
            'alias_index' => $aliases,
            'ontology' => ['crosswalks' => $crosswalks],
            'locale_policy' => ['requested_locale' => $locale, 'available_locales' => $hasTraditionalFile ? ['en', 'zh-CN', 'zh-TW'] : ['en', 'zh-CN']],
            'seo_contract' => ['canonical_path' => $path, 'canonical_target' => $path,
                'index_state' => $indexable ? 'indexable' : 'noindex', 'index_eligible' => $indexable,
                'robots_policy' => $indexable ? 'index,follow' : 'noindex,follow',
                'reason_codes' => ['runtime_publish_projection', 'release_gate_pass'],
                'metadata_fingerprint' => $page['source_content_sha256']],
            'career_page' => $page,
        ]);
    }

    /** Fetch the compatibility data in one round trip without joining the two one-to-many relations. */
    private function occupationReferences(string $slug, bool $includeAliases = true): array
    {
        $query = Occupation::query()->where('canonical_slug', $slug);
        $aggregate = match ($query->getModel()->getConnection()->getDriverName()) {
            'mysql', 'mariadb' => 'JSON_ARRAYAGG',
            'sqlite' => 'JSON_GROUP_ARRAY',
            default => null,
        };
        if ($aggregate === null) {
            $occupation = $query->with($includeAliases ? ['aliases', 'crosswalks'] : ['crosswalks'])->first();

            return [
                $occupation,
                $includeAliases ? ($occupation?->aliases?->map(static fn ($alias): array => [
                    'alias' => $alias->alias, 'normalized' => $alias->normalized, 'lang' => $alias->lang,
                ])->all() ?? []) : [],
                $occupation?->crosswalks?->map(static fn ($crosswalk): array => [
                    'source_system' => $crosswalk->source_system, 'source_code' => $crosswalk->source_code,
                    'source_title' => $crosswalk->source_title, 'mapping_type' => $crosswalk->mapping_type,
                    'confidence_score' => $crosswalk->confidence_score,
                ])->all() ?? [],
            ];
        }

        $selects = [
            'detail_crosswalks' => OccupationCrosswalk::query()
                ->whereColumn('occupation_id', 'occupations.id')
                ->selectRaw("$aggregate(JSON_OBJECT('source_system', source_system, 'source_code', source_code, 'source_title', source_title, 'mapping_type', mapping_type, 'confidence_score', confidence_score))"),
        ];
        $casts = ['detail_crosswalks' => 'array'];
        if ($includeAliases) {
            $selects['detail_aliases'] = OccupationAlias::query()
                ->whereColumn('occupation_id', 'occupations.id')
                ->selectRaw("$aggregate(JSON_OBJECT('alias', alias, 'normalized', normalized, 'lang', lang))");
            $casts['detail_aliases'] = 'array';
        }

        $occupation = $query->select(['id', 'family_id', 'entity_level', 'parent_id'])
            ->addSelect($selects)
            ->withCasts($casts)
            ->first();
        $crosswalks = $occupation?->detail_crosswalks ?? [];
        // Match the existing model cast regardless of how the driver encodes decimal columns.
        foreach ($crosswalks as &$crosswalk) {
            if ($crosswalk['confidence_score'] !== null) {
                $crosswalk['confidence_score'] = (float) $crosswalk['confidence_score'];
            }
        }
        unset($crosswalk);

        return [$occupation, $includeAliases ? ($occupation?->detail_aliases ?? []) : [], $crosswalks];
    }

    private function checkedEntry(string $slug, string $locale): array
    {
        $entry = $this->pages->fileEntry($slug, $locale);
        $path = $this->content->checkedFilePath($slug, $locale);
        if (filesize($path) !== $entry['bytes']
            || ! hash_equals($entry['sha256'], hash_file('sha256', $path))) {
            throw new CareerCurrentAuthorityPackageFailure('CURRENT_CONTENT_V3_FILE_HASH_MISMATCH');
        }

        return $entry;
    }

    private function hasIndexableAlternate(string $slug, string $locale): bool
    {
        $alternateLocale = $locale === 'en' ? 'zh-CN' : 'en';
        try {
            $projection = $this->publication->filePagePublication($slug, $alternateLocale);
            if (! $this->publication->jobDetailProjectionItemIsPublished($projection)) {
                return false;
            }
            $this->checkedEntry($slug, $alternateLocale);

            return $this->content->hasPublicBody($slug, $alternateLocale);
        } catch (\Throwable $error) {
            Log::notice('career_alternate_index_unavailable', [
                'canonical_slug' => $slug,
                'locale' => $alternateLocale,
                'error_type' => $error::class,
            ]);

            return false;
        }
    }

    public function traditionalTitle(string $slug): ?string
    {
        $projection = $this->publication->filePagePublication($slug, 'zh-CN');
        if (! $this->publication->jobDetailProjectionItemIsPublished($projection)
            || ! isset($this->content->authority()['entries'][$slug]['zh-TW'])) {
            return null;
        }

        return $this->content->subjectName($slug, 'zh-TW');
    }

    public static function cacheKey(array $page): string
    {
        return self::cacheKeyFromIdentity(
            (string) $page['subject']['canonical_slug'],
            (string) $page['locale'],
            (string) $page['source_content_sha256'],
            (string) ($page['contract_version'] ?? CareerPageProjector::VERSION),
        );
    }

    private static function cacheKeyFromIdentity(
        string $slug,
        string $locale,
        string $sourceHash,
        string $contractVersion = CareerPageProjector::VERSION,
    ): string {
        // Earlier forever-cached v2 pages compacted recruitment signals into stubs.
        if ($contractVersion === CareerPageProjector::LIGHTWEIGHT_VERSION) {
            $contractVersion .= ':r2';
        }

        return 'career:page:'.$contractVersion.":{$slug}:{$locale}:{$sourceHash}";
    }

    private function validCachedPage(
        mixed $page,
        string $slug,
        string $locale,
        string $sourceHash,
        string $contractVersion = CareerPageProjector::VERSION,
    ): bool {
        return is_array($page)
            && ($page['contract_version'] ?? null) === $contractVersion
            && ($page['locale'] ?? null) === $locale
            && data_get($page, 'subject.canonical_slug') === $slug
            && ($page['source_content_sha256'] ?? null) === $sourceHash
            && is_array($page['content'] ?? null)
            && data_get($page, 'content.subject.canonical_slug') === $slug
            && data_get($page, 'content.source_content_sha256') === $sourceHash;
    }

    public function seo(array $bundle): array
    {
        $page = $bundle['career_page'];
        $path = $bundle['seo_contract']['canonical_path'];
        $title = $page['seo']['title']['text'] ?? $page['subject']['name'];
        $description = $page['seo']['description']['text'];
        $indexable = $bundle['seo_contract']['index_eligible'] === true;
        $robots = $indexable ? 'index,follow' : 'noindex,follow';
        $alternates = [];
        if ($indexable) {
            foreach (['en' => 'en', 'zh-CN' => 'zh', 'zh-TW' => 'zh-TW'] as $locale => $segment) {
                $slug = $page['subject']['canonical_slug'];
                $publicationLocale = $locale === 'zh-TW' ? 'zh-CN' : $locale;
                if (isset($this->content->authority()['entries'][$slug][$locale])
                    && $this->publication->jobDetailProjectionItemIsPublished($this->publication->filePagePublication($slug, $publicationLocale))
                    && $this->content->hasPublicBody($slug, $locale)) {
                    $alternates[$locale] = '/'.$segment.'/career/jobs/'.$slug;
                }
            }
        }
        $meta = ['title' => $title, 'description' => $description, 'canonical' => $path,
            'robots' => $robots, 'hreflang' => $alternates];

        $meta['alternates'] = $meta['hreflang'];
        $meta['og'] = ['title' => $title, 'description' => $description, 'url' => $path, 'image' => null];
        $meta['twitter'] = ['title' => $title, 'description' => $description, 'image' => null];

        return ['meta' => $meta, 'jsonld' => null, 'seo_surface_v1' => [
            'metadata_contract_version' => 'seo.surface.v1', 'surface_type' => 'career_job_detail',
            'canonical_url' => $path, 'robots_policy' => $robots, 'title' => $title,
            'description' => $description ?? '', 'index_eligible' => $indexable, 'index_state' => $indexable ? 'indexable' : 'noindex',
            'indexability_state' => $indexable ? 'indexable' : 'noindex', 'sitemap_state' => $indexable ? 'included' : 'excluded', 'llms_exposure_state' => $indexable ? 'allow' : 'withhold',
            'alternates' => $alternates,
            'structured_data_keys' => [], 'metadata_fingerprint' => $page['source_content_sha256'],
        ]];
    }
}
