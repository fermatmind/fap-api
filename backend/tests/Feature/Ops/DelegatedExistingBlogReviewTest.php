<?php

declare(strict_types=1);

namespace Tests\Feature\Ops;

use App\Models\AdminUser;
use App\Models\Article;
use App\Models\ArticleCategory;
use App\Models\ArticleEditorialPackageImport;
use App\Models\ArticleSeoMeta;
use App\Models\ArticleTag;
use App\Models\ArticleTranslationRevision as Revision;
use App\Models\AuditLog;
use App\Services\BigFive\AuthorityV2\VisibleProvenance\BigFiveVisibleProvenanceProjector;
use App\Services\Cms\ArticlePublishedProvenanceBinder;
use App\Services\Cms\ArticleSeoService;
use App\Services\Cms\ArticleTranslationWorkflowService;
use App\Services\Cms\CmsEditorialReviewAttestationService;
use App\Services\Cms\DelegatedBlogReview;
use App\Support\ArticleSourceTargetSnapshot;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class DelegatedExistingBlogReviewTest extends TestCase
{
    use RefreshDatabase;

    private int $owner;

    private int $delegate;

    private string $key;

    private array $frozen = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        $this->owner = $this->admin('source-owner');
        $this->delegate = $this->admin('body-review-delegate');
        $this->key = sodium_crypto_sign_keypair();
        config([
            'review_governance.mode' => 'solo_owner',
            'review_governance.solo_owner_admin_user_id' => $this->owner,
            'review_governance.delegated_blog.admin_user_id' => $this->delegate,
            'review_governance.delegated_blog.public_key' => base64_encode(sodium_crypto_sign_publickey($this->key)),
        ]);
        $fixture = getenv('HOLLAND60_LOCAL_REPLAY');
        if ($fixture !== false) {
            $this->frozen = json_decode(file_get_contents($fixture), true, flags: JSON_THROW_ON_ERROR);
        }
    }

    public function test_three_groups_reuse_exact_source_review_and_publish_only_signed_updates(): void
    {
        $groups = [
            ['college-major-choice-holland-mbti-career-test', [52, 1785, 2533], [189, 1787, 2531], [386, 1789, 2532]],
            ['after-holland-test-compare-job-postings', [406, 1764, 2536], [412, 1765, 2534], [419, 1766, 2535]],
            ['ric-holland-code-career-exploration', [275, 1873, 2539], [278, 1875, 2546], [301, 1876, 2547]],
        ];
        foreach ($groups as [$slug, $zh, $en, $tw]) {
            $source = $this->article($slug, 'zh-CN', $zh);
            $targets = [$this->article($slug, 'en', $en, $source), $this->article($slug, 'zh-TW', $tw, $source)];
            if ($source->id === 275) {
                // Replay the native owner signature that preceded the real 2539 publication.
                app(ArticleTranslationWorkflowService::class)->approveEditorialWorkingRevision($source, $this->owner);
            } else {
                $body = $source->workingRevision->content_md;
                $this->failReview([$this->row($source, 0)], 'delegated_blog_review_signature_or_grant_invalid', badSignature: true);
                $this->failReview([array_replace($this->row($source, 0), ['published_revision_id' => $zh[1] + 100])], 'delegated_existing_blog_review_revision_drift');
                $this->failReview([array_replace($this->row($source, 0), ['body_sha256' => str_repeat('b', 64), 'frozen_sha256' => str_repeat('b', 64)])], 'delegated_blog_review_ineligible');
                $this->failReview([array_replace($this->row($source, 0), ['independent_review' => ['verdict' => 'GO']])], 'delegated_existing_blog_review_independent_evidence_mismatch');
                [$packet, $signature] = $this->signed([$this->row($source, 0)]);
                foreach ([null => 'delegated_existing_blog_review_operator_evidence_required', '{}' => 'delegated_existing_blog_review_independent_evidence_mismatch'] as $artifact => $message) {
                    try {
                        app(DelegatedBlogReview::class)->run($packet, $signature, true, $artifact === '' ? null : $artifact);
                        $this->fail('Signer-provided evidence was accepted without matching operator evidence.');
                    } catch (DomainException $exception) {
                        $this->assertSame($message, $exception->getMessage());
                    }
                }
                $this->assertSame($zh[1], $source->fresh()->published_revision_id);
                $this->assertSame($body, $source->workingRevision->content_md);
                $this->approve([$this->row($source, 0)]);
            }

            $this->failReview([$this->row($targets[0], $zh[2])], 'delegated_existing_blog_review_source_binding_missing');
            $this->assertSame($en[1], $targets[0]->fresh()->published_revision_id);
            $this->promote($source->fresh());
            $source->refresh();
            $this->assertSame($zh[2], $source->published_revision_id);

            $workflow = app(ArticleTranslationWorkflowService::class);
            $attestations = app(CmsEditorialReviewAttestationService::class);
            $this->assertTrue($attestations->hasReviewedPublishedSourceRevision($source, $source->publishedRevision));
            foreach ($targets as $target) {
                $this->assertContains('working revision is stale', $workflow->preflight($target)['blockers']);
                $this->bindSource($target, $source);
                $this->assertSame([], $workflow->preflight($target->fresh())['blockers']);
            }
            $signedSource = $source->publishedRevision;
            $actor = $signedSource->reviewed_by;
            $signedSource->updateQuietly(['reviewed_by' => null]);
            $this->assertContains('source article editorial approval missing', $workflow->preflight($targets[0]->fresh())['blockers']);
            $signedSource->updateQuietly(['reviewed_by' => $actor]);

            $bound = $targets[0]->fresh()->workingRevision;
            $original = $bound->authority_metadata_json;
            $bound->updateQuietly(['authority_metadata_json' => [
                'published_translation_source_v1' => ['revision_id' => $zh[2], 'hash' => str_repeat('0', 64)],
            ]]);
            $this->assertContains('bound published source revision or hash changed', $workflow->preflight($targets[0]->fresh())['blockers']);
            $bound->updateQuietly(['authority_metadata_json' => $original]);
            $this->failReview([$this->row($targets[0]->fresh(), $zh[1])], 'delegated_blog_review_source_drift');
            $this->failReview([array_replace($this->row($targets[0]->fresh(), $zh[2]), ['revision_id' => $en[1]])], 'delegated_existing_blog_review_revision_drift');

            $targets[1]->updateQuietly(['is_indexable' => false]);
            $this->failReview(array_map(fn (Article $a) => $this->row($a->fresh(), $zh[2]), $targets), 'delegated_existing_blog_review_protected');
            $this->assertSame('human_review', $targets[0]->fresh()->workingRevision->revision_status);
            $targets[1]->updateQuietly(['is_indexable' => true]);
            $seoHold = $targets[1]->fresh()->seoMeta;
            $seoHold->updateQuietly(['robots' => 'noindex, follow']);
            $this->failReview([$this->row($targets[1]->fresh(), $zh[2])], 'delegated_existing_blog_review_protected');
            $seoHold->updateQuietly(['robots' => 'index,follow']);

            $this->approve(array_map(fn (Article $a) => $this->row($a->fresh(), $zh[2]), $targets));
            try {
                $workflow->publishTranslation($targets[0]->fresh());
                $this->fail('Generic translation publishing accepted a delegated update.');
            } catch (\App\Services\Cms\ArticleTranslationWorkflowException $exception) {
                $this->assertSame('Translation publish preflight failed.', $exception->getMessage());
            }
            try {
                app(\App\Services\Cms\ArticlePublishService::class)->publishArticle($targets[0]->id);
                $this->fail('Generic article publishing accepted a delegated update.');
            } catch (\RuntimeException $exception) {
                $this->assertSame('delegated_existing_review_requires_controlled_promotion', $exception->getMessage());
            }
            $seo = $targets[0]->fresh()->seoMeta;
            $oldOg = $seo->og_title;
            ArticleSeoMeta::withoutTimestamps(fn () => $seo->updateQuietly(['og_title' => 'Changed after the signed review']));
            $this->promote($targets[0]->fresh(), expectSuccess: false);
            $this->assertSame($en[1], $targets[0]->fresh()->published_revision_id);
            ArticleSeoMeta::withoutTimestamps(fn () => $seo->updateQuietly(['og_title' => $oldOg]));
            $targets[1]->updateQuietly(['is_indexable' => false]);
            $this->promote($targets[1]->fresh(), expectSuccess: false);
            $this->assertSame($tw[1], $targets[1]->fresh()->published_revision_id);
            $targets[1]->updateQuietly(['is_indexable' => true]);
            $source->updateQuietly(['working_revision_id' => $zh[1]]);
            $this->promote($targets[0]->fresh(), expectSuccess: false);
            $this->assertSame($en[1], $targets[0]->fresh()->published_revision_id);
            $source->updateQuietly(['working_revision_id' => $zh[2]]);
            foreach ($targets as $target) {
                $before = $target->fresh()->workingRevision;
                $this->promote($target->fresh());
                $this->assertSame($before->id, $target->fresh()->published_revision_id);
                $this->assertSame($before->content_md, $target->fresh()->publishedRevision->content_md);
            }
        }
    }

    #[DataProvider('citationVisibility')]
    public function test_rebound_translation_projects_current_delegated_review_and_verified_inherited_sources(bool $hidden): void
    {
        $slug = 'big-five-vs-riasec-fixture';
        $quote = 'Career source [Read the full work](https://example.test/career)';
        $candidateQuote = $hidden ? '<!-- '.$quote.' -->' : $quote;
        $this->frozen[72] = ['old' => $quote, 'new' => str_repeat('One activity worth testing in a career.', 80)."\n\n".$candidateQuote];
        $source = $this->article($slug, 'zh-CN', [70, 701, 702]);
        app(ArticleTranslationWorkflowService::class)->approveEditorialWorkingRevision($source, $this->owner);
        $this->promote($source->fresh());
        $source->refresh();
        $article = $this->article($slug, 'en', [72, 721, 722], $source);
        $article->updateQuietly(['author_name' => 'FermatMind Editorial']);
        $article->seoMeta->updateQuietly(['schema_json' => ['editorial_package_v1' => [
            'article_schema_enabled' => true, 'breadcrumb_schema_enabled' => true,
        ]]]);
        $previous = $article->publishedRevision;
        $url = 'https://example.test/career';
        $key = hash('sha256', $url);
        $reviewedAt = now()->subDays(2);
        $previous->updateQuietly(['created_by' => $this->owner, 'published_at' => now()->subDay(),
            'reviewed_by' => $this->owner, 'reviewed_at' => $reviewedAt,
            'authority_metadata_json' => [
                'visible_provenance' => [
                    'author' => ['identity' => 'admin_user:'.$this->owner, 'label' => 'FermatMind Editorial',
                        'role' => 'editorial_author', 'authority_ref' => 'revision-author:721'],
                    'reviewer' => ['identity' => 'admin_user:'.$this->owner, 'label' => 'FermatMind Editorial',
                        'role' => 'editorial_reviewer', 'authority_ref' => 'review-ledger:fixture',
                        'review_state' => 'published', 'reviewed_at' => $reviewedAt->toIso8601String()],
                    'sources' => [['source_id' => $key, 'label' => 'Career source', 'category' => 'academic_evidence',
                        'authority_ref' => 'source-ledger:academic:article-revision:721:'.$key]],
                ],
                'published_provenance_binding_v1' => [
                    'revision_id' => 721, 'body_sha256' => hash('sha256', $quote),
                    'citations' => [$key => ['url' => $url, 'label' => 'Career source', 'category' => 'academic_evidence',
                        'body_quote' => $quote, 'quote_sha256' => hash('sha256', $quote)]],
                ],
            ],
        ]);
        $this->bindSource($article, $source);
        $this->approve([$this->row($article->fresh(), 702)]);
        $this->promote($article->fresh(), expectSuccess: ! $hidden);
        if ($hidden) {
            $this->assertSame(721, $article->fresh()->published_revision_id);
            $this->assertSame('published', $previous->fresh()->revision_status);

            return;
        }

        $article->refresh();
        $revision = $article->publishedRevision;
        $projector = app(BigFiveVisibleProvenanceProjector::class);
        $result = $projector->forArticle($article, $revision);
        $this->assertTrue($result['eligibility']['promotion_eligible']);
        $this->assertNull($revision->created_by);
        $this->assertArrayNotHasKey('visible_provenance', $revision->authority_metadata_json);
        $this->assertSame('admin_user:'.$this->owner, $result['visible_provenance']['author']['identity']);
        $this->assertSame('admin_user:'.$this->delegate, $result['visible_provenance']['reviewer']['identity']);
        $this->assertStringContainsString('article-revision:722:', $result['visible_provenance']['sources'][0]['authority_ref']);
        $graph = app(ArticleSeoService::class)->generateJsonLd($article, $revision);
        $this->assertSame(['Article', 'BreadcrumbList'], array_column($graph['@graph'], '@type'));

        config(['review_governance.delegated_blog.admin_user_id' => 999999, 'review_governance.solo_owner_admin_user_id' => 999998]);
        $this->assertTrue($projector->forArticle($article, $revision)['eligibility']['promotion_eligible']);

        $goodMetadata = $previous->fresh()->authority_metadata_json;
        $malformed = $goodMetadata;
        $malformed['visible_provenance']['sources'] = 'invalid legacy list';
        $previous->updateQuietly(['authority_metadata_json' => $malformed]);
        $this->assertFalse($projector->forArticle($article, $revision)['eligibility']['promotion_eligible']);
        $malformed = $goodMetadata;
        $malformed['visible_provenance']['sources'][0]['authority_ref'] = 'source-ledger:academic:article-revision:999:'.$key;
        $previous->updateQuietly(['authority_metadata_json' => $malformed]);
        $this->assertFalse($projector->forArticle($article, $revision)['eligibility']['promotion_eligible']);
        $previous->updateQuietly(['authority_metadata_json' => $goodMetadata]);

        $tampered = clone $revision;
        $tampered->content_md .= ' Post-approval content drift.';
        $this->assertFalse($projector->forArticle($article, $tampered)['eligibility']['promotion_eligible']);
        $tampered = clone $revision;
        $tampered->reviewed_by = $this->owner;
        $this->assertFalse($projector->forArticle($article, $tampered)['eligibility']['promotion_eligible']);

        $binder = app(ArticlePublishedProvenanceBinder::class);
        $boundRevision = clone $revision;
        $sourceGuard = $revision->authority_metadata_json;
        $sourceGuard['published_translation_source_v1']['revision_id'] = ['invalid legacy value'];
        $boundRevision->authority_metadata_json = $sourceGuard;
        $this->assertNull($binder->delegatedReboundProvenance($article, $boundRevision));

        $boundRevision = clone $revision;
        $boundRevision->translated_from_version_hash = str_repeat('0', 64);
        $this->assertNull($binder->delegatedReboundProvenance($article, $boundRevision));

        $audit = AuditLog::query()->where('reason', 'delegated_blog_review')->where('target_id', '72')->firstOrFail();
        $audit->update(['result' => 'failed']);
        $this->assertFalse($projector->forArticle($article, $revision)['eligibility']['promotion_eligible']);
    }

    public static function citationVisibility(): array
    {
        return ['visible anchor with adjacent source label' => [false], 'signed but hidden citation' => [true]];
    }

    private function admin(string $name): int
    {
        return AdminUser::query()->create([
            'name' => $name, 'email' => $name.'@example.test', 'password' => 'test-password', 'is_active' => 1,
        ])->id;
    }

    private function article(string $slug, string $locale, array $ids, ?Article $source = null): Article
    {
        [$id, $published, $working] = $ids;
        $route = '/'.($locale === 'zh-CN' ? 'zh' : $locale).'/articles/'.$slug;
        $frozen = $this->frozen[$id] ?? [];
        $old = $frozen['old'] ?? 'Existing public text.';
        $new = $frozen['new'] ?? ("## 决策步骤\n\n".str_repeat('这是一段用于本地验证的学习活动记录。', 135)."\n\n[兴趣工作表](/zh/career/interest-worksheet#my-worksheet)");
        $category = ArticleCategory::withoutGlobalScopes()->firstOrCreate(
            ['org_id' => 0, 'slug' => 'career'], ['name' => 'Career', 'is_active' => true],
        );
        $tag = ArticleTag::withoutGlobalScopes()->firstOrCreate(['org_id' => 0, 'slug' => 'career'], ['name' => 'Career', 'is_active' => true]);
        $article = Article::unguarded(fn () => Article::withoutGlobalScopes()->create([
            'id' => $id, 'org_id' => 0, 'category_id' => $category->id, 'locale' => $locale,
            'slug' => $slug, 'translation_group_id' => $frozen['group'] ?? $slug,
            'source_locale' => 'zh-CN', 'source_article_id' => $source?->id, 'translated_from_article_id' => $source?->id,
            'translation_status' => $source ? 'published' : 'source', 'status' => 'published', 'is_public' => true,
            'is_indexable' => true, 'sitemap_eligible' => true, 'published_at' => now()->subDay(),
            'title' => $frozen['title'] ?? 'Career interest guide', 'excerpt' => $frozen['excerpt'] ?? 'Career interest guide excerpt',
            'content_md' => $old, 'cover_image_url' => 'https://fermatmind.com/cover.webp',
            'cover_image_alt' => $frozen['cover_image_alt'] ?? 'Cover', 'related_test_slug' => $frozen['related_test_slug'] ?? null,
        ]));
        $article->tags()->attach($tag->id, ['org_id' => 0]);
        $fields = [
            'org_id' => 0, 'article_id' => $id, 'locale' => $locale, 'source_article_id' => $source?->id ?? $id,
            'source_locale' => 'zh-CN', 'translation_group_id' => $article->translation_group_id,
            'title' => $article->title, 'excerpt' => $article->excerpt, 'seo_title' => 'Career interest guide',
            'seo_description' => 'Read a career interest guide.',
        ];
        $projected = (clone $article)->forceFill(['content_md' => $new, 'content_html' => null]);
        $sourceHash = $source?->publishedRevision->source_version_hash;
        if (! $source && isset($frozen['source_working_sha256'])) {
            $this->assertSame($frozen['source_working_sha256'], $projected->computeSourceVersionHash());
        }
        Revision::unguarded(function () use ($published, $working, $fields, $article, $old, $new, $sourceHash, $projected): void {
            Revision::withoutGlobalScopes()->create($fields + [
                'id' => $published, 'revision_number' => 1, 'revision_status' => 'published', 'content_md' => $old,
                'source_version_hash' => $sourceHash ?? $article->source_version_hash, 'translated_from_version_hash' => $sourceHash,
            ]);
            Revision::withoutGlobalScopes()->create($fields + [
                'id' => $working, 'revision_number' => 2, 'revision_status' => 'human_review', 'content_md' => $new,
                'source_version_hash' => $sourceHash ?? $projected->computeSourceVersionHash(),
                'translated_from_version_hash' => $sourceHash ?? $projected->computeSourceVersionHash(),
                'supersedes_revision_id' => $published,
            ]);
        });
        $article->updateQuietly(['published_revision_id' => $published, 'working_revision_id' => $working]);
        ArticleSeoMeta::withoutGlobalScopes()->create([
            'org_id' => 0, 'article_id' => $id, 'locale' => $locale, 'is_indexable' => true,
            'canonical_url' => 'https://fermatmind.com'.$route, 'robots' => 'index,follow',
            'seo_title' => $fields['seo_title'], 'seo_description' => $fields['seo_description'],
            'og_title' => $fields['seo_title'], 'og_description' => $fields['seo_description'], 'og_image_url' => 'https://fermatmind.com/cover.webp',
        ]);
        $bodyHash = hash('sha256', preg_replace("/\r\n?/", "\n", trim($new)));
        ArticleEditorialPackageImport::withoutGlobalScopes()->create([
            'org_id' => 0, 'article_id' => $id, 'locale' => $locale, 'slug' => $slug, 'title' => $article->title,
            'content_track' => 'seo_content_package_existing_article_update', 'status' => 'imported',
            'intended_status' => 'working_revision_human_review', 'body_hash' => $bodyHash,
            'exactness_json' => ['status' => 'passed', 'body_hash' => $bodyHash, 'article_id' => $id, 'slug' => $slug,
                'canonical_url' => $route, 'translation_group_id' => $article->translation_group_id],
            'validation_summary_json' => ['operation' => 'update_existing_article_working_revision',
                'article_id' => $id, 'working_revision_id' => $working, 'published_revision_id' => $published, 'schema_hreflang_search_hold' => true],
            'claim_result_json' => ['status' => 'passed'], 'media_json' => ['status' => 'unchanged_hold'],
            'graph_json' => ['status' => 'unchanged_hold'], 'references_json' => ['status' => 'operator_review_required'],
            'answer_surface_json' => ['status' => 'visible_only'],
        ]);

        return $article->fresh();
    }

    private function bindSource(Article $target, Article $source): void
    {
        $hash = $source->source_version_hash;
        // The native guarded fork itself is covered by ArticleUpdateExistingSeoContentPackageCommandTest.
        $target->fresh()->workingRevision->updateQuietly([
            'source_version_hash' => $hash, 'translated_from_version_hash' => $hash,
            'authority_metadata_json' => ['published_translation_source_v1' => ['revision_id' => $source->published_revision_id, 'hash' => $hash]],
        ]);
    }

    private function row(Article $article, int $source): array
    {
        $digest = hash('sha256', $article->workingRevision->content_md);

        return [
            'article_id' => $article->id, 'revision_id' => $article->working_revision_id,
            'published_revision_id' => $article->published_revision_id, 'source_revision_id' => $source,
            'locale' => $article->locale, 'slug' => $article->slug, 'protection_verdict' => 'CLEARED',
            'frozen_sha256' => $digest, 'body_sha256' => $digest,
            'independent_evidence_sha256' => hash('sha256', 'local independent test evidence '.$digest),
            'independent_verdict' => 'GO', 'publication_state_sha256' => ArticleSourceTargetSnapshot::publicationHash($article),
            'review_state_sha256' => ArticleSourceTargetSnapshot::publicationHash($article, delegatedBodyReview: true),
            'independent_source_hash_fixture' => data_get($article->workingRevision->authority_metadata_json, 'published_translation_source_v1.hash'),
        ];
    }

    private function signed(array $rows): array
    {
        $targets = array_map(static fn (array $row): array => [
            ...array_intersect_key($row, array_flip(['article_id', 'revision_id', 'published_revision_id', 'body_sha256', 'source_revision_id'])),
            'source_version_hash' => $row['independent_source_hash_fixture'], 'verdict' => 'GO',
        ], $rows);
        $reviewer = 'local independent review fixture';
        $artifact = json_encode(['reviewer' => $reviewer, 'targets' => $targets], JSON_THROW_ON_ERROR);
        foreach ($rows as $index => &$row) {
            $row['independent_artifact_base64'] = base64_encode($artifact);
            $row['independent_review'] ??= [
                ...$targets[$index], 'reviewer' => $reviewer, 'artifact_sha256' => hash('sha256', $artifact),
            ];
            $row['independent_evidence_sha256'] = hash('sha256', app(\App\Services\ReviewGovernance\ReviewAttestationCanonicalizer::class)->encode($row['independent_review']));
            unset($row['independent_source_hash_fixture']);
        }
        unset($row);
        $packet = json_encode([
            'schema' => 'fermatmind.cms_delegated_existing_blog_review.v1', 'environment' => 'testing',
            'delegated_admin_id' => $this->delegate, 'granting_admin_id' => $this->owner, 'pages' => $rows,
        ], JSON_THROW_ON_ERROR);

        return [$packet, base64_encode(sodium_crypto_sign_detached($packet, sodium_crypto_sign_secretkey($this->key))), $artifact];
    }

    private function approve(array $rows): void
    {
        [$packet, $signature, $artifact] = $this->signed($rows);
        $packetPath = tempnam(sys_get_temp_dir(), 'existing-blog-packet-');
        $signaturePath = tempnam(sys_get_temp_dir(), 'existing-blog-signature-');
        $evidencePath = tempnam(sys_get_temp_dir(), 'existing-blog-evidence-');
        try {
            file_put_contents($evidencePath, $artifact);
            file_put_contents($packetPath, $packet);
            file_put_contents($signaturePath, $signature);
            $options = ['--packet' => $packetPath, '--signature' => $signaturePath, '--operator-evidence' => $evidencePath];

            $exitCode = Artisan::call('articles:approve-delegated-blog-batch', $options);
            $result = Artisan::output();
            $this->assertSame(0, $exitCode, $result);
            $this->assertFalse(json_decode($result, true, flags: JSON_THROW_ON_ERROR)['results'][0]['approved']);
            $this->assertSame('human_review', Revision::withoutGlobalScopes()->findOrFail($rows[0]['revision_id'])->revision_status);

            $exitCode = Artisan::call('articles:approve-delegated-blog-batch', $options + ['--apply' => true]);
            $result = Artisan::output();
            $this->assertSame(0, $exitCode, $result);
            $this->assertTrue(json_decode($result, true, flags: JSON_THROW_ON_ERROR)['results'][0]['approved']);
        } finally {
            unlink($packetPath);
            unlink($signaturePath);
            unlink($evidencePath);
        }
    }

    private function failReview(array $rows, string $message, bool $badSignature = false): void
    {
        [$packet, $signature, $artifact] = $this->signed($rows);
        try {
            app(DelegatedBlogReview::class)->run($badSignature ? $packet.' ' : $packet, $signature, true, $artifact);
            $this->fail('Unexpected delegated approval.');
        } catch (DomainException $exception) {
            $this->assertSame($message, $exception->getMessage());
        }
    }

    private function promote(Article $article, bool $expectSuccess = true): void
    {
        $id = $article->id;
        $revision = $article->working_revision_id;
        $options = [
            '--article-id' => $id, '--working-revision-id' => $revision,
            '--current-published-revision-id' => $article->published_revision_id,
            '--translation-group-id' => $article->translation_group_id, '--expected-slug' => $article->slug,
            '--expected-canonical' => $article->seoMeta->canonical_url,
            '--expected-article-state-sha256' => ArticleSourceTargetSnapshot::publicationHash($article),
            '--schema-hold' => true, '--hreflang-hold' => true, '--search-hold' => true,
            '--no-revalidation' => true, '--no-sitemap' => true, '--no-llms' => true, '--json' => true,
        ];
        if ($expectSuccess) {
            $this->assertSame(0, Artisan::call('articles:promote-existing-working-revision', $options + ['--dry-run' => true]), Artisan::output());
        }
        $code = Artisan::call('articles:promote-existing-working-revision', $options + [
            '--execute' => true, '--preview-approved' => true,
            '--confirm' => "I explicitly approve Codex to promote article id {$id} working revision {$revision} after preflight passes.",
        ]);
        $this->assertSame($expectSuccess ? 0 : 1, $code, Artisan::output());
    }
}
