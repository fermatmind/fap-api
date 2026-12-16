<?php

declare(strict_types=1);

namespace App\Services\ContentPromotion;

use App\Events\PublicAuthorityChanged;
use App\Filament\Ops\Resources\CareerGuideResource\Support\CareerGuideWorkspace;
use App\Models\Article;
use App\Models\ArticleSeoMeta;
use App\Models\ArticleTranslationRevision;
use App\Models\CareerGuide;
use App\Models\CareerGuideRevision;
use App\Models\CareerGuideSeoMeta;
use App\Models\CmsTranslationRevision;
use App\Models\ContentPage;
use App\Models\LandingSurface;
use App\Models\TopicProfileRevision;
use App\Services\Cms\ArticleMaterialDecisionService;
use App\Services\Cms\ArticleSeoGateRollout;
use App\Services\Cms\ContentPagePublishGate;
use App\Services\Cms\ContentPageTranslationAdapter;
use DomainException;
use Illuminate\Support\Facades\DB;

/** Copy-only native writes; never edits existing revisions or operator drafts. */
final class PublicContent53Writer
{
    public function __construct(
        private readonly PublicContent53Package $package,
        private readonly PublicContent53State $states,
        private readonly ArticleMaterialDecisionService $material,
        private readonly ArticleSeoGateRollout $articleSeoGate,
        private readonly ContentPageTranslationAdapter $pages,
        private readonly ContentPagePublishGate $pageGate,
    ) {}

    /** Initialize only the absent staging counterpart from its reviewed live baseline. */
    public function initializeStagingBaseline(PromotionContext $context): int
    {
        $this->assertContext($context);
        if (PublicContent53Package::environment() !== 'staging') {
            return 0;
        }
        foreach ($this->package->read(base_path(), $context->packageSha256, (string) config('content_promotion.public_content_53_environment', 'production'))['candidates'] as $row) {
            if (! PublicContent53Package::stagingBootstrap($row)) {
                continue;
            }

            return DB::transaction(function () use ($row, $context): int {
                if (DB::table('articles')->where($row['identity'])->lockForUpdate()->exists()) {
                    return 0; // Existing holds, drafts and source drift remain preflight failures.
                }
                $sources = DB::table('articles')->where('org_id', 0)->where('locale', 'zh-CN')
                    ->where('slug', $row['staging_bootstrap']['source_slug'])->lockForUpdate()->get();
                if ($sources->count() !== 1 || $sources[0]->status !== 'published' || ! $sources[0]->is_public
                    || $sources[0]->deleted_at !== null
                    || $sources[0]->translation_group_id !== $row['staging_source_identity']['translation_group_id']) {
                    throw new DomainException('public_content_53_staging_source_unavailable');
                }
                if (DB::table('articles')->where('org_id', 0)->where('locale', 'en')
                    ->where('translation_group_id', $sources[0]->translation_group_id)->exists()) {
                    throw new DomainException('public_content_53_staging_identity_collision');
                }
                $row['snapshot'] = $row['staging_before'];
                $this->article($row, ['staging_missing' => true, 'source' => [(array) $sources[0]]], $context);

                return 1;
            }, 3);
        }

        return 0;
    }

