<?php

declare(strict_types=1);

namespace App\Services\ContentPromotion;

use App\Services\Cms\ComparisonArticlePeers;
use DomainException;

/** Exact reviewed native content packages. No writes. @review-surface article */
final class PublicContent53Package
{
    public const PACKAGE = 'content_assets/public_content_53';

    private const ENGLISH_CAREER_GUIDES = [
        'annual-career-review-system', 'big5-for-career-decisions', 'build-five-year-career-roadmap',
        'build-portfolio-for-career-switch', 'career-growth-with-manager', 'career-risk-management',
        'cross-industry-move-strategy', 'first-90-days-in-new-role', 'from-mbti-to-job-fit',
        'how-to-choose-college-major', 'improve-workplace-competitiveness', 'interview-strategy-by-role',
        'leader-track-vs-expert-track', 'networking-that-actually-works', 'personal-brand-for-professionals',
        'prevent-burnout-while-growing', 'salary-negotiation-framework',
    ];

    private const RIASEC_AMENDMENT_TARGETS = [
        'PAGE-65' => ['article', 'riasec-holland-career-interest-test-explained', 'zh-CN'],
        'PAGE-66' => ['article', 'what-is-riasec-holland-code-career-interest-test', 'en'],
        'PAGE-67' => ['article', 'mbti-vs-holland-career-choice', 'zh-CN'],
        'PAGE-68' => ['article', 'mbti-vs-holland-code-career-choice', 'en'],
    ];

    private const ZH_READING_LINKS_TARGETS = [
        'ZH-READ-MBTI' => 'mbti-basics',
        'ZH-READ-RIASEC' => 'riasec-holland-career-interest-test-explained',
        'ZH-READ-ENNEAGRAM' => 'enneagram-personality-test-explained',
        'ZH-READ-BIG5' => 'big-five-tool-guide',
        'ZH-READ-EQ' => 'eq-test-tool-guide',
    ];

    private const IAR_AMENDMENT_TARGETS = [
        'IAR-ZH' => ['article', 'iar-holland-code-career-exploration', 'zh-CN'],
        'IAR-EN' => ['article', 'iar-holland-code-career-exploration', 'en'],
    ];

    private const SEO_ALIGNMENT_TARGETS = [
        'PAGE-55' => ['article', 'career-confusion-test-map', 'zh-CN'],
        'PAGE-56' => ['article', 'choose-career-using-personality-tests', 'en'],
        'PAGE-57' => ['article', 'career-interest-vs-personality-test-differences', 'zh-CN'],
        'PAGE-58' => ['article', 'career-interest-test-vs-personality-test', 'en'],
        'PAGE-59' => ['article', 'ocean-traits-what-the-five-letters-mean', 'zh-CN'],
        'PAGE-60' => ['article', 'ocean-traits-what-the-five-letters-mean', 'en'],
        'PAGE-61' => ['surface', 'tests', 'zh-CN'],
        'PAGE-62' => ['surface', 'tests', 'en'],
        'PAGE-63' => ['page', 'reliability-validity', 'zh-CN'],
        'PAGE-64' => ['page', 'reliability-validity', 'en'],
    ];

    private const TARGETS = [
        'PAGE-HOME' => ['surface', 'home', 'en'],
        'PAGE-02' => ['page', 'about', 'en'],
        'PAGE-03' => ['article', 'best-valentines-date-by-personality-and-relationship-science', 'en'],
        'PAGE-04' => ['article', 'big-five-conscientiousness-low-procrastination-task-plan', 'en'],
        'PAGE-05' => ['article', 'big-five-emotional-stability-stress-recovery-communication', 'en'],
        'PAGE-06' => ['article', 'big-five-growth-guide', 'en'],
        'PAGE-07' => ['article', 'big-five-narrative-portrait', 'en'],
        'PAGE-08' => ['article', 'big-five-personality-test-vs-mbti', 'en'],
        'PAGE-09' => ['article', 'big-five-tool-guide', 'en'],
        'PAGE-10' => ['article', 'childhood-dream-job-still-shapes-career-choice', 'en'],
        'PAGE-11' => ['article', 'college-major-choice-holland-mbti-career-test', 'en'],
        'PAGE-12' => ['article', 'enneagram-workplace-friction-core-motivations', 'en'],
        'PAGE-13' => ['article', 'gaokao-major-adjustment-unacceptable-major-checklist', 'en'],
        'PAGE-14' => ['article', 'gaokao-major-choice-parent-conflict-riasec-course-checklist', 'en'],
        'PAGE-15' => ['article', 'gaokao-score-major-shortlist-riasec-checklist', 'en'],
        'PAGE-16' => ['article', 'holland-career-interest-test-can-and-cannot-tell-you', 'en'],
        'PAGE-17' => ['article', 'how-16-personality-types-talk-to-an-ai-coach', 'en'],
        'PAGE-18' => ['article', 'how-personality-shapes-attitude-toward-ai', 'en'],
        'PAGE-19' => ['article', 'major-career-mismatch-job-search-skills-plan', 'en'],
        'PAGE-20' => ['article', 'mbti-basics', 'en'],
        'PAGE-21' => ['article', 'mbti-growth-guide', 'en'],
        'PAGE-22' => ['article', 'mbti-narrative-portrait', 'en'],
        'PAGE-23' => ['article', 'which-love-script-fits-you-best', 'en'],
        'PAGE-24' => ['article', 'why-mbti-and-holland-code-results-dont-match', 'en'],
        'PAGE-25' => ['page', 'careers', 'en'],
        'PAGE-26' => ['page', 'charter', 'en'],
        'PAGE-27' => ['page', 'help-faq', 'en'],
        'PAGE-28' => ['page', 'help-for-business-and-research', 'en'],
        'PAGE-29' => ['page', 'privacy', 'en'],
        'PAGE-30' => ['page', 'science', 'en'],
        'PAGE-31' => ['page', 'terms', 'en'],
        'PAGE-32' => ['surface', 'tests', 'en'],
        'PAGE-33' => ['surface', 'tests_category_career', 'en'],
        'PAGE-34' => ['surface', 'tests_category_personality', 'en'],
        'PAGE-37' => ['profile', 'big-five', 'en'],
        'PAGE-38' => ['profile', 'mbti', 'en'],
        'PAGE-39' => ['article', 'big-five-couples-conversation-not-relationship-prediction', 'zh-CN'],
        'PAGE-40' => ['article', 'big-five-evidence-strength-from-one-study-to-review', 'zh-CN'],
        'PAGE-41' => ['article', 'big-five-growth-guide', 'zh-CN'],
        'PAGE-42' => ['article', 'big-five-narrative-portrait', 'zh-CN'],
        'PAGE-43' => ['article', 'how-to-place-new-big-five-research-in-context', 'zh-CN'],
        'PAGE-44' => ['article', 'how-to-read-a-big-five-research-paper', 'zh-CN'],
        'PAGE-45' => ['article', 'mbti-full-report-career-relationship-communication', 'zh-CN'],
        'PAGE-46' => ['article', 'personality-test-norms-percentiles-and-unknowns', 'zh-CN'],
        'PAGE-47' => ['article', 'procrastination-is-not-a-big-five-personality-label', 'zh-CN'],
        'PAGE-48' => ['article', 'reliability-and-validity-in-personality-tests-explained', 'zh-CN'],
        'PAGE-49' => ['article', 'why-big-five-is-not-a-personality-type-system', 'zh-CN'],
        'PAGE-50' => ['page', 'help-faq', 'zh-CN'],
        'PAGE-51' => ['page', 'help-for-business-and-research', 'zh-CN'],
        'PAGE-52' => ['page', 'science', 'zh-CN'],
        'PAGE-53' => ['surface', 'tests_category_career', 'zh-CN'],
        'PAGE-54' => ['article', 'mbti-full-report-career-relationship-communication', 'en'],
    ];

    private const AI_METHOD_TARGET = ['article', 'how-16-personality-types-talk-to-an-ai-coach', 'zh-CN'];

    private const TRANSLATION_PAGES = [
        'PAGE-02' => 'about', 'PAGE-25' => 'careers', 'PAGE-26' => 'charter',
        'PAGE-27' => 'help-faq', 'PAGE-28' => 'help-for-business-and-research',
        'PAGE-29' => 'privacy', 'PAGE-30' => 'science', 'PAGE-31' => 'terms',
        'PAGE-BRAND' => 'brand', 'PAGE-FOUNDATION' => 'foundation', 'PAGE-POLICIES' => 'policies',
        'PAGE-METHOD-BOUNDARIES' => 'method-boundaries', 'PAGE-ITEM-DESIGN' => 'item-design-notes',
        'PAGE-RELIABILITY' => 'reliability-validity', 'PAGE-DATA-PRIVACY' => 'data-privacy',
        'PAGE-MISCONCEPTIONS' => 'common-misconceptions', 'PAGE-CONTACT' => 'help-contact',
        'PAGE-HELP-ABOUT' => 'help-about', 'PAGE-HELP-TEAM' => 'help-team', 'PAGE-HELP-MENTIONS' => 'help-used-and-mentioned',
        'PAGE-HELP-PAYMENT' => 'help-payment-refund', 'PAGE-HELP-UNLOCK' => 'help-unlock-failure', 'PAGE-HELP-RECOVERY' => 'help-result-recovery',
    ];

