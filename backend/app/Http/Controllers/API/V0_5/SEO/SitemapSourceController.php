<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\V0_5\SEO;

use App\Console\Commands\CareerPublicResolutionTypeMatrix;
use App\Domain\Career\Display\CareerContentV3CanonicalReader;
use App\Domain\Career\Display\CareerCurrentIdentity;
use App\Domain\Career\Publish\CareerRuntimePublishProjectionLookup;
use App\Domain\Career\Publish\CareerRuntimePublishProjectionService;
use App\Http\Controllers\Controller;
use App\Services\Career\PublicCareerAuthorityResponseCache;
use App\Services\SEO\SitemapGenerator;
use App\Support\PublicProjectionCache as Cache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SitemapSourceController extends Controller
{
    // Old schedulers retain v1 while this release validates Current body eligibility.
    // Separate identities keep their shared-cache writes from replacing this candidate.
    public const CACHE_KEY_FRESH = 'seo:sitemap-source:v2:fresh';

    public const CACHE_KEY_STALE = 'seo:sitemap-source:v2:stale';

    public const CACHE_KEY_LOCK = 'seo:sitemap-source:v2:lock';

    public const FRESH_TTL_SECONDS = 600;

    public const LOCK_TTL_SECONDS = 120;

    private const FALLBACK_LASTMOD = '2026-06-08T00:00:00+00:00';

    private const FALLBACK_PATHS = [
        '/',
        '/en',
        '/zh',
        '/en/tests',
        '/zh/tests',
        '/en/career',
        '/zh/career',
        '/en/holland-test/pdf-download',
        '/zh/holland-test/pdf-download',
        '/en/tests/mbti-personality-test-16-personality-types',
        '/zh/tests/mbti-personality-test-16-personality-types',
        '/en/tests/big-five-personality-test',
        '/zh/tests/big-five-personality-test',
        '/en/tests/enneagram-personality-test',
        '/zh/tests/enneagram-personality-test',
        '/en/tests/holland-career-interest-test-riasec',
        '/zh/tests/holland-career-interest-test-riasec',
        '/en/method-boundaries',
        '/zh/method-boundaries',
        '/en/reliability-validity',
        '/zh/reliability-validity',
        '/en/privacy',
        '/zh/privacy',
    ];

    private const PRIVATE_PATH_PATTERN = '#^/(?:en|zh)?/?(?:result|results|orders?|share|pay|payment|history)(?:/|$)|^/(?:en|zh)/tests/[^/]+/take(?:/|$)#i';

    public function index(Request $request): JsonResponse
    {
        $fresh = Cache::get(self::CACHE_KEY_FRESH);
        if ($request->query('projection_contract') === 'career.navigation.links.v1') {
            return $this->careerNavigationLinks($fresh, $request->query('include_traditional') === '1');
        }
        if (is_array($fresh)) {
            return $this->cachedResponse($fresh, 'hit');
        }

        // Dynamic URLs may have been depublished since this cache was written.
        Cache::forget(self::CACHE_KEY_STALE);

        return $this->cachedResponse($this->fallbackPayload(), 'fallback');
    }

    private function careerNavigationLinks(mixed $fresh, bool $traditional): JsonResponse
    {
        $paths = [];
        if (is_array($fresh) && ($fresh['ok'] ?? null) === true
            && ($fresh['source'] ?? null) === 'backend_sitemap_generator'
            && is_array($fresh['items'] ?? null) && ($fresh['count'] ?? null) === count($fresh['items'])) {
            $reader = app(CareerContentV3CanonicalReader::class);
            $slugs = $reader->forPageRequest(fn (): array => array_fill_keys($reader->authority()['slugs'], true));
            foreach ($fresh['items'] as $item) {
                $url = parse_url((string) ($item['loc'] ?? ''));
                $path = is_array($url) ? ($url['path'] ?? '') : '';
                if (preg_match('#^/(?:en|zh|zh-TW)/career/jobs/([a-z0-9-]+)$#D', $path, $matches) !== 1
                    || (! $traditional && str_starts_with($path, '/zh-TW/'))) {
                    continue;
                }
                if (($url['scheme'] ?? null) !== 'https'
                    || ! in_array($url['host'] ?? null, ['fermatmind.com', 'www.fermatmind.com'], true)
                    || isset($url['query']) || isset($url['fragment'])
                    || isset($url['user']) || isset($url['pass'])
                    || ! isset($slugs[$matches[1]]) || isset($paths[$path])) {
                    $paths = [];
                    break;
                }
                $paths[$path] = true;
            }
        }

        $targets = array_keys($paths);
        sort($targets, SORT_STRING);

        return response()->json([
            'contract_version' => 'career.navigation.links.v1',
            'paths' => $targets,
        ], $paths === [] ? 503 : 200)->header('Cache-Control', 'private, no-store');
    }

    /**
     * @return array{ok: bool, source: string, count: int, items: list<array{loc: string, lastmod: string}>}
     */
    public function buildPayload(SitemapGenerator $generator, CareerRuntimePublishProjectionLookup $projection): array
    {
        return $this->buildPayloadFromAuthorityUrls($generator->generateSitemapUrls(), $projection);
    }

    /**
     * @param  list<array<string, mixed>>  $authorityUrls
     * @return array{ok: bool, source: string, count: int, items: list<array{loc: string, lastmod: string}>}
     */
    public function buildPayloadFromAuthorityUrls(array $authorityUrls, CareerRuntimePublishProjectionLookup $projection): array
    {
        $careerIdentity = app(CareerCurrentIdentity::class);
        $careerContent = app(CareerContentV3CanonicalReader::class);
        $careerCache = app(PublicCareerAuthorityResponseCache::class);
        $items = collect($authorityUrls)
            ->map(static function (array $item): array {
                return [
                    'loc' => (string) ($item['loc'] ?? ''),
                    'lastmod' => (string) ($item['lastmod'] ?? ''),
                ];
            })
            ->filter(static fn (array $item): bool => $item['loc'] !== '')
            ->map(fn (array $item): array => [
                ...$item,
                'loc' => $this->normalizeOwnedCanonicalUrl($item['loc']),
            ])
            ->filter(fn (array $item): bool => ! $this->isCareerJobDetailUrl($item['loc'])
                || $this->isRuntimePublishedCareerJobDetailUrl($item['loc'], $projection, $careerIdentity, $careerContent, $careerCache))
            ->values()
            ->all();

        return [
            'ok' => true,
            'source' => 'backend_sitemap_generator',
            'count' => count($items),
            'items' => $items,
        ];
    }

    /**
     * @return array{ok: bool, source: string, count: int, items: list<array{loc: string, lastmod: string}>}
     */
    public function fallbackPayload(): array
    {
        $baseUrl = $this->fallbackBaseUrl();
        $items = collect(self::FALLBACK_PATHS)
            ->map(fn (string $path): string => $this->normalizeFallbackPath($path))
            ->unique()
            ->filter(fn (string $path): bool => ! $this->isPrivateFallbackPath($path))
            ->map(fn (string $path): array => [
                'loc' => $path === '/' ? $baseUrl : $baseUrl.$path,
                'lastmod' => in_array($path, ['/en/career', '/zh/career', '/en/holland-test/pdf-download', '/zh/holland-test/pdf-download'], true)
                    ? ''
                    : self::FALLBACK_LASTMOD,
            ])
            ->values()
            ->all();

        return [
            'ok' => true,
            'source' => 'backend_sitemap_generator_fallback',
            'count' => count($items),
            'items' => $items,
        ];
    }

    /**
     * @param  array{ok: bool, source: string, count: int, items: list<array{loc: string, lastmod: string}>}  $payload
     */
    public function storeCache(array $payload, int $ttlSeconds = self::FRESH_TTL_SECONDS): void
    {
        if ($ttlSeconds < 1 || $ttlSeconds > self::FRESH_TTL_SECONDS) {
            throw new \RuntimeException('Sitemap candidate freshness is invalid.');
        }
        if (($payload['ok'] ?? null) !== true || ($payload['source'] ?? null) !== 'backend_sitemap_generator'
            || ! is_array($payload['items'] ?? null) || count($payload['items']) < 1
            || ($payload['count'] ?? null) !== count($payload['items'])) {
            throw new \RuntimeException('Sitemap candidate authority or completeness is invalid.');
        }
        $seen = [];
        foreach ($payload['items'] as $item) {
            $loc = $item['loc'] ?? '';
            $parts = is_string($loc) ? parse_url($loc) : false;
            if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https'
                || ($parts['host'] ?? '') !== parse_url($this->fallbackBaseUrl(), PHP_URL_HOST)
                || isset($parts['query']) || isset($parts['fragment']) || isset($parts['user'])
                || $this->isPrivateFallbackPath($parts['path'] ?? '/')
                || ! is_string($item['lastmod'] ?? null)
                || ($item['lastmod'] !== '' && strtotime($item['lastmod']) === false)
                || isset($seen[$loc])) {
                throw new \RuntimeException('Sitemap candidate contains an invalid or duplicate public URL.');
            }
            $seen[$loc] = true;
        }
        if (! Cache::put(self::CACHE_KEY_FRESH, $payload, $ttlSeconds)) {
            throw new \RuntimeException('Sitemap authority cache write failed.');
        }
        if (Cache::get(self::CACHE_KEY_FRESH) !== $payload) {
            throw new \RuntimeException('Sitemap authority cache readback failed.');
        }
        Cache::forget(self::CACHE_KEY_STALE);
    }

    /**
     * @param  array{ok: bool, source: string, count: int, items: list<array{loc: string, lastmod: string}>}  $payload
     */
    private function cachedResponse(array $payload, string $cacheState): JsonResponse
    {
        $cacheControl = match ($cacheState) {
            'fallback' => 'public, max-age=30, s-maxage=60',
            default => 'public, max-age=300, s-maxage=600',
        };

        return response()->json([...$payload, 'career_current_identity' => app(CareerCurrentIdentity::class)->inventory()])
            ->header('X-Fermat-Cache', $cacheState)
            ->header('Cache-Control', $cacheControl);
    }

    private function normalizeOwnedCanonicalUrl(string $loc): string
    {
        $normalized = trim($loc);
        if ($normalized === '') {
            return '';
        }

        $parts = parse_url($normalized);
        if (! is_array($parts)) {
            return $normalized;
        }

        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host !== 'fermatmind.com' && $host !== 'www.fermatmind.com') {
            return $normalized;
        }

        $path = (string) ($parts['path'] ?? '/');
        $query = isset($parts['query']) && $parts['query'] !== '' ? '?'.$parts['query'] : '';

        return $this->fallbackBaseUrl().$path.$query;
    }

    private function isCareerJobDetailUrl(string $loc): bool
    {
        return $this->careerJobDetailRouteParts($loc) !== null;
    }

    private function isRuntimePublishedCareerJobDetailUrl(
        string $loc,
        CareerRuntimePublishProjectionLookup $projection,
        CareerCurrentIdentity $careerIdentity,
        CareerContentV3CanonicalReader $content,
        PublicCareerAuthorityResponseCache $careerCache,
    ): bool {
        $route = $this->careerJobDetailRouteParts($loc);
        if ($route === null || $careerIdentity->isAlias($route['slug'])) {
            return false;
        }

        $locale = $route['locale'] === 'zh' ? 'zh-CN' : 'en';
        $current = isset($content->authority()['entries'][$route['slug']][$locale]);
        // Current file pages and their inventories must use the same validated
        // active publication snapshot, including promotions newer than generation.
        $item = $current
            ? $careerCache->filePagePublication($route['slug'], $locale)
            : $projection->itemForSlug($route['slug'], $route['locale']);
        if (! is_array($item)) {
            return false;
        }

        $published = ($item['public_resolution_type'] ?? null) === CareerPublicResolutionTypeMatrix::PUBLIC_CANONICAL_JOB
            && ($item['runtime_publish_state'] ?? null) === CareerRuntimePublishProjectionService::STATE_PUBLISHED
            && ($item['detail_route_enabled'] ?? false) === true
            && ($item['canonical_self'] ?? false) === true
            && ($item['robots_indexable'] ?? false) === true
            && ($item['release_gate_pass'] ?? false) === true;
        if (! $published) {
            return false;
        }

        return ! $current || $content->hasPublicBody($route['slug'], $locale);
    }

    /**
     * @return array{locale: string, slug: string}|null
     */
    private function careerJobDetailRouteParts(string $loc): ?array
    {
        $parts = parse_url($loc);
        $path = is_array($parts) ? (string) ($parts['path'] ?? '') : '';

        if (preg_match('#^/(en|zh)/career/jobs/([^/]+)$#i', $path, $matches) !== 1) {
            return null;
        }

        $slug = strtolower(trim(rawurldecode((string) $matches[2])));
        if ($slug === '') {
            return null;
        }

        return [
            'locale' => strtolower((string) $matches[1]) === 'zh' ? 'zh' : 'en',
            'slug' => $slug,
        ];
    }

    private function fallbackBaseUrl(): string
    {
        $configured = rtrim((string) config('app.frontend_url', config('app.url', 'https://fermatmind.com')), '/');
        if ($configured === '') {
            $configured = 'https://fermatmind.com';
        }

        $parts = parse_url($configured);
        if (! is_array($parts)) {
            return 'https://fermatmind.com';
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
        $host = strtolower((string) ($parts['host'] ?? 'fermatmind.com'));
        if ($host === 'www.fermatmind.com') {
            $host = 'fermatmind.com';
        }

        if ($scheme !== 'http' && $scheme !== 'https') {
            $scheme = 'https';
        }

        return $scheme.'://'.$host;
    }

    private function normalizeFallbackPath(string $path): string
    {
        $normalized = '/'.ltrim(trim($path), '/');

        $trimmed = rtrim($normalized, '/');

        return $trimmed === '' ? '/' : $trimmed;
    }

    private function isPrivateFallbackPath(string $path): bool
    {
        return preg_match(self::PRIVATE_PATH_PATTERN, $path) === 1;
    }
}
