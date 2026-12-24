<?php

declare(strict_types=1);

namespace Tests\Feature\Cms;

use Tests\TestCase;

final class IqEncyclopediaTest extends TestCase
{
    public function test_all_public_editions_match_the_registered_localized_assets(): void
    {
        $root = base_path('content_assets/iq_public/atlas');
        $manifest = json_decode(file_get_contents($root.'/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertCount(36, $manifest);
        foreach (['zh', 'zh-TW', 'en'] as $locale) {
            $pages = ['iq', 'iq-scale', 'iq-tasks'];
            foreach (range(70, 150, 10) as $start) {
                $pages[] = 'iq/'.$start.'-'.($start === 150 ? 160 : $start + 9);
            }
            foreach ($pages as $path) {
                $key = $locale.'/'.str_replace('/', '-', $path);
                $entry = $manifest[$key];
                $this->assertSame('/'.$locale.'/learn/'.$path, $entry['path']);
                $response = $this->getJson('/api/v0.5/iq-encyclopedia/'.$key);
                $response->assertOk()
                    ->assertHeader('Content-Language', $locale === 'zh' ? 'zh-CN' : $locale)
                    ->assertHeader('X-Fermat-Content-SHA256', $entry['sha256'])
                    ->assertJsonStructure(['title', 'lead', 'schema', 'sections']);
                $this->assertSame($entry['sha256'], hash('sha256', $response->getContent()));
                $this->assertNotEmpty($response->json('sections'));
            }
        }
    }

    public function test_unknown_editions_do_not_fall_back_to_another_page(): void
    {
        foreach (['fr/iq', 'zh/iq-160-169', 'en/manifest', 'en/iq.json', 'zh-TW/iq-70-80'] as $key) {
            $this->getJson('/api/v0.5/iq-encyclopedia/'.$key)->assertNotFound();
        }
    }
}
