<?php

declare(strict_types=1);

namespace Tests\Fixtures\Seo;

use App\Services\SEO\SitemapGenerator;

/** Isolate article-only fixtures from the separate Career generation store. Keep the real warm command and cache. */
trait WithArticleSitemapAuthority
{
    protected function setUpWithArticleSitemapAuthority(): void
    {
        config(['app.frontend_url' => 'https://fermatmind.com', 'app.url' => 'https://fermatmind.com']);
        $this->mock(SitemapGenerator::class)->shouldReceive('generateSitemapUrls')->andReturn([
            ['loc' => 'https://fermatmind.com/en/articles', 'lastmod' => '2026-10-05T00:00:00Z'],
        ]);
    }
}