    public function read(string $backendRoot, string $expectedSha256, string $environment = 'production'): array
    {
        $root = realpath($backendRoot);
        if ($expectedSha256 === 'c7d9c984ca417507641a096104b685800004f94fe53ba4922ebc95e130760779') {
            return $this->comparison($root, $expectedSha256, $environment);
        }
        if ($expectedSha256 === '0c65b82d9a1cbe75c4ee70779de28ae6cf0be0035e59f349bacc6c91f86fc96f') {
            return $this->iqCurrent($root, $expectedSha256, $environment);
        }
        $indexFile = TraditionalArticleIndexPackage::FILE;
        if (is_file($root.'/'.self::PACKAGE.'/'.$indexFile)) {
            $bytes = $this->bytes($root, $indexFile);
            $chain = TraditionalArticleIndexPackage::SCHEMA."\n".$indexFile."\n".hash('sha256', $bytes)."\n";
            if (hash_equals($expectedSha256, hash('sha256', $chain))) {
                return TraditionalArticleIndexPackage::read($bytes, $environment);
            }
        }
        foreach ([StagingArticleOriginals::FILE, StagingArticleOriginals::TAIWAN_DELTA_FILE] as $stagingOriginals) {
            if (! is_file($root.'/'.self::PACKAGE.'/'.$stagingOriginals)) {
                continue;
            }
            $bytes = $this->bytes($root, $stagingOriginals);
            $chain = StagingArticleOriginals::SCHEMA."\n".$stagingOriginals."\n".hash('sha256', $bytes)."\n";
            if (hash_equals($expectedSha256, hash('sha256', $chain))) {
                $package = StagingArticleOriginals::package($bytes, $stagingOriginals);
                foreach ($package['candidates'] as &$candidate) {
                    $candidate['package_sha256'] = $expectedSha256;
                }
                unset($candidate);

                return $package;
            }
        }
        if (is_file($root.'/'.self::PACKAGE.'/support-contact.json')) {
            $chain = "fermatmind.public_support_contact.v1\n";
            foreach (['support-contact.json', 'support-contact-review.json'] as $name) {
                $chain .= $name."\n".hash('sha256', $this->bytes($root, $name))."\n";
            }
            if (hash_equals($expectedSha256, hash('sha256', $chain))) {
                return self::supportContactPackage($this->bytes($root, 'support-contact.json'), $this->bytes($root, 'support-contact-review.json'), $expectedSha256);
            }
        }
        if (is_file($root.'/'.self::PACKAGE.'/pricing-refund.json')) {
            $chain = "fermatmind.public_content_pricing_refund.v1\n";
            foreach (['pricing-refund.json', 'pricing-refund-review.json'] as $name) {
                $chain .= $name."\n".hash('sha256', $this->bytes($root, $name))."\n";
            }
            if (hash_equals($expectedSha256, hash('sha256', $chain))) {
                return self::pricingRefundPackage($this->bytes($root, 'pricing-refund.json'), $this->bytes($root, 'pricing-refund-review.json'), $expectedSha256);
            }
        }
        $featuredOrder = 'traditional-blog-featured-order.json';
        if (is_file($root.'/'.self::PACKAGE.'/'.$featuredOrder)) {
            $bytes = $this->bytes($root, $featuredOrder);
            $chain = TraditionalLandingSurfacePublication::FEATURED_ORDER_SCHEMA."\n".$featuredOrder."\n".hash('sha256', $bytes)."\n";
            if (hash_equals($expectedSha256, hash('sha256', $chain))) {
                $directoryDigest = '4fc4331c5b1962af4324ba2ced6ec0c64fc6545ffee9434aff3d3bbc4976f69c';
                $articleDigest = '44598344b8bc155564ff2cee09650e6a72d9a9be43ed153c80f36f912b6e63c4';
                $directories = array_values(array_filter($this->read($backendRoot, $directoryDigest)['candidates'], fn (array $row): bool => $row['new_traditional_blog'] ?? false));
                $productionArticles = $this->read($backendRoot, $articleDigest)['candidates'];
                $articles = $environment === 'production' ? $productionArticles : $this->read($backendRoot, $articleDigest, $environment)['candidates'];
                $directory = $directories[0] ?? [];
                if (($directory['source_snapshot']['payload_json']['blog_v1']['featured_article_ids'] ?? null)
                    !== array_column(array_column($productionArticles, 'source_identity'), 'source_article_id')) {
                    throw new DomainException('traditional_blog_featured_order_source_drift');
                }

                return TraditionalLandingSurfacePublication::featuredOrder($bytes, $environment, $directory, $articles);
            }
        }
        $blogBatch = 'blog-missing-translations.json';
        if (is_file($root.'/'.self::PACKAGE.'/'.$blogBatch)) {
            $bytes = $this->bytes($root, $blogBatch);
            $chain = TraditionalArticlePublication::BLOG_BATCH_SCHEMA."\n".$blogBatch."\n".hash('sha256', $bytes)."\n";
            if (hash_equals($expectedSha256, hash('sha256', $chain))) {
                $package = TraditionalArticlePublication::blogBatch($bytes, $environment);
                foreach ($package['candidates'] as &$row) {
                    $row['package_sha256'] = $expectedSha256;
                }
                unset($row);

                return $package;
            }
        }
        foreach (['traditional-article-batch', 'traditional-article-featured', 'traditional-article-career-eq', 'traditional-article-big-five', 'traditional-article-assessment-guides', 'traditional-article-interpretation', 'traditional-article-cross-group', 'traditional-article-reading-research', 'traditional-article-big-five-application', 'traditional-article-assessment-reading', 'traditional-article-enneagram-career-guides', 'traditional-article-admissions-and-reading', 'traditional-article-relationship-and-guides', 'traditional-article-admissions-checklists', 'traditional-article-evidence-and-ai', 'traditional-article-source-lineage', 'traditional-article-taiwan-delta', 'traditional-article-localized-media'] as $name) {
            if (! is_file($root.'/'.self::PACKAGE.'/'.$name.'.json')) {
                continue;
            }
            $bytes = $this->bytes($root, $name.'.json');
            $review = $this->bytes($root, $name.'-review.json');
            $chain = TraditionalArticlePublication::BATCH_SCHEMA."\n".$name.".json\n".hash('sha256', $bytes)
                ."\n".$name."-review.json\n".hash('sha256', $review)."\n";
            if (hash_equals($expectedSha256, hash('sha256', $chain))) {
                $package = TraditionalArticlePublication::batch($bytes, $review, $environment);
                foreach ($package['candidates'] as &$row) {
                    $row['package_sha256'] = $expectedSha256;
                }
                unset($row);

                return $package;
            }
        }
        foreach (['traditional-article', 'traditional-article-english'] as $name) {
            if (! is_file($root.'/'.self::PACKAGE.'/'.$name.'.json')) {
                continue;
            }
            $bytes = $this->bytes($root, $name.'.json');
            $review = $this->bytes($root, $name.'-review.json');
            $chain = TraditionalArticlePublication::SCHEMA."\n".$name.".json\n".hash('sha256', $bytes)
                ."\n".$name."-review.json\n".hash('sha256', $review)."\n";
            if (hash_equals($expectedSha256, hash('sha256', $chain))) {
                $package = TraditionalArticlePublication::package($bytes, $review, $environment);
                $package['candidates'][0]['package_sha256'] = $expectedSha256;

                return $package;
            }
        }
        if (is_file($root.'/'.self::PACKAGE.'/traditional-entrance.json')) {
            $bytes = $this->bytes($root, 'traditional-entrance.json');
            $review = $this->bytes($root, 'traditional-entrance-review.json');
            $chain = TraditionalLandingSurfacePublication::SCHEMA."\ntraditional-entrance.json\n".hash('sha256', $bytes)
                ."\ntraditional-entrance-review.json\n".hash('sha256', $review)."\n";
            if (hash_equals($expectedSha256, hash('sha256', $chain))) {
                return TraditionalLandingSurfacePublication::package($bytes, $review, $environment);
            }
        }
        if (is_file($root.'/'.self::PACKAGE.'/traditional-pages.json')) {
            $chain = TraditionalContentPagePublication::SCHEMA."\n";
            foreach (['traditional-pages.json', 'traditional-pages-review.json'] as $name) {
                $chain .= $name."\n".hash('sha256', $this->bytes($root, $name))."\n";
            }
            if (hash_equals($expectedSha256, hash('sha256', $chain))) {
                $package = TraditionalContentPagePublication::package($this->bytes($root, 'traditional-pages.json'), $this->bytes($root, 'traditional-pages-review.json'), $expectedSha256);
                $package['candidates'] = array_map(static fn (array $row): array => TraditionalContentPagePublication::forEnvironment($row, $environment), $package['candidates']);

                return $package;
            }
        }
        $articleStageFile = TraditionalArticleStageParity::FILE;
        if (is_file($root.'/'.self::PACKAGE.'/'.$articleStageFile)) {
            $bytes = $this->bytes($root, $articleStageFile);
            $digest = hash('sha256', TraditionalArticleStageParity::SCHEMA."\n".$articleStageFile."\n".hash('sha256', $bytes)."\n");
            if (hash_equals($expectedSha256, $digest)) {
                return ['candidates' => TraditionalArticleStageParity::readPackage($bytes), 'package_sha256' => $digest];
            }
        }
        foreach ([TraditionalCmsIndexRelease::FILE, TraditionalCmsIndexRelease::SCIENCE_FILE] as $cmsIndexFile) {
            if (! is_file($root.'/'.self::PACKAGE.'/'.$cmsIndexFile)) {
                continue;
            }
            $bytes = $this->bytes($root, $cmsIndexFile);
            $digest = TraditionalCmsIndexRelease::packageDigest($bytes, $cmsIndexFile);
            if (hash_equals($expectedSha256, $digest)) {
                return ['candidates' => TraditionalCmsIndexRelease::readPackage($bytes, $environment, $cmsIndexFile), 'package_sha256' => $digest];
            }
        }
        if (is_file($root.'/'.self::PACKAGE.'/traditional-topics.json')) {
            $name = 'traditional-topics.json';
            $schema = 'fermatmind.traditional_topics.v1';
            $bytes = $this->bytes($root, $name);
            if (hash_equals($expectedSha256, hash('sha256', $schema."\n".$name."\n".hash('sha256', $bytes)."\n"))) {
                $package = json_decode($bytes, true, 64, JSON_THROW_ON_ERROR);
                $rows = $package['candidates'] ?? [];
                if (($package['schema'] ?? null) !== $schema || ! array_is_list($rows) || $rows === []) {
                    throw new DomainException('traditional_topic_package_invalid');
                }
                $candidates = [];
                foreach ($rows as $row) {
                    $slug = $row['identity']['slug'] ?? '';
                    $id = 'TRADITIONAL-TOPIC-'.$slug;
                    $draft = $row['native_draft'] ?? [];
                    $stagingOriginals = $environment === 'staging' && $slug === 'england-post16-options'
                        ? ($row['staging_originals'] ?? null)
                        : null;
                    $sourceId = $row['source_ids'][$environment] ?? null;
                    if (! in_array($slug, ['big-five', 'england-post16-options', 'iq-eq', 'mbti'], true)
                        || isset($candidates[$id]) || ($row['identity'] ?? null) !== ['org_id' => 0, 'slug' => $slug, 'locale' => 'zh-TW']
                        || ($stagingOriginals === null ? (! is_int($sourceId) || $sourceId < 1) : ! is_array($stagingOriginals))
                        || ! is_array($row['source_snapshots'][$environment] ?? null) || ! is_array($row['snapshot'] ?? null)
                        || ($draft['seo_meta']['robots'] ?? null) !== 'noindex,follow'
                        || ($draft['seo_meta']['canonical_url'] ?? null) !== '/zh-TW/topics/'.$slug
                        || array_diff(array_keys($draft['profile'] ?? []), ['topic_code', 'title', 'subtitle', 'excerpt', 'hero_kicker', 'hero_quote', 'cover_image_url'])
                        || ! is_string($draft['profile']['topic_code'] ?? null)
                        || ! is_array($draft['sections'] ?? null) || ! is_array($draft['entries'] ?? null)) {
                        throw new DomainException('traditional_topic_package_identity_invalid');
                    }
                    $candidates[$id] = [
                        'page_id' => $id, 'kind' => 'profile', 'identity' => $row['identity'],
                        'new_traditional_topic' => true, 'native_draft' => $draft, 'snapshot' => $row['snapshot'],
                        'source_id' => $sourceId, 'source_snapshot' => $row['source_snapshots'][$environment],
                        'staging_originals' => $stagingOriginals,
                    ];
                }

                return ['candidates' => array_values($candidates), 'package_sha256' => $expectedSha256];
            }
        }
        if (is_file($root.'/'.self::PACKAGE.'/traditional-career-guides.json')) {
            $schema = 'fermatmind.traditional_career_guides.v1';
            $bytes = $this->bytes($root, 'traditional-career-guides.json');
            $review = $this->bytes($root, 'traditional-career-guides-review.json');
            $chain = $schema."\ntraditional-career-guides.json\n".hash('sha256', $bytes)
                ."\ntraditional-career-guides-review.json\n".hash('sha256', $review)."\n";
            if (hash_equals($expectedSha256, hash('sha256', $chain))) {
                return $this->readTraditionalCareerGuides($bytes, $review, $schema, $environment, $expectedSha256);
            }
        }
        if (is_file($root.'/'.self::PACKAGE.'/zh-reading-links.json')) {
            $chain = "fermatmind.public_content_zh_reading_links.v1\n";
            foreach (['zh-reading-links.json', 'zh-reading-links-review.json'] as $name) {
                $chain .= $name."\n".hash('sha256', $this->bytes($root, $name))."\n";
            }
            if (hash_equals($expectedSha256, hash('sha256', $chain))) {
                return $this->readZhReadingLinks($root, $expectedSha256);
            }
        }
        if (is_file($root.'/'.self::PACKAGE.'/directory-card-copy.json')) {
            $chain = "fermatmind.tests_directory_card_copy.v1\n";
            foreach (['directory-card-copy.json', 'directory-card-copy-review.json'] as $name) {
                $chain .= $name."\n".hash('sha256', $this->bytes($root, $name))."\n";
            }
            if (hash_equals($expectedSha256, hash('sha256', $chain))) {
                return $this->readDirectoryCardCopy($root, $expectedSha256);
            }
        }
        if (is_file($root.'/'.self::PACKAGE.'/mbti-native-leaf-copy.json')) {
            $chain = PublicContent53MbtiResultCopy::NATIVE_SCHEMA."\n";
            foreach (['mbti-native-leaf-copy.json', 'mbti-native-leaf-copy-review.json'] as $name) {
                $chain .= $name."\n".hash('sha256', $this->bytes($root, $name))."\n";
            }
            if (hash_equals($expectedSha256, hash('sha256', $chain))) {
                return PublicContent53MbtiResultCopy::nativeLeafPackage($this->bytes($root, 'mbti-native-leaf-copy.json'), $this->bytes($root, 'mbti-native-leaf-copy-review.json'));
            }
        }
        if (is_file($root.'/'.self::PACKAGE.'/mbti-four-leaf-copy.json')) {
            $chain = "fermatmind.mbti_english_four_leaf_copy.v1\n";
            foreach (['mbti-four-leaf-copy.json', 'mbti-four-leaf-copy-review.json'] as $name) {
                $chain .= $name."\n".hash('sha256', $this->bytes($root, $name))."\n";
            }
            if (hash_equals($expectedSha256, hash('sha256', $chain))) {
                return PublicContent53MbtiResultCopy::fourLeafPackage($this->bytes($root, 'mbti-four-leaf-copy.json'), $this->bytes($root, 'mbti-four-leaf-copy-review.json'));
            }
        }
        if (is_file($root.'/'.self::PACKAGE.'/mbti-result-copy.json')) {
            $chain = "fermatmind.mbti_english_result_copy.v1\n";
            foreach (['mbti-result-copy.json', 'mbti-result-copy-review.json'] as $name) {
                $chain .= $name."\n".hash('sha256', $this->bytes($root, $name))."\n";
            }
            if (hash_equals($expectedSha256, hash('sha256', $chain))) {
                return PublicContent53MbtiResultCopy::package($this->bytes($root, 'mbti-result-copy.json'), $this->bytes($root, 'mbti-result-copy-review.json'));
            }
        }
        if (is_file($root.'/'.self::PACKAGE.'/english-career-guides.json')) {
            $chain = "fermatmind.public_content_english_career_guides.v1\n";
            foreach (['english-career-guides.json', 'english-career-guides-review.json'] as $name) {
                $chain .= $name."\n".hash('sha256', $this->bytes($root, $name))."\n";
            }
            if (hash_equals($expectedSha256, hash('sha256', $chain))) {
                return $this->readEnglishCareerGuides($root, $expectedSha256);
            }
        }
        if (is_file($root.'/'.self::PACKAGE.'/reviewed-blog.json')) {
            $bytes = $this->bytes($root, 'reviewed-blog.json');
            $review = $this->bytes($root, 'reviewed-blog-review.json');
            if (hash_equals($expectedSha256, ReviewedBlogPublication::packageDigest($bytes, $review))) {
                return ReviewedBlogPublication::package($bytes, $review, $expectedSha256, $environment);
            }
        }
        if (is_file($root.'/'.self::PACKAGE.'/riasec-code-samples.json')) {
            $chain = "fermatmind.riasec_code_samples.v1\n";
            foreach (['riasec-code-samples.json', 'riasec-code-samples-review.json'] as $name) {
                $chain .= $name."\n".hash('sha256', $this->bytes($root, $name))."\n";
            }
            if (hash_equals($expectedSha256, hash('sha256', $chain))) {
                return RiasecCodeSampleArticles::package($this->bytes($root, 'riasec-code-samples.json'), $this->bytes($root, 'riasec-code-samples-review.json'), $expectedSha256);
            }
        }
        if (is_file($root.'/'.self::PACKAGE.'/career-planning.json')) {
            $chain = "fermatmind.public_content_career_planning.v1\n";
            foreach (['career-planning.json', 'career-planning-review.json'] as $name) {
                $chain .= $name."\n".hash('sha256', $this->bytes($root, $name))."\n";
            }
            if (hash_equals($expectedSha256, hash('sha256', $chain))) {
                return $this->readCareerPlanning($root, $expectedSha256);
            }
        }
        if (is_file($root.'/'.self::PACKAGE.'/iar-amendment.json')) {
            $chain = "fermatmind.public_content_article_amendment.v1\n";
            foreach (['iar-amendment.json', 'iar-amendment-review.json'] as $name) {
                $chain .= $name."\n".hash('sha256', $this->bytes($root, $name))."\n";
            }
            if (hash_equals($expectedSha256, hash('sha256', $chain))) {
                return $this->readArticleAmendment($root, $expectedSha256, 'iar-amendment');
            }
        }
        if (is_file($root.'/'.self::PACKAGE.'/riasec-amendment.json')) {
            $chain = "fermatmind.public_content_article_amendment.v1\n";
            foreach (['riasec-amendment.json', 'riasec-amendment-review.json'] as $name) {
                $chain .= $name."\n".hash('sha256', $this->bytes($root, $name))."\n";
            }
            if (hash_equals($expectedSha256, hash('sha256', $chain))) {
                return $this->readArticleAmendment($root, $expectedSha256, 'riasec-amendment');
            }
        }
        if (is_file($root.'/'.self::PACKAGE.'/seo-alignment.json')) {
            $chain = "fermatmind.public_content_seo_alignment.v1\n";
            foreach (['seo-alignment.json', 'seo-alignment-review.json'] as $name) {
                $chain .= $name."\n".hash('sha256', $this->bytes($root, $name))."\n";
            }
            if (hash_equals($expectedSha256, hash('sha256', $chain))) {
                return $this->readSeoAlignment($root, $expectedSha256);
            }
        }
        if (is_file($root.'/'.self::PACKAGE.'/copy-amendment.json')) {
            $chain = "fermatmind.public_content_copy_amendment.v1\n";
            foreach (['copy-amendment.json', 'copy-amendment-review.json'] as $name) {
                $chain .= $name."\n".hash('sha256', $this->bytes($root, $name))."\n";
            }
            if (hash_equals($expectedSha256, hash('sha256', $chain))) {
                return $this->readCopyAmendment($root, $expectedSha256);
            }
        }
        if (is_file($root.'/'.self::PACKAGE.'/guide-amendment.json')) {
            $chain = "fermatmind.public_content_guide_amendment.v1\n";
            foreach (['guide-amendment.json', 'guide-amendment-review.json'] as $name) {
                $chain .= $name."\n".hash('sha256', $this->bytes($root, $name))."\n";
            }
            if (hash_equals($expectedSha256, hash('sha256', $chain))) {
                return $this->readGuideAmendment($root, $expectedSha256);
            }
        }
        if (is_file($root.'/'.self::PACKAGE.'/article-amendment.json')) {
            $chain = "fermatmind.public_content_article_amendment.v1\n";
            foreach (['article-amendment.json', 'article-amendment-review.json'] as $name) {
                $chain .= $name."\n".hash('sha256', $this->bytes($root, $name))."\n";
            }
            if (hash_equals($expectedSha256, hash('sha256', $chain))) {
                return $this->readArticleAmendment($root, $expectedSha256);
            }
        }
        // Both immutable package identities remain readable; the workflow selects
        // the active translation package and binds its exact digest.
        if (is_file($root.'/'.self::PACKAGE.'/translation-batch.json')) {
            $chain = "fermatmind.public_content_translation.v1\n";
            foreach (['translation-batch.json', 'translation-review.json'] as $name) {
                $chain .= $name."\n".hash('sha256', $this->bytes($root, $name))."\n";
            }
            if (hash_equals($expectedSha256, hash('sha256', $chain))) {
                return $this->readTranslation($root, $expectedSha256);
            }
        }
        $bytes = $this->bytes($root, 'assets.json');
        $review = $this->bytes($root, 'independent-review.json');
        $proof = json_decode($review, true, 64, JSON_THROW_ON_ERROR);
        if (($proof['candidate_sha256'] ?? null) !== hash('sha256', $bytes)
            || ($proof['verdict'] ?? null) !== 'PASS' || count($proof['pages'] ?? []) !== 53) {
            throw new DomainException('public_content_53_review_unbound');
        }
        for ($i = 1; $i <= 53; $i++) {
            if (($proof['pages'][sprintf('PAGE-%02d', $i)] ?? null) !== 'PASS') {
                throw new DomainException('public_content_53_review_unbound');
            }
        }
        foreach (['assets.json', 'enneagram_metrics.en.json', 'enneagram_public_copy.en.json', 'riasec_technical_note.en.json'] as $asset) {
            if (($proof['asset_sha256'][$asset] ?? null) !== hash('sha256', $this->bytes($root, $asset))) {
                throw new DomainException('public_content_53_review_unbound');
            }
        }
        $chain = 'fermatmind.public_content_53.v1'."\n";
        foreach (['assets.json', 'independent-review.json', 'enneagram_metrics.en.json', 'enneagram_public_copy.en.json', 'riasec_technical_note.en.json'] as $path) {
            $chain .= $path."\n".hash('sha256', $this->bytes($root, $path))."\n";
        }
        if (! hash_equals($expectedSha256, hash('sha256', $chain))) {
            throw new DomainException('public_content_53_digest_mismatch');
        }
        $package = json_decode($bytes, true, 64, JSON_THROW_ON_ERROR);
        if (($package['schema'] ?? null) !== 'fermatmind.public_content_53.v1' || count($package['candidates'] ?? []) !== 50) {
            throw new DomainException('public_content_53_schema_invalid');
        }
        $seen = [];
        foreach ($package['candidates'] as $row) {
            $id = $row['page_id'] ?? '';
            $identity = $row['identity'] ?? [];
            if (! isset(self::TARGETS[$id]) || isset($seen[$id]) || ($identity['org_id'] ?? null) !== 0
                || [$row['kind'] ?? null, $identity['slug'] ?? null, $identity['locale'] ?? null] !== self::TARGETS[$id]
                || ($proof['pages'][$id] ?? null) !== 'PASS') {
                throw new DomainException('public_content_53_scope_invalid');
            }
            $seen[$id] = true;
            $fields = ['article' => ['title', 'excerpt', 'content_md'], 'page' => ['title', 'summary', 'content_md', 'faq_items'],
                'surface' => ['payload_json'], 'profile' => ['title', 'subtitle', 'excerpt', 'sections', 'entry_groups', 'seo_text']][$row['kind']];
            foreach (['before', 'staging_before', 'snapshot'] as $version) {
                $actual = array_keys($row[$version] ?? []);
                sort($actual);
                sort($fields);
                if ($actual !== $fields) {
                    throw new DomainException('public_content_53_fields_invalid');
                }
            }
            if (isset($row['snapshot']['content_md']) && trim($row['snapshot']['content_md']) === '') {
                throw new DomainException('public_content_53_body_empty');
            }
        }

        return ['candidates' => $package['candidates'], 'package_sha256' => $expectedSha256];
    }