    public function publish(PromotionContext $context, array $before): array
    {
        $this->assertContext($context);
        if ($this->states->hash($this->states->read($context->packageSha256, true)) !== $this->states->hash($before)) {
            throw new DomainException('public_content_53_native_prestate_drift');
        }
        $rows = $this->package->read(base_path(), $context->packageSha256, (string) config('content_promotion.public_content_53_environment', 'production'))['candidates'];
        $this->states->assertLockedBaseline($rows, $before);
        if (isset($rows[0]['staging_article_original'])) {
            $staging = PublicContent53Package::environment() === 'staging';
            if ($staging) {
                app(StagingArticleOriginals::class)->create($rows);
            }

            return ['written_count' => $staging ? count($rows) : 0, 'created_count' => $staging ? count(array_filter(array_column($before, 'missing'))) : 0,
                'state' => $this->states->read($context->packageSha256, true)];
        }
        if (isset($rows[0]['traditional_article_index'])) {
            $release = app(TraditionalArticleIndexRelease::class);
            $specs = array_column($rows, 'traditional_article_index', 'page_id');
            $members = array_map(static fn (array $row): array => $row['index_members'], $before);
            $release->activateBatch($specs, $members);
            $release->assertActiveBatch($specs, $members);

            return ['written_count' => count($rows), 'state' => $this->states->read($context->packageSha256, true)];
        }
        if (isset($rows[0]['traditional_stage_parity'])) {
            $staging = PublicContent53Package::environment() === 'staging';
            $sync = app(TraditionalArticleStageParity::class);
            if ($staging) {
                foreach ($rows as $row) {
                    $sync->apply($row, $before[$row['page_id']], $context);
                    $sync->assertCopy($row, $sync->read($row, true), false);
                }
            }

            return ['written_count' => $staging ? count($rows) : 0, 'state' => $this->states->read($context->packageSha256, true)];
        }
        if (isset($rows[0]['traditional_cms_index'])) {
            $release = app(TraditionalCmsIndexRelease::class);
            foreach ($rows as $row) {
                $release->write($row, $before[$row['page_id']], true);
                $release->assertActive($release->read($row, true));
            }

            return ['written_count' => count($rows), 'state' => $this->states->read($context->packageSha256, true)];
        }
        // Reviewed blog rows already carry each declared source before its variants.
        if (! ($rows[0]['reviewed_blog'] ?? false)) {
            usort($rows, static fn (array $a, array $b): int => ($a['identity']['locale'] === 'en') <=> ($b['identity']['locale'] === 'en'));
        }
        $written = [];
        $created = 0;
        foreach ($rows as $row) {
            $saved = $before[$row['page_id']];
            if ($row['new_traditional_topic'] ?? false) {
                if (app(TraditionalTopicPublication::class)->publish($row, $saved, $context)) {
                    $written[$row['page_id']] = true;
                    $created += $saved['missing'] ? 1 : 0;
                }

                continue;
            }
            if ($row['new_traditional_guide'] ?? false) {
                if (app(TraditionalCareerGuideTarget::class)->publish($row, $saved['target'])) {
                    $written[$row['page_id']] = true;
                    $created += $saved['missing'] ? 1 : 0;
                }

                continue;
            }
            if ($row['new_traditional_article'] ?? false) {
                $created += app(TraditionalArticlePublication::class)->publish($row, $saved, $context) ? 1 : 0;
                $written[$row['page_id']] = true;

                continue;
            }
            if ($row['new_traditional_landing'] ?? false) {
                if (app(TraditionalLandingSurfacePublication::class)->publish($row, $saved)) {
                    $written[$row['page_id']] = true;
                    $created += $saved['missing'] ? 1 : 0;
                }

                continue;
            }
            if ($row['new_traditional_page'] ?? false) {
                if (app(TraditionalContentPagePublication::class)->publish($row, $saved, $context)) {
                    $written[$row['page_id']] = true;
                    $created += $saved['missing'] ? 1 : 0;
                }

                continue;
            }
            if (($row['new_article'] ?? false) && (($saved['missing'] ?? false) || ($saved['retained_draft'] ?? false))) {
                $creator = ($row['reviewed_blog'] ?? false) ? ReviewedBlogPublication::class : RiasecCodeSampleArticles::class;
                $created += app($creator)->create($row, $context) ? 1 : 0;
                $written[$row['page_id']] = true;

                continue;
            }
            $projection = isset($saved['native_sections'])
                ? app(PublicContent53MbtiResultCopy::class)->lockedNativeProjection($row, $saved)
                : $this->states->projection($row);
            if ($this->states->hash($projection) === $this->states->hash($row['snapshot'])) {
                continue;
            }
            match ($row['kind']) {
                PublicContent53MbtiResultCopy::KIND => app(PublicContent53MbtiResultCopy::class)->publish($row, $saved, $context),
                'guide' => $this->guide($row, $saved, $context),
                'article' => $this->article($row, $saved, $context),
                'page' => $this->page($row, $saved, $context),
                'surface' => $this->surface($row, $saved),
                'profile' => $this->topic($row, $saved, $context),
            };
            $written[$row['page_id']] = true;
        }

        app(RiasecCodeSampleArticles::class)->enableGates(array_filter($rows, static fn (array $row): bool => ! ($row['reviewed_blog'] ?? false)), $written);
        $writtenBlogs = array_filter($rows, static fn (array $row): bool => ($row['reviewed_blog'] ?? false) && isset($written[$row['page_id']]));
        if ($writtenBlogs !== []) {
            app(ReviewedBlogPublication::class)->enableGates($writtenBlogs);
        }
        foreach ($this->enableReviewedHreflang($rows) as $pageId) {
            $written[$pageId] = true;
        }

        $after = $this->states->read($context->packageSha256, true);
        foreach ($before as $id => $saved) {
            if ($saved['table'] !== 'career_guides') {
                continue;
            }
            if (isset($saved['target'])) {
                if ($after[$id]['source'] !== $saved['source']) {
                    throw new DomainException('public_content_53_guide_protected_state_changed');
                }

                continue;
            }
            $protected = $after[$id];
            foreach (['body_md', 'body_html', 'updated_at'] as $field) {
                $protected['values'][$field] = $saved['values'][$field];
            }
            $row = collect($rows)->firstWhere('page_id', $id);
            if (isset($row['snapshot']['seo_text'])) {
                $protected['values']['excerpt'] = $saved['values']['excerpt'];
                foreach (array_keys($row['snapshot']['seo_text']) as $field) {
                    $protected['controls']['seo'][0][$field] = $saved['controls']['seo'][0][$field];
                }
                $protected['controls']['seo'][0]['updated_at'] = $saved['controls']['seo'][0]['updated_at'];
            }
            $protected['revisions'] = $saved['revisions'];
            if ($this->states->hash($protected) !== $this->states->hash($saved)) {
                throw new DomainException('public_content_53_guide_protected_state_changed');
            }
        }

        return ['written_count' => count($written), 'created_count' => $created, 'state' => $after];
    }

