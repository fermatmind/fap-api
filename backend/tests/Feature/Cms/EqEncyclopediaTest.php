<?php

declare(strict_types=1);

namespace Tests\Feature\Cms;

use Tests\TestCase;

final class EqEncyclopediaTest extends TestCase
{
    public function test_all_editions_include_the_reviewed_activities(): void
    {
        $manifest = json_decode(file_get_contents(base_path('content_assets/eq_public/atlas/manifest.json')), true, 512, JSON_THROW_ON_ERROR);
        $this->assertCount(15, $manifest);
        foreach (['zh', 'zh-TW', 'en'] as $locale) {
            foreach (['', '/self-awareness', '/regulation', '/empathy', '/relationship-management'] as $suffix) {
                $key = $locale.'/eq'.str_replace('/', '-', $suffix);
                $this->assertSame('/'.$locale.'/learn/eq'.$suffix, $manifest[$key]['path']);
                $response = $this->getJson('/api/v0.5/eq-encyclopedia/'.$key);
                $response->assertOk()->assertJsonStructure(['title', 'lead', 'sections', 'intro', 'quiz']);
                $this->assertSame($manifest[$key]['sha256'], hash('sha256', $response->getContent()));
                $response->assertJsonCount($suffix ? 9 : 5, $suffix ? 'quiz.comments' : 'quiz.timeline.scenes');
            }
        }
    }

    public function test_rejects_unregistered_content(): void
    {
        foreach (['eq-encyclopedia/zh/iq', 'iq-encyclopedia/en/eq', 'eq-encyclopedia/fr/eq', 'eq-encyclopedia/en/eq-missing'] as $path) {
            $this->getJson('/api/v0.5/'.$path)->assertNotFound();
        }
    }
}
