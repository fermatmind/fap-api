<?php

declare(strict_types=1);

namespace App\Filament\Ops\Support;

use App\Models\Article;
use App\Services\Audit\AuditLogger;
use App\Services\Cms\ArticleReviewedCounterpartService;
use App\Services\Cms\ContentReleasePathPlanner;
use App\Services\Ops\OpsAlertService;
use App\Support\Logging\SensitiveDiagnosticRedactor;
use App\Support\SevenSinsArticleScope;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

final class ContentReleaseFollowUp
{
    public static function articleCacheConfigured(): bool
    {
        return self::cacheInvalidationUrls() !== [] && self::cacheInvalidationSecret() !== '';
    }

    /** Strict closeout for an already committed native article publication. */
    public static function dispatchArticlePathsStrict(Article $article, string $source, bool $includeDiscoverability = false, bool $includeReviewedCounterparts = true): void
    {
        if (! self::articleCacheConfigured()) {
            throw new \RuntimeException('Article cache transport is not configured.');
        }
        $planner = app(ContentReleasePathPlanner::class);
        $paths = $planner->paths('article', $article);
        if ($paths === []) {
            throw new \RuntimeException('No committed article paths were resolved.');
        }
        if ($includeDiscoverability) {
            $paths[] = '/sitemap.xml';
        }
        $receipts = self::dispatchExplicitPaths('article', $article, $paths, $source,
            Request::create('/ops/articles/controlled-publication', 'POST'),
            contentExtras: SevenSinsArticleScope::target($article) ? [
                'translation_group_id' => $article->translation_group_id,
                'source_article_id' => (int) $article->source_article_id,
                'published_revision_id' => (int) $article->published_revision_id,
            ] : [],
            broadcast: false, throwOnFailure: true,
            expectedCacheReceipt: [
                'revalidated_paths' => $planner->expectedArticleReceiptPaths($article, $paths),
                'rejected_paths' => [],
                'invalidated_tags' => [
                    'article-detail:'.$article->locale.':'.$article->slug,
                    'article-seo:'.$article->locale.':'.$article->slug,
                ],
            ], includeReviewedCounterparts: $includeReviewedCounterparts && ! SevenSinsArticleScope::target($article));
        if (count($receipts) !== count(self::cacheInvalidationUrls())) {
            throw new \RuntimeException('Article cache acknowledgement is missing.');
        }
    }

    /** Strict acknowledgement for one revision-bound detail, without follow-ups. */
    public static function dispatchArticleDetailStrict(Article $article, string $canonicalPath, string $bodySha256, string $source, Request $request): array
    {
        if (! self::articleCacheConfigured()) {
            throw new \RuntimeException('Article cache transport is not configured.');
        }

        $receipts = self::dispatchExplicitPaths(
            'article', $article, [$canonicalPath], $source, $request,
            [
                'path_scope' => 'article_detail_only',
                'published_revision_id' => (int) $article->published_revision_id,
                'content_sha256' => $bodySha256,
            ],
            broadcast: false,
            throwOnFailure: true,
            expectedCacheReceipt: [
                'revalidated_paths' => [$canonicalPath],
                'invalidated_tags' => [
                    'article-detail:'.$article->locale.':'.$article->slug,
                    'article-seo:'.$article->locale.':'.$article->slug,
                ],
                'rejected_paths' => [],
            ],
            includeReviewedCounterparts: false,
        );
        if (count($receipts) !== count(self::cacheInvalidationUrls())) {
            throw new \RuntimeException('Article cache acknowledgement is missing.');
        }

        return $receipts;
    }

    public static function dispatch(string $type, object $record, string $source, ?Request $request = null): void
    {
        $request ??= app()->bound('request') && request() instanceof Request
            ? request() : Request::create('/ops/content-release', 'POST');
        $payload = self::payload($type, $record, $source);
        self::dispatchPayload($request, $payload);
        if ($type === 'article' && $record instanceof Article) {
            self::dispatchReviewedPeers($record, $source, false);
        }
    }