    /** The package selects only an already-public, verified translation pair. */
    private function enableReviewedHreflang(array $rows): array
    {
        $selected = array_values(array_filter($rows, static fn (array $row): bool => ($row['enable_hreflang'] ?? false) === true));
        if ($selected === []) {
            return [];
        }
        $ids = [];
        $slugs = [];
        $needsChange = false;
        foreach ($selected as $row) {
            $article = Article::query()->withoutGlobalScopes()->where($row['identity'])->firstOrFail();
            $schema = $article->seoMeta?->schema_json ?? [];
            // A standing operator hold is not a missing default gate.
            if (data_get($schema, 'editorial_package_v1.hreflang_hold') === true) {
                throw new DomainException('public_content_53_hreflang_operator_hold');
            }
            $needsChange = $needsChange || data_get($schema, 'editorial_package_v1.hreflang_gate_v1.enabled') !== true;
            $ids[] = $article->id;
            $slugs[] = $article->slug;
        }
        if (! $needsChange) {
            return [];
        }
        $result = $this->articleSeoGate->run([
            'article_ids' => implode(',', $ids), 'expected_slugs' => implode(',', $slugs),
            'translation_group_id' => $selected[0]['source_identity']['translation_group_id'],
            'enable_hreflang' => true, 'execute' => true,
            'no_publish' => true, 'no_search' => true, 'no_sitemap_llms_change' => true,
            'no_content_change' => true, 'no_revalidation' => true,
        ], false);
        if (($result['ok'] ?? false) !== true) {
            throw new DomainException('public_content_53_hreflang_pair_invalid');
        }

        return array_column($selected, 'page_id');
    }

