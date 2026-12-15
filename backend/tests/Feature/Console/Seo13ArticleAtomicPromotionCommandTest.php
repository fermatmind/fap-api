<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Models\AdminUser;
use App\Models\Article;
use App\Models\ArticleCategory;
use App\Models\ArticleEditorialPackageImport;
use App\Models\ArticleSeoMeta;
use App\Models\ArticleTag;
use App\Models\ArticleTranslationRevision;
use App\Models\AuditLog;
use App\Services\Cms\ArticleBodyHeadingGuard;
use App\Services\Cms\ArticlePublishService;
use App\Services\Cms\ArticleReviewedCounterpartService;
use App\Services\Cms\CmsEditorialReviewAttestationService;
use App\Support\PublicProjectionCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

final class Seo13ArticleAtomicPromotionCommandTest extends TestCase
{
    use RefreshDatabase;

    private const BATCH = 'seo13-20260726';

    /**
     * @var list<array{
     *   article_id:int,
     *   working_revision_id:int,
     *   published_revision_id:int,
     *   slug:string,
     *   translation_group_id:string
     * }>
     */
    private const TARGETS = [
        ['article_id' => 1, 'working_revision_id' => 446, 'published_revision_id' => 341, 'slug' => 'big-five-growth-guide', 'translation_group_id' => 'big5-v2-f29331ce54d2f28a7051702932c39aaf69d2bf61'],
        ['article_id' => 2, 'working_revision_id' => 445, 'published_revision_id' => 347, 'slug' => 'big-five-narrative-portrait', 'translation_group_id' => 'big5-v2-8381cc150e7180b365a397ce3e3a25e2626b8970'],
        ['article_id' => 5, 'working_revision_id' => 444, 'published_revision_id' => 5, 'slug' => 'iq-test-growth-guide', 'translation_group_id' => 'article-5'],
        ['article_id' => 6, 'working_revision_id' => 443, 'published_revision_id' => 6, 'slug' => 'iq-test-narrative-portrait', 'translation_group_id' => 'article-6'],
        ['article_id' => 7, 'working_revision_id' => 442, 'published_revision_id' => 7, 'slug' => 'iq-test-tool-guide', 'translation_group_id' => 'article-7'],
        ['article_id' => 9, 'working_revision_id' => 441, 'published_revision_id' => 9, 'slug' => 'mbti-growth-guide', 'translation_group_id' => 'article-9'],
        ['article_id' => 10, 'working_revision_id' => 440, 'published_revision_id' => 10, 'slug' => 'mbti-narrative-portrait', 'translation_group_id' => 'article-10'],
        ['article_id' => 11, 'working_revision_id' => 436, 'published_revision_id' => 30, 'slug' => 'are-infj-men-rare-or-socially-silenced', 'translation_group_id' => 'article-11'],
        ['article_id' => 12, 'working_revision_id' => 437, 'published_revision_id' => 31, 'slug' => 'best-valentines-date-by-personality-and-relationship-science', 'translation_group_id' => 'article-12'],
        ['article_id' => 13, 'working_revision_id' => 439, 'published_revision_id' => 32, 'slug' => 'childhood-dream-job-still-shapes-career-choice', 'translation_group_id' => 'article-13'],
        ['article_id' => 14, 'working_revision_id' => 438, 'published_revision_id' => 33, 'slug' => 'how-16-personality-types-talk-to-an-ai-coach', 'translation_group_id' => 'article-14'],
        ['article_id' => 15, 'working_revision_id' => 434, 'published_revision_id' => 34, 'slug' => 'how-personality-shapes-attitude-toward-ai', 'translation_group_id' => 'article-15'],
        ['article_id' => 16, 'working_revision_id' => 435, 'published_revision_id' => 35, 'slug' => 'which-love-script-fits-you-best', 'translation_group_id' => 'article-16'],
    ];

