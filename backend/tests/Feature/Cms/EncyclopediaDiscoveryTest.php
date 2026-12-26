<?php

declare(strict_types=1);

namespace Tests\Feature\Cms;

use Tests\TestCase;

final class EncyclopediaDiscoveryTest extends TestCase
{
    public function test_disc_guides_link_to_the_local_assessment_in_the_rendered_body(): void
    {
        $manifest = json_decode(file_get_contents(base_path('content_assets/disc_public/atlas/manifest.json')), true, 512, JSON_THROW_ON_ERROR);
        $this->assertCount(21, $manifest);
        foreach (array_keys($manifest) as $key) {
            [$locale] = explode('/', $key);
            $sections = $this->getJson('/api/v0.5/disc-encyclopedia/'.$key)->assertOk()->json('sections');
            $links = [];
            array_walk_recursive($sections, static function ($value, $field) use (&$links): void {
                if ($field === 'href' && str_contains($value, '/tests/disc-behavioral-style-test')) {
                    $links[] = $value;
                }
            });
            $this->assertSame(['/'.$locale.'/tests/disc-behavioral-style-test'], $links, $key);
        }
    }
}
