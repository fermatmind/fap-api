<?php

declare(strict_types=1);

namespace Tests\Feature\Ops;

use App\Console\Commands\UpdateArticlePublicReaderMetadata as NativeUpdater;
use App\Filament\Ops\Resources\ArticleResource\Pages\EditArticle;
use App\Filament\Ops\Support\ArticleControlledPublicationWorkspace;
use App\Filament\Ops\Support\ArticleHreflangWorkspace;
use App\Filament\Ops\Support\ArticlePublishedFaqWorkspace;
use App\Filament\Ops\Support\ContentReleaseFollowUp;
use App\Models\AdminUser;
use App\Models\Article;
use App\Models\ArticleCategory;
use App\Models\ArticleEditorialPackageImport;
use App\Models\ArticleSeoMeta;
use App\Models\ArticleTag;
use App\Models\ArticleTranslationRevision;
use App\Models\AuditLog;
use App\Models\Permission;
use App\Models\Role;
use App\Services\Audit\AuditLogger;
use App\Services\Cms\ArticlePublishedProvenanceBinder;
use App\Services\Cms\ArticlePublishService;
use App\Services\Cms\ArticleReviewedCounterpartService;
use App\Services\Cms\ArticleSeoService;
use App\Services\Cms\ArticleTranslationWorkflowService;
use App\Services\Cms\CmsEditorialReviewAttestationService;
use App\Services\SEO\SitemapGenerator;
use App\Support\CanonicalTranslationPayloadHash as Hash;
use Filament\Facades\Filament;
use Filament\PanelRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class ArticleReviewedCounterpartTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.frontend_url' => 'https://fermatmind.com', 'app.url' => 'https://fermatmind.com']);
        $this->mock(SitemapGenerator::class)->shouldReceive('generateSitemapUrls')->andReturn([
            ['loc' => 'https://fermatmind.com/en/articles', 'lastmod' => '2026-10-05T00:00:00Z'],
        ]);
    }

    public function test_native_action_links_two_independent_sources_without_changing_their_history(): void
    {
        [$en, $zh] = $this->pair();
        $before = [NativeUpdater::state($en), NativeUpdater::state($zh)];
        $data = app(ArticleHreflangWorkspace::class)->prepare($en, $zh->id);
        $data['pair_reviewed'] = true;
        Filament::setCurrentPanel(app(PanelRegistry::class)->get('ops'));
        Livewire::test(EditArticle::class, ['record' => $en->id])
            ->callAction('linkReviewedCounterpart', $data)->assertHasNoActionErrors()->assertRedirect();
        foreach ([$en, $zh] as $i => $article) {
            $after = NativeUpdater::state($article->fresh());
            $this->assertSame($before[$i]['article'], $after['article']);
            $this->assertSame($before[$i]['history'], $after['history']);
            $this->assertSame(Arr::except($before[$i]['seo'], ['schema_json', 'updated_at']), Arr::except($after['seo'], ['schema_json', 'updated_at']));
            $this->assertTrue($article->fresh()->isSourceArticle());
            $this->assertSame(1, Article::withoutGlobalScopes()->where('translation_group_id', $article->translation_group_id)->count());
            $this->assertCount(2, app(ArticleReviewedCounterpartService::class)->resolve($article->fresh()));
            $this->getJson('/api/v0.5/articles/'.$article->slug.'?locale='.$article->locale)->assertOk()
                ->assertJsonPath('article.seo_meta.hreflang_gate_v1.enabled', true)
                ->assertJsonMissingPath('article.seo_meta.hreflang_gate_v1.counterpart_binding_v1');
            $seo = $this->getJson('/api/v0.5/articles/'.$article->slug.'/seo?locale='.$article->locale)->assertOk()->json('meta');
            $this->assertSame('https://fermatmind.com/en/articles/'.$en->slug, $seo['alternates']['en']);
            $this->assertSame('https://fermatmind.com/zh/articles/'.$zh->slug, $seo['alternates']['zh-CN']);
        }
        Http::assertSentCount(2);
        $this->assertSame(1, AuditLog::withoutGlobalScopes()->where('action', 'article_hreflang_pair_released')->count());
    }

    public function test_existing_pair_can_be_reviewed_again_without_reassigning_its_traditional_edition(): void
    {
        [$en, $zh] = $this->pair();
        $this->release($en, $zh);
        $group = $zh->translation_group_id;
        $tw = $this->traditionalEdition($zh);
        $oldTw = NativeUpdater::state($tw->fresh());

        $revision = $this->revision($zh, 2);
        $zh->updateQuietly(['working_revision_id' => $revision->id, 'published_revision_id' => $revision->id]);
        $this->assertSame([], app(ArticleReviewedCounterpartService::class)->resolveForSearch($en->fresh()));
        $this->release($en->fresh(), $zh->fresh());
        $this->assertCount(3, app(ArticleReviewedCounterpartService::class)->resolveForSearch($en->fresh()));
        $this->assertSame($oldTw, NativeUpdater::state($tw->fresh()));
        $this->assertNotSame($en->fresh()->translation_group_id, $zh->fresh()->translation_group_id);
        $this->assertSame($group, $tw->fresh()->translation_group_id);
    }

    #[DataProvider('driftCases')]
    public function test_any_public_pair_drift_disables_cross_links_in_both_readers(string $case): void
    {
        [$en, $zh] = $this->pair();
        $this->release($en, $zh);
        $schema = $zh->fresh()->seoMeta->schema_json;
        match ($case) {
            'revision' => $zh->updateQuietly(['published_revision_id' => $this->revision($zh, 2)->id]),
            'bytes' => $zh->publishedRevision->updateQuietly(['content_md' => 'Changed after review']),
            'private' => $zh->updateQuietly(['is_public' => false]),
            'index' => $zh->updateQuietly(['is_indexable' => false]),
            'seo_index' => $zh->seoMeta->updateQuietly(['is_indexable' => false]),
            'robots' => $zh->seoMeta->updateQuietly(['robots' => 'noindex,follow']),
            'canonical' => $zh->seoMeta->updateQuietly(['canonical_url' => '/zh/articles/somewhere-else']),
            'deleted' => $zh->forceFill(['deleted_at' => now()])->saveQuietly(),
            'archived' => $zh->updateQuietly(['lifecycle_state' => Article::LIFECYCLE_ARCHIVED]),
            'locale' => $zh->updateQuietly(['locale' => 'en']),
            'slug' => $zh->updateQuietly(['slug' => 'changed-slug']),
            'missing_gate' => $zh->seoMeta->updateQuietly(['schema_json' => []]),
            'disabled' => $this->gatePatch($zh, $schema, ['enabled' => false]),
            'one_sided' => $this->gatePatch($zh, $schema, ['counterpart_binding_v1' => ['endpoints' => []]]),
            'duplicate' => $this->gatePatch($zh, $schema, ['counterpart_binding_v1' => ['endpoints' => [
                $schema['editorial_package_v1']['hreflang_gate_v1']['counterpart_binding_v1']['endpoints'][0],
                $schema['editorial_package_v1']['hreflang_gate_v1']['counterpart_binding_v1']['endpoints'][0],
            ]]]),
        };
        foreach ([$en, $zh] as $article) {
            $this->assertSame([], app(ArticleReviewedCounterpartService::class)->resolve($article->fresh()) ?? []);
            $meta = app(ArticleSeoService::class)->buildSeoPayload($article->fresh());
            $this->assertFalse(isset($meta['alternates']['en'], $meta['alternates']['zh-CN']));
        }
        $this->getJson('/api/v0.5/articles/'.$en->slug.'?locale=en')->assertOk()
            ->assertJsonPath('article.seo_meta.hreflang_gate_v1.enabled', false);
    }

    public static function driftCases(): array
    {
        return array_map(fn ($case): array => [$case], ['revision', 'bytes', 'private', 'index', 'seo_index', 'robots', 'canonical', 'deleted', 'archived', 'locale', 'slug', 'missing_gate', 'disabled', 'one_sided', 'duplicate']);
    }

    public function test_public_faq_change_invalidates_reviewed_semantic_pair(): void
    {
        [$en, $zh] = $this->pair();
        foreach ([$en, $zh] as $member) {
            $schema = $member->seoMeta->schema_json;
            $schema['editorial_package_v1'] += ['answer_surface_policy' => 'editor_supplied',
                'answer_surface_visibility' => 'visible', 'answer_surface_v1' => ['faq_items' => [
                    ['key' => 'test', 'question' => 'Is it suitable?', 'answer' => 'It is suitable.'],
                ]]];
            $member->seoMeta->updateQuietly(['schema_json' => $schema]);
        }
        $this->release($en->fresh(), $zh->fresh());
        $revision = $zh->published_revision_id;
        $workspace = app(ArticlePublishedFaqWorkspace::class);
        $data = $workspace->prepare($zh->fresh());
        $data['faq_items'][0]['answer'] = 'It is unsuitable; use another approach.';
        $this->assertTrue($workspace->update($zh->fresh(), $data)['ok']);
        $this->assertSame($revision, $zh->fresh()->published_revision_id);
        $this->assertSame([], app(ArticleReviewedCounterpartService::class)->resolve($en->fresh()));
        $this->getJson('/api/v0.5/articles/'.$en->slug.'?locale=en')->assertOk()
            ->assertJsonPath('article.seo_meta.hreflang_gate_v1.enabled', false);
        foreach ([$en, $zh] as $member) {
            $seo = $this->getJson('/api/v0.5/articles/'.$member->slug.'/seo?locale='.$member->locale)->assertOk()->json('meta');
            $this->assertFalse(isset($seo['alternates']['en'], $seo['alternates']['zh-CN']));
        }
        Http::assertSent(fn ($request): bool => $request['source'] === 'article_published_faq_updated'
            && $request['content']['locale'] === 'en' && $request['content']['slug'] === $en->slug);
    }

    public function test_private_draft_changes_do_not_invalidate_the_published_correspondence(): void
    {
        [$en, $zh] = $this->pair();
        $this->release($en, $zh);
        $draft = $this->revision($zh, 2);
        $draft->updateQuietly(['revision_status' => 'human_review', 'content_md' => 'Private future body']);
        $zh->updateQuietly(['working_revision_id' => $draft->id]);
        $this->assertCount(2, app(ArticleReviewedCounterpartService::class)->resolve($en->fresh()));
        $this->getJson('/api/v0.5/articles/'.$en->slug.'?locale=en')->assertOk()
            ->assertJsonPath('article.seo_meta.hreflang_gate_v1.enabled', true);
    }

    public function test_post_publish_cache_closeout_uses_the_expired_raw_peer_binding(): void
    {
        [$en, $zh] = $this->pair();
        $this->release($en, $zh);
        $zh->updateQuietly(['published_revision_id' => $this->revision($zh, 2)->id]);
        $this->assertSame([], app(ArticleReviewedCounterpartService::class)->resolve($zh->fresh()));
        ContentReleaseFollowUp::dispatchArticlePathsStrict($zh->fresh(), 'new_public_revision');
        Http::assertSentCount(4);
        Http::assertSent(fn ($request): bool => $request['source'] === 'new_public_revision'
            && $request['content']['locale'] === 'en' && $request['content']['slug'] === $en->slug);
    }

    public function test_failed_cache_is_committed_once_and_does_not_republish(): void
    {
        [$en, $zh] = $this->pair();
        Http::swap((new Factory)->fake(['*' => Http::response(['ok' => false], 503)]));
        $data = app(ArticleHreflangWorkspace::class)->prepare($en, $zh->id);
        $data['pair_reviewed'] = true;
        $this->assertSame(['ok' => false, 'hreflang' => 'committed', 'cache_closeout' => 'failed'], app(ArticleHreflangWorkspace::class)->release($en, $data));
        $this->assertCount(2, app(ArticleReviewedCounterpartService::class)->resolve($en->fresh()));
        $this->assertSame(1, AuditLog::withoutGlobalScopes()->where('action', 'article_hreflang_pair_released')->count());
        $this->assertSame(2, ArticleTranslationRevision::withoutGlobalScopes()->count());
    }

    public function test_failed_audit_rolls_back_both_gate_writes(): void
    {
        [$en, $zh] = $this->pair();
        $data = app(ArticleHreflangWorkspace::class)->prepare($en, $zh->id);
        $data['pair_reviewed'] = true;
        $before = [NativeUpdater::state($en), NativeUpdater::state($zh)];
        $this->mock(AuditLogger::class)->shouldReceive('log')->andThrow(new RuntimeException('audit failed'));
        try {
            app(ArticleHreflangWorkspace::class)->release($en, $data);
            $this->fail('Audit failure must reject the write.');
        } catch (RuntimeException $exception) {
            $this->assertSame('audit failed', $exception->getMessage());
        }
        $this->assertSame($before, [NativeUpdater::state($en->fresh()), NativeUpdater::state($zh->fresh())]);
        Http::assertNothingSent();
    }

    #[DataProvider('writeRejections')]
    public function test_unauthorized_stale_or_conflicting_pair_is_zero_write(string $case): void
    {
        [$en, $zh] = $this->pair();
        $workspace = app(ArticleHreflangWorkspace::class);
        $data = $workspace->prepare($en, $zh->id);
        $data['pair_reviewed'] = true;
        match ($case) {
            'stale' => $zh->seoMeta->updateQuietly(['seo_title' => 'Concurrent metadata']),
            'draft' => $zh->updateQuietly(['working_revision_id' => null]),
            'noindex' => $zh->updateQuietly(['is_indexable' => false]),
            'mfa' => session()->forget('ops_admin_totp_verified_user_id'),
            'permission' => $this->login('content.write'),
            'review' => $data['pair_reviewed'] = false,
            'third' => $this->gatePatch($zh, $zh->seoMeta->schema_json, ['counterpart_binding_v1' => ['endpoints' => [['article_id' => 987], ['article_id' => $zh->id]]]]),
        };
        $before = [NativeUpdater::state($en->fresh()), NativeUpdater::state($zh->fresh())];
        try {
            $workspace->release($en, $data);
            $this->fail('Invalid release must be rejected.');
        } catch (ValidationException|HttpException) {
            $this->assertSame($before, [NativeUpdater::state($en->fresh()), NativeUpdater::state($zh->fresh())]);
        }
        Http::assertNothingSent();
    }

    public static function writeRejections(): array
    {
        return array_map(fn ($case): array => [$case], ['stale', 'draft', 'noindex', 'mfa', 'permission', 'review', 'third']);
    }

    public function test_default_promotion_keeps_the_reviewed_counterpart_and_canonical_urls(): void
    {
        [$en, $zh] = $this->pair();
        $this->release($en, $zh);
        $tw = $this->traditionalEdition($zh);
        $oldTw = NativeUpdater::state($tw->fresh());
        $resolver = app(ArticleReviewedCounterpartService::class);
        $before = array_map(fn (Article $member) => $resolver->readerLanguageSlugs($member->fresh()), [$en, $zh, $tw]);
        $old = (int) $en->published_revision_id;
        $draft = $this->revision($en, 2);
        $draft->updateQuietly(['revision_status' => 'approved', 'published_at' => null, 'content_md' => "## Body\n\nReviewed public content with an extra sentence."]);
        $en->updateQuietly(['working_revision_id' => $draft->id]);
        $actor = auth('admin')->id();
        $draft->updateQuietly(['reviewed_by' => $actor, 'reviewed_at' => now()->subSecond()]);
        $this->approveProvenanceTarget($en, $draft, $actor);

        app(ArticlePublishService::class)->promoteExistingWorkingRevision(
            $en->id, $draft->id, $old, dispatchFollowUp: false,
        );

        $this->assertSame($draft->id, $en->fresh()->published_revision_id);
        $this->assertSame($before, array_map(fn (Article $member) => $resolver->readerLanguageSlugs($member->fresh()), [$en, $zh, $tw]));
        $this->assertSame([$draft->id, $zh->published_revision_id], array_column($resolver->binding($en->fresh())['endpoints'], 'published_revision_id'));
        $this->assertSame($resolver->binding($en->fresh()), $resolver->binding($zh->fresh()));
        $this->assertCount(3, $resolver->resolveForSearch($en->fresh()));
        $this->assertSame($oldTw, NativeUpdater::state($tw->fresh()));
    }

    public function test_default_promotion_rolls_back_when_the_pair_cannot_be_read_after_rebinding(): void
    {
        [$en, $zh] = $this->pair();
        $this->release($en, $zh);
        $old = (int) $en->published_revision_id;
        $resolver = app(ArticleReviewedCounterpartService::class);
        $before = $resolver->binding($en->fresh());
        $draft = $this->revision($en, 2);
        $draft->updateQuietly(['revision_status' => 'approved', 'published_at' => null, 'content_md' => "## Body\n\nReviewed revision."]);
        $en->updateQuietly(['working_revision_id' => $draft->id]);
        $actor = auth('admin')->id();
        $draft->updateQuietly(['reviewed_by' => $actor, 'reviewed_at' => now()->subSecond()]);
        $this->approveProvenanceTarget($en, $draft, $actor);
        ArticleSeoMeta::saving(static function (ArticleSeoMeta $meta) use ($zh): void {
            if ($meta->article_id === $zh->id) {
                $meta->robots = 'noindex,follow';
            }
        });

        try {
            app(ArticlePublishService::class)->promoteExistingWorkingRevision(
                $en->id, $draft->id, $old, dispatchFollowUp: false,
            );
            $this->fail('An incomplete post-publication pair must reject the entire promotion.');
        } catch (RuntimeException $error) {
            $this->assertSame('reviewed_counterpart_not_current', $error->getMessage());
        }

        $this->assertSame($old, $en->fresh()->published_revision_id);
        $this->assertSame('approved', $draft->fresh()->revision_status);
        $this->assertSame($before, $resolver->binding($en->fresh()));
        $this->assertSame($before, $resolver->binding($zh->fresh()));
        $this->assertCount(2, $resolver->resolve($en->fresh()));
    }

    public function test_imported_revision_is_replaced_with_schema_provenance_and_all_language_bindings_together(): void
    {
        [$en, $zh, $tw, $ancestor, $import, $working, $citations] = $this->provenancePromotionFixture();
        $seo = app(ArticleSeoService::class);
        $alternates = $this->alternates([$en, $zh, $tw]);
        $this->assertEqualsCanonicalizing(['en', 'zh-CN', 'zh-TW', 'zh'], array_keys($alternates[0]));
        $this->assertSame([], $seo->generateJsonLd($en->fresh(['publishedRevision', 'seoMeta'])));
        $twBefore = NativeUpdater::state($tw->fresh());

        $this->recordExistingUpdateImport($en, $working);
        // Exercise the same authenticated Ops action used for the live promotion.
        $workspace = app(ArticleControlledPublicationWorkspace::class);
        $preflight = $workspace->prepare($en->fresh());
        $this->assertTrue($workspace->publish($en->fresh(), array_replace($preflight, [
            'preview_approved' => true, 'preserve_reviewed_counterpart' => false,
        ]))['ok']);

        $published = $en->fresh(['publishedRevision', 'seoMeta', 'category', 'tags']);
        $this->assertSame($working->id, $published->published_revision_id);
        $this->assertSame($working->content_md, $published->content_md);
        $this->assertSame($import->content_md, $published->content_md);
        $this->assertSame('stale', $import->fresh()->revision_status);
        $this->assertNull($import->fresh()->authority_metadata_json);
        $this->assertSame($alternates, $this->alternates([$en, $zh, $tw]));
        $this->assertSame($twBefore, NativeUpdater::state($tw->fresh()));
        $this->assertSame($ancestor->authority_metadata_json, $ancestor->fresh()->authority_metadata_json);
        $jsonld = $seo->generateJsonLd($published);
        $this->assertArrayHasKey('@graph', $jsonld);
        $graph = $jsonld['@graph'];
        $this->assertSame(['Article', 'BreadcrumbList'], array_column($graph, '@type'));
        $this->assertSame(array_column($citations, 'label'), $graph[0]['citation']);
        $binding = $published->publishedRevision->authority_metadata_json['published_provenance_binding_v1'];
        $this->assertSame($working->id, $binding['revision_id']);
        $this->assertNotSame($ancestor->authority_metadata_json['published_provenance_binding_v1']['review_attestation_id'], $binding['review_attestation_id']);
    }

    public function test_native_provenance_repair_rebinds_the_current_pair_in_its_transaction(): void
    {
        [$en, $zh, $tw, , $import, $working, $citations] = $this->provenancePromotionFixture();
        // Model the intermediate historical state: revision already public and paired, provenance pending.
        $import->updateQuietly(['revision_status' => 'stale']);
        $working->updateQuietly(['revision_status' => 'published', 'published_at' => now()]);
        $en->updateQuietly(['published_revision_id' => $working->id, 'content_md' => $working->content_md]);
        $this->release($en->fresh(), $zh);
        $alternates = $this->alternates([$en, $zh, $tw]);
        $article = $en->fresh();
        $state = NativeUpdater::state($article);
        $audit = AuditLog::query()->where('target_id', (string) $en->id)->where('action', 'editorial_review_approved')->latest('id')->firstOrFail();
        $package = ['schema' => 'article_public_reader_metadata.v1',
            'identity' => $article->only(['id', 'org_id', 'slug', 'locale', 'published_revision_id', 'working_revision_id']),
            'before_sha256' => Hash::hash($state), 'candidate' => ['schema_json' => $article->seoMeta->schema_json,
                'article_fields' => [], 'published_provenance' => ['body_sha256' => hash('sha256', $working->content_md),
                    'editorial_review_audit_id' => $audit->id, 'citations' => $citations, 'preview_qa_acknowledged' => true]]];
        $file = tempnam(sys_get_temp_dir(), 'paired-provenance-');
        try {
            $contents = json_encode($package, JSON_THROW_ON_ERROR);
            file_put_contents($file, $contents);
            $hash = hash('sha256', $contents);
            $code = Artisan::call('articles:update-public-reader-metadata', ['--file' => $file, '--sha256' => $hash,
                '--confirm' => $hash, '--execute' => true, '--admin-user-id' => (string) auth('admin')->id()]);
            $this->assertSame(0, $code, Artisan::output());
        } finally {
            unlink($file);
        }

        $this->assertSame($working->id, $en->fresh()->published_revision_id);
        $this->assertSame($alternates, $this->alternates([$en, $zh, $tw]));
        $this->assertSame($working->id, data_get($working->fresh()->authority_metadata_json, 'published_provenance_binding_v1.revision_id'));
    }

    #[DataProvider('provenancePromotionFailures')]
    public function test_failed_provenance_or_rebind_preserves_the_entire_publication_state(string $failure, string $error): void
    {
        [$en, $zh, $tw, , $import, $working] = $this->provenancePromotionFixture($failure);
        $members = [$en, $zh, $tw];
        $before = array_map(fn (Article $article) => NativeUpdater::state($article->fresh()), $members);
        $alternates = $this->alternates($members);
        if ($failure === 'rebind') {
            ArticleSeoMeta::saving(function (ArticleSeoMeta $meta) use ($en, $working, $zh): void {
                if ($meta->article_id === $zh->id) {
                    $this->assertSame($working->id, $en->fresh()->published_revision_id);
                    $this->assertSame($working->id, data_get($working->fresh()->authority_metadata_json, 'published_provenance_binding_v1.revision_id'));
                    $meta->robots = 'noindex,follow';
                }
            });
        }

        try {
            app(ArticlePublishService::class)->promoteExistingWorkingRevision(
                $en->id, $working->id, $import->id, dispatchFollowUp: false,
            );
            $this->fail('The publication must fail and roll back.');
        } catch (RuntimeException $exception) {
            $this->assertSame($error, $exception->getMessage());
        }

        $this->assertSame($before, array_map(fn (Article $article) => NativeUpdater::state($article->fresh()), $members));
        $this->assertSame($alternates, $this->alternates($members));
        $this->assertSame('approved', $working->fresh()->revision_status);
        $this->assertNull($working->fresh()->authority_metadata_json);
    }

    public static function provenancePromotionFailures(): array
    {
        return [
            'attestation for another body' => ['review', 'published_provenance_exact_review_evidence_missing'],
            'inherited quote removed' => ['citation', 'published_provenance_citation_not_in_body'],
            'language rebind after provenance write' => ['rebind', 'reviewed_counterpart_not_current'],
        ];
    }

    #[DataProvider('importScenarios')]
    public function test_reviewed_link_import_requires_exact_lineage(string $scenario): void
    {
        [$en, $zh, $tw, $previous, , $working] = $this->provenancePromotionFixture('link');
        if ($scenario !== 'missing') {
            $this->recordExistingUpdateImport($en, $working);
            $row = ArticleEditorialPackageImport::withoutGlobalScopes()->where('article_id', $en->id)->latest('id')->firstOrFail();
            $row->updateQuietly([
                'validation_summary_json' => [...$row->validation_summary_json, 'article_id' => $en->id,
                    'working_revision_id' => $working->id, 'published_revision_id' => $previous->id],
                'exactness_json' => [...$row->exactness_json, 'article_id' => $en->id, 'slug' => $en->slug,
                    'translation_group_id' => $en->translation_group_id, 'body_hash' => $row->body_hash],
            ]);
        }
        if ($scenario === 'drift') {
            $working->updateQuietly(['content_md' => $working->content_md."\nAltered."]);
        }
        if ($scenario === 'author') {
            $previous->updateQuietly(['created_by' => null]);
        }
        if ($scenario !== 'ok') {
            $this->expectExceptionMessage($scenario === 'author' ? 'reviewed_counterpart_not_current' : 'published_provenance_revision_invalid');
        }
        try {
            app(ArticlePublishService::class)->promoteExistingWorkingRevision(
                $en->id, $working->id, $previous->id, dispatchFollowUp: false,
            );
        } finally {
            if ($scenario !== 'ok') {
                $this->assertSame($previous->id, $en->fresh()->published_revision_id);
                $this->assertSame('approved', $working->fresh()->revision_status);
            }
        }
        $this->assertNull($working->fresh()->created_by);
        $this->assertSame('author-ledger:article-revision:'.$working->id.':inherited-from:'.$previous->id,
            data_get($working->fresh()->authority_metadata_json, 'visible_provenance.author.authority_ref'));
        $this->assertCount(3, $this->alternates([$en->fresh(), $zh->fresh(), $tw]));
        $service = app(ArticleTranslationWorkflowService::class);
        $published = $working->fresh();
        $this->assertTrue($service->hasReviewedPublishedSourceRevision($en->fresh(), $published));
        $this->assertNotNull($published->authority_metadata_json);
        $tampered = clone $published;
        $tampered->authority_metadata_json = [...$published->authority_metadata_json, 'extra' => true];
        $this->assertFalse($service->hasReviewedPublishedSourceRevision($en->fresh(), $tampered));
        $tampered = clone $published;
        $tampered->content_md .= ' changed';
        $this->assertFalse($service->hasReviewedPublishedSourceRevision($en->fresh(), $tampered));
        $row->updateQuietly(['body_hash' => str_repeat('0', 64)]);
        $this->assertNull(app(ArticlePublishedProvenanceBinder::class)->verifiedImportAuthor($en->fresh(), $working->fresh()));
    }

    public static function importScenarios(): array
    {
        return [['ok'], ['missing'], ['drift'], ['author']];
    }

    private function provenancePromotionFixture(?string $failure = null): array
    {
        [$en, $zh] = $this->pair();
        $actor = auth('admin')->id();
        config(['review_governance.mode' => 'solo_owner', 'review_governance.solo_owner_admin_user_id' => $actor]);
        $citations = [
            ['url' => 'https://example.org/study-z', 'label' => 'Research article', 'category' => 'academic_evidence', 'body_quote' => '[Research article](https://example.org/study-z)'],
            ['url' => 'https://example.org/guide-a', 'label' => 'Practice guide', 'category' => 'official_guidance', 'body_quote' => '[Practice guide](https://example.org/guide-a)'],
        ];
        $body = "## Body\n\n".implode("\n\n", array_column($citations, 'body_quote'));
        $cover = 'https://assets.fermatmind.com/example-cover.jpg';
        $category = ArticleCategory::withoutGlobalScopes()->create(['org_id' => 0, 'slug' => 'big-five-fixture', 'name' => 'Big Five']);
        $tag = ArticleTag::withoutGlobalScopes()->create(['org_id' => 0, 'slug' => 'big-five-fixture', 'name' => 'Big Five']);
        $en->tags()->attach($tag->id, ['org_id' => 0]);
        $en->updateQuietly(['slug' => 'big-five-reviewed-body', 'author_name' => 'FermatMind Editorial', 'content_md' => $body,
            'cover_image_url' => $cover, 'cover_image_alt' => 'Big Five illustration', 'category_id' => $category->id]);
        $schema = $en->seoMeta->schema_json;
        $schema['editorial_package_v1'] += ['article_schema_enabled' => true, 'breadcrumb_schema_enabled' => true, 'faq_schema_enabled' => false];
        $en->seoMeta->updateQuietly(['canonical_url' => '/en/articles/big-five-reviewed-body', 'og_image_url' => $cover, 'schema_json' => $schema]);
        $ancestor = $en->publishedRevision;
        $ancestor->updateQuietly(['content_md' => $body, 'created_by' => $actor, 'reviewed_by' => $actor, 'reviewed_at' => now()->subMinute()]);
        $audit = $this->approveProvenanceTarget($en, $ancestor, $actor);
        $binder = app(ArticlePublishedProvenanceBinder::class);
        $binder->apply($binder->plan($en->fresh(), ['body_sha256' => hash('sha256', $body),
            'editorial_review_audit_id' => $audit->id, 'citations' => $citations, 'preview_qa_acknowledged' => true], false));
        if ($failure === 'link') {
            $slug = 'big-five-emotional-stability-stress-recovery-communication';
            $en->updateQuietly(['slug' => $slug]);
            $en->seoMeta->updateQuietly(['canonical_url' => '/en/articles/'.$slug]);
            $this->release($en->fresh(), $zh);
            $tw = $this->traditionalEdition($zh);
            $working = $this->revision($en->fresh(), 2);
            $link = 'When reading a report, check [how neuroticism relates to stress sensitivity](https://fermatmind.com/en/personality/big-five/neuroticism) before interpreting one difficult day.';
            $working->updateQuietly(['supersedes_revision_id' => $ancestor->id, 'published_at' => null, 'revision_status' => 'approved',
                'content_md' => str_replace('## Body', "## Body\n\n".$link, $body),
                'reviewed_by' => $actor, 'reviewed_at' => now()->subSecond()]);
            $en->updateQuietly(['working_revision_id' => $working->id]);
            $this->approveProvenanceTarget($en, $working, $actor, true);

            return [$en, $zh, $tw, $ancestor, null, $working, $citations];
        }
        $ancestor->refresh()->updateQuietly(['revision_status' => 'stale']);

        // The CLI import preserved the language graph but carried neither an authenticated creator nor structured-data provenance.
        $import = $this->revision($en, 2);
        $import->updateQuietly(['content_md' => $body."\n\nNew contextual link.", 'supersedes_revision_id' => $ancestor->id]);
        $en->updateQuietly(['content_md' => $import->content_md, 'published_revision_id' => $import->id, 'working_revision_id' => $import->id]);
        $this->release($en->fresh(), $zh);
        $tw = $this->traditionalEdition($zh);
        $working = $this->revision($en->fresh(), 3);
        $working->updateQuietly(['supersedes_revision_id' => $import->id, 'published_at' => null, 'revision_status' => 'approved',
            'created_by' => $actor, 'reviewed_by' => $actor, 'reviewed_at' => now()->subSecond()]);
        if ($failure === 'citation') {
            $working->updateQuietly(['content_md' => str_replace($citations[0]['body_quote'], 'Citation removed.', $working->content_md)]);
        }
        $en->updateQuietly(['working_revision_id' => $working->id]);
        $this->approveProvenanceTarget($en, $working, $actor);
        if ($failure === 'review') {
            $working->updateQuietly(['content_md' => $working->content_md."\n\nUnreviewed addition."]);
        }

        return [$en, $zh, $tw, $ancestor, $import, $working, $citations];
    }

    private function recordExistingUpdateImport(Article $article, ArticleTranslationRevision $revision): void
    {
        ArticleEditorialPackageImport::withoutGlobalScopes()->create(['org_id' => 0, 'article_id' => $article->id,
            'slug' => $article->slug, 'locale' => $article->locale, 'title' => $article->title,
            'content_track' => 'seo_content_package_existing_article_update', 'status' => ArticleEditorialPackageImport::STATUS_IMPORTED,
            'intended_status' => 'working_revision_human_review', 'body_hash' => hash('sha256', trim($revision->content_md)),
            'validation_summary_json' => ['operation' => 'update_existing_article_working_revision', 'schema_hreflang_search_hold' => true],
            'exactness_json' => ['status' => 'passed', 'canonical_url' => 'https://fermatmind.com/en/articles/big-five-reviewed-body'], 'media_json' => ['status' => 'unchanged_hold'],
            'graph_json' => ['status' => 'unchanged_hold'], 'answer_surface_json' => ['status' => 'visible_only'],
        ]);
    }

    private function approveProvenanceTarget(Article $article, ArticleTranslationRevision $revision, int $actor, bool $includeArticle = false): AuditLog
    {
        config(['review_governance.mode' => 'solo_owner', 'review_governance.solo_owner_admin_user_id' => $actor]);
        $attestation = app(CmsEditorialReviewAttestationService::class)->bindOrCreateApproved(null,
            'cms_editorial_review', 'article:'.$article->id.':workflow:'.$revision->id,
            [...($includeArticle ? [['surface_id' => 'article', 'record' => $article]] : []), ['surface_id' => 'article_translation_revision', 'record' => $revision]], $actor);

        return AuditLog::query()->create(['org_id' => 0, 'actor_admin_id' => $actor,
            'action' => 'editorial_review_approved', 'target_type' => 'article', 'target_id' => (string) $article->id,
            'reason' => 'cms_editorial_review', 'meta_json' => ['locale' => $article->locale, 'review_attestation_id' => $attestation->id],
            'result' => 'success', 'created_at' => now()]);
    }

    private function alternates(array $members): array
    {
        return array_map(fn (Article $article): array => app(ArticleSeoService::class)->buildSeoPayload($article->fresh())['alternates'], $members);
    }

    public function test_traditional_edition_uses_its_source_binding_and_rejects_missing_review(): void
    {
        [$en, $zh] = $this->pair();
        $this->release($en, $zh);
        $tw = $this->traditionalEdition($zh);
        $old = $tw->publishedRevision;
        $draft = $old->replicate();
        $actor = auth('admin')->id();
        $draft->forceFill(['revision_number' => 2, 'revision_status' => 'approved', 'published_at' => null,
            'reviewed_by' => $actor, 'reviewed_at' => now()->subSecond(), 'content_md' => 'Reviewed Traditional body.'])->save();
        $tw->updateQuietly(['working_revision_id' => $draft->id]);
        $alternates = $this->alternates([$en, $zh, $tw]);
        $before = NativeUpdater::state($tw->fresh());
        $publisher = app(ArticlePublishService::class);
        try {
            $publisher->promoteExistingWorkingRevision($tw->id, $draft->id, $old->id, dispatchFollowUp: false);
            $this->fail('The Traditional edition cannot publish without exact review evidence.');
        } catch (RuntimeException $exception) {
            $this->assertSame('published_provenance_review_record_missing', $exception->getMessage());
        }
        $this->assertSame($before, NativeUpdater::state($tw->fresh()));
        $this->approveProvenanceTarget($tw, $draft, $actor);
        $publisher->promoteExistingWorkingRevision($tw->id, $draft->id, $old->id, dispatchFollowUp: false);
        $this->assertSame($draft->id, $tw->fresh()->published_revision_id);
        $this->assertSame($alternates, $this->alternates([$en, $zh, $tw]));
    }

    public function test_pair_preservation_flag_requires_the_authenticated_ops_release_session(): void
    {
        $this->login();
        session()->forget('ops_admin_totp_verified_user_id');
        $code = Artisan::call('articles:promote-existing-working-revision', [
            '--preserve-reviewed-counterpart' => true, '--dry-run' => true, '--json' => true,
        ]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('authenticated_release_required', Artisan::output());
    }

    private function traditionalEdition(Article $zh): Article
    {
        $tw = $this->article('zh-TW');
        $tw->updateQuietly(['slug' => 'reviewed-traditional', 'translation_status' => 'published',
            'translation_group_id' => $zh->translation_group_id, 'source_locale' => 'zh-CN', 'source_article_id' => $zh->id]);
        $tw->publishedRevision->updateQuietly(['translation_group_id' => $zh->translation_group_id,
            'source_locale' => 'zh-CN', 'source_article_id' => $zh->id]);
        $tw->seoMeta->updateQuietly(['canonical_url' => '/zh-TW/articles/reviewed-traditional']);
        $this->gatePatch($tw, $tw->seoMeta->schema_json, ['enabled' => true, 'policy' => 'reciprocal_counterparts_verified']);

        return $tw->fresh();
    }

    private function release(Article $en, Article $zh): void
    {
        $workspace = app(ArticleHreflangWorkspace::class);
        $data = $workspace->prepare($en, $zh->id);
        $data['pair_reviewed'] = true;
        $this->assertTrue($workspace->release($en, $data)['ok']);
    }

    private function gatePatch(Article $a, array $schema, array $patch): void
    {
        $schema['editorial_package_v1']['hreflang_gate_v1'] = array_replace($schema['editorial_package_v1']['hreflang_gate_v1'] ?? [], $patch);
        $a->seoMeta->updateQuietly(['schema_json' => $schema]);
    }

    private function pair(): array
    {
        $this->login();

        return [$this->article('en'), $this->article('zh-CN')];
    }

    private function login(string $permission = 'admin.owner'): void
    {
        config(['app.frontend_url' => 'https://fermatmind.com', 'admin.totp.enabled' => true,
            'ops.content_release_observability.cache_invalidation_urls' => ['https://cache.example.test/revalidate'],
            'ops.content_release_observability.cache_invalidation_secret' => 'fixture-only-secret']);
        $role = Role::create(['name' => 'counterpart-'.uniqid()]);
        $role->permissions()->attach(Permission::firstOrCreate(['name' => $permission], ['description' => $permission]));
        $actor = AdminUser::create(['name' => 'Operator', 'email' => uniqid().'@example.test', 'password' => 'test-only', 'is_active' => true]);
        $actor->roles()->attach($role);
        $this->actingAs($actor, 'admin');
        session(['ops_admin_totp_verified_user_id' => $actor->id]);
        Http::fake(function ($request) {
            $payload = $request->data();
            $locale = $payload['content']['locale'];
            $slug = $payload['content']['slug'];
            $paths = array_values(array_unique([...$payload['cache_signal']['paths'], '/zh/articles', '/en/articles', '/zh/articles/'.$slug, '/en/articles/'.$slug, '/llms.txt', '/llms-full.txt']));

            return Http::response(['ok' => true, 'revalidated_paths' => $paths, 'rejected_paths' => [],
                'invalidated_tags' => ['article-detail:'.$locale.':'.$slug, 'article-seo:'.$locale.':'.$slug]]);
        });
    }

    private function article(string $locale): Article
    {
        $article = Article::withoutGlobalScopes()->create(['org_id' => 0, 'slug' => 'reviewed-'.($locale === 'en' ? 'english' : 'chinese'),
            'locale' => $locale, 'source_locale' => $locale, 'translation_status' => 'source', 'translation_group_id' => 'own-'.$locale,
            'title' => 'Published '.$locale, 'excerpt' => 'Existing excerpt', 'content_md' => "## Body\n\nReviewed public content.",
            'status' => 'published', 'is_public' => true, 'is_indexable' => true, 'sitemap_eligible' => true, 'llms_eligible' => true, 'published_at' => now()]);
        $revision = $this->revision($article, 1);
        $article->updateQuietly(['working_revision_id' => $revision->id, 'published_revision_id' => $revision->id]);
        ArticleSeoMeta::withoutGlobalScopes()->create(['org_id' => 0, 'article_id' => $article->id, 'locale' => $locale,
            'seo_title' => 'Existing title', 'seo_description' => 'Existing description', 'is_indexable' => true,
            'canonical_url' => '/'.($locale === 'en' ? 'en' : 'zh').'/articles/'.$article->slug, 'robots' => 'index,follow',
            'schema_json' => ['editorial_package_v1' => ['opaque_review' => 'keep']]]);

        return $article->fresh(['publishedRevision', 'workingRevision', 'seoMeta']);
    }

    private function revision(Article $article, int $number): ArticleTranslationRevision
    {
        return ArticleTranslationRevision::withoutGlobalScopes()->create(['org_id' => 0, 'article_id' => $article->id,
            'source_article_id' => $article->id, 'translation_group_id' => $article->translation_group_id, 'locale' => $article->locale,
            'source_locale' => $article->locale, 'revision_number' => $number, 'revision_status' => 'published',
            'source_version_hash' => $article->source_version_hash, 'title' => $article->title, 'excerpt' => $article->excerpt,
            'content_md' => $article->content_md, 'published_at' => now(), 'approved_at' => now()]);
    }
}
