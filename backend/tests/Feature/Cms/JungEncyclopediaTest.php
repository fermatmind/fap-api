<?php

declare(strict_types=1);

namespace Tests\Feature\Cms;

use Tests\TestCase;

final class JungEncyclopediaTest extends TestCase
{
    public function test_all_localized_jung_editions(): void
    {
        $manifest = json_decode(file_get_contents(base_path('content_assets/jung_public/atlas/manifest.json')), true, 512, JSON_THROW_ON_ERROR);
        $this->assertCount(123, $manifest);
        foreach (['zh', 'zh-TW', 'en'] as $locale) {
            foreach ([
                'index' => '/learn/jung-cognitive-functions',
                'hero' => '/learn/jung-archetypes/hero',
                'intj' => '/tests/jung-cognitive-functions-test/results/intj',
                'ni' => '/tests/jung-cognitive-functions-test/results/ni',
                'ni-ne' => '/learn/jung-cognitive-functions/compare/ni-vs-ne',
                'caregiver' => '/learn/jung-archetypes/caregiver',
                'creator' => '/learn/jung-archetypes/creator',
                'enfj' => '/tests/jung-cognitive-functions-test/results/enfj',
                'enfp' => '/tests/jung-cognitive-functions-test/results/enfp',
                'entj' => '/tests/jung-cognitive-functions-test/results/entj',
                'entp' => '/tests/jung-cognitive-functions-test/results/entp',
                'esfj' => '/tests/jung-cognitive-functions-test/results/esfj',
                'esfp' => '/tests/jung-cognitive-functions-test/results/esfp',
                'estj' => '/tests/jung-cognitive-functions-test/results/estj',
                'estp' => '/tests/jung-cognitive-functions-test/results/estp',
                'everyperson' => '/learn/jung-archetypes/everyperson',
                'explorer' => '/learn/jung-archetypes/explorer',
                'fe' => '/tests/jung-cognitive-functions-test/results/fe',
                'fi' => '/tests/jung-cognitive-functions-test/results/fi',
                'fi-fe' => '/learn/jung-cognitive-functions/compare/fi-vs-fe',
                'infj' => '/tests/jung-cognitive-functions-test/results/infj',
                'infp' => '/tests/jung-cognitive-functions-test/results/infp',
                'innocent' => '/learn/jung-archetypes/innocent',
                'intp' => '/tests/jung-cognitive-functions-test/results/intp',
                'isfj' => '/tests/jung-cognitive-functions-test/results/isfj',
                'isfp' => '/tests/jung-cognitive-functions-test/results/isfp',
                'istj' => '/tests/jung-cognitive-functions-test/results/istj',
                'istp' => '/tests/jung-cognitive-functions-test/results/istp',
                'jester' => '/learn/jung-archetypes/jester',
                'lover' => '/learn/jung-archetypes/lover',
                'magician' => '/learn/jung-archetypes/magician',
                'ne' => '/tests/jung-cognitive-functions-test/results/ne',
                'rebel' => '/learn/jung-archetypes/rebel',
                'ruler' => '/learn/jung-archetypes/ruler',
                'sage' => '/learn/jung-archetypes/sage',
                'se' => '/tests/jung-cognitive-functions-test/results/se',
                'si' => '/tests/jung-cognitive-functions-test/results/si',
                'si-se' => '/learn/jung-cognitive-functions/compare/si-vs-se',
                'te' => '/tests/jung-cognitive-functions-test/results/te',
                'ti' => '/tests/jung-cognitive-functions-test/results/ti',
                'ti-te' => '/learn/jung-cognitive-functions/compare/ti-vs-te',
            ] as $id => $path) {
                $home = $id === 'index';
                $key = $locale.'/jung'.($home ? '' : '-'.$id);
                $this->assertSame('/'.$locale.$path, $manifest[$key]['path']);
                $response = $this->getJson('/api/v0.5/jung-encyclopedia/'.$key);
                $response->assertOk()->assertJsonStructure(['title', 'lead', 'intro', 'sections', 'psyche']);
                $this->assertSame($manifest[$key]['sha256'], hash('sha256', $response->getContent()));
                if ($home) {
                    $response->assertJsonCount(12, 'psyche.panel.roles');
                } else {
                    $this->assertGreaterThanOrEqual(7, count($response->json('sections')));
                }
            }
        }
        foreach (['jung-encyclopedia/en/jung-xyz', 'jung-encyclopedia/zh/eq', 'eq-encyclopedia/zh/jung', 'jung-encyclopedia/fr/jung'] as $path) {
            $this->getJson('/api/v0.5/'.$path)->assertNotFound();
        }
    }
}
