<?php

declare(strict_types=1);

namespace Tests\Feature\Cms;

use App\Models\Article;
use App\Models\ArticleSeoMeta;
use App\Models\ArticleTranslationRevision as Revision;
use App\Services\Cms\ComparisonArticlePeers as Peers;
use App\Services\Cms\ComparisonTranslationAmendment as Amendment;
use Tests\TestCase;

final class ComparisonTranslationAmendmentTest extends TestCase
{
    public function test_exact_body_and_lineage_only_preserve_the_bound_reader_group(): void
    {
        $amendment = Amendment::forArticle(411);
        $page = Peers::pages()[411];
        $original = str_replace('[30 題推理測驗與計分方式](/en/tests/', '[52 題綜合推理測驗與計分方式](/zh-TW/tests/',
            file_get_contents(base_path('content_assets/public_content_53/comparison-411.md')));
        $article = (new Article)->forceFill(['id' => 411, 'org_id' => 0, 'source_article_id' => 283, 'slug' => $page['slug'],
            'translation_group_id' => $page['original_group'], 'locale' => 'zh-TW']);
        $article->setRelation('seoMeta', (new ArticleSeoMeta)->forceFill(['org_id' => 0, 'locale' => 'zh-TW']));
        $revision = (new Revision)->forceFill(['id' => 2747, 'article_id' => 411, 'locale' => 'zh-TW', 'source_locale' => 'en',
            'source_article_id' => 283, 'revision_status' => 'published', 'content_md' => $original,
            'source_version_hash' => $amendment->history['hash'], 'translated_from_version_hash' => $amendment->history['hash']]);
        $article->setRelation('publishedRevision', $revision);
        self::assertTrue(Peers::matches($article, $page));
        $candidate = strtr($original, [
            '](/en/articles/mbti-vs-holland-code-career-choice)' => '](/zh-TW/articles/mbti-vs-holland-career-choice)',
            '](/en/holland-test/pdf-download)' => '](/zh-TW/career/interest-worksheet)',
            '](/en/' => '](/zh-TW/',
            '官方 MBTI 工具' => ' MBTI 官方提供的工具',
            '官方 MBTI 評量' => 'MBTI 官方提供的評量',
            '提供 60 題和 140 題版本' => '提供 60 題版本',
        ]);
        self::assertSame($amendment->body, hash('sha256', $candidate));
        $revision->forceFill(['id' => 3000, 'supersedes_revision_id' => 2747, 'content_md' => $candidate]);
        self::assertFalse(Peers::matches($article, $page));
        $revision->authority_metadata_json = $amendment->metadata();
        self::assertTrue(Peers::matches($article, $page));
        $wrong = $amendment->metadata();
        $wrong['historical_translation_source_v1']['revision_id'] = '1175';
        foreach (['content_md' => $candidate."\n", 'source_article_id' => 297, 'supersedes_revision_id' => 2746,
            'translated_from_version_hash' => $amendment->current['hash'], 'authority_metadata_json' => $wrong,
            'source_version_hash' => $amendment->current['hash'], 'article_id' => 422, 'source_locale' => 'zh-CN'] as $field => $value) {
            $article->setRelation('publishedRevision', (clone $revision)->forceFill([$field => $value]));
            self::assertFalse(Peers::matches($article, $page), $field);
        }
    }

    public function test_amendments_are_scoped_to_the_exact_translation_and_source_pair(): void
    {
        foreach ([407, 421, 423, 42, 308, 274, 283, 297, 410] as $id) {
            self::assertNull(Amendment::forArticle($id));
        }
        foreach ([422 => [2746, 1175, 2749], 424 => [1305, 844, 2861], 425 => [2748, 1176, 2750]] as $id => [$base, $old, $live]) {
            $rule = Amendment::forArticle($id);
            self::assertSame($id, $rule->target);
            self::assertSame($base, $rule->base);
            self::assertSame($old, $rule->metadata()['historical_translation_source_v1']['revision_id']);
            self::assertSame($live, $rule->metadata()['comparison_source_lock_v1']['revision_id']);
            self::assertNotSame($rule->history['hash'], $rule->current['hash']);
            self::assertNotSame($rule->body, Amendment::forArticle(411)->body);
        }
    }

    public function test_chinese_career_links_require_the_frozen_body_and_original_source(): void
    {
        $rule = Amendment::forArticle(424);
        self::assertSame('1122f3c27520d44e00aec49cd6aa9d6c26bba6edcb7eb879d27d0b50a89d0b78', $rule->body);
        $revision = (new Revision)->forceFill([
            'id' => 3000, 'article_id' => 424, 'locale' => 'zh-CN', 'source_locale' => 'en',
            'source_article_id' => 42, 'supersedes_revision_id' => 1305,
            'source_version_hash' => $rule->history['hash'], 'translated_from_version_hash' => $rule->history['hash'],
            'authority_metadata_json' => $rule->metadata(), 'content_md' => 'changed links',
        ]);
        self::assertFalse($rule->matchesRevision($revision));
        self::assertNotContains(424, Peers::IDS);
    }
}