    public function restore(PromotionContext $context, array $before, array $after): void
    {
        $this->assertContext($context);
        $current = $this->states->read($context->packageSha256, true);
        $alreadyPrivate = count(array_filter($before, static fn ($saved): bool => ($saved['missing'] ?? false) || ($saved['retained_draft'] ?? false))) === count($before)
            && count(array_filter($current, static fn ($saved): bool => ($saved['retained_draft'] ?? false))) === count($before);
        if ($alreadyPrivate || $this->businessHash($current) === $this->businessHash($before)) {
            return;
        }
        if ($this->states->hash($current) !== $this->states->hash($after)) {
            throw new DomainException('public_content_53_rollback_concurrent_state');
        }
        $rows = collect($this->package->read(base_path(), $context->packageSha256, (string) config('content_promotion.public_content_53_environment', 'production'))['candidates'])->keyBy('page_id');
        foreach ($before as $id => $saved) {
            if (isset($rows[$id]['traditional_stage_parity'])) {
                app(TraditionalArticleStageParity::class)->restore($saved, $after[$id]);

                continue;
            }
            if (isset($rows[$id]['traditional_cms_index'])) {
                app(TraditionalCmsIndexRelease::class)->write($rows[$id], $saved, false);

                continue;
            }
            if ($rows[$id]['new_traditional_topic'] ?? false) {
                app(TraditionalTopicPublication::class)->restore($rows[$id], $saved, $after[$id], $context);

                continue;
            }
            if ($rows[$id]['new_traditional_guide'] ?? false) {
                app(TraditionalCareerGuideTarget::class)->restore($rows[$id], $saved['target'], $after[$id]['target']);

                continue;
            }
            if (isset($rows[$id]['staging_article_original'])) {
                app(StagingArticleOriginals::class)->restore($rows[$id]);

                continue;
            }
            if (isset($rows[$id]['traditional_article_index'])) {
                app(TraditionalArticleIndexRelease::class)->restore($rows[$id]['traditional_article_index'], $saved['index_members'], $after[$id]['index_members']);

                continue;
            }
            if ($saved['traditional_article'] ?? false) {
                app(TraditionalArticlePublication::class)->restore($rows[$id], $after[$id]);

                continue;
            }
            if ($saved['traditional_landing'] ?? false) {
                app(TraditionalLandingSurfacePublication::class)->restore($rows[$id], $saved, $after[$id]);

                continue;
            }
            if ($saved['traditional_page'] ?? false) {
                app(TraditionalContentPagePublication::class)->restore($saved, $after[$id]);

                continue;
            }
            if ($saved['table'] === 'personality_profile_variant_sections') {
                app(PublicContent53MbtiResultCopy::class)->restore($context, $saved, $after[$id]);

                continue;
            }
            if (($saved['missing'] ?? false) || ($saved['retained_draft'] ?? false)) {
                if (($rows[$id]['reviewed_blog'] ?? false) && $rows[$id]['production_draft'] !== null) {
                    $this->restoreValues('articles', $saved['values']);
                    $this->restoreValues('article_translation_revisions', $saved['working'][0]);
                    $this->restoreValues('article_seo_meta', $saved['relations']['article_seo_meta'][0]);
                    $article = Article::withoutGlobalScopes()->findOrFail($saved['values']['id']);
                    $decision = $this->material->recordUnpublished($article, now());
                    event(new PublicAuthorityChanged('article', (string) $article->id, $article->locale, $decision->material_fingerprint, 'unpublish'));

                    continue;
                }
                $publisher = ($rows[$id]['reviewed_blog'] ?? false) ? ReviewedBlogPublication::class : RiasecCodeSampleArticles::class;
                app($publisher)->unpublish($after[$id], $context);

                continue;
            }
            $this->restoreValues($saved['table'], $saved['values']);
            foreach ($saved['relations'] as $table => $records) {
                foreach ($records as $record) {
                    $this->restoreValues($table, $record);
                }
            }
            if ($saved['table'] === 'career_guides') {
                foreach ($saved['controls']['seo'] as $record) {
                    $this->restoreValues('career_guide_seo_meta', $record);
                }
            }
            if ($saved['table'] === 'articles') {
                $article = Article::query()->withoutGlobalScopes()->findOrFail($saved['values']['id']);
                $revision = ArticleTranslationRevision::query()->withoutGlobalScopes()->findOrFail($saved['published']['id']);
                $this->material->recordPublished($article, $revision, now(), 'rollback');
            }
        }
        $restored = $this->states->read($context->packageSha256, true);
        foreach ($before as $id => $saved) {
            if (($saved['missing'] ?? false) || ($saved['retained_draft'] ?? false)) {
                unset($restored[$id], $before[$id]);
            }
        }
        if ($this->businessHash($restored) !== $this->businessHash($before)) {
            throw new DomainException('public_content_53_rollback_readback');
        }
    }

