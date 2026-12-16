<?php

declare(strict_types=1);

namespace App\Services\ContentPromotion;

use App\Console\Commands\WarmSitemapSourceCacheCommand;
use App\Models\Article;
use DomainException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/** Uses the existing signed, bounded frontend endpoint; never submits URLs. */
final class PublicContent53FrontendRevalidator
{
    public function revalidate(array $rows): void
    {
        [$endpoint, $secret] = $this->configuration();
        $rateLimitWaited = false;
        $index = isset($rows[0]['traditional_article_index']) || isset($rows[0]['traditional_cms_index']);
        if ($index && Artisan::call('seo:warm-sitemap-source-cache', ['--refresh-if-changed' => true, '--json' => true]) !== 0) {
            throw new DomainException('public_content_53_traditional_index_sitemap_refresh_failed');
        }
        if (! $index && in_array('article', array_column($rows, 'kind'), true)
            && ! WarmSitemapSourceCacheCommand::refreshAfterPublication()) {
            throw new DomainException('public_content_53_article_sitemap_refresh_failed');
        }
        $requests = match (true) {
            isset($rows[0]['traditional_article_index']) => $this->traditionalIndexRequests($rows),
            isset($rows[0]['traditional_cms_index']) => $this->traditionalCmsIndexRequests($rows),
            default => $rows,
        };
        $originals = [];
        foreach ($rows as $row) {
            if (! ($row['new_traditional_article'] ?? false)) {
                continue;
            }
            $proof = $row['source_expectations'];
            $locales = ['source' => $row['source_identity']['source_locale'], 'existing_english' => 'en'];
            if (TraditionalArticlePublication::usesChineseSourceCopy($proof)) {
                $locales['existing_chinese'] = 'zh-CN';
            }
            foreach ($locales as $role => $locale) {
                $original = $proof[$role] ?? null;
                if ($original !== null) {
                    $originals[$original['id']] = ['kind' => 'article', 'identity' => [
                        'org_id' => 0, 'id' => $original['id'], 'slug' => $original['slug'], 'locale' => $locale,
                    ]];
                }
            }
        }
        array_push($requests, ...array_values($originals));
        if (array_filter($rows, static fn ($row): bool => ($row['new_article'] ?? false) === true)) {
            $requests[] = ['kind' => 'discovery', 'identity' => ['locale' => 'en', 'slug' => 'articles']];
        }
        foreach ($requests as $row) {
            if ((($row['new_traditional_article'] ?? false) && ! ($row['blog_translation'] ?? false))
                || (($row['reviewed_blog'] ?? false) && $row['identity']['locale'] === 'zh-TW')
                || ($row['new_traditional_guide'] ?? false) || ($row['new_traditional_topic'] ?? false)) {
                // The zh-TW page uses no-store. Its original readers are handled above.
                continue;
            }

            $segment = $row['identity']['locale'] === 'zh-TW' ? 'zh-TW' : ($row['identity']['locale'] === 'en' ? 'en' : 'zh');
            $slug = $row['identity']['slug'];
            $tags = [];
            if ($row['kind'] === 'traditional_index_cache') {
                $paths = $row['paths'];
                $content = ['type' => 'public_content_53'];
            } elseif ($row['kind'] === 'discovery') {
                $paths = ['/en/articles', '/zh/articles', '/sitemap.xml', '/llms.txt', '/llms-full.txt'];
                $content = ['type' => 'public_content_53'];
            } elseif ($row['kind'] === 'article') {
                $article = Article::query()->withoutGlobalScopes()->where($row['identity'])->firstOrFail();
                $revision = $article->publishedRevision;
                if (! $revision && isset($row['staging_article_original']) && PublicContent53Package::environment() === 'staging'
                    && $article->workingRevision?->authority_asset_key === $row['page_id']
                    && $article->workingRevision?->authority_package_sha256 === $row['package_sha256']) {
                    $revision = $article->workingRevision;
                }
                if (! $revision && ($row['new_article'] ?? false) && RiasecCodeSampleArticles::isRestored($article->getRawOriginal(), (string) $article->workingRevision?->authority_package_sha256)) {
                    $revision = $article->workingRevision;
                }
                if (! $revision && ($row['reviewed_blog'] ?? false)) {
                    $blog = app(ReviewedBlogPublication::class);
                    if ($blog->isRestored($article, (string) $article->workingRevision?->authority_package_sha256)
                        || $blog->matchesDraft($row, $article)) {
                        $revision = $article->workingRevision;
                    }
                }
                if (! $revision && ($row['blog_translation'] ?? false) && ! $article->is_public && $article->status === 'draft'
                    && $article->workingRevision?->authority_asset_key === $row['page_id']
                    && $article->workingRevision?->authority_package_sha256 === $row['package_sha256']) {
                    $revision = $article->workingRevision;
                }
                if (! $revision) {
                    throw new DomainException('public_content_53_revalidation_revision_missing');
                }
                $paths = ["/$segment/articles/$slug"];
                $content = ['type' => 'article', 'slug' => $slug, 'locale' => $row['identity']['locale'],
                    'path_scope' => 'article_detail_only', 'published_revision_id' => $revision->id,
                    'content_sha256' => hash('sha256', (string) $revision->content_md)];
                $tags = ['article-detail:'.$row['identity']['locale'].':'.$slug, 'article-seo:'.$row['identity']['locale'].':'.$slug];
            } elseif ($row['kind'] === 'guide' && $slug === 'from-mbti-to-job-fit') {
                $paths = ["/$segment/career/guides/$slug"];
                $content = ['type' => 'public_content_53'];
            } elseif ($row['kind'] === 'profile') {
                $paths = ["/$segment/topics/$slug"];
                $content = ['type' => 'public_content_53'];
            } elseif ($row['kind'] === 'page' && $row['identity']['locale'] === 'zh-TW' && in_array($slug, ['methodology', 'source-review-policy'], true)) {
                $paths = [TraditionalContentPagePublication::targetPath($slug)];
                $content = ['type' => 'public_content_53'];
            } elseif ($row['kind'] === 'page' && in_array($slug, ['about', 'careers', 'charter', 'help-faq', 'help-contact', 'help-for-business-and-research'], true)
                || ($row['kind'] === 'page' && $row['identity']['locale'] === 'zh-TW' && in_array($slug, ['foundation', 'policies', 'help-about', 'help-team', 'help-used-and-mentioned', 'common-misconceptions', 'data-privacy', 'help-data-deletion', 'help-payment-refund', 'help-privacy-data', 'help-result-recovery', 'help-unlock-failure', 'item-design-notes', 'reliability-validity'], true))) {
                $path = str_starts_with($slug, 'help-') ? 'help/'.substr($slug, 5) : $slug;
                $paths = ["/$segment/$path"];
                $content = ['type' => 'public_content_53'];
            } else {
                // Policy, science and directory paths are outside the existing
                // endpoint allowlist. Online acceptance waits for their existing
                // 300-second public fetch cache; it never broadens that allowlist.
                continue;
            }
            $body = json_encode(['content' => $content, 'cache_signal' => ['paths' => $paths]], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            do {
                $timestamp = (string) time();
                $nonce = bin2hex(random_bytes(16));
                try {
                    $response = Http::acceptJson()->timeout(15)->connectTimeout(5)->withoutRedirecting()
                        ->withHeaders(['X-FM-Content-Release-Timestamp' => $timestamp, 'X-FM-Content-Release-Nonce' => $nonce,
                            'X-FM-Content-Release-Signature' => 'sha256='.hash_hmac('sha256', $timestamp.'.'.$nonce.'.'.$body, $secret)])
                        ->withBody($body, 'application/json')->post($endpoint);
                } catch (ConnectionException $error) {
                    throw new DomainException('public_content_53_revalidation_transport_failed', previous: $error);
                }
                $receipt = $response->json();
                if ($response->status() === 429 && ($receipt['error_code'] ?? null) === 'RATE_LIMITED' && ! $rateLimitWaited) {
                    // The existing endpoint uses a 300-second window. Permit one
                    // bounded wait for derived-cache recovery, with a fresh nonce.
                    $retryAfter = filter_var($response->header('Retry-After'), FILTER_VALIDATE_INT,
                        ['options' => ['min_range' => 1, 'max_range' => 300]]);
                    $rateLimitWaited = true;
                    Sleep::for($retryAfter === false ? 300 : $retryAfter)->seconds();

                    continue;
                }
                break;
            } while (true);
            if (! $response->successful()) {
                throw new DomainException('public_content_53_revalidation_http_'.$response->status());
            }
            if (($receipt['ok'] ?? null) !== true || ($receipt['revalidated_paths'] ?? null) !== $paths
                || ($receipt['rejected_paths'] ?? null) !== [] || ($receipt['invalidated_tags'] ?? null) !== $tags) {
                throw new DomainException('public_content_53_revalidation_failed');
            }
        }
    }

    private function traditionalIndexRequests(array $rows): array
    {
        // Traditional detail already uses no-store. Refresh the exact affected
        // original detail paths and the shared discovery documents.
        $paths = ['/sitemap.xml', '/llms.txt', '/llms-full.txt'];
        foreach ($rows as $row) {
            foreach ($row['traditional_article_index']['peers'] as $peer) {
                $paths[] = parse_url($peer['canonical'], PHP_URL_PATH);
            }
        }

        return $this->cachePathRequests($paths);
    }

    private function traditionalCmsIndexRequests(array $rows): array
    {
        $paths = ['/sitemap.xml'];
        foreach ($rows as $row) {
            $slug = $row['identity']['slug'];
            $path = match ($row['kind']) {
                'guide' => "/career/guides/$slug",
                'profile' => "/topics/$slug",
                'page' => null,
            };
            if ($path === null) {
                $paths[] = "/zh-TW/$slug";
                if ($row['science_cms_index'] ?? false) {
                    $paths[] = "/zh/$slug";
                    $paths[] = "/en/$slug";
                }

                continue;
            }

            // Traditional guide and topic details already fetch without a cache.
            $paths[] = "/en$path";
            $paths[] = "/zh$path";
        }

        return $this->cachePathRequests($paths);
    }

    private function cachePathRequests(array $paths): array
    {
        return array_map(static fn (array $chunk): array => [
            'kind' => 'traditional_index_cache',
            'identity' => ['locale' => 'en', 'slug' => 'articles'],
            'paths' => $chunk,
        ], array_chunk(array_values(array_unique($paths)), 24));
    }

    public function assertConfigured(): void
    {
        $this->configuration();
    }

    private function configuration(): array
    {
        $endpoint = trim((string) config('ops.content_release_observability.hmac_revalidation_url', ''));
        $secret = trim((string) config('ops.content_release_observability.hmac_revalidation_secret', ''));
        $url = parse_url($endpoint);
        if (! is_array($url) || ($url['scheme'] ?? '') !== 'https' || empty($url['host'])
            || ($url['path'] ?? '') !== '/api/content-release/revalidate'
            || isset($url['user']) || isset($url['pass']) || isset($url['query']) || isset($url['fragment']) || $secret === '') {
            throw new DomainException('public_content_53_revalidation_not_configured');
        }

        return [$endpoint, $secret];
    }
}
