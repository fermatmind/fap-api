<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Career\Publish\CareerRuntimePublishProjectionLookup;
use App\Http\Controllers\API\V0_5\SEO\SitemapSourceController;
use App\Services\Career\PublicProjectionMigration;
use App\Services\Ops\CacheLifecycleAlerts;
use App\Services\SEO\SitemapGenerator;
use App\Support\PublicProjectionCache as Cache;
use Illuminate\Cache\Lock;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Sleep;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

final class WarmSitemapSourceCacheCommand extends Command
{
    public const FINGERPRINT_CACHE_KEY = 'seo:sitemap-source:warm-fingerprint:v2';

    private const FINGERPRINT_SCHEMA_VERSION = 'fermatmind.sitemap-source-warm-fingerprint.v1';

    private const PUBLIC_ENUMERATION_AUTHORITY_VERSION = 'fermatmind.backend-sitemap-generator.v1';

    private const CACHE_SCHEMA_VERSION = 'seo.sitemap-source.v1';

    private const MEMORY_RETRY_DELAY_SECONDS = 5;

    private const MEMORY_RETRY_BUDGET_SECONDS = 30;

    private const CODE_FINGERPRINT_PATHS = [
        'app/Console/Commands/WarmSitemapSourceCacheCommand.php',
        'app/Http/Controllers/API/V0_5/SEO/SitemapSourceController.php',
        'app/Services/SEO/SitemapGenerator.php',
    ];

    protected $signature = 'seo:warm-sitemap-source-cache
        {--refresh-if-changed : Verify the exact authority fingerprint and rebuild only when it changed}
        {--json : Emit JSON output}';

    private array $fingerprintDiagnostics = [];

    protected $description = 'Warm the SEO sitemap-source fresh and stale caches outside the HTTP request path.';

    /** Keep the parent publication receipt intact, including when run through Artisan::call. */
    public static function refreshAfterPublication(): bool
    {
        try {
            $warm = app(self::class);
            $warm->setLaravel(app());

            return $warm->run(new ArrayInput(['--refresh-if-changed' => true, '--json' => true]), new NullOutput) === self::SUCCESS;
        } catch (\Throwable $exception) {
            report($exception);

            return false;
        }
    }

    public function handle(): int
    {
        $start = microtime(true);
        $refresh = (bool) $this->option('refresh-if-changed');
        $deadline = hrtime(true) + self::MEMORY_RETRY_BUDGET_SECONDS * 1_000_000_000;
        $maxRetries = intdiv(self::MEMORY_RETRY_BUDGET_SECONDS, self::MEMORY_RETRY_DELAY_SECONDS);

        for ($attempt = 0; ; $attempt++) {
            $this->fingerprintDiagnostics = [];
            try {
                return $this->warm($start, $refresh);
            } catch (\Throwable $error) {
                $memoryPressure = $error instanceof \RuntimeException
                    && $error->getCode() === PublicProjectionMigration::HOST_MEMORY_HEADROOM_FAILURE;
                if ($refresh && $memoryPressure && $attempt < $maxRetries
                    && hrtime(true) + self::MEMORY_RETRY_DELAY_SECONDS * 1_000_000_000 <= $deadline) {
                    // The previous attempt released its lease. Re-read authority after waiting.
                    Sleep::for(self::MEMORY_RETRY_DELAY_SECONDS)->seconds();

                    continue;
                }

                $reason = match (true) {
                    $memoryPressure => 'HOST_MEMORY_HEADROOM',
                    str_contains($error->getMessage(), 'OOM') => 'REDIS_OOM',
                    default => get_class($error),
                };
                $this->emitResult('failed', 0, round(microtime(true) - $start, 3), $reason);

                return self::FAILURE;
            }
        }
    }

    private function warm(float $start, bool $refresh): int
    {
        $lock = Cache::lock(SitemapSourceController::CACHE_KEY_LOCK, SitemapSourceController::LOCK_TTL_SECONDS);
        try {
            // Wait at most the scheduler lease; ordinary scheduler ticks stay nonblocking.
            $acquired = $refresh ? $lock->block(SitemapSourceController::LOCK_TTL_SECONDS) : $lock->get();
        } catch (LockTimeoutException) {
            $acquired = false;
        }
        if (! $acquired) {
            $this->emitResult('locked', 0, round(microtime(true) - $start, 3));

            return self::FAILURE;
        }

        try {
            // Resolve authority readers after contention, so waiting cannot bind an old projection.
            $controller = app(SitemapSourceController::class);
            $generator = app(SitemapGenerator::class);
            $projection = app(CareerRuntimePublishProjectionLookup::class);
            $authorityUrls = $generator->generateSitemapUrls();
            $payload = $controller->buildPayloadFromAuthorityUrls($authorityUrls, $projection);
            if ((int) ($payload['count'] ?? 0) < 1) {
                throw new \RuntimeException('Generated sitemap-source payload was empty.');
            }

            if ($refresh) {
                return $this->refreshIfChanged($controller, $payload, $authorityUrls, $start, $lock);
            }

            $this->assertPublicationLease($lock);
            $controller->storeCache($payload);

            return $this->emitResult('warmed', (int) ($payload['count'] ?? 0), round(microtime(true) - $start, 3));
        } finally {
            $lock->release();
        }
    }