    private function businessHash(array $state): string
    {
        foreach ($state as &$saved) {
            if ($saved['table'] === 'personality_profile_variant_sections') {
                unset($saved['controls']['revisions']);
            }
            if ($saved['table'] === 'career_guides') {
                unset($saved['revisions']);
            }
        }
        unset($saved);

        return $this->states->hash($state);
    }

    private function guide(array $row, array $saved, PromotionContext $context): void
    {
        $guide = CareerGuide::query()->withoutGlobalScopes()->findOrFail($saved['values']['id']);
        $guide->forceFill(['body_md' => $row['snapshot']['body_md'], 'body_html' => null,
            'excerpt' => $row['snapshot']['excerpt']])->saveQuietly();
        if (isset($row['snapshot']['seo_text'])) {
            CareerGuideSeoMeta::query()->where('career_guide_id', $guide->id)->firstOrFail()
                ->forceFill($row['snapshot']['seo_text'])->saveQuietly();
        }
        $snapshot = CareerGuideWorkspace::snapshotPayload($guide);
        $snapshot['promotion'] = ['source_commit' => $context->sourceCommit, 'workflow_run_id' => $context->workflowRunId,
            'package_sha256' => $context->packageSha256, 'approval_kind' => 'verified_automated_exact_package'];
        CareerGuideRevision::query()->create([
            'career_guide_id' => $guide->id, 'revision_no' => CareerGuideWorkspace::nextRevisionNo($guide),
            'snapshot_json' => $snapshot, 'note' => 'verified-automated-exact-package:'.$context->packageSha256,
            'created_by_admin_user_id' => null, 'created_at' => now(),
        ]);
    }