    private function readTraditionalCareerGuides(string $bytes, string $review, string $schema, string $environment, string $sha): array
    {
        $package = json_decode($bytes, true, 64, JSON_THROW_ON_ERROR);
        $proof = json_decode($review, true, 64, JSON_THROW_ON_ERROR);
        $rows = $package['candidates'] ?? [];
        if (($package['schema'] ?? null) !== $schema || ! array_is_list($rows) || count($rows) !== 20
            || ($proof['schema'] ?? null) !== $schema.'.review' || ($proof['verdict'] ?? null) !== 'PASS'
            || ($proof['candidate_sha256'] ?? null) !== hash('sha256', $bytes)
            || count($proof['pages'] ?? []) !== count($rows)) {
            throw new DomainException('public_content_53_traditional_guide_review_invalid');
        }
        $candidates = [];
        foreach ($rows as $row) {
            $identity = $row['identity'] ?? [];
            $slug = $identity['slug'] ?? '';
            $id = 'TRADITIONAL-GUIDE-'.$slug;
            $draft = $row['native_draft'] ?? [];
            if (! preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $slug) || isset($candidates[$id])
                || $identity !== ['org_id' => 0, 'slug' => $slug, 'locale' => 'zh-TW']
                || ($row['page_id'] ?? null) !== $id || ($row['kind'] ?? null) !== 'guide'
                || ($proof['pages'][$id] ?? null) !== 'PASS'
                || ($draft['slug'] ?? null) !== $slug || ($draft['locale'] ?? null) !== 'zh-TW'
                || ($draft['status'] ?? null) !== 'draft' || ($draft['is_public'] ?? null) !== false
                || ($draft['is_indexable'] ?? null) !== false) {
                throw new DomainException('public_content_53_traditional_guide_identity_invalid');
            }
            foreach (['production', 'staging'] as $name) {
                $source = $row['sources'][$name] ?? [];
                if (($source['guide']['guideCode'] ?? null) !== ($draft['guide_code'] ?? null)
                    || ! is_int($source['guide']['sourceId'] ?? null)
                    || array_column($source['articles'] ?? [], 'slug') !== array_column($draft['related_articles'] ?? [], 'slug')) {
                    throw new DomainException('public_content_53_traditional_guide_source_invalid');
                }
            }
            $snapshot = array_intersect_key($draft, array_flip(['title', 'excerpt', 'body_md']));
            // The native guide importer trims the authored Markdown at the storage boundary.
            $snapshot['body_md'] = trim($snapshot['body_md']);
            $snapshot['seo_text'] = array_intersect_key($draft['seo_meta'], array_flip([
                'seo_title', 'seo_description', 'og_title', 'og_description', 'twitter_title', 'twitter_description',
            ]));
            $candidates[$id] = [
                'page_id' => $id, 'kind' => 'guide', 'identity' => $identity,
                'new_traditional_guide' => true, 'snapshot' => $snapshot,
                'native_draft' => $draft, 'source_expectation' => $row['sources'][$environment],
                'source_identity' => ['guide_code' => $draft['guide_code']],
            ];
        }