    private function assertPublicationLease(Lock $lock): void
    {
        // A build that outlived its lease must not publish or release a successor's lock.
        // Redis renewal is atomic and succeeds only for this lock's owner token.
        if (! $lock->isOwnedByCurrentProcess() || ! $lock->refresh()) {
            throw new \RuntimeException('Sitemap source warm lock ownership lost.');
        }
    }

    /**
     * @param  array{ok: bool, source: string, count: int, items: list<array{loc: string, lastmod: string}>}  $payload
     * @param  list<array<string, mixed>>  $authorityUrls
     */
    private function refreshIfChanged(
        SitemapSourceController $controller,
        array $payload,
        array $authorityUrls,
        float $start,
        Lock $lock,
    ): int {
        $fingerprint = $this->buildFingerprint($authorityUrls);
        $cachedFingerprint = Cache::get(self::FINGERPRINT_CACHE_KEY);
        $cachedPayload = Cache::get(SitemapSourceController::CACHE_KEY_FRESH);
        $this->fingerprintDiagnostics = [
            'input_sha256' => $fingerprint['fingerprint_sha256'],
            'previous_input_sha256' => is_array($cachedFingerprint) ? ($cachedFingerprint['fingerprint_sha256'] ?? null) : null,
            'changed_components' => array_values(array_filter(array_keys($fingerprint),
                fn (string $key): bool => $key !== 'fingerprint_sha256'
                    && (! is_array($cachedFingerprint) || ($cachedFingerprint[$key] ?? null) !== $fingerprint[$key]))),
            'cached_receipt_valid' => $this->fingerprintReceiptMatches($cachedFingerprint, $fingerprint),
            'cached_payload_readable' => $this->cachePayloadIsReadable($cachedPayload),
        ];

        if (
            $this->fingerprintReceiptMatches($cachedFingerprint, $fingerprint)
            && $this->cachePayloadIsReadable($cachedPayload)
        ) {
            // Renew freshness only after the authority fingerprint, including removals, matches.
            $this->assertPublicationLease($lock);
            $controller->storeCache($cachedPayload);

            return $this->emitResult(
                'verified_unchanged',
                (int) ($cachedPayload['count'] ?? 0),
                round(microtime(true) - $start, 3),
            );
        }

        $this->assertPublicationLease($lock);
        $controller->storeCache($payload);
        $storedPayload = Cache::get(SitemapSourceController::CACHE_KEY_FRESH);
        if (! $this->cachePayloadIsReadable($storedPayload)) {
            throw new \RuntimeException('Sitemap source cache rebuild did not produce a readable backend authority payload.');
        }

        $receipt = [
            ...$fingerprint,
            'generated_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
        ];
        $this->assertPublicationLease($lock);
        if (! Cache::forever(self::FINGERPRINT_CACHE_KEY, $receipt)) {
            throw new \RuntimeException('Sitemap source authority fingerprint could not be published.');
        }

        return $this->emitResult(
            'rebuilt',
            (int) ($storedPayload['count'] ?? 0),
            round(microtime(true) - $start, 3),
        );
    }

