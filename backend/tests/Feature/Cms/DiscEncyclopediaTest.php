<?php

declare(strict_types=1);

namespace Tests\Feature\Cms;

use Tests\TestCase;

final class DiscEncyclopediaTest extends TestCase
{
    public function test_all_editions_include_the_reviewed_activities(): void
    {
        $manifest = json_decode(file_get_contents(base_path('content_assets/disc_public/atlas/manifest.json')), true, 512, JSON_THROW_ON_ERROR);
        $this->assertCount(21, $manifest);
        foreach (['zh', 'zh-TW', 'en'] as $locale) {
            foreach (['', '/d', '/i', '/s', '/c', '/profile', '/legend'] as $suffix) {
                $key = $locale.'/disc'.str_replace('/', '-', $suffix);
                $this->assertSame('/'.$locale.'/learn/disc'.$suffix, $manifest[$key]['path']);
                $response = $this->getJson('/api/v0.5/disc-encyclopedia/'.$key);
                $response->assertOk()->assertJsonStructure(['title', 'lead', 'sections', 'intro', 'activity']);
                $this->assertSame($manifest[$key]['sha256'], hash('sha256', $response->getContent()));
                $response->assertJsonCount(match ($suffix) {
                    '' => 47, '/profile' => 14, '/legend' => 6, default => 0
                }, 'activity.words');
            }
        }
    }

    public function test_rejects_unregistered_content(): void
    {
        foreach (['disc-encyclopedia/zh/iq', 'iq-encyclopedia/en/disc', 'disc-encyclopedia/fr/disc', 'disc-encyclopedia/en/disc-missing'] as $path) {
            $this->getJson('/api/v0.5/'.$path)->assertNotFound();
        }
    }
}