        return ['candidates' => array_values($candidates), 'package_sha256' => $sha];
    }

    /** Small batches within the selected English guide set, using the native guide writer. */
    private function readEnglishCareerGuides(string $root, string $sha): array
    {
        $bytes = $this->bytes($root, 'english-career-guides.json');
        $data = json_decode($bytes, true, 64, JSON_THROW_ON_ERROR);
        $proof = json_decode($this->bytes($root, 'english-career-guides-review.json'), true, 64, JSON_THROW_ON_ERROR);
        $rows = $data['candidates'] ?? [];
        if (($data['schema'] ?? null) !== 'fermatmind.public_content_english_career_guides.v1'
            || ! is_array($rows) || ! array_is_list($rows) || count($rows) < 2 || count($rows) > 4
            || ($proof['schema'] ?? null) !== 'fermatmind.public_content_english_career_guides.review.v1'
            || ($proof['candidate_sha256'] ?? null) !== hash('sha256', $bytes)
            || ($proof['verdict'] ?? null) !== 'PASS' || count($proof['pages'] ?? []) !== count($rows)) {
            throw new DomainException('public_content_53_english_guides_review_invalid');
        }
        $seen = [];
        foreach ($rows as $row) {
            $slug = $row['identity']['slug'] ?? '';
            $id = 'EN-GUIDE-'.$slug;
            if (! in_array($slug, self::ENGLISH_CAREER_GUIDES, true) || isset($seen[$slug])
                || ($row['page_id'] ?? null) !== $id || ($row['kind'] ?? null) !== 'guide'
                || ($row['identity'] ?? null) !== ['org_id' => 0, 'slug' => $slug, 'locale' => 'en']
                || array_diff(array_keys($row), ['page_id', 'kind', 'identity', 'before', 'staging_before', 'snapshot', 'source_identity', 'staging_source_identity']) !== []
                || ($proof['pages'][$id] ?? null) !== 'PASS') {
                throw new DomainException('public_content_53_english_guides_identity_invalid');
            }
            $seen[$slug] = true;
            foreach (['before', 'staging_before', 'snapshot'] as $version) {
                $copy = $row[$version] ?? [];
                $keys = is_array($copy) ? array_keys($copy) : [];
                sort($keys);
                if ($keys !== ['body_md', 'excerpt', 'seo_text', 'title'] || ! is_array($copy['seo_text'])
                    || array_keys($copy['seo_text']) !== ['seo_title', 'seo_description', 'og_title', 'og_description', 'twitter_title', 'twitter_description']
                    || array_filter(array_merge(array_intersect_key($copy, array_flip(['body_md', 'excerpt', 'title'])), $copy['seo_text']),
                        static fn ($value): bool => ! is_string($value) || trim($value) === '')
                    || $copy['title'] !== $row['before']['title']) {
                    throw new DomainException('public_content_53_english_guides_fields_invalid');
                }
                foreach ($copy['seo_text'] as $field => $value) {
                    $title = str_contains($field, 'title');
                    if (mb_strlen($value) > ($title ? 60 : 160)
                        || ($title && $value !== $row['snapshot']['seo_text'][$field])) {
                        throw new DomainException('public_content_53_english_guides_seo_invalid');
                    }
                }
                if ($slug === 'from-mbti-to-job-fit' && $copy['body_md'] !== $row['snapshot']['body_md']) {
                    throw new DomainException('public_content_53_english_guides_mbti_body_changed');
                }
            }
            foreach (['source_identity', 'staging_source_identity'] as $field) {
                if (($row[$field] ?? null) !== ['guide_code' => $slug]) {
                    throw new DomainException('public_content_53_english_guides_source_invalid');
                }
            }
        }

        return ['candidates' => $rows, 'package_sha256' => $sha];
    }

    /** Selected planning guides; URL, SEO, publication state and the other locale stay locked. */
    private function readCareerPlanning(string $root, string $sha): array
    {
        $bytes = $this->bytes($root, 'career-planning.json');
        $data = json_decode($bytes, true, 64, JSON_THROW_ON_ERROR);
        $proof = json_decode($this->bytes($root, 'career-planning-review.json'), true, 64, JSON_THROW_ON_ERROR);
        $legacyTargets = ['CAREER-DIRECTION' => 'how-to-find-right-career-direction', 'CAREER-TRANSITION' => 'career-transition-playbook'];
        $applicationTargets = ['CAREER-BIG5' => 'big5-for-career-decisions', 'CAREER-RISK' => 'career-risk-management', 'CAREER-FIRST90' => 'first-90-days-in-new-role'];
        $targets = $legacyTargets + $applicationTargets;
        $rows = $data['candidates'] ?? [];
        if (($data['schema'] ?? null) !== 'fermatmind.public_content_career_planning.v1'
            || ! is_array($rows) || count($rows) < 1 || count($rows) > 3
            || ($proof['schema'] ?? null) !== 'fermatmind.public_content_career_planning.review.v1'
            || ($proof['candidate_sha256'] ?? null) !== hash('sha256', $bytes)
            || ($proof['verdict'] ?? null) !== 'PASS' || count($proof['pages'] ?? []) !== count($rows)) {
            throw new DomainException('public_content_53_career_review_invalid');
        }
        $seen = [];
        foreach ($rows as $row) {
            $id = $row['page_id'] ?? '';
            $locale = $row['identity']['locale'] ?? null;
            if (! isset($targets[$id]) || isset($seen[$id]) || ($row['kind'] ?? null) !== 'guide'
                || ! in_array($locale, ['en', 'zh-CN'], true)
                || ($locale === 'en' && ! isset($legacyTargets[$id]))
                || ($row['identity'] ?? null) !== ['org_id' => 0, 'slug' => $targets[$id], 'locale' => $locale]
                || array_diff(array_keys($row), ['page_id', 'kind', 'identity', 'before', 'staging_before', 'snapshot', 'source_identity', 'staging_source_identity']) !== []
                || ($proof['pages'][$id] ?? null) !== 'PASS') {
                throw new DomainException('public_content_53_career_identity_invalid');
            }
            $seen[$id] = true;
            foreach (['before', 'staging_before', 'snapshot'] as $version) {
                $copy = $row[$version] ?? [];
                $keys = array_keys($copy);
                sort($keys);
                if ($keys !== ['body_md', 'excerpt', 'seo_text', 'title'] || ! is_array($copy['seo_text'])
                    || array_keys($copy['seo_text']) !== ['seo_title', 'seo_description', 'og_title', 'og_description', 'twitter_title', 'twitter_description']
                    || array_filter(array_merge(array_intersect_key($copy, array_flip(['body_md', 'excerpt', 'title'])), $copy['seo_text']),
                        static fn ($value): bool => ! is_string($value) || trim($value) === '')
                    || $copy['title'] !== $row['before']['title']) {
                    throw new DomainException('public_content_53_career_fields_invalid');
                }
                foreach ($copy['seo_text'] as $field => $value) {
                    if (mb_strlen($value) > (str_contains($field, 'title') ? 60 : 160)) {
                        throw new DomainException('public_content_53_career_seo_length');
                    }
                }
            }
            if ($locale === 'zh-CN') {
                $lockedFields = isset($applicationTargets[$id]) ? ['title', 'seo_text'] : ['title', 'excerpt', 'seo_text'];
                foreach ($lockedFields as $field) {
                    if ($row['snapshot'][$field] !== $row['before'][$field]
                        || $row['staging_before'][$field] !== $row['before'][$field]) {
                        throw new DomainException('public_content_53_career_nonbody_changed');
                    }
                }
            }
            foreach (['source_identity', 'staging_source_identity'] as $field) {
                if (($row[$field] ?? null) !== ['guide_code' => $targets[$id]]) {
                    throw new DomainException('public_content_53_career_source_invalid');
                }
            }
        }

        return ['candidates' => $rows, 'package_sha256' => $sha];
    }

    private function readGuideAmendment(string $root, string $sha): array
    {
        $bytes = $this->bytes($root, 'guide-amendment.json');
        $package = json_decode($bytes, true, 64, JSON_THROW_ON_ERROR);
        $proof = json_decode($this->bytes($root, 'guide-amendment-review.json'), true, 64, JSON_THROW_ON_ERROR);
        $rows = $package['candidates'] ?? [];
        if (($package['schema'] ?? null) !== 'fermatmind.public_content_guide_amendment.v1'
            || ! is_array($rows) || count($rows) !== 1
            || ($proof['schema'] ?? null) !== 'fermatmind.public_content_guide_amendment.review.v1'
            || ($proof['candidate_sha256'] ?? null) !== hash('sha256', $bytes)
            || ($proof['verdict'] ?? null) !== 'PASS' || count($proof['pages'] ?? []) !== 1) {
            throw new DomainException('public_content_53_guide_review_invalid');
        }
        $row = $rows[0];
        $identity = $row['identity'] ?? [];
        $keys = array_keys($identity);
        sort($keys);
        if (($row['kind'] ?? null) !== 'guide' || ($row['page_id'] ?? null) !== 'MBTI-GUIDE'
            || $keys !== ['locale', 'org_id', 'slug'] || ($identity['org_id'] ?? null) !== 0
            || ($identity['slug'] ?? null) !== 'from-mbti-to-job-fit'
            || ! in_array($identity['locale'] ?? null, ['zh-CN', 'en'], true)
            || array_diff(array_keys($row), ['page_id', 'kind', 'identity', 'before', 'staging_before', 'snapshot', 'source_identity', 'staging_source_identity']) !== []
            || ($proof['pages']['MBTI-GUIDE'] ?? null) !== 'PASS') {
            throw new DomainException('public_content_53_guide_identity_invalid');
        }
        foreach (['before', 'staging_before', 'snapshot'] as $version) {
            $copy = $row[$version] ?? [];
            $fields = array_keys($copy);
            sort($fields);
            if ($fields !== ['body_md', 'excerpt', 'title']
                || array_filter($copy, static fn ($value): bool => ! is_string($value) || trim($value) === '')) {
                throw new DomainException('public_content_53_guide_fields_invalid');
            }
            foreach (['title', 'excerpt'] as $field) {
                if ($copy[$field] !== ($row['snapshot'][$field] ?? null)) {
                    throw new DomainException('public_content_53_guide_nonbody_changed');
                }
            }
        }
        foreach (['source_identity', 'staging_source_identity'] as $field) {
            if (($row[$field] ?? null) !== ['guide_code' => 'from-mbti-to-job-fit']) {
                throw new DomainException('public_content_53_guide_source_identity_invalid');
            }
        }

        return ['candidates' => $rows, 'package_sha256' => $sha];
    }

    /** Correct existing bilingual search copy and test-card text through native CAS. */
    private function readSeoAlignment(string $root, string $sha): array
    {
        $bytes = $this->bytes($root, 'seo-alignment.json');
        $data = json_decode($bytes, true, 64, JSON_THROW_ON_ERROR);
        $review = json_decode($this->bytes($root, 'seo-alignment-review.json'), true, 64, JSON_THROW_ON_ERROR);
        $rows = $data['candidates'] ?? [];
        if (($data['schema'] ?? null) !== 'fermatmind.public_content_seo_alignment.v1'
            || ! is_array($rows) || count($rows) !== count(self::SEO_ALIGNMENT_TARGETS)
            || ($review['schema'] ?? null) !== 'fermatmind.public_content_seo_alignment.review.v1'
            || ($review['candidate_sha256'] ?? null) !== hash('sha256', $bytes)
            || ($review['verdict'] ?? null) !== 'PASS' || count($review['pages'] ?? []) !== count($rows)) {
            throw new DomainException('public_content_53_alignment_review_invalid');
        }
        $seen = [];
        foreach ($rows as $row) {
            $id = $row['page_id'] ?? '';
            if (! isset(self::SEO_ALIGNMENT_TARGETS[$id]) || isset($seen[$id])
                || ($row['identity']['org_id'] ?? null) !== 0
                || array_keys($row['identity']) !== ['org_id', 'slug', 'locale']
                || [$row['kind'] ?? null, $row['identity']['slug'] ?? null, $row['identity']['locale'] ?? null] !== self::SEO_ALIGNMENT_TARGETS[$id]
                || ($review['pages'][$id] ?? null) !== 'PASS'
                || array_diff(array_keys($row), ['page_id', 'kind', 'identity', 'before', 'staging_before', 'snapshot', 'source_identity', 'staging_source_identity', 'staging_bootstrap', 'staging_snapshot', 'native_blocks']) !== []) {
                throw new DomainException('public_content_53_alignment_identity_invalid');
            }
            $seen[$id] = true;
            if ($row['kind'] === 'surface') {
                $blocks = $row['native_blocks'] ?? null;
                if (! is_array($blocks) || array_keys($blocks) !== ['before', 'snapshot', 'staging_before', 'staging_snapshot']) {
                    throw new DomainException('public_content_53_alignment_native_blocks_invalid');
                }
                foreach (['before', 'snapshot', 'staging_before', 'staging_snapshot'] as $version) {
                    if (! is_array($blocks[$version]) || array_keys($blocks[$version]) !== ['hero', 'families']
                        || ! is_array($blocks[$version]['hero']) || ! is_array($blocks[$version]['families'])) {
                        throw new DomainException('public_content_53_alignment_native_blocks_invalid');
                    }
                }
                foreach (['' => 'snapshot', 'staging_' => 'staging_snapshot'] as $prefix => $version) {
                    $this->assertAlignmentSurface($blocks[$prefix.'before'], $blocks[$version]);
                    $public = $row[$version] ?? $row['snapshot'];
                    if (($blocks[$version]['hero']['title'] ?? null) !== $public['payload_json']['hero']['title']) {
                        throw new DomainException('public_content_53_alignment_native_blocks_invalid');
                    }
                    $expected = [];
                    foreach ($public['payload_json']['families']['items'] as $family) {
                        foreach ($family['tests'] ?? [] as $card) {
                            if (($card['key'] ?? null) === 'eq-test-emotional-intelligence-assessment') {
                                $expected[] = array_intersect_key($card, array_flip(['title', 'description', 'outputLabel']));
                            }
                        }
                    }
                    $actual = [];
                    foreach ($blocks[$version]['families']['items'] ?? [] as $family) {
                        foreach ($family['tests'] ?? [] as $card) {
                            if (($card['key'] ?? null) === 'eq-test-emotional-intelligence-assessment') {
                                $actual[] = array_intersect_key($card, array_flip(['title', 'description', 'outputLabel']));
                            }
                        }
                    }
                    if (count($actual) !== 2 || PromotionContextFactory::canonicalJson($actual) !== PromotionContextFactory::canonicalJson($expected)) {
                        throw new DomainException('public_content_53_alignment_native_blocks_invalid');
                    }
                }
            } elseif (isset($row['native_blocks'])) {
                throw new DomainException('public_content_53_alignment_native_blocks_invalid');
            }
            if (isset($row['staging_bootstrap'])) {
                $bootstrap = $row['staging_bootstrap'];
                if ($id !== 'PAGE-60' || $row['staging_before'] !== $row['before']
                    || array_keys($bootstrap) !== ['source_slug', 'source_locale', 'author_name', 'reading_minutes', 'is_indexable']
                    || $bootstrap['source_slug'] !== 'ocean-traits-what-the-five-letters-mean' || $bootstrap['source_locale'] !== 'zh-CN'
                    || ($bootstrap['author_name'] !== null && (! is_string($bootstrap['author_name']) || trim($bootstrap['author_name']) === ''))
                    || ! is_int($bootstrap['reading_minutes']) || $bootstrap['reading_minutes'] < 1 || $bootstrap['is_indexable'] !== true) {
                    throw new DomainException('public_content_53_alignment_bootstrap_invalid');
                }
            }
            foreach (['before', 'staging_before', 'snapshot'] as $version) {
                $copy = $row[$version] ?? null;
                $fields = is_array($copy) ? array_keys($copy) : [];
                sort($fields);
                $expected = match ($row['kind']) {
                    'article' => ['content_md', 'excerpt', 'seo_text', 'title'],
                    'surface' => ['block_copy', 'description', 'payload_json', 'title'],
                    'page' => ['content_md', 'faq_items', 'meta_description', 'seo_title', 'summary', 'title'],
                };
                if ($fields !== $expected) {
                    throw new DomainException('public_content_53_alignment_fields_invalid');
                }
                if (array_filter(array_intersect_key($copy, array_flip(['title', 'content_md'])), static fn ($v): bool => ! is_string($v) || trim($v) === '')) {
                    throw new DomainException('public_content_53_alignment_fields_invalid');
                }
                foreach ($copy as $field => $value) {
                    if (in_array($field, ['seo_text', 'payload_json', 'faq_items', 'block_copy'], true) ? ! is_array($value)
                        : (! is_string($value) && ! ($value === null && in_array($field, ['summary', 'meta_description', 'seo_title'], true)))) {
                        throw new DomainException('public_content_53_alignment_fields_invalid');
                    }
                }
                if ($row['kind'] === 'article') {
                    $seo = $copy['seo_text'];
                    $keys = array_keys($seo);
                    sort($keys);
                    if ($keys !== ['og_description', 'og_title', 'seo_description', 'seo_title']
                        || array_filter($seo, static fn ($v): bool => ! is_string($v) || trim($v) === '')) {
                        throw new DomainException('public_content_53_alignment_fields_invalid');
                    }
                    foreach (['seo_title' => 60, 'seo_description' => 160, 'og_title' => 90, 'og_description' => 200] as $field => $limit) {
                        if (mb_strlen($seo[$field]) > $limit) {
                            throw new DomainException('public_content_53_alignment_seo_capacity_invalid');
                        }
                    }
                }
                if ($row['kind'] === 'surface') {
                    $candidate = $version === 'staging_before' ? ($row['staging_snapshot'] ?? $row['snapshot']) : $row['snapshot'];
                    $this->assertAlignmentSurface($copy['payload_json'], $candidate['payload_json']);
                    if (array_keys($copy['block_copy']) !== ['hero', 'families']) {
                        throw new DomainException('public_content_53_alignment_fields_invalid');
                    }
                    $this->assertAlignmentSurface($copy['block_copy'], $candidate['block_copy']);
                }
            }
            if (isset($row['staging_snapshot']) && ($row['kind'] !== 'surface' || array_keys($row['staging_snapshot']) !== array_keys($row['snapshot']))) {
                throw new DomainException('public_content_53_alignment_fields_invalid');
            }
            if (isset($row['staging_snapshot'])) {
                foreach (['title', 'description'] as $field) {
                    if ($row['staging_snapshot'][$field] !== $row['snapshot'][$field]) {
                        throw new DomainException('public_content_53_alignment_fields_invalid');
                    }
                }
            }
            foreach (['source_identity', 'staging_source_identity'] as $field) {
                if (! is_array($row[$field] ?? null)
                    || ($row['kind'] !== 'article' && $row[$field] !== [])
                    || ($row['kind'] === 'article' && (array_keys($row[$field]) !== ['translation_group_id', 'source_locale']
                        || trim((string) $row[$field]['translation_group_id']) === '' || ! in_array($row[$field]['source_locale'], ['zh-CN', 'en'], true)))) {
                    throw new DomainException('public_content_53_alignment_source_invalid');
                }
            }
        }

        // The deploy driver counts the package after Composer autoload but before
        // Laravel bootstraps. Helpers exist then, while the config binding does not.
        if (function_exists('app') && app()->bound('config') && self::environment() === 'staging') {
            foreach ($rows as &$row) {
                $row['snapshot'] = $row['staging_snapshot'] ?? $row['snapshot'];
            }
            unset($row);
        }

        return ['candidates' => $rows, 'package_sha256' => $sha];
    }

    private function assertAlignmentSurface(mixed $before, mixed $after, string $path = '', string $card = ''): void
    {
        if ($before === $after) {
            return;
        }
        if (is_array($before) && is_array($after) && array_keys($before) === array_keys($after)) {
            $card = is_string($before['key'] ?? null) ? $before['key'] : $card;
            foreach ($after as $key => $value) {
                $this->assertAlignmentSurface($before[$key], $value, ltrim($path.'.'.$key, '.'), $card);
            }

            return;
        }
        $field = substr($path, strrpos('.'.$path, '.'));
        if (! is_string($before) || ! is_string($after) || trim($after) === ''
            || (! in_array($path, ['hero.title', 'seo.title', 'seo.description'], true)
                && ! ($card === 'eq-test-emotional-intelligence-assessment' && in_array($field, ['title', 'description', 'outputLabel'], true)))) {
            throw new DomainException('public_content_53_alignment_surface_protected');
        }
    }

    public static function stagingBootstrap(array $row): bool
    {
        return self::environment() === 'staging' && ($row['page_id'] ?? null) === 'PAGE-60'
            && isset($row['staging_bootstrap']);
    }

    private function readZhReadingLinks(string $root, string $sha): array
    {
        $bytes = $this->bytes($root, 'zh-reading-links.json');
        $data = json_decode($bytes, true, 64, JSON_THROW_ON_ERROR);
        $review = json_decode($this->bytes($root, 'zh-reading-links-review.json'), true, 64, JSON_THROW_ON_ERROR);
        $rows = $data['candidates'] ?? [];
        $verdicts = array_fill_keys(array_keys(self::ZH_READING_LINKS_TARGETS), 'PASS');
        if (($data['schema'] ?? null) !== 'fermatmind.public_content_zh_reading_links.v1'
            || ! is_array($rows) || count($rows) !== count(self::ZH_READING_LINKS_TARGETS)
            || ($review['schema'] ?? null) !== 'fermatmind.public_content_zh_reading_links.review.v1'
            || ($review['candidate_sha256'] ?? null) !== hash('sha256', $bytes)
            || ($review['verdict'] ?? null) !== 'PASS' || ($review['pages'] ?? null) !== $verdicts) {
            throw new DomainException('public_content_53_zh_reading_review_invalid');
        }
        $seen = [];
        foreach ($rows as &$row) {
            $id = $row['page_id'] ?? '';
            if (! isset(self::ZH_READING_LINKS_TARGETS[$id]) || isset($seen[$id])
                || ($row['kind'] ?? null) !== 'article'
                || ($row['identity'] ?? null) !== ['org_id' => 0, 'slug' => self::ZH_READING_LINKS_TARGETS[$id], 'locale' => 'zh-CN']
                || array_diff(array_keys($row), ['page_id', 'kind', 'identity', 'before', 'staging_before', 'snapshot', 'staging_snapshot', 'source_identity', 'staging_source_identity']) !== []) {
                throw new DomainException('public_content_53_zh_reading_identity_invalid');
            }
            $seen[$id] = true;
            foreach (['' => 'snapshot', 'staging_' => 'staging_snapshot'] as $prefix => $version) {
                $before = $row[$prefix.'before'] ?? [];
                $after = $row[$version] ?? [];
                foreach ([$before, $after] as $copy) {
                    $fields = array_keys($copy);
                    sort($fields);
                    if ($fields !== ['content_md', 'excerpt', 'title']
                        || array_filter($copy, static fn ($value): bool => ! is_string($value) || trim($value) === '')) {
                        throw new DomainException('public_content_53_zh_reading_fields_invalid');
                    }
                }
                if ($before['title'] !== $after['title'] || $before['excerpt'] !== $after['excerpt']) {
                    throw new DomainException('public_content_53_zh_reading_nonbody_changed');
                }
                $identity = $row[$prefix.'source_identity'] ?? [];
                if (! is_array($identity) || ($identity['translation_group_id'] ?? '') === ''
                    || ($identity['source_locale'] ?? null) !== 'zh-CN') {
                    throw new DomainException('public_content_53_zh_reading_source_invalid');
                }
            }
            if (function_exists('app') && app()->bound('config') && self::environment() === 'staging') {
                $row['snapshot'] = $row['staging_snapshot'];
            }
        }
        unset($row);

        return ['candidates' => $rows, 'package_sha256' => $sha];
    }

    private function readDirectoryCardCopy(string $root, string $sha): array
    {
        $bytes = $this->bytes($root, 'directory-card-copy.json');
        $data = json_decode($bytes, true, 64, JSON_THROW_ON_ERROR);
        $review = json_decode($this->bytes($root, 'directory-card-copy-review.json'), true, 64, JSON_THROW_ON_ERROR);
        $rows = $data['candidates'] ?? [];
        if (($data['schema'] ?? null) !== 'fermatmind.tests_directory_card_copy.v1'
            || ! is_array($rows) || count($rows) !== 1
            || ($review['schema'] ?? null) !== 'fermatmind.tests_directory_card_copy.review.v1'
            || ($review['candidate_sha256'] ?? null) !== hash('sha256', $bytes)
            || ($review['verdict'] ?? null) !== 'PASS' || ($review['pages'] ?? null) !== ['PAGE-61' => 'PASS']) {
            throw new DomainException('public_content_53_directory_review_invalid');
        }
        $row = $rows[0];
        if (($row['page_id'] ?? null) !== 'PAGE-61' || ($row['kind'] ?? null) !== 'surface'
            || ($row['identity'] ?? null) !== ['org_id' => 0, 'slug' => 'tests', 'locale' => 'zh-CN']
            || ($row['source_identity'] ?? null) !== [] || ($row['staging_source_identity'] ?? null) !== []
            || array_diff(array_keys($row), ['page_id', 'kind', 'identity', 'before', 'staging_before', 'snapshot', 'staging_snapshot', 'source_identity', 'staging_source_identity']) !== []) {
            throw new DomainException('public_content_53_directory_identity_invalid');
        }
        foreach (['' => 'snapshot', 'staging_' => 'staging_snapshot'] as $prefix => $version) {
            $before = $row[$prefix.'before'] ?? null;
            $after = $row[$version] ?? null;
            if (! is_array($before) || ! is_array($after) || array_keys($before) !== ['payload_json']
                || array_keys($after) !== ['payload_json'] || ! is_array($before['payload_json']) || ! is_array($after['payload_json'])) {
                throw new DomainException('public_content_53_directory_fields_invalid');
            }
            $this->assertDirectoryCardCopyOnly($before['payload_json'], $after['payload_json']);
        }
        if (function_exists('app') && app()->bound('config') && self::environment() === 'staging') {
            $rows[0]['snapshot'] = $row['staging_snapshot'];
        }

        return ['candidates' => $rows, 'package_sha256' => $sha];
    }

    private function assertDirectoryCardCopyOnly(mixed $before, mixed $after, string $path = '', string $card = ''): void
    {
        if ($before === $after) {
            return;
        }
        if (is_array($before) && is_array($after) && array_keys($before) === array_keys($after)) {
            $card = is_string($before['key'] ?? null) ? $before['key'] : $card;
            foreach ($after as $key => $value) {
                $this->assertDirectoryCardCopyOnly($before[$key], $value, ltrim($path.'.'.$key, '.'), $card);
            }

            return;
        }
        if (! is_string($before) || ! is_string($after) || trim($after) === ''
            || ! in_array($card, ['mbti-personality-test-16-personality-types', 'big-five-personality-test-ocean-model'], true)
            || preg_match('/\Afamilies\.items\.\d+\.tests\.\d+\.(?:questionsLabel|durationLabel)\z/', $path) !== 1) {
            throw new DomainException('public_content_53_directory_protected_field');
        }
    }

    /** Update only the authorized support address and its existing contact explanations. */
    public static function supportContactPackage(string $bytes, string $reviewBytes, string $sha): array
    {
        $package = json_decode($bytes, true, 64, JSON_THROW_ON_ERROR);
        $review = json_decode($reviewBytes, true, 64, JSON_THROW_ON_ERROR);
        $rows = $package['candidates'] ?? [];
        $targets = [];
        foreach (['TERMS' => 'terms', 'REFUND' => 'help-payment-refund', 'CONTACT' => 'help-contact', 'UNLOCK' => 'help-unlock-failure', 'RECOVERY' => 'help-result-recovery'] as $key => $slug) {
            foreach (['ZH' => 'zh-CN', 'EN' => 'en'] as $suffix => $locale) {
                $targets['CONTACT-'.$key.'-'.$suffix] = ['org_id' => 0, 'slug' => $slug, 'locale' => $locale];
            }
        }
        $email = $rows[0]['snapshot']['support_contact'] ?? '';
        if (($package['schema'] ?? null) !== 'fermatmind.public_support_contact.v1'
            || ! is_array($rows) || ! array_is_list($rows) || count($rows) !== 10
            || ! is_string($email) || filter_var($email, FILTER_VALIDATE_EMAIL) === false
            || ($review['schema'] ?? null) !== 'fermatmind.public_support_contact.review.v1'
            || ($review['candidate_sha256'] ?? null) !== hash('sha256', $bytes)
            || ($review['verdict'] ?? null) !== 'PASS' || count($review['pages'] ?? []) !== 10) {
            throw new DomainException('public_content_53_support_contact_review_invalid');
        }
        $seen = [];
        foreach ($rows as $row) {
            $id = $row['page_id'] ?? '';
            if (! isset($targets[$id]) || isset($seen[$id]) || ($row['kind'] ?? null) !== 'page'
                || ($row['identity'] ?? null) !== $targets[$id] || ($review['pages'][$id] ?? null) !== 'PASS'
                || array_diff(array_keys($row), ['page_id', 'kind', 'identity', 'before', 'staging_before', 'snapshot', 'staging_snapshot', 'source_identity', 'staging_source_identity']) !== []) {
                throw new DomainException('public_content_53_support_contact_scope_invalid');
            }
            $seen[$id] = true;
            foreach (['' => 'before', 'staging_' => 'staging_before'] as $prefix => $beforeKey) {
                $before = $row[$beforeKey] ?? [];
                $after = $row[$prefix.'snapshot'] ?? [];
                foreach ([$before, $after] as $copy) {
                    if (! is_array($copy) || array_keys($copy) !== ['title', 'summary', 'content_md', 'faq_items', 'support_contact']
                        || ! is_string($copy['title']) || trim($copy['title']) === ''
                        || ! is_string($copy['summary'])
                        || ($copy['support_contact'] !== null && ! is_string($copy['support_contact']))
                        || ! is_string($copy['content_md']) || ! is_array($copy['faq_items'])
                        || ! array_is_list($copy['faq_items'])) {
                        throw new DomainException('public_content_53_support_contact_fields_invalid');
                    }
                    foreach ($copy['faq_items'] as $faq) {
                        $keys = is_array($faq) ? array_keys($faq) : [];
                        sort($keys);
                        if ($keys !== ['answer', 'question'] || ! is_string($faq['question']) || ! is_string($faq['answer'])) {
                            throw new DomainException('public_content_53_support_contact_faq_invalid');
                        }
                    }
                }
                $body = str_replace('support@fermatmind.com', $email, $before['content_md']);
                $faq = $before['faq_items'];
                foreach ($faq as &$item) {
                    $item['answer'] = str_replace('support@fermatmind.com', $email, $item['answer']);
                }
                unset($item);
                if ($after['title'] !== $before['title'] || $after['summary'] !== $before['summary']
                    || $after['support_contact'] !== $email || $after['faq_items'] !== $faq
                    || ($row[$prefix.'source_identity'] ?? null) !== []
                    || ($row['identity']['slug'] === 'help-contact'
                        ? ! str_ends_with($after['content_md'], $body) || ! str_contains($after['content_md'], 'mailto:'.$email)
                        : $after['content_md'] !== $body)) {
                    throw new DomainException('public_content_53_support_contact_noncontact_change');
                }
            }
        }
        if (function_exists('app') && app()->bound('config') && self::environment() === 'staging') {
            foreach ($rows as &$row) {
                $row['snapshot'] = $row['staging_snapshot'];
            }
            unset($row);
        }

        return ['candidates' => $rows, 'package_sha256' => $sha];
    }

    /** Copy-only publication of the eight existing billing/policy pages. */
    public static function pricingRefundPackage(string $bytes, string $reviewBytes, string $sha): array
    {
        $package = json_decode($bytes, true, 64, JSON_THROW_ON_ERROR);
        $review = json_decode($reviewBytes, true, 64, JSON_THROW_ON_ERROR);
        $rows = $package['candidates'] ?? [];
        $targets = [];
        foreach (['TERMS' => 'terms', 'POLICIES' => 'policies', 'REFUND' => 'help-payment-refund', 'FAQ' => 'help-faq'] as $key => $slug) {
            foreach (['ZH' => 'zh-CN', 'EN' => 'en', 'TW' => 'zh-TW'] as $suffix => $locale) {
                $targets['PR-'.$key.'-'.$suffix] = ['org_id' => 0, 'slug' => $slug, 'locale' => $locale];
            }
        }
        if (($package['schema'] ?? null) !== 'fermatmind.public_content_pricing_refund.v1'
            || ! is_array($rows) || ! array_is_list($rows) || count($rows) !== count($targets)
            || ($review['schema'] ?? null) !== 'fermatmind.public_content_pricing_refund.review.v1'
            || ($review['candidate_sha256'] ?? null) !== hash('sha256', $bytes)
            || ($review['verdict'] ?? null) !== 'PASS' || count($review['pages'] ?? []) !== count($targets)) {
            throw new DomainException('public_content_53_pricing_refund_review_invalid');
        }
        $seen = [];
        foreach ($rows as $row) {
            $id = $row['page_id'] ?? '';
            if (! isset($targets[$id]) || isset($seen[$id]) || ($row['kind'] ?? null) !== 'page'
                || ($row['identity'] ?? null) !== $targets[$id] || ($review['pages'][$id] ?? null) !== 'PASS'
                || array_diff(array_keys($row), ['page_id', 'kind', 'identity', 'before', 'staging_before', 'snapshot', 'staging_snapshot', 'source_identity', 'staging_source_identity']) !== []) {
                throw new DomainException('public_content_53_pricing_refund_scope_invalid');
            }
            $seen[$id] = true;
            foreach (['before', 'staging_before', 'snapshot', 'staging_snapshot'] as $version) {
                $copy = $row[$version] ?? null;
                if (! is_array($copy) || array_keys($copy) !== ['title', 'summary', 'content_md', 'faq_items']
                    || ! is_string($copy['title']) || trim($copy['title']) === ''
                    || ! is_string($copy['summary']) || ! is_string($copy['content_md']) || trim($copy['content_md']) === ''
                    || ! is_array($copy['faq_items']) || ! array_is_list($copy['faq_items'])) {
                    throw new DomainException('public_content_53_pricing_refund_fields_invalid');
                }
                foreach ($copy['faq_items'] as $faq) {
                    $keys = is_array($faq) ? array_keys($faq) : [];
                    sort($keys);
                    if ($keys !== ['answer', 'question'] || ! is_string($faq['question']) || trim($faq['question']) === ''
                        || ! is_string($faq['answer']) || trim($faq['answer']) === '') {
                        throw new DomainException('public_content_53_pricing_refund_faq_invalid');
                    }
                }
            }
            foreach (['' => 'before', 'staging_' => 'staging_before'] as $prefix => $before) {
                $snapshot = $row[$prefix.'snapshot'];
                $flags = $row[$prefix.'source_identity'] ?? null;
                if ($snapshot['title'] !== $row[$before]['title']
                    || ($row['identity']['slug'] !== 'help-payment-refund' && $snapshot['faq_items'] !== $row[$before]['faq_items'])
                    || $flags !== []) {
                    throw new DomainException('public_content_53_pricing_refund_controls_invalid');
                }
            }
        }
        if (function_exists('app') && app()->bound('config') && self::environment() === 'staging') {
            foreach ($rows as &$row) {
                $row['snapshot'] = $row['staging_snapshot'];
            }
            unset($row);
        }

        return ['candidates' => $rows, 'package_sha256' => $sha];
    }

    private function readCopyAmendment(string $root, string $sha): array
    {
        $bytes = $this->bytes($root, 'copy-amendment.json');
        $package = json_decode($bytes, true, 64, JSON_THROW_ON_ERROR);
        $review = json_decode($this->bytes($root, 'copy-amendment-review.json'), true, 64, JSON_THROW_ON_ERROR);
        $rows = $package['candidates'] ?? [];
        if (($package['schema'] ?? null) !== 'fermatmind.public_content_copy_amendment.v1'
            || ! is_array($rows) || count($rows) < 1 || count($rows) > 6
            || ($review['schema'] ?? null) !== 'fermatmind.public_content_copy_amendment.review.v1'
            || ($review['candidate_sha256'] ?? null) !== hash('sha256', $bytes)
            || ($review['verdict'] ?? null) !== 'PASS' || count($review['pages'] ?? []) !== count($rows)) {
            throw new DomainException('public_content_53_copy_review_invalid');
        }
        $seen = [];
        foreach ($rows as $row) {
            $id = $row['page_id'] ?? '';
            if (! in_array($id, ['PAGE-17', 'PAGE-23', 'PAGE-32', 'PAGE-33', 'PAGE-34', 'PAGE-HOME'], true) || isset($seen[$id])
                || ($row['identity']['org_id'] ?? null) !== 0
                || [$row['kind'] ?? null, $row['identity']['slug'] ?? null, $row['identity']['locale'] ?? null] !== self::TARGETS[$id]
                || ($review['pages'][$id] ?? null) !== 'PASS'
                || array_diff(array_keys($row), ['page_id', 'kind', 'identity', 'before', 'staging_before', 'snapshot', 'source_identity', 'staging_source_identity']) !== []) {
                throw new DomainException('public_content_53_copy_identity_invalid');
            }
            $seen[$id] = true;
            foreach (['before', 'staging_before', 'snapshot'] as $version) {
                $copy = $row[$version] ?? [];
                if (array_keys($copy) !== ($row['kind'] === 'article' ? ($id === 'PAGE-17' ? ['title', 'seo_text'] : ['seo_text']) : ($id === 'PAGE-HOME' ? ['payload_json', 'block_copy'] : ['payload_json']))) {
                    throw new DomainException('public_content_53_copy_fields_invalid');
                }
                if ($row['kind'] === 'article') {
                    if ($id === 'PAGE-17' && (! is_string($copy['title']) || trim($copy['title']) === '')) {
                        throw new DomainException('public_content_53_copy_fields_invalid');
                    }
                    $fields = array_keys($copy['seo_text'] ?? []);
                    sort($fields);
                    if ($fields !== ['og_description', 'og_title', 'seo_description', 'seo_title']
                        || array_filter($copy['seo_text'], static fn ($v): bool => ! is_string($v) || trim($v) === '')) {
                        throw new DomainException('public_content_53_copy_fields_invalid');
                    }
                } elseif (! is_array($copy['payload_json'] ?? null)) {
                    throw new DomainException('public_content_53_copy_fields_invalid');
                }
            }
            foreach (['source_identity', 'staging_source_identity'] as $key) {
                if (! is_array($row[$key] ?? null)
                    || ($row['kind'] === 'article' && (($row[$key]['translation_group_id'] ?? '') === '' || ! in_array($row[$key]['source_locale'] ?? '', ['en', 'zh-CN'], true)))
                    || ($row['kind'] === 'surface' && $row[$key] !== [])) {
                    throw new DomainException('public_content_53_copy_source_invalid');
                }
            }
            if ($row['kind'] === 'surface') {
                foreach (['before', 'staging_before'] as $version) {
                    if ($id === 'PAGE-HOME') {
                        $this->assertHomeCopyOnly($row[$version]['payload_json'], $row['snapshot']['payload_json']);
                        if (array_keys($row[$version]['block_copy'] ?? []) !== ['header', 'footer']
                            || array_keys($row['snapshot']['block_copy'] ?? []) !== ['header', 'footer']) {
                            throw new DomainException('public_content_53_copy_fields_invalid');
                        }
                        $this->assertHomeCopyOnly($row[$version]['block_copy'], $row['snapshot']['block_copy']);
                    } else {
                        $this->assertCardCopyOnly($row[$version]['payload_json'], $row['snapshot']['payload_json']);
                    }
                }
            }
        }

        return ['candidates' => $rows, 'package_sha256' => $sha];
    }

    private function assertHomeCopyOnly(mixed $before, mixed $after, string $path = ''): void
    {
        if ($before === $after) {
            return;
        }
        if (is_array($before) && is_array($after) && array_keys($before) === array_keys($after)) {
            foreach ($after as $key => $value) {
                $this->assertHomeCopyOnly($before[$key], $value, ltrim($path.'.'.$key, '.'));
            }

            return;
        }
        if (! is_string($before) || ! is_string($after) || trim($after) === ''
            || ! in_array($path, ['header.groups.0.links.2.description', 'header.groups.0.links.2.outputLabel',
                'footer.groups.0.links.2.description', 'quickStart.items.4.description'], true)) {
            throw new DomainException('public_content_53_copy_protected_field');
        }
    }

    private function assertCardCopyOnly(mixed $before, mixed $after, string $path = ''): void
    {
        if ($before === $after) {
            return;
        }
        if (is_array($before) && is_array($after) && array_keys($before) === array_keys($after)) {
            foreach ($after as $key => $value) {
                $this->assertCardCopyOnly($before[$key], $value, ltrim($path.'.'.$key, '.'));
            }

            return;
        }
        if (! is_string($before) || ! is_string($after) || trim($after) === ''
            || preg_match('/\A(?:families\.items\.\d+\.tests|featured\.items|allTests\.items)\.\d+\.(?:description|durationLabel|questionsLabel|outputLabel|primaryLabel|secondaryLabel)\z/', $path) !== 1) {
            throw new DomainException('public_content_53_copy_protected_field');
        }
    }

    /** Body amendments and the exact AI gate-only pair retain native CAS and rollback. */
    // Only the historical English translation needs the package writer.
    // Current originals and their matching translation use normal CMS publication.
    private function iqCurrent(string $root, string $sha, string $environment): array
    {
        // The standalone row reader has no Composer loader. Historical packages do not carry this class.
        require_once $root.'/app/Services/Cms/ComparisonArticlePeers.php';
        $chain = "fermatmind.public_content_53.iq_current.v1\n";
        foreach (['iq-current.json', 'iq-current-review.json', 'iq-current-old.md', 'iq-current-new.md'] as $file) {
            $bytes[$file] = $this->bytes($root, $file);
            $chain .= $file."\n".hash('sha256', $bytes[$file])."\n";
        }
        $manifest = json_decode($bytes['iq-current.json'], true, 12, JSON_THROW_ON_ERROR);
        $review = json_decode($bytes['iq-current-review.json'], true, 12, JSON_THROW_ON_ERROR);
        $page = $manifest['pages'][425];
        $before = $bytes['iq-current-old.md'];
        $body = $bytes['iq-current-new.md'];
        if (! hash_equals($sha, hash('sha256', $chain)) || ! in_array($environment, ['production', 'staging'], true)
            || $manifest['binding'] !== ComparisonArticlePeers::MANIFEST
            || hash('sha256', $bytes['iq-current.json']) !== ComparisonArticlePeers::IQ_CURRENT
            || $review['candidate_sha256'] !== ComparisonArticlePeers::IQ_CURRENT
            || $review['verdict'] !== 'PASS' || $review['reviewer'] !== 'fm_independent_reviewer'
            || hash('sha256', $before) !== $page['before'] || hash('sha256', $body) !== $page['after']) {
            throw new DomainException('iq_current_package_invalid');
        }

        return ['candidates' => [[
            'page_id' => 'IQ-425', 'kind' => 'article',
            'identity' => ['org_id' => 0, 'locale' => 'en', 'slug' => 'free-personality-tests-results-compared-six-tools'],
            'before' => ['content_md' => $before], 'staging_before' => ['content_md' => $before],
            'snapshot' => ['content_md' => $body],
            'source_identity' => ['source_locale' => 'zh-CN', 'translation_group_id' => '0709326a-bc39-483d-acfb-fbd595d5b37a'],
            'comparison_anchor' => $environment === 'staging' ? [382, 934, 292] : [425, $page['revision'], 297],
        ]], 'package_sha256' => $sha];
    }

    private function comparison(string $root, string $sha, string $environment): array
    {
        $schema = 'fermatmind.public_content_53.comparison_amendment.v1';
        $chain = $schema."\n";
        foreach (['comparison.json', 'comparison-review.json', 'comparison-411.md', 'comparison-422.md'] as $file) {
            $bytes[$file] = $this->bytes($root, $file);
            $chain .= $file."\n".hash('sha256', $bytes[$file])."\n";
        }
        $manifest = json_decode($bytes['comparison.json'], true, 24, JSON_THROW_ON_ERROR);
        $review = json_decode($bytes['comparison-review.json'], true, 24, JSON_THROW_ON_ERROR);
        if (! hash_equals($sha, hash('sha256', $chain)) || $manifest['schema'] !== $schema
            || ! in_array($environment, ['production', 'staging'], true)
            || $review['schema'] !== 'fermatmind.public_content_53.comparison_amendment.review.v1'
            || $review['candidate_sha256'] !== hash('sha256', $bytes['comparison.json']) || $review['verdict'] !== 'PASS') {
            throw new DomainException('comparison_package_invalid');
        }
        $rows = [];
        foreach ($manifest['pages'] as $page) {
            $id = $page['id'];
            if ($review['pages'][$id] !== 'PASS') {
                throw new DomainException('comparison_review_missing');
            }
            if (! in_array($id, [411, 422], true)) {
                continue;
            }
            $tw = $id === 411;
            $body = $bytes["comparison-$id.md"];
            $old = $tw ? '[30 題推理測驗與計分方式](/en/tests/' : '[30 题推理测验与计分方式](/en/tests/';
            $new = $tw ? '[52 題綜合推理測驗與計分方式](/zh-TW/tests/' : '[52 题综合推理测试与计分方式](/zh/tests/';
            $suffix = 'iq-test-intelligence-quotient-assessment)';
            $after = str_replace($old.$suffix, $new.$suffix, $body, $count);
            if ($count !== 1 || $page['locale'] !== ($tw ? 'zh-TW' : 'zh-CN')
                || hash('sha256', $body) !== $page['body_sha256'] || hash('sha256', $after) !== $page['candidate_sha256']) {
                throw new DomainException('comparison_body_mismatch');
            }
            $rows[] = [
                'page_id' => 'IQ-'.$id, 'kind' => 'article',
                'identity' => ['org_id' => 0, 'locale' => $page['locale'], 'slug' => $page['slug']],
                'before' => ['content_md' => $body], 'staging_before' => ['content_md' => $body],
                'snapshot' => ['content_md' => $after],
                'source_identity' => ['source_locale' => 'en', 'translation_group_id' => $page['original_group']],
                'comparison_anchor' => $environment === 'staging' ? ($tw ? [367, 919, 284] : [379, 931, 284]) : [$id, $page['revision'], 283],
            ];
        }

        return ['candidates' => $rows, 'package_sha256' => $sha];
    }

    private function readArticleAmendment(string $root, string $sha, string $name = 'article-amendment'): array
    {
        $bytes = $this->bytes($root, $name.'.json');
        $package = json_decode($bytes, true, 64, JSON_THROW_ON_ERROR);
        $proof = json_decode($this->bytes($root, $name.'-review.json'), true, 64, JSON_THROW_ON_ERROR);
        $rows = $package['candidates'] ?? [];
        if (($package['schema'] ?? null) !== 'fermatmind.public_content_article_amendment.v1'
            || ! is_array($rows) || count($rows) < 1 || count($rows) > 33
            || ($proof['schema'] ?? null) !== 'fermatmind.public_content_article_amendment.review.v1'
            || ($proof['candidate_sha256'] ?? null) !== hash('sha256', $bytes)
            || ($proof['verdict'] ?? null) !== 'PASS' || count($proof['pages'] ?? []) !== count($rows)) {
            throw new DomainException('public_content_53_amendment_review_or_scope_invalid');
        }
        $targets = match ($name) {
            'riasec-amendment' => self::RIASEC_AMENDMENT_TARGETS,
            'iar-amendment' => self::IAR_AMENDMENT_TARGETS,
            default => self::TARGETS + ['PAGE-AI-ZH' => self::AI_METHOD_TARGET],
        };
        if (in_array($name, ['riasec-amendment', 'iar-amendment'], true) && count($rows) !== count($targets)) {
            throw new DomainException('public_content_53_amendment_review_or_scope_invalid');
        }
        $aiGate = $name === 'article-amendment' && count(array_filter($rows, static fn (array $row): bool => array_key_exists('enable_hreflang', $row))) > 0;
        if ($aiGate && (count($rows) !== 2 || array_diff(['PAGE-AI-ZH', 'PAGE-17'], array_column($rows, 'page_id')) !== [])) {
            throw new DomainException('public_content_53_amendment_identity_invalid');
        }
        $seen = [];
        foreach ($rows as $row) {
            $id = $row['page_id'] ?? '';
            $identity = $row['identity'] ?? [];
            $riasec = in_array($name, ['riasec-amendment', 'iar-amendment'], true);
            $allowed = ['page_id', 'kind', 'identity', 'before', 'staging_before', 'snapshot', 'source_identity', 'staging_source_identity'];
            if ($riasec) {
                $allowed = array_merge($allowed, ['staging_snapshot', 'enable_hreflang']);
            } elseif ($aiGate) {
                $allowed[] = 'enable_hreflang';
            }
            if (! isset($targets[$id]) || isset($seen[$id]) || ($row['kind'] ?? null) !== 'article'
                || (! $riasec && $id !== 'PAGE-AI-ZH' && ($identity['locale'] ?? null) !== 'en')
                || array_diff(array_keys($row), $allowed) !== []
                || ($identity['org_id'] ?? null) !== 0
                || ['article', $identity['slug'] ?? null, $identity['locale'] ?? null] !== $targets[$id]
                || ($proof['pages'][$id] ?? null) !== 'PASS') {
                throw new DomainException('public_content_53_amendment_identity_invalid');
            }
            $seen[$id] = true;
            if ($aiGate && (($row['enable_hreflang'] ?? null) !== true
                || PromotionContextFactory::canonicalJson($row['before'] ?? []) !== PromotionContextFactory::canonicalJson($row['snapshot'] ?? [])
                || PromotionContextFactory::canonicalJson($row['staging_before'] ?? []) !== PromotionContextFactory::canonicalJson($row['snapshot'] ?? [])
                || ($row['source_identity']['translation_group_id'] ?? null) !== 'article-14'
                || ($row['staging_source_identity']['translation_group_id'] ?? null) !== 'article-14')) {
                throw new DomainException('public_content_53_amendment_gate_only_invalid');
            }
            if ($riasec && (($row['enable_hreflang'] ?? null) !== in_array($id, ['PAGE-67', 'PAGE-68'], true)
                || ($row['staging_snapshot']['content_md'] ?? null) !== ($row['snapshot']['content_md'] ?? null))) {
                throw new DomainException('public_content_53_amendment_identity_invalid');
            }
            foreach ($riasec ? ['before', 'staging_before', 'snapshot', 'staging_snapshot'] : ['before', 'staging_before', 'snapshot'] as $version) {
                $copy = $row[$version] ?? [];
                $fields = array_keys($copy);
                sort($fields);
                if ($fields !== ['content_md', 'excerpt', 'title']
                    || array_filter($copy, static fn ($value): bool => ! is_string($value) || trim($value) === '')) {
                    throw new DomainException('public_content_53_amendment_fields_invalid');
                }
                foreach (['title', 'excerpt'] as $field) {
                    $candidate = $riasec && in_array($version, ['staging_before', 'staging_snapshot'], true) ? $row['staging_snapshot'] : $row['snapshot'];
                    if ($copy[$field] !== $candidate[$field]) {
                        throw new DomainException('public_content_53_amendment_nonbody_changed');
                    }
                }
            }
            foreach (['source_identity', 'staging_source_identity'] as $field) {
                if (! is_array($row[$field] ?? null) || ($row[$field]['translation_group_id'] ?? '') === ''
                    || ! in_array($row[$field]['source_locale'] ?? '', ['en', 'zh-CN'], true)) {
                    throw new DomainException('public_content_53_amendment_source_identity_invalid');
                }
            }
        }

        if (in_array($name, ['riasec-amendment', 'iar-amendment'], true) && function_exists('app') && app()->bound('config') && self::environment() === 'staging') {
            foreach ($rows as &$row) {
                $row['snapshot'] = $row['staging_snapshot'];
            }
            unset($row);
        }

        return ['candidates' => $rows, 'package_sha256' => $sha];
    }

    private function readTranslation(string $root, string $sha): array
    {
        $bytes = $this->bytes($root, 'translation-batch.json');
        $package = json_decode($bytes, true, 64, JSON_THROW_ON_ERROR);
        $proof = json_decode($this->bytes($root, 'translation-review.json'), true, 64, JSON_THROW_ON_ERROR);
        $rows = $package['candidates'] ?? [];
        if (($package['schema'] ?? null) !== 'fermatmind.public_content_translation.v1'
            || ($package['source_locale'] ?? null) !== 'zh-CN' || ($package['target_locale'] ?? null) !== 'en'
            || ($package['excluded_families'] ?? null) !== ['career', 'personality', 'blog']
            || count($rows) < 1 || count($rows) > count(self::TRANSLATION_PAGES) + 3 || ($proof['schema'] ?? null) !== 'fermatmind.public_content_translation.review.v1'
            || ($proof['candidate_sha256'] ?? null) !== hash('sha256', $bytes)
            || ($proof['verdict'] ?? null) !== 'PASS' || count($proof['pages'] ?? []) !== count($rows)) {
            throw new DomainException('public_content_53_translation_review_or_scope_invalid');
        }
        $seen = [];
        foreach ($rows as $row) {
            $id = $row['page_id'] ?? '';
            if (in_array($id, ['PAGE-32', 'PAGE-33', 'PAGE-34'], true) && ! isset($seen[$id])) {
                $this->translationSurface($row, $proof['pages'][$id] ?? []);
                $seen[$id] = true;

                continue;
            }
            if (! isset(self::TRANSLATION_PAGES[$id]) || isset($seen[$id]) || ($row['kind'] ?? null) !== 'page'
                || ($row['identity'] ?? null) !== ['org_id' => 0, 'slug' => self::TRANSLATION_PAGES[$id], 'locale' => 'en']
                || ($row['source_identity'] ?? null) !== [] || ($row['staging_source_identity'] ?? null) !== []) {
                throw new DomainException('public_content_53_translation_scope_invalid');
            }
            $seen[$id] = true;
            $fields = array_keys($row['source_snapshot'] ?? []);
            sort($fields);
            if (array_diff(['title', 'summary', 'content_md', 'faq_items'], $fields)
                || array_diff($fields, ['title', 'summary', 'content_md', 'faq_items', 'kicker', 'seo_title', 'meta_description'])) {
                throw new DomainException('public_content_53_translation_fields_invalid');
            }
            $versions = ['before', 'staging_before', 'snapshot', 'source_snapshot'];
            if (isset($row['staging_source_snapshot'])) {
                $versions[] = 'staging_source_snapshot';
            }
            foreach ($versions as $version) {
                $value = $row[$version] ?? [];
                $actual = array_keys($value);
                sort($actual);
                if ($actual !== $fields || ! is_array($value['faq_items'])
                    || array_filter(['title', 'content_md'], fn ($field) => ! is_string($value[$field]) || trim($value[$field]) === '')
                    || array_filter(array_diff($fields, ['title', 'content_md', 'faq_items']), fn ($field) => $value[$field] !== null && ! is_string($value[$field]))) {
                    throw new DomainException('public_content_53_translation_fields_invalid');
                }
                foreach ($value['faq_items'] as $faq) {
                    if (! is_array($faq) || ! is_string($faq['question'] ?? null) || ! is_string($faq['answer'] ?? null)
                        || trim($faq['question']) === '' || trim($faq['answer']) === '') {
                        throw new DomainException('public_content_53_translation_fields_invalid');
                    }
                }
            }
            foreach ($fields as $field) {
                if ($row['source_snapshot'][$field] === null && $row['snapshot'][$field] !== null) {
                    throw new DomainException('public_content_53_translation_null_changed');
                }
            }
            $readable = $row['snapshot'];
            // Only the two source-bound official Chinese name literals in the
            // reviewed Brand naming paragraph may survive English translation.
            if (self::TRANSLATION_PAGES[$id] === 'brand' && str_contains($row['source_snapshot']['content_md'], '正式中文名称')) {
                foreach (['“费马测试（FermatMind）”', '“费马测试”'] as $literal) {
                    if (substr_count($row['source_snapshot']['content_md'], $literal) < 1 || substr_count($readable['content_md'], $literal) !== 1) {
                        throw new DomainException('public_content_53_translation_brand_literal_invalid');
                    }
                    $readable['content_md'] = str_replace($literal, '', $readable['content_md']);
                }
            }
            $review = $proof['pages'][$id] ?? [];
            if (($review['verdict'] ?? null) !== 'PASS'
                || ($review['source_sha256'] ?? null) !== hash('sha256', PromotionContextFactory::canonicalJson($row['source_snapshot']))
                || ($review['snapshot_sha256'] ?? null) !== hash('sha256', PromotionContextFactory::canonicalJson($row['snapshot']))
                || (isset($row['staging_source_snapshot']) && ($review['staging_source_sha256'] ?? null) !== hash('sha256', PromotionContextFactory::canonicalJson($row['staging_source_snapshot'])))
                || $this->structure($row['source_snapshot']['content_md']) !== $this->structure($row['snapshot']['content_md'])
                || count($row['source_snapshot']['faq_items']) !== count($row['snapshot']['faq_items'])
                || preg_match('/[\x{3400}-\x{9fff}]/u', json_encode($readable, JSON_UNESCAPED_UNICODE)) === 1) {
                throw new DomainException('public_content_53_translation_coverage_invalid');
            }
        }

        return ['candidates' => $rows, 'package_sha256' => $sha];
    }

    /** Existing Tests surfaces accept source-bound human copy only. */
    private function translationSurface(array $row, array $review): void
    {
        if (($row['kind'] ?? null) !== 'surface'
            || ($row['identity'] ?? null) !== ['org_id' => 0, 'slug' => self::TARGETS[$row['page_id']][1], 'locale' => 'en']
            || ($row['source_identity'] ?? null) !== [] || ($row['staging_source_identity'] ?? null) !== []) {
            throw new DomainException('public_content_53_translation_scope_invalid');
        }
        $paths = [
            ['quickStart', 'items', 1, 'description'], ['quickStart', 'items', 2, 'description'],
            ['quickStart', 'items', 3, 'description'], ['quickStart', 'items', 4, 'description'],
            ['families', 'items', 1, 'tests', 0, 'description'], ['families', 'items', 0, 'tests', 1, 'outputLabel'],
        ];
        if ($row['page_id'] !== 'PAGE-32') {
            $paths = $this->categoryHumanPaths($row['source_snapshot']['payload_json'] ?? []);
            if ($paths === []) {
                throw new DomainException('public_content_53_translation_fields_invalid');
            }
        }
        $remaining = [];
        foreach (['before', 'staging_before', 'snapshot', 'source_snapshot', 'staging_source_snapshot'] as $version) {
            $value = $row[$version] ?? [];
            if (array_keys($value) !== ['payload_json'] || ! is_array($value['payload_json'])) {
                throw new DomainException('public_content_53_translation_fields_invalid');
            }
            foreach ($paths as $path) {
                $part = &$value['payload_json'];
                foreach ($path as $key) {
                    if (! is_array($part) || ! array_key_exists($key, $part)) {
                        throw new DomainException('public_content_53_translation_fields_invalid');
                    }
                    $part = &$part[$key];
                }
                if (! is_string($part) || trim($part) === ''
                    || ($version === 'snapshot' && preg_match('/[\x{3400}-\x{9fff}]/u', $part) === 1)) {
                    throw new DomainException('public_content_53_translation_coverage_invalid');
                }
                $part = null;
                unset($part);
            }
            $remaining[$version] = PromotionContextFactory::canonicalJson($value);
        }
        if ($remaining['snapshot'] !== $remaining['before'] || $remaining['snapshot'] !== $remaining['staging_before']) {
            throw new DomainException('public_content_53_translation_machine_fields_changed');
        }
        if (($review['verdict'] ?? null) !== 'PASS'
            || ($review['source_sha256'] ?? null) !== hash('sha256', PromotionContextFactory::canonicalJson($row['source_snapshot']))
            || ($review['snapshot_sha256'] ?? null) !== hash('sha256', PromotionContextFactory::canonicalJson($row['snapshot']))
            || ($review['staging_source_sha256'] ?? null) !== hash('sha256', PromotionContextFactory::canonicalJson($row['staging_source_snapshot']))) {
            throw new DomainException('public_content_53_translation_coverage_invalid');
        }
    }

    private function categoryHumanPaths(array $payload, array $prefix = []): array
    {
        $paths = [];
        $fields = ['title', 'description', 'body', 'label', 'eyebrow', 'kicker', 'meta', 'outputLabel',
            'primaryLabel', 'secondaryLabel', 'durationLabel', 'questionsLabel', 'scientificBasis',
            'typeLabel', 'exploreLabel', 'allLabel', 'ctaLabel'];
        foreach ($payload as $key => $value) {
            $path = [...$prefix, $key];
            if (is_array($value)) {
                $paths = [...$paths, ...$this->categoryHumanPaths($value, $path)];
            } elseif (is_string($value) && (in_array($key, $fields, true)
                || (is_int($key) && in_array(end($prefix), ['points', 'representativeLabels'], true)))) {
                $paths[] = $path;
            }
        }

        return $paths;
    }

    private function structure(string $markdown): array
    {
        $shape = [];
        foreach (preg_split('/\n\s*\n/', trim($markdown)) as $block) {
            foreach (preg_split('/\n(?=(?:#{1,6} |[-*+] |\d+[.)] ))/', $block) as $unit) {
                $shape[] = preg_match('/^(#{1,6}|[-*+]|\d+[.)]) /', $unit, $match) === 1 ? $match[1] : 'paragraph';
            }
        }

        return $shape;
    }

    public static function environment(): string
    {
        $value = config('content_promotion.public_content_53_environment', 'production');
        if (! in_array($value, ['staging', 'production'], true)) {
            throw new DomainException('public_content_53_environment_invalid');
        }

        return $value;
    }

    public static function source(array $row): array
    {
        return self::environment() === 'staging' ? ($row['staging_source_snapshot'] ?? $row['source_snapshot']) : $row['source_snapshot'];
    }

    public static function before(array $row): array
    {
        return self::environment() === 'staging' ? $row['staging_before'] : $row['before'];
    }

    /** Raw compatibility blocks are distinct from the public API's derived items. */
    public static function nativeBlocks(array $row, bool $candidate): ?array
    {
        if (! isset($row['native_blocks'])) {
            return null;
        }
        $prefix = self::environment() === 'staging' ? 'staging_' : '';

        return $row['native_blocks'][$prefix.($candidate ? 'snapshot' : 'before')];
    }

    private function bytes(string|false $root, string $name): string
    {
        $file = $root.'/'.self::PACKAGE.'/'.$name;
        if ($root === false || ! is_file($file) || is_link($file) || realpath($file) !== $file || stat($file)['nlink'] !== 1) {
            throw new DomainException('public_content_53_path_invalid');
        }

        return file_get_contents($file);
    }
}