    /**
     * @param  list<array<string, mixed>>  $authorityUrls
     * @return array{
     *   schema_version: string,
     *   fingerprint_sha256: string,
     *   public_enumeration_authority_version: string,
     *   authoritative_record_summary_sha256: string,
     *   cache_schema_version: string,
     *   code_fingerprint_sha256: string,
     *   normalization_identity_sha256: string,
     *   environment_identity_sha256: string
     * }
     */
    public function buildFingerprint(array $authorityUrls): array
    {
        $authoritySummary = collect($authorityUrls)
            ->map(static function (array $url): array {
                $slug = trim((string) ($url['slug'] ?? ''));

                return [
                    'slug' => $slug,
                    'loc' => trim((string) ($url['loc'] ?? '')),
                    // Static routes have no content timestamp; their paths and
                    // generator code hash are the actual authority identity.
                    'lastmod' => str_starts_with($slug, 'static-index:')
                        ? self::PUBLIC_ENUMERATION_AUTHORITY_VERSION
                        : trim((string) ($url['lastmod'] ?? '')),
                ];
            })
            ->sortBy([
                ['loc', 'asc'],
                ['slug', 'asc'],
            ])
            ->values()
            ->all();

        $codeHashes = [];
        foreach (self::CODE_FINGERPRINT_PATHS as $relativePath) {
            $absolutePath = base_path($relativePath);
            $digest = is_file($absolutePath) ? hash_file('sha256', $absolutePath) : false;
            if (! is_string($digest) || preg_match('/\A[a-f0-9]{64}\z/', $digest) !== 1) {
                throw new \RuntimeException(sprintf(
                    'Sitemap source fingerprint code authority is unavailable: %s.',
                    $relativePath,
                ));
            }
            $codeHashes[$relativePath] = $digest;
        }

        $components = [
            'public_enumeration_authority_version' => self::PUBLIC_ENUMERATION_AUTHORITY_VERSION,
            'authoritative_record_summary_sha256' => $this->fingerprint([
                'record_count' => count($authoritySummary),
                'published_indexable_records' => $authoritySummary,
            ]),
            'cache_schema_version' => self::CACHE_SCHEMA_VERSION,
            'code_fingerprint_sha256' => $this->fingerprint($codeHashes),
            'normalization_identity_sha256' => $this->fingerprint([
                'locales' => ['en', 'zh-CN'],
                'frontend_segments' => ['en', 'zh'],
                'cohorts' => [
                    'scales',
                    'articles',
                    'career_jobs',
                    'career_guides',
                    'personality_profiles',
                    'personality_public_content',
                    'personality_comparisons',
                    'topics',
                    'content_pages',
                    'static_index',
                ],
                'static_lastmod_identity' => self::PUBLIC_ENUMERATION_AUTHORITY_VERSION,
            ]),
            'environment_identity_sha256' => $this->fingerprint([
                'app_environment' => app()->environment(),
                'frontend_url' => rtrim((string) config('app.frontend_url', config('app.url', '')), '/'),
                'cache_default_store' => (string) config('cache.default'),
                'cache_prefix' => (string) config('cache.prefix'),
            ]),
        ];

        return [
            'schema_version' => self::FINGERPRINT_SCHEMA_VERSION,
            'fingerprint_sha256' => $this->fingerprint($components),
            ...$components,
        ];
    }

    private function cachePayloadIsReadable(mixed $payload): bool
    {
        if (! is_array($payload) || array_is_list($payload)) {
            return false;
        }

        $items = $payload['items'] ?? null;

        return ($payload['ok'] ?? false) === true
            && ($payload['source'] ?? null) === 'backend_sitemap_generator'
            && is_int($payload['count'] ?? null)
            && ($payload['count'] ?? 0) >= 1
            && is_array($items)
            && count($items) === $payload['count']
            && collect($items)->every(static fn (mixed $item): bool => is_array($item)
                && trim((string) ($item['loc'] ?? '')) !== ''
                && is_string($item['lastmod'] ?? null)
                && ($item['lastmod'] === '' || strtotime($item['lastmod']) !== false));
    }

    /**
     * @param  array<string, string>  $expected
     */
    private function fingerprintReceiptMatches(mixed $cached, array $expected): bool
    {
        if (! is_array($cached) || array_is_list($cached)) {
            return false;
        }

        $expectedKeys = [...array_keys($expected), 'generated_at'];
        $actualKeys = array_keys($cached);
        sort($expectedKeys);
        sort($actualKeys);
        if ($actualKeys !== $expectedKeys) {
            return false;
        }

        foreach ($expected as $field => $value) {
            if (! is_string($cached[$field] ?? null) || ! hash_equals($value, $cached[$field])) {
                return false;
            }
        }

        return is_string($cached['generated_at'] ?? null)
            && preg_match('/\A20[0-9]{2}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z\z/', $cached['generated_at']) === 1;
    }

    private function fingerprint(mixed $value): string
    {
        return hash('sha256', json_encode(
            $this->canonicalize($value),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        ));
    }

    private function canonicalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map(fn (mixed $item): mixed => $this->canonicalize($item), $value);
        }

        ksort($value, SORT_STRING);
        foreach ($value as $key => $item) {
            $value[$key] = $this->canonicalize($item);
        }

        return $value;
    }

    private function emitResult(string $status, int $count, float $elapsed, ?string $error = null): int
    {
        app(CacheLifecycleAlerts::class)->observe('sitemap_refresh',
            ! in_array($status, ['failed', 'locked'], true), $error === 'REDIS_OOM');
        if ((bool) $this->option('json')) {
            $payload = [
                'status' => $status,
                'count' => $count,
                'elapsed_seconds' => $elapsed,
                'fingerprint_diagnostics' => $this->fingerprintDiagnostics,
            ];
            if ($error !== null && $error !== '') {
                $payload['error'] = $error;
            }

            $this->line((string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $suffix = $error === null || $error === '' ? '' : " error=\"{$error}\"";
        $this->line("status={$status} count={$count} elapsed={$elapsed}s{$suffix}");

        return self::SUCCESS;
    }
}