    public function test_batch_dry_run_locks_exact_thirteen_without_writes(): void
    {
        $this->createCohort();
        $before = $this->revisionState();

        $exitCode = Artisan::call('articles:promote-existing-working-revision', $this->dryRunOptions());
        $payload = $this->jsonOutput();

        $this->assertSame(0, $exitCode);
        $this->assertTrue($payload['ok']);
        $this->assertTrue($payload['dry_run']);
        $this->assertFalse($payload['production_write_execution']);
        $this->assertSame(13, $payload['target_count']);
        $this->assertCount(13, $payload['rows']);
        $this->assertSame(
            'd8ec2e4ba7bbc3c920cadcddfb7dabf5c632a006bb168c7ce51fee8b888f1fa9',
            $payload['preview_evidence_sha256'],
        );
        $this->assertSame(
            'ffbfd7f0396a7adce52e050642bb05050e25693e092b078cd67d75efe2d7ca95',
            $payload['preview_revision_set_sha256'],
        );
        $this->assertSame(
            '107d577dbbb14a7a4ae55bed4f414e2ebfed6bc9b12b7f55284a7f02e4f944db',
            $payload['rows'][0]['working_revision_body_hash'],
        );
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $payload['preflight_state_sha256']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $payload['revision_set_sha256']);
        $this->assertSame($before, $this->revisionState());
        $this->assertSame(0, AuditLog::query()->withoutGlobalScopes()
            ->where('action', 'codex_controlled_seo13_atomic_working_revision_promotion')
            ->count());
    }

    public function test_batch_execute_promotes_all_thirteen_atomically_and_preserves_holds(): void
    {
        $this->createCohort();
        Cache::put(PublicProjectionCache::physicalKey('seo:sitemap-source:v2:fresh'), 'held-source', 600);
        Cache::put('seo:sitemap:xml:v6', 'held-xml', 600);
        Cache::put('seo:sitemap:etag:v6', 'held-etag', 600);

        Artisan::call('articles:promote-existing-working-revision', $this->dryRunOptions());
        $preflight = $this->jsonOutput();

        $exitCode = Artisan::call(
            'articles:promote-existing-working-revision',
            $this->executeOptions($preflight),
        );
        $payload = $this->jsonOutput();

        $this->assertSame(0, $exitCode);
        $this->assertTrue($payload['ok']);
        $this->assertTrue($payload['production_write_execution']);
        $this->assertSame(13, $payload['publish_count']);
        $this->assertSame(0, $payload['schema_write_count']);
        $this->assertSame(0, $payload['hreflang_write_count']);
        $this->assertSame(0, $payload['search_submission_count']);
        $this->assertSame(0, $payload['revalidation_count']);
        $this->assertSame(0, $payload['sitemap_eligibility_write_count']);
        $this->assertSame(0, $payload['llms_eligibility_write_count']);
        $this->assertSame(0, $payload['queue_dispatch_count']);

        foreach (self::TARGETS as $target) {
            $article = Article::query()->withoutGlobalScopes()->with('seoMeta')->findOrFail($target['article_id']);
            $this->assertSame($target['working_revision_id'], (int) $article->published_revision_id);
            $this->assertSame($target['working_revision_id'], (int) $article->working_revision_id);
            $this->assertTrue((bool) $article->is_public);
            $this->assertTrue((bool) $article->is_indexable);
            $this->assertTrue((bool) $article->sitemap_eligible);
            $this->assertTrue((bool) $article->llms_eligible);
            $this->assertSame('index,follow', (string) $article->seoMeta?->robots);
            $this->assertSame(['existing' => 'held'], $article->seoMeta?->schema_json);
            $this->assertSame(
                ArticleTranslationRevision::STATUS_PUBLISHED,
                ArticleTranslationRevision::query()->withoutGlobalScopes()
                    ->findOrFail($target['working_revision_id'])
                    ->revision_status,
            );
            $this->assertSame(
                ArticleTranslationRevision::STATUS_STALE,
                ArticleTranslationRevision::query()->withoutGlobalScopes()
                    ->findOrFail($target['published_revision_id'])
                    ->revision_status,
            );
        }

        $this->assertSame('held-source', Cache::get(PublicProjectionCache::physicalKey('seo:sitemap-source:v2:fresh')));
        $this->assertSame('held-xml', Cache::get('seo:sitemap:xml:v6'));
        $this->assertSame('held-etag', Cache::get('seo:sitemap:etag:v6'));
        $this->assertSame(1, AuditLog::query()->withoutGlobalScopes()
            ->where('action', 'codex_controlled_seo13_atomic_working_revision_promotion')
            ->count());
        $this->assertSame(0, AuditLog::query()->withoutGlobalScopes()
            ->where('action', 'content_release_publish')
            ->count());
    }

    #[DataProvider('reviewedPairBatchCases')]
    public function test_cli_batch_uses_default_pair_protection_for_every_target(bool $reviewed): void
    {
        $this->createCohort();
        config(['app.frontend_url' => 'https://fermatmind.com']);
        $zh = Article::withoutGlobalScopes()->with(['workingRevision', 'publishedRevision', 'seoMeta'])->findOrFail(16);
        $working = $zh->workingRevision;
        $fields = $working->only(['title', 'excerpt', 'seo_title', 'seo_description']);
        $zh->publishedRevision->updateQuietly($fields);
        $zh->updateQuietly($working->only(['title', 'excerpt']));
        $zh->seoMeta->updateQuietly($working->only(['seo_title', 'seo_description']));
        $en = $this->publishedPairEdition($zh, 'en');
        $tw = $this->publishedPairEdition($zh, 'zh-TW');
        $resolver = app(ArticleReviewedCounterpartService::class);
        $binding = $resolver->createBinding([$zh->fresh(), $en]);
        foreach ([$zh, $en] as $endpoint) {
            $schema = $endpoint->seoMeta->schema_json;
            $schema['editorial_package_v1']['hreflang_gate_v1'] = ['enabled' => true,
                'policy' => 'reciprocal_counterparts_verified', 'counterpart_binding_v1' => $binding];
            $endpoint->seoMeta->updateQuietly(['schema_json' => $schema]);
        }
        $this->assertCount(3, $resolver->resolveForSearch($zh->fresh()));
        // MySQL normalizes JSON object key order. Compare the persisted snapshots strictly.
        $storedBinding = $resolver->binding($en->fresh());
        $this->assertNotNull($storedBinding);
        $this->assertSame($storedBinding, $resolver->binding($zh->fresh()));
        if ($reviewed) {
            $actor = AdminUser::create(['name' => 'Batch Reviewer', 'email' => 'batch-reviewer@example.test', 'password' => 'fixture', 'is_active' => true]);
            config(['review_governance.mode' => 'solo_owner', 'review_governance.solo_owner_admin_user_id' => $actor->id]);
            $working->updateQuietly(['reviewed_by' => $actor->id]);
            $attestation = app(CmsEditorialReviewAttestationService::class)->bindOrCreateApproved(null,
                'cms_editorial_review', 'article:'.$zh->id.':workflow:batch',
                [['surface_id' => 'article_translation_revision', 'record' => $working]], $actor->id);
            AuditLog::query()->create(['org_id' => 0, 'actor_admin_id' => $actor->id, 'action' => 'editorial_review_approved',
                'target_type' => 'article', 'target_id' => (string) $zh->id, 'reason' => 'cms_editorial_review',
                'meta_json' => ['locale' => 'zh-CN', 'review_attestation_id' => $attestation->id], 'result' => 'success', 'created_at' => now()]);
        }

        $before = $this->revisionState();
        $dryRun = Artisan::call('articles:promote-existing-working-revision', $this->dryRunOptions());
        $preflight = $this->jsonOutput();
        $this->assertSame(0, $dryRun, json_encode($preflight, JSON_THROW_ON_ERROR));
        $result = Artisan::call('articles:promote-existing-working-revision', $this->executeOptions($preflight));
        $output = Artisan::output();
        $this->assertSame($reviewed ? 0 : 1, $result, $output);
        if (! $reviewed) {
            $this->assertStringContainsString('published_provenance_review_record_missing', $output);
            $this->assertSame($before, $this->revisionState());
            $this->assertSame($storedBinding, $resolver->binding($en->fresh()));
            $this->assertSame($storedBinding, $resolver->binding($zh->fresh()));
        } else {
            $this->assertSame($working->id, $zh->fresh()->published_revision_id);
            $this->assertNotSame($storedBinding, $resolver->binding($en->fresh()));
        }
        $this->assertSame([$zh->id, $en->id, $tw->id], array_column($resolver->resolveForSearch($zh->fresh()), 'id'));
    }

    public static function reviewedPairBatchCases(): array
    {
        return ['exact review' => [true], 'missing review rolls back earlier targets' => [false]];
    }

    private function publishedPairEdition(Article $zh, string $locale): Article
    {
        $article = $zh->replicate();
        $article->forceFill(['slug' => 'seo13-pair-'.strtolower($locale), 'locale' => $locale,
            'translation_group_id' => $locale === 'en' ? 'seo13-independent-en' : $zh->translation_group_id,
            'source_article_id' => $locale === 'en' ? null : $zh->id, 'source_locale' => $locale === 'en' ? 'en' : 'zh-CN',
            'translation_status' => $locale === 'en' ? 'source' : 'published', 'published_revision_id' => null, 'working_revision_id' => null])->save();
        $revision = $zh->publishedRevision->replicate();
        $revision->forceFill(['article_id' => $article->id, 'locale' => $locale, 'source_locale' => $article->source_locale,
            'source_article_id' => $article->source_article_id ?? $article->id, 'translation_group_id' => $article->translation_group_id])->save();
        $article->updateQuietly(['published_revision_id' => $revision->id, 'working_revision_id' => $revision->id]);
        $seo = $zh->seoMeta->replicate();
        $seo->forceFill(['article_id' => $article->id, 'locale' => $locale, 'canonical_url' => 'https://fermatmind.com/'.$locale.'/articles/'.$article->slug,
            'schema_json' => ['editorial_package_v1' => ['hreflang_gate_v1' => ['enabled' => true, 'policy' => 'reciprocal_counterparts_verified']]]])->save();

        return $article->fresh(['publishedRevision', 'seoMeta']);
    }

    public function test_batch_execute_replaces_legacy_published_body_h1_with_clean_working_revision(): void
    {
        $this->createCohort();
        Article::query()
            ->withoutGlobalScopes()
            ->whereKey(5)
            ->update([
                'content_md' => "# 遗留线上标题\n\n这段旧正文会被已审核的工作修订替换。",
                'content_html' => '<h1>遗留线上标题</h1><p>这段旧正文会被已审核的工作修订替换。</p>',
            ]);

        Artisan::call('articles:promote-existing-working-revision', $this->dryRunOptions());
        $preflight = $this->jsonOutput();
        $this->assertTrue($preflight['ok']);

        $exitCode = Artisan::call(
            'articles:promote-existing-working-revision',
            $this->executeOptions($preflight),
        );
        $payload = $this->jsonOutput();

        $this->assertSame(0, $exitCode);
        $this->assertTrue($payload['ok']);
        $this->assertSame(13, $payload['publish_count']);

        $article = Article::query()->withoutGlobalScopes()->findOrFail(5);
        $this->assertFalse(app(ArticleBodyHeadingGuard::class)->containsMarkdownH1((string) $article->content_md));
        $this->assertNull($article->content_html);
        $this->assertSame(444, (int) $article->published_revision_id);
    }

    public function test_thirteenth_validation_failure_keeps_first_twelve_unpublished(): void
    {
        $this->createCohort(shortArticleId: 16);
        $before = $this->revisionState();

        $exitCode = Artisan::call('articles:promote-existing-working-revision', $this->dryRunOptions());
        $payload = $this->jsonOutput();

        $this->assertSame(1, $exitCode);
        $this->assertFalse($payload['ok']);
        $this->assertSame(0, $payload['publish_count']);
        $this->assertContains(
            'body_han_characters_below_minimum',
            array_column($payload['errors'], 'code'),
        );
        $this->assertSame($before, $this->revisionState());
        $this->assertSame(0, AuditLog::query()->withoutGlobalScopes()
            ->where('action', 'codex_controlled_seo13_atomic_working_revision_promotion')
            ->count());
    }

    public function test_atomic_service_rolls_back_first_twelve_when_thirteenth_guard_fails(): void
    {
        $this->createCohort();
        $before = $this->revisionState();
        $targets = array_map(
            static fn (array $target): array => [
                'article_id' => $target['article_id'],
                'working_revision_id' => $target['working_revision_id'],
                'current_published_revision_id' => $target['published_revision_id'],
            ],
            self::TARGETS,
        );

        try {
            app(ArticlePublishService::class)->promoteExistingWorkingRevisionsAtomically(
                $targets,
                validateLockedBatch: static fn (): array => ['locked' => true],
                transactionGuard: static function (Article $article): void {
                    if ((int) $article->id === 16) {
                        throw new RuntimeException('simulated_thirteenth_guard_failure');
                    }
                },
                validateReadback: static fn (array $state): array => $state,
            );
            $this->fail('The thirteenth transaction guard must fail the atomic batch.');
        } catch (RuntimeException $exception) {
            $this->assertSame('simulated_thirteenth_guard_failure', $exception->getMessage());
        }

        $this->assertSame($before, $this->revisionState());
        $this->assertSame(0, AuditLog::query()->withoutGlobalScopes()
            ->where('action', 'content_release_publish')
            ->count());
    }

    public function test_execute_rejects_body_hash_drift_without_partial_writes(): void
    {
        $this->createCohort();
        Artisan::call('articles:promote-existing-working-revision', $this->dryRunOptions());
        $preflight = $this->jsonOutput();
        $before = $this->revisionState();

        $target = self::TARGETS[0];
        ArticleTranslationRevision::query()
            ->withoutGlobalScopes()
            ->whereKey($target['working_revision_id'])
            ->update(['content_md' => $this->longBody(99)]);

        $exitCode = Artisan::call(
            'articles:promote-existing-working-revision',
            $this->executeOptions($preflight),
        );
        $payload = $this->jsonOutput();

        $this->assertSame(1, $exitCode);
        $this->assertFalse($payload['ok']);
        $this->assertSame(0, $payload['publish_count']);
        $this->assertContains('body_hash_mismatch', array_column($payload['errors'], 'code'));
        $after = $this->revisionState();
        foreach (self::TARGETS as $target) {
            $this->assertSame(
                $before[$target['article_id']]['published_revision_id'],
                $after[$target['article_id']]['published_revision_id'],
            );
            $this->assertSame(
                ArticleTranslationRevision::STATUS_APPROVED,
                $after[$target['article_id']]['working_revision_status'],
            );
        }
    }

    public function test_batch_rejects_committed_content_title_drift(): void
    {
        $this->createCohort();
        ArticleTranslationRevision::query()
            ->withoutGlobalScopes()
            ->whereKey(446)
            ->update(['title' => '已漂移的工作修订标题']);

        $exitCode = Artisan::call('articles:promote-existing-working-revision', $this->dryRunOptions());
        $payload = $this->jsonOutput();

        $this->assertSame(1, $exitCode);
        $this->assertFalse($payload['ok']);
        $this->assertContains(
            'content_set_working_revision_title_hash_mismatch',
            array_column($payload['errors'], 'code'),
        );
        $this->assertSame(0, $payload['publish_count']);
    }

    public function test_batch_rejects_locale_drift(): void
    {
        $this->createCohort();
        Article::query()->withoutGlobalScopes()->whereKey(16)->update(['locale' => 'en']);
        ArticleTranslationRevision::query()->withoutGlobalScopes()->whereKey(435)->update(['locale' => 'en']);

        $exitCode = Artisan::call('articles:promote-existing-working-revision', $this->dryRunOptions());
        $payload = $this->jsonOutput();

        $this->assertSame(1, $exitCode);
        $this->assertFalse($payload['ok']);
        $this->assertContains('locale_lock_mismatch', array_column($payload['errors'], 'code'));
        $this->assertSame(0, $payload['publish_count']);
    }

    public function test_batch_rejects_private_routes_even_when_import_hash_matches(): void
    {
        $this->createCohort();
        $target = self::TARGETS[12];
        $body = $this->longBody($target['article_id'])."\n\n[查看订单](/orders/123)";
        $hash = $this->bodyHash($body);
        ArticleTranslationRevision::query()
            ->withoutGlobalScopes()
            ->whereKey($target['working_revision_id'])
            ->update(['content_md' => $body]);
        $import = ArticleEditorialPackageImport::query()
            ->withoutGlobalScopes()
            ->where('article_id', $target['article_id'])
            ->latest('id')
            ->firstOrFail();
        $exactness = (array) $import->exactness_json;
        $exactness['body_hash'] = $hash;
        $import->forceFill([
            'body_hash' => $hash,
            'exactness_json' => $exactness,
        ])->save();

        $exitCode = Artisan::call('articles:promote-existing-working-revision', $this->dryRunOptions());
        $payload = $this->jsonOutput();

        $this->assertSame(1, $exitCode);
        $this->assertFalse($payload['ok']);
        $this->assertContains(
            'private_route_found_in_working_revision',
            array_column($payload['errors'], 'code'),
        );
        $this->assertSame(0, $payload['publish_count']);
    }

    public function test_batch_rejects_claim_warnings_instead_of_implicitly_acknowledging_them(): void
    {
        $this->createCohort();
        ArticleEditorialPackageImport::query()
            ->withoutGlobalScopes()
            ->where('article_id', 16)
            ->latest('id')
            ->firstOrFail()
            ->forceFill([
                'claim_result_json' => [
                    'status' => 'warning',
                    'matches' => [
                        ['boundary_context' => true],
                    ],
                ],
            ])
            ->save();

        $exitCode = Artisan::call('articles:promote-existing-working-revision', $this->dryRunOptions());
        $payload = $this->jsonOutput();

        $this->assertSame(1, $exitCode);
        $this->assertFalse($payload['ok']);
        $this->assertContains('claim_warning_ack_required', array_column($payload['errors'], 'code'));
        $this->assertSame(0, $payload['publish_count']);
    }

    public function test_non_batch_callers_cannot_suppress_release_audit_or_cache_invalidation(): void
    {
        $this->createCohort();
        $target = self::TARGETS[0];

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('promotion side effects may be held only by the locked SEO 13 atomic lane');

        app(ArticlePublishService::class)->promoteExistingWorkingRevision(
            $target['article_id'],
            $target['working_revision_id'],
            $target['published_revision_id'],
            source: 'untrusted_side_effect_suppression',
            dispatchFollowUp: false,
            recordReleaseAudit: false,
            invalidateDiscoverabilityCaches: false,
        );
    }

    /**
     * @return array<string,mixed>
     */
    private function dryRunOptions(): array
    {
        return [
            '--batch' => self::BATCH,
            '--expected-target-count' => 13,
            '--dry-run' => true,
            '--json' => true,
        ];
    }

    /**
     * @param  array<string,mixed>  $preflight
     * @return array<string,mixed>
     */
    private function executeOptions(array $preflight): array
    {
        return [
            '--batch' => self::BATCH,
            '--expected-target-count' => 13,
            '--expected-state-sha256' => $preflight['preflight_state_sha256'],
            '--expected-revision-set-sha256' => $preflight['revision_set_sha256'],
            '--confirm' => $preflight['expected_confirmation'],
            '--preview-approved' => true,
            '--schema-hold' => true,
            '--hreflang-hold' => true,
            '--search-hold' => true,
            '--no-revalidation' => true,
            '--no-sitemap' => true,
            '--no-llms' => true,
            '--execute' => true,
            '--json' => true,
        ];
    }

    private function createCohort(?int $shortArticleId = null): void
    {
        $category = ArticleCategory::query()->withoutGlobalScopes()->create([
            'org_id' => 0,
            'slug' => 'seo-13',
            'name' => 'SEO 13',
            'is_active' => true,
        ]);
        $tag = ArticleTag::query()->withoutGlobalScopes()->create([
            'org_id' => 0,
            'slug' => 'seo-13',
            'name' => 'SEO 13',
            'is_active' => true,
        ]);

        foreach (self::TARGETS as $index => $target) {
            $articleId = $target['article_id'];
            $group = $target['translation_group_id'];
            $lockedContent = $this->lockedContent($articleId);
            $body = $articleId === $shortArticleId ? '短正文。' : $lockedContent['body'];
            $publishedBody = "## 旧版本\n\n旧正文 {$articleId}。";
            $canonical = 'https://fermatmind.com/zh/articles/'.$target['slug'];

            $article = Article::unguarded(fn (): Article => Article::query()->withoutGlobalScopes()->create([
                'id' => $articleId,
                'org_id' => 0,
                'category_id' => (int) $category->id,
                'slug' => $target['slug'],
                'locale' => 'zh-CN',
                'translation_group_id' => $group,
                'source_locale' => 'zh-CN',
                'translation_status' => Article::TRANSLATION_STATUS_SOURCE,
                'title' => "旧标题 {$articleId}",
                'excerpt' => "旧摘要 {$articleId}",
                'content_md' => $publishedBody,
                'content_html' => '<p>old</p>',
                'cover_image_url' => 'https://cdn.fermatmind.com/media/seo13-cover.jpg',
                'cover_image_alt' => '费马测试文章封面',
                'status' => 'published',
                'lifecycle_state' => Article::LIFECYCLE_ACTIVE,
                'is_public' => true,
                'is_indexable' => true,
                'sitemap_eligible' => true,
                'llms_eligible' => true,
                'published_at' => now()->subDay(),
            ]));
            $article->tags()->attach((int) $tag->id, ['org_id' => 0]);

            $published = ArticleTranslationRevision::unguarded(
                fn (): ArticleTranslationRevision => ArticleTranslationRevision::query()->withoutGlobalScopes()->create([
                    'id' => $target['published_revision_id'],
                    'org_id' => 0,
                    'article_id' => $articleId,
                    'source_article_id' => $articleId,
                    'translation_group_id' => $group,
                    'locale' => 'zh-CN',
                    'source_locale' => 'zh-CN',
                    'revision_number' => 1,
                    'revision_status' => ArticleTranslationRevision::STATUS_PUBLISHED,
                    'title' => "旧标题 {$articleId}",
                    'excerpt' => "旧摘要 {$articleId}",
                    'content_md' => $publishedBody,
                    'seo_title' => "旧 SEO 标题 {$articleId}",
                    'seo_description' => "旧 SEO 描述 {$articleId}",
                    'published_at' => now()->subDay(),
                ])
            );
            $working = ArticleTranslationRevision::unguarded(
                fn (): ArticleTranslationRevision => ArticleTranslationRevision::query()->withoutGlobalScopes()->create([
                    'id' => $target['working_revision_id'],
                    'org_id' => 0,
                    'article_id' => $articleId,
                    'source_article_id' => $articleId,
                    'translation_group_id' => $group,
                    'locale' => 'zh-CN',
                    'source_locale' => 'zh-CN',
                    'revision_number' => 2,
                    'revision_status' => ArticleTranslationRevision::STATUS_APPROVED,
                    'title' => $lockedContent['title'],
                    'excerpt' => $lockedContent['excerpt'],
                    'content_md' => $body,
                    'seo_title' => $lockedContent['seo_title'],
                    'seo_description' => $lockedContent['seo_description'],
                    'reviewed_by' => 1,
                    'reviewed_at' => now()->subMinutes(10),
                    'approved_at' => now()->subMinutes(5),
                    'supersedes_revision_id' => (int) $published->id,
                ])
            );
            $article->forceFill([
                'working_revision_id' => (int) $working->id,
                'published_revision_id' => (int) $published->id,
            ])->save();

            ArticleSeoMeta::query()->withoutGlobalScopes()->create([
                'org_id' => 0,
                'article_id' => $articleId,
                'locale' => 'zh-CN',
                'seo_title' => "旧 SEO 标题 {$articleId}",
                'seo_description' => "旧 SEO 描述 {$articleId}",
                'canonical_url' => $canonical,
                'og_title' => "旧 OG 标题 {$articleId}",
                'og_description' => "旧 OG 描述 {$articleId}",
                'og_image_url' => 'https://cdn.fermatmind.com/media/seo13-cover.jpg',
                'robots' => 'index,follow',
                'schema_json' => ['existing' => 'held'],
                'is_indexable' => true,
            ]);
            ArticleEditorialPackageImport::query()->withoutGlobalScopes()->create([
                'org_id' => 0,
                'article_id' => $articleId,
                'slug' => $target['slug'],
                'locale' => 'zh-CN',
                'title' => $lockedContent['title'],
                'content_track' => 'seo_content_package_existing_article_update',
                'status' => ArticleEditorialPackageImport::STATUS_IMPORTED,
                'intended_status' => 'working_revision_human_review',
                'validation_summary_json' => [
                    'source' => 'articles:update-existing-seo-content-package',
                    'operation' => 'update_existing_article_working_revision',
                    'schema_hreflang_search_hold' => true,
                ],
                'claim_result_json' => ['status' => 'not_reviewed', 'matches' => []],
                'exactness_json' => [
                    'status' => 'passed',
                    'article_id' => $articleId,
                    'slug' => $target['slug'],
                    'canonical_url' => $canonical,
                    'body_hash' => $this->bodyHash($body),
                ],
                'references_json' => ['status' => 'complete'],
                'media_json' => ['status' => 'unchanged_hold'],
                'graph_json' => ['status' => 'unchanged_hold'],
                'answer_surface_json' => ['status' => 'visible_only'],
                'body_hash' => $this->bodyHash($body),
                'heading_sequence_json' => ['2:快速答案', '2:常见问题', '2:参考来源'],
                'references_count' => 3,
            ]);
        }
    }

    /**
     * @return array{title:string,excerpt:string,seo_title:string,seo_description:string,body:string}
     */
    private function lockedContent(int $articleId): array
    {
        $root = dirname(__DIR__, 3).'/docs/seo/import-packages/seo-13-article-refresh-2026-07-26';
        $cohort = json_decode(
            (string) file_get_contents($root.'/cohort.lock.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $package = collect($cohort['packages'])->firstWhere('article_id', $articleId);
        $this->assertIsArray($package);
        $cmsRelativePath = collect($package['files'])
            ->pluck('path')
            ->first(static fn (string $path): bool => str_contains($path, '/cms/CMS_FIELDS_UPDATE_'));
        $this->assertIsString($cmsRelativePath);
        $cms = json_decode(
            (string) file_get_contents($root.'/'.$cmsRelativePath),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $body = file_get_contents($root.'/'.$package['slug'].'/'.$cms['body_markdown_file']);
        $this->assertIsString($body);
        $normalizedBody = preg_replace("/\r\n?/", "\n", $body);
        if (preg_match('/\A---\n.*?\n---\n(.*)\z/s', $normalizedBody, $matches) === 1) {
            $body = (string) $matches[1];
        }

        return [
            'title' => (string) $cms['title'],
            'excerpt' => (string) $cms['excerpt'],
            'seo_title' => (string) $cms['meta_title'],
            'seo_description' => (string) $cms['meta_description'],
            'body' => $body,
        ];
    }

    private function longBody(int $articleId): string
    {
        return "## 快速答案\n\n"
            .str_repeat("第{$articleId}篇文章用可验证的问题、证据和行动步骤帮助读者理解自己，并保留必要边界。", 90)
            ."\n\n## 常见问题\n\n常见问题必须与可见正文一致。\n\n## 参考来源\n\n- 示例公开来源";
    }

    private function bodyHash(string $body): string
    {
        return hash('sha256', preg_replace("/\r\n?/", "\n", trim($body)));
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function revisionState(): array
    {
        $state = [];
        foreach (self::TARGETS as $target) {
            $article = Article::query()->withoutGlobalScopes()->findOrFail($target['article_id']);
            $state[$target['article_id']] = [
                'published_revision_id' => (int) $article->published_revision_id,
                'working_revision_id' => (int) $article->working_revision_id,
                'working_revision_status' => (string) ArticleTranslationRevision::query()
                    ->withoutGlobalScopes()
                    ->findOrFail($target['working_revision_id'])
                    ->revision_status,
                'previous_revision_status' => (string) ArticleTranslationRevision::query()
                    ->withoutGlobalScopes()
                    ->findOrFail($target['published_revision_id'])
                    ->revision_status,
            ];
        }

        return $state;
    }

    /**
     * @return array<string,mixed>
     */
    private function jsonOutput(): array
    {
        $payload = json_decode(Artisan::output(), true);
        $this->assertIsArray($payload, Artisan::output());

        return $payload;
    }
}