    private function article(array $row, array $saved, PromotionContext $context): void
    {
        $creating = ($saved['staging_missing'] ?? false) === true;
        if ($creating) {
            if (! PublicContent53Package::stagingBootstrap($row)) {
                throw new DomainException('public_content_53_staging_bootstrap_invalid');
            }
            $source = Article::query()->withoutGlobalScopes()->findOrFail($saved['source'][0]['id']);
            $sourceRevision = $source->publishedRevision;
            if (! $sourceRevision instanceof ArticleTranslationRevision || ! $sourceRevision->isPubliclyReadableForArticle($source)) {
                throw new DomainException('public_content_53_staging_source_unavailable');
            }
            $article = $source->replicate();
            $article->forceFill([
                'locale' => 'en', 'slug' => $row['identity']['slug'], 'source_article_id' => $source->id,
                'source_locale' => 'zh-CN', 'translated_from_article_id' => $source->id,
                'translation_status' => 'published', 'published_revision_id' => null, 'working_revision_id' => null,
                'is_indexable' => $row['staging_bootstrap']['is_indexable'],
                'author_name' => $row['staging_bootstrap']['author_name'], 'reading_minutes' => $row['staging_bootstrap']['reading_minutes'],
                'cover_image_alt' => $row['snapshot']['title'],
            ])->saveQuietly();
            $old = $sourceRevision->getAttributes();
            $sourceSeo = ArticleSeoMeta::query()->where('article_id', $source->id)->firstOrFail();
            $seo = $sourceSeo->replicate();
            $seo->forceFill(['article_id' => $article->id, 'locale' => 'en',
                'canonical_url' => '/en/articles/'.$article->slug, 'schema_json' => [],
                'is_indexable' => $row['staging_bootstrap']['is_indexable']])->saveQuietly();
            $saved['relations']['article_seo_meta'] = [$seo->getAttributes()];
        } else {
            $article = Article::query()->withoutGlobalScopes()->findOrFail($saved['values']['id']);
            $old = $saved['published'];
        }
        $seoCopy = $row['snapshot']['seo_text'] ?? null;
        $revisionCopy = $seoCopy !== null
            ? array_intersect_key($seoCopy, array_flip(['seo_title', 'seo_description']))
                + array_intersect_key($row['snapshot'], array_flip(['title', 'excerpt', 'content_md']))
                + (array_key_exists('content_md', $row['snapshot']) ? ['content_html' => null] : [])
            : $row['snapshot'] + ['content_html' => null];
        if ($seoCopy === null) {
            $article->forceFill($revisionCopy);
        } else {
            $article->forceFill(array_intersect_key($revisionCopy, array_flip(['title', 'excerpt', 'content_md', 'content_html'])));
        }
        $hash = $article->computeSourceVersionHash();
        $source = Article::query()->withoutGlobalScopes()->findOrFail($old['source_article_id']);
        if ($source->org_id !== $article->org_id || $source->translation_group_id !== $article->translation_group_id || $source->locale !== $old['source_locale']) {
            throw new DomainException('public_content_53_article_source_identity');
        }
        $sourceHash = $source->id === $article->id ? $hash : $source->source_version_hash;
        if (isset($row['comparison_anchor'])) {
            // This small correction is based on the original translation, never the newer conversion article.
            if ([(int) $article->id, (int) $old['id'], (int) $source->id] !== $row['comparison_anchor']
                || $article->working_revision_id !== $article->published_revision_id
                || $old['authority_source_package'] !== PublicContent53Package::PACKAGE
                || $old['content_md'] !== $row['before']['content_md']
                || $article->getRawOriginal('content_md') !== $old['content_md']
                || ! filled($old['translated_from_version_hash'])
                || $old['source_version_hash'] !== $old['translated_from_version_hash']
                || $article->translated_from_version_hash !== $old['translated_from_version_hash']
                || (bool) $article->is_indexable !== ($article->locale === 'zh-TW')
                || (bool) $article->sitemap_eligible !== ($article->locale === 'zh-TW')) {
                throw new DomainException('comparison_article_drift');
            }
            $sourceHash = $old['translated_from_version_hash'];
        }
        $payload = $old;
        if ($creating) {
            $payload['article_id'] = $article->id;
            $payload['locale'] = 'en';
            $payload['source_article_id'] = $source->id;
            $payload['source_locale'] = 'zh-CN';
        }
        foreach (['id', 'created_at', 'updated_at', 'archived_at'] as $key) {
            unset($payload[$key]);
        }
        $revision = ArticleTranslationRevision::query()->withoutGlobalScopes()->create(array_replace($payload, $revisionCopy, [
            'revision_number' => (int) ArticleTranslationRevision::query()->withoutGlobalScopes()->where('article_id', $article->id)->max('revision_number') + 1,
            'revision_status' => ArticleTranslationRevision::STATUS_PUBLISHED,
            'source_version_hash' => $sourceHash, 'translated_from_version_hash' => $sourceHash,
            'supersedes_revision_id' => $creating ? null : $old['id'], 'authority_asset_key' => $row['page_id'].':'.$context->sourceCommit.($creating ? ':staging-baseline' : ''),
            'authority_source_package' => PublicContent53Package::PACKAGE, 'authority_source_hash' => $this->states->hash($row['snapshot']),
            'authority_package_sha256' => $context->packageSha256,
            'authority_metadata_json' => ['source_commit' => $context->sourceCommit, 'workflow_run_id' => $context->workflowRunId, 'approval_kind' => 'verified_automated_exact_package'],
            'created_by' => null, 'reviewed_by' => null, 'reviewed_at' => null,
            'approved_at' => now(), 'published_at' => now(),
        ]));
        $article->forceFill(['source_version_hash' => $hash, 'published_revision_id' => $revision->id]);
        if ($source->id !== $article->id) {
            $article->translated_from_version_hash = $sourceHash;
        }
        if ($creating || $saved['values']['working_revision_id'] === $old['id']) {
            $article->working_revision_id = $revision->id;
        }
        $article->saveQuietly();
        if ($seoCopy !== null) {
            if (count($saved['relations']['article_seo_meta']) !== 1) {
                throw new DomainException('public_content_53_copy_seo_missing');
            }
            DB::table('article_seo_meta')->where('id', $saved['relations']['article_seo_meta'][0]['id'])->update($seoCopy);
        }
        $this->material->recordPublished($article, $revision, now());
    }

