<?php

declare(strict_types=1);

namespace Tests\Feature\Cms;

use Tests\TestCase;

final class RiasecEncyclopediaTest extends TestCase
{
    public function test_all_localized_interest_editions(): void
    {
        $manifest = json_decode(file_get_contents(base_path('content_assets/riasec_public/atlas/manifest.json')), true, 512, JSON_THROW_ON_ERROR);
        $this->assertCount(93, $manifest);
        foreach (['zh', 'zh-TW', 'en'] as $locale) {
            foreach (['index', 'r', 'i', 'a', 's', 'e', 'c', 'ari', 'cei', 'cer', 'ces', 'cir', 'cre', 'cri', 'eci', 'ecr', 'ecs', 'icr', 'iec', 'irc', 'rac', 'rce', 'rci', 'rcs', 'ric', 'sce', 'scr', 'sec', 'sia', 'sic', 'sir'] as $id) {
                $home = $id === 'index';
                $key = $locale.'/riasec'.($home ? '' : '-'.$id);
                $this->assertSame('/'.$locale.($home ? '/learn/riasec' : '/career/interests/'.$id), $manifest[$key]['path']);
                $response = $this->getJson('/api/v0.5/riasec-encyclopedia/'.$key);
                $response->assertOk()->assertJsonStructure(['title', 'lead', 'intro', 'sections', 'interest']);
                $this->assertSame($manifest[$key]['sha256'], hash('sha256', $response->getContent()));
                if ($home) {
                    $response->assertJsonCount(120, 'interest.panels.1.readings');
                } else {
                    $this->assertGreaterThanOrEqual(7, count($response->json('sections')));
                }
            }
        }
        foreach (['riasec-encyclopedia/en/riasec-xyz', 'riasec-encyclopedia/zh/eq', 'eq-encyclopedia/zh/riasec', 'riasec-encyclopedia/fr/riasec'] as $path) {
            $this->getJson('/api/v0.5/'.$path)->assertNotFound();
        }
    }
}
