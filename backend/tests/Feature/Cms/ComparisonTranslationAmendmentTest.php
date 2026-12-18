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
        $page = Peers::pages()[411];
        $original = str_replace('[30 題推理測驗與計分方式](/en/tests/', '[52 題綜合推理測驗與計分方式](/zh-TW/tests/',
            file_get_contents(base_path('content_assets/public_content_53/comparison-411.md')));
        $article = (new Article)->forceFill(['id' => 411, 'org_id' => 0, 'source_article_id' => 283, 'slug' => $page['slug'],
            'translation_group_id' => $page['original_group'], 'locale' => 'zh-TW']);
        $article->setRelation('seoMeta', (new ArticleSeoMeta)->forceFill(['org_id' => 0, 'locale' => 'zh-TW']));
        $revision = (new Revision)->forceFill(['id' => 2747, 'article_id' => 411, 'locale' => 'zh-TW', 'source_locale' => 'en',
            'source_article_id' => 283, 'revision_status' => 'published', 'content_md' => $original,
            'source_version_hash' => Amendment::HISTORY['hash'], 'translated_from_version_hash' => Amendment::HISTORY['hash']]);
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
        self::assertSame(Amendment::BODY, hash('sha256', $candidate));
        $revision->forceFill(['id' => 3000, 'supersedes_revision_id' => 2747, 'content_md' => $candidate]);
        self::assertFalse(Peers::matches($article, $page));
        $revision->authority_metadata_json = Amendment::metadata();
        self::assertTrue(Peers::matches($article, $page));
        $wrong = Amendment::metadata();
        $wrong['historical_translation_source_v1']['revision_id'] = '1175';
        foreach (['content_md' => $candidate."\n", 'source_article_id' => 297, 'supersedes_revision_id' => 2746,
            'translated_from_version_hash' => Amendment::CURRENT['hash'], 'authority_metadata_json' => $wrong,
            'source_version_hash' => Amendment::CURRENT['hash'], 'article_id' => 422, 'source_locale' => 'zh-CN'] as $field => $value) {
            $article->setRelation('publishedRevision', (clone $revision)->forceFill([$field => $value]));
            self::assertFalse(Peers::matches($article, $page), $field);
        }
    }
}