    private function page(array $row, array $saved, PromotionContext $context): void
    {
        $page = ContentPage::query()->withoutGlobalScopes()->findOrFail($saved['values']['id']);
        $page->forceFill($row['snapshot'] + ['content_html' => '']);
        $page->headings_json = preg_match_all('/^## (.+)$/m', $page->content_md, $matches) ? $matches[1] : [];
        $this->pageGate->assertPasses($page);
        $hash = $page->freshSourceVersionHash();
        $translatedHash = $page->translated_from_version_hash;
        if ($page->source_content_id) {
            $source = ContentPage::query()->withoutGlobalScopes()->findOrFail($page->source_content_id);
            if ($source->org_id !== $page->org_id || $source->translation_group_id !== $page->translation_group_id || $source->locale !== $page->source_locale) {
                throw new DomainException('public_content_53_page_source_identity');
            }
            $translatedHash = $source->source_version_hash;
        }
        $revision = CmsTranslationRevision::query()->create([
            'org_id' => 0, 'content_type' => 'content_page', 'content_id' => $page->id,
            'source_content_id' => $page->source_content_id, 'translation_group_id' => $page->translation_group_id,
            'locale' => $page->locale, 'source_locale' => $page->source_locale,
            'revision_number' => (int) CmsTranslationRevision::query()->where('content_type', 'content_page')->where('content_id', $page->id)->max('revision_number') + 1,
            'revision_status' => CmsTranslationRevision::STATUS_PUBLISHED,
            'source_version_hash' => $hash, 'translated_from_version_hash' => $translatedHash,
            'payload_json' => $this->pages->snapshotPayload($page), 'supersedes_revision_id' => $page->published_revision_id,
            'authority_asset_key' => $row['page_id'].':'.$context->sourceCommit, 'authority_source_package' => PublicContent53Package::PACKAGE,
            'authority_source_hash' => $this->states->hash($row['snapshot']), 'authority_package_sha256' => $context->packageSha256,
            'approved_at' => now(), 'published_at' => now(),
        ]);
        if ($page->working_revision_id === $page->published_revision_id) {
            $page->working_revision_id = $revision->id;
        }
        $page->published_revision_id = $revision->id;
        $page->source_version_hash = $hash;
        $page->translated_from_version_hash = $translatedHash;
        $page->saveQuietly();
    }

