<?php

declare(strict_types=1);

namespace Tests\Feature\Cms;

use App\Models\Article;
use App\Models\ArticleTranslationRevision as Revision;
use App\Services\Cms\CareerComparisonLinkRevision;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class CareerComparisonLinkRevisionTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_the_frozen_navigation_delta_can_reach_group_validation(): void
    {
        $assets = json_decode(file_get_contents(base_path('content_assets/public_content_53/assets.json')), true, flags: JSON_THROW_ON_ERROR);
        $snapshot = collect($assets['candidates'])->firstWhere('page_id', 'PAGE-24')['snapshot'];
        $identity = ['org_id' => 0, 'locale' => 'en', 'translation_group_id' => 'ef7444ca-d060-41f0-a130-188e3bb53d4b', 'source_locale' => 'en'];
        $a = (new Article)->forceFill($identity + $snapshot + ['id' => 42, 'status' => 'published', 'is_public' => true, 'translation_status' => 'source', 'published_revision_id' => 844, 'working_revision_id' => 3000,
            'voice' => 'editorial', 'related_test_slug' => 'holland-career-interest-test-riasec', 'cover_image_alt' => 'Abstract career-interest map with six work activity icons around a compass.']);
        $old = (new Revision)->forceFill($identity + $snapshot + ['article_id' => 42, 'id' => 844, 'source_article_id' => 42, 'source_version_hash' => $a->computeSourceVersionHash(), 'revision_status' => 'published']);
        $next = clone $old;
        $next->id = 3000;
        $next->setRelation('supersedes', $old);
        $next->content_md = trim(str_replace([
            '[add Big Five as broader behavioral-tendency context](https://fermatmind.com/en/tests/big-five-personality-test)',
            "- [MBTI personality test](https://fermatmind.com/en/tests/mbti-personality-test-16-personality-types)\n",
            "- [Big Five personality test](https://fermatmind.com/en/tests/big-five-personality-test)\n",
        ], ['try the [Big Five personality test](https://fermatmind.com/en/tests/big-five-personality-test-ocean-model)', '', ''], $old->content_md));
        $projection = clone $a;
        $projection->content_md = $next->content_md;
        $a->source_version_hash = $next->source_version_hash = $projection->computeSourceVersionHash();
        foreach (['content_md' => $next->content_md.'!', 'source_version_hash' => $old->source_version_hash, 'title' => 'changed', 'source_article_id' => 43] as $field => $value) {
            try {
                CareerComparisonLinkRevision::assertCandidate($a, (clone $next)->forceFill([$field => $value]), ['content_md'], false);
                self::fail($field);
            } catch (DomainException $e) {
                self::assertSame('career_comparison_source_drift', $e->getMessage());
            }
        }
        $this->expectExceptionMessage('career_comparison_group_drift');
        CareerComparisonLinkRevision::assertCandidate($a, $next, ['content_md'], false);
    }
}