    /** Raw bindings remain usable for cache removal after a revision invalidates correspondence. */
    private static function dispatchReviewedPeers(Article $article, string $source, bool $throwOnFailure): void
    {
        foreach (app(ArticleReviewedCounterpartService::class)->cachePeers($article) as $peer) {
            try {
                self::dispatchArticlePathsStrict($peer, $source, includeReviewedCounterparts: false);
            } catch (\Throwable $exception) {
                if ($throwOnFailure) {
                    throw $exception;
                }
            }
        }
    }

    /**
     * @param  list<string>  $paths
     * @param  array<string, mixed>  $contentExtras
     */
    public static function dispatchExplicitPaths(
        string $type,
        object $record,
        array $paths,
        string $source,
        Request $request,
        array $contentExtras = [],
        bool $broadcast = true,
        bool $throwOnFailure = false,
        ?array $expectedCacheReceipt = null,
        bool $includeReviewedCounterparts = true,
    ): array {
        $payload = self::payload(
            type: $type,
            record: $record,
            source: $source,
            paths: self::normalizePaths($paths),
            contentExtras: $contentExtras,
            event: 'content_release_revalidate',
        );

        $receipts = self::dispatchPayload($request, $payload, $broadcast, $throwOnFailure, $expectedCacheReceipt);
        if ($includeReviewedCounterparts && $type === 'article' && $record instanceof Article) {
            self::dispatchReviewedPeers($record, $source, $throwOnFailure);
        }

        return $receipts;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private static function dispatchPayload(
        Request $request,
        array $payload,
        bool $broadcast = true,
        bool $throwOnFailure = false,
        ?array $expectedCacheReceipt = null,
    ): array {
        $cacheReceipts = [];
        $cacheInvalidationUrls = self::cacheInvalidationUrls();
        $cacheInvalidationSecret = self::cacheInvalidationSecret();

        if ($cacheInvalidationUrls === [] || $cacheInvalidationSecret === '') {
            self::auditCacheConfigMissing(
                request: $request,
                payload: $payload,
                missingUrls: $cacheInvalidationUrls === [],
                missingSecret: $cacheInvalidationSecret === ''
            );
        } else {
            foreach ($cacheInvalidationUrls as $endpoint) {
                $receipt = self::postEvent(
                    request: $request,
                    action: 'content_release_cache_signal',
                    endpoint: $endpoint,
                    payload: $payload,
                    alertLabel: 'cache invalidation',
                    throwOnFailure: $throwOnFailure,
                    expectedReceipt: $expectedCacheReceipt,
                );
                if ($receipt !== null) {
                    $cacheReceipts[] = $receipt;
                }
            }
        }

        $broadcastWebhook = self::broadcastWebhook();
        if ($broadcast && $broadcastWebhook !== '') {
            self::postEvent(
                request: $request,
                action: 'content_release_broadcast',
                endpoint: $broadcastWebhook,
                payload: $payload,
                alertLabel: 'event broadcast'
            );
        }

        return $cacheReceipts;
    }

    /**
     * @return list<string>
     */
    private static function cacheInvalidationUrls(): array
    {
        return array_values(array_filter(array_map(
            static fn (mixed $value): string => trim((string) $value),
            (array) config('ops.content_release_observability.cache_invalidation_urls', [])
        )));
    }

    private static function broadcastWebhook(): string
    {
        return trim((string) config('ops.content_release_observability.broadcast_webhook', ''));
    }

    /**
     * @param  list<string>|null  $paths
     * @param  array<string, mixed>  $contentExtras
     * @return array<string, mixed>
     */
    private static function payload(
        string $type,
        object $record,
        string $source,
        ?array $paths = null,
        array $contentExtras = [],
        string $event = 'content_release_publish',
    ): array {
        $title = trim((string) data_get($record, 'title', 'Untitled'));
        $locale = trim((string) data_get($record, 'locale', ''));
        $publishedAt = optional(data_get($record, 'published_at'))?->toISOString();
        $paths = $paths ?? self::invalidateUrls($type, $record);
        $verb = $event === 'content_release_publish' ? 'published' : 'revalidated';

        return [
            'event' => $event,
            'text' => sprintf(
                '[CMS release] %s %s via %s (%s)',
                $title !== '' ? $title : 'Untitled',
                $verb,
                $source,
                $type
            ),
            'source' => $source,
            'content' => [
                'type' => $type,
                'id' => (int) data_get($record, 'id'),
                'org_id' => (int) data_get($record, 'org_id', 0),
                'title' => $title,
                'slug' => trim((string) data_get($record, 'slug', '')),
                'locale' => $locale,
                'status' => trim((string) data_get($record, 'status', 'published')),
                'visibility' => data_get($record, 'is_public') ? 'public' : 'private',
                'published_at' => $publishedAt,
            ] + $contentExtras,
            'cache_signal' => [
                'kind' => 'invalidate',
                'paths' => $paths,
            ] + (data_get($contentExtras, 'path_scope') === 'article_detail_only'
                ? []
                : ['urls' => $paths]),
        ];
    }

    /**
     * @return list<string>
     */
    private static function invalidateUrls(string $type, object $record): array
    {
        return app(ContentReleasePathPlanner::class)->paths($type, $record);
    }

    /**
     * @param  list<string>  $paths
     * @return list<string>
     */
    private static function normalizePaths(array $paths): array
    {
        $normalized = [];
        foreach ($paths as $path) {
            $path = trim($path);
            if ($path === '' || ! str_starts_with($path, '/')) {
                continue;
            }

            $normalized[] = $path;
        }

        return array_values(array_unique($normalized));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private static function auditCacheConfigMissing(
        Request $request,
        array $payload,
        bool $missingUrls,
        bool $missingSecret,
    ): void {
        app(AuditLogger::class)->log(
            $request,
            'content_release_cache_config_missing',
            (string) data_get($payload, 'content.type', 'content'),
            (string) data_get($payload, 'content.id', ''),
            [
                'source' => (string) data_get($payload, 'source', 'unknown'),
                'title' => data_get($payload, 'content.title', ''),
                'locale' => data_get($payload, 'content.locale', ''),
                'missing_cache_invalidation_urls' => $missingUrls,
                'missing_cache_invalidation_secret' => $missingSecret,
                'planned_paths' => self::redactStringList(data_get($payload, 'cache_signal.paths', [])),
            ],
            reason: 'cms_release_observability',
            result: 'failed',
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private static function postEvent(
        Request $request,
        string $action,
        string $endpoint,
        array $payload,
        string $alertLabel,
        bool $throwOnFailure = false,
        ?array $expectedReceipt = null,
    ): ?array {
        $audit = app(AuditLogger::class);
        $meta = [
            'endpoint' => SensitiveDiagnosticRedactor::redactString($endpoint),
            'source' => (string) ($payload['source'] ?? 'unknown'),
            'title' => data_get($payload, 'content.title', ''),
            'locale' => data_get($payload, 'content.locale', ''),
            'visibility' => data_get($payload, 'content.visibility', ''),
            'published_at' => data_get($payload, 'content.published_at'),
            'cache_urls' => self::redactStringList(data_get($payload, 'cache_signal.urls', [])),
        ];

        try {
            $requestBuilder = Http::acceptJson()
                ->timeout((int) config('ops.content_release_observability.http_timeout_seconds', 5))
                ->withHeaders([
                    'X-FM-Content-Release-Source' => (string) ($payload['source'] ?? 'unknown'),
                ]);

            $secret = self::cacheInvalidationSecret();
            $body = self::jsonBody($payload);
            if ($secret !== '' && $action === 'content_release_cache_signal') {
                $requestBuilder = $requestBuilder->withHeaders(self::hmacHeaders($secret, $body));
            }

            $response = $requestBuilder->withBody($body, 'application/json')->post($endpoint);

            if (! $response->successful()) {
                throw new RequestException($response);
            }

            $receipt = $response->json();
            if ($action === 'content_release_cache_signal'
                && data_get($payload, 'content.type') === 'article'
                && (! is_array($receipt) || ($receipt['ok'] ?? null) !== true)) {
                throw new \RuntimeException('Article cache revalidation was not acknowledged.');
            }
            if ($expectedReceipt !== null) {
                if (! is_array($receipt) || ! self::receiptMatches($receipt, $expectedReceipt)) {
                    throw new \RuntimeException('Cache revalidation receipt did not match the exact requested scope.');
                }
            }

            $audit->log(
                $request,
                $action,
                (string) data_get($payload, 'content.type', 'content'),
                (string) data_get($payload, 'content.id', ''),
                $meta + ['http_status' => $response->status()],
                reason: 'cms_release_observability',
                result: 'success',
            );

            return is_array($receipt) ? $receipt : null;
        } catch (\Throwable $exception) {
            $audit->log(
                $request,
                $action,
                (string) data_get($payload, 'content.type', 'content'),
                (string) data_get($payload, 'content.id', ''),
                $meta + ['error' => SensitiveDiagnosticRedactor::redactString(trim($exception->getMessage()))],
                reason: 'cms_release_observability',
                result: 'failed',
            );

            self::alertFailure($request, $payload, $endpoint, $alertLabel, $exception);

            if ($throwOnFailure) {
                throw $exception;
            }

            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $receipt
     * @param  array<string, mixed>  $expected
     */
    private static function receiptMatches(array $receipt, array $expected): bool
    {
        foreach (['revalidated_paths', 'invalidated_tags', 'rejected_paths'] as $key) {
            if (! array_key_exists($key, $receipt) || $receipt[$key] !== ($expected[$key] ?? null)) {
                return false;
            }
        }

        return true;
    }

    private static function cacheInvalidationSecret(): string
    {
        $hmacSecret = trim((string) config('ops.content_release_observability.hmac_revalidation_secret', ''));
        if ($hmacSecret !== '') {
            return $hmacSecret;
        }

        return trim((string) config('ops.content_release_observability.cache_invalidation_secret', ''));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private static function jsonBody(array $payload): string
    {
        return (string) json_encode(
            $payload,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE,
        );
    }

    /**
     * @return array<string, string>
     */
    private static function hmacHeaders(string $secret, string $body): array
    {
        $timestamp = (string) time();
        $nonce = bin2hex(random_bytes(16));
        $signature = hash_hmac('sha256', $timestamp.'.'.$nonce.'.'.$body, $secret);

        return [
            'X-FM-Content-Release-Timestamp' => $timestamp,
            'X-FM-Content-Release-Nonce' => $nonce,
            'X-FM-Content-Release-Signature' => 'sha256='.$signature,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private static function alertFailure(
        Request $request,
        array $payload,
        string $endpoint,
        string $alertLabel,
        \Throwable $exception,
    ): void {
        $alertWebhook = trim((string) config('ops.alert.webhook', ''));
        if ($alertWebhook === '') {
            return;
        }

        $message = sprintf(
            '[CMS release follow-up failed] %s for %s #%s via %s -> %s (%s)',
            $alertLabel,
            (string) data_get($payload, 'content.type', 'content'),
            (string) data_get($payload, 'content.id', ''),
            (string) data_get($payload, 'source', 'unknown'),
            SensitiveDiagnosticRedactor::redactString($endpoint),
            SensitiveDiagnosticRedactor::redactString(trim($exception->getMessage()))
        );

        OpsAlertService::send($message);

        app(AuditLogger::class)->log(
            $request,
            'content_release_failure_alert',
            (string) data_get($payload, 'content.type', 'content'),
            (string) data_get($payload, 'content.id', ''),
            [
                'title' => data_get($payload, 'content.title', ''),
                'source' => data_get($payload, 'source', ''),
                'alert_label' => $alertLabel,
                'failed_endpoint' => SensitiveDiagnosticRedactor::redactString($endpoint),
                'alert_webhook_fingerprint' => SensitiveDiagnosticRedactor::fingerprint($alertWebhook),
            ],
            reason: 'cms_release_observability',
            result: 'success',
        );
    }

    /**
     * @return list<string>
     */
    private static function redactStringList(mixed $values): array
    {
        if (! is_array($values)) {
            return [];
        }

        return array_values(array_map(
            static fn (mixed $value): string => SensitiveDiagnosticRedactor::redactString((string) $value),
            $values
        ));
    }
}