    private function surface(array $row, array $saved): void
    {
        $copy = $row['snapshot'];
        unset($copy['block_copy']);
        LandingSurface::query()->withoutGlobalScopes()->findOrFail($saved['values']['id'])->forceFill($copy)->saveQuietly();
        foreach (PublicContent53Package::nativeBlocks($row, true) ?? $row['snapshot']['block_copy'] ?? [] as $key => $payload) {
            DB::table('page_blocks')->where('landing_surface_id', $saved['values']['id'])->where('block_key', $key)
                ->update(['payload_json' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
        }
    }

    private function topic(array $row, array $saved, PromotionContext $context): void
    {
        $candidate = $row['snapshot'];
        $id = $saved['values']['id'];
        DB::table('topic_profiles')->where('id', $id)->update(array_intersect_key($candidate, array_flip(['title', 'subtitle', 'excerpt'])));
        foreach ($candidate['sections'] as $section) {
            $matches = array_values(array_filter($saved['relations']['topic_profile_sections'], static fn (array $s): bool => $s['section_key'] === $section['section_key']));
            if (count($matches) !== 1) {
                throw new DomainException('public_content_53_topic_section_identity');
            }
            DB::table('topic_profile_sections')->where('id', $matches[0]['id'])->update(['title' => $section['title'], 'body_md' => $section['body_md']]);
        }
        foreach ($candidate['entry_groups'] as $entries) {
            foreach ($entries as $entry) {
                $matches = array_values(array_filter($saved['relations']['topic_profile_entries'], static fn (array $e): bool => $e['entry_type'] === $entry['entry_type'] && $e['group_key'] === $entry['group_key'] && $e['target_key'] === $entry['target_key']));
                if (count($matches) !== 1) {
                    throw new DomainException('public_content_53_topic_entry_identity');
                }
                // Preserve derived source excerpts unless this package actually edits one.
                $beforeEntries = $row['before']['entry_groups'][$entry['group_key']];
                $previous = array_values(array_filter($beforeEntries, static fn (array $e): bool => $e['target_key'] === $entry['target_key'] && $e['entry_type'] === $entry['entry_type']));
                if ($previous[0]['excerpt'] !== $entry['excerpt']) {
                    DB::table('topic_profile_entries')->where('id', $matches[0]['id'])->update(['excerpt_override' => $entry['excerpt']]);
                }
            }
        }
        if (count($saved['relations']['topic_profile_seo_meta']) !== 1) {
            throw new DomainException('public_content_53_topic_seo_identity');
        }
        DB::table('topic_profile_seo_meta')->where('id', $saved['relations']['topic_profile_seo_meta'][0]['id'])->update(['seo_title' => $candidate['seo_text']['title'], 'seo_description' => $candidate['seo_text']['description']]);
        TopicProfileRevision::query()->create([
            'profile_id' => $id, 'revision_no' => (int) TopicProfileRevision::query()->where('profile_id', $id)->max('revision_no') + 1,
            'authority_asset_key' => $row['page_id'].':'.$context->sourceCommit, 'source_package' => PublicContent53Package::PACKAGE,
            'source_hash' => $this->states->hash($candidate), 'authority_package_sha256' => $context->packageSha256,
            'snapshot_json' => $candidate, 'workflow_state' => 'approved_exact_package', 'created_at' => now(),
        ]);
    }

    private function assertContext(PromotionContext $context): void
    {
        if (DB::transactionLevel() < 1 || $context->lane !== 'W3' || $context->subscope !== 'PUBLIC-CONTENT-53'
            || $context->expectedRowCount !== count($this->package->read(base_path(), $context->packageSha256, (string) config('content_promotion.public_content_53_environment', 'production'))['candidates']) || realpath($context->packageDirectory) !== realpath(base_path(PublicContent53Package::PACKAGE))) {
            throw new DomainException('public_content_53_writer_context_invalid');
        }
    }

    private function restoreValues(string $table, array $values): void
    {
        $id = $values['id'];
        unset($values['id']);
        DB::table($table)->where('id', $id)->update($values);
    }
}
