<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Events\PublicAuthorityChanged;
use App\Models\AdminUser;
use App\Models\Article;
use App\Models\ArticleSeoMeta;
use App\Models\ScaleRegistry;
use App\Services\Audit\AuditLogger;
use App\Services\Cms\ArticlePublicListReadCache;
use App\Services\Cms\ArticlePublishedProvenanceBinder;
use App\Services\Cms\ArticleReviewedCounterpartService;
use App\Services\Cms\ArticleSeoGateRollout;
use App\Services\Cms\ArticleSeoService;
use App\Services\Cms\CmsEditorialReviewAttestationService;
use App\Support\ArticleBrandByline;
use App\Support\ArticleSourceTargetSnapshot;
use App\Support\CanonicalTranslationPayloadHash as Hash;
use App\Support\Rbac\PermissionNames;
use App\Support\SchemaBaseline;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/** Existing public metadata only; does not approve, publish or modify a text revision.
 * @review-surface article
 * @review-surface article_translation_revision
 */
final class UpdateArticlePublicReaderMetadata extends Command
{
    protected $signature = 'articles:update-public-reader-metadata
        {--file= : Locked native article/SEO metadata package}
        {--sha256= : Exact package bytes SHA-256}
        {--execute : Default is strictly read-only}
        {--admin-user-id= : Active operator with publish permission}
        {--deployed-sha= : Exact active production revision}
        {--confirm= : Exact package bytes SHA-256 for execute}
        {--article-15-visible-faq-body-sha256= : Reserved Article 15 exact reviewed published body for FAQ-only reconciliation}';

    protected $description = 'Merge bounded editorial byline, FAQ, cover alt, reading time and test entry metadata while preserving content, history, pointers and eligibility.';

    /** @return array<string,mixed> */
    public static function state(Article $article, bool $lock = false): array
    {
        $query = ArticleSeoMeta::withoutGlobalScopes()->where('article_id', $article->id)->orderBy('id');
        $seo = ($lock ? $query->lockForUpdate() : $query)->get();
        if ($seo->count() !== 1 || (int) $seo[0]->org_id !== 0 || $seo[0]->locale !== $article->locale) {
            throw new RuntimeException('existing_native_seo_row_required');
        }
        $article->setRelation('seoMeta', $seo[0]);

        return ['article' => $article->getAttributes(), 'seo' => $seo[0]->getAttributes(),
            'history' => ArticleSourceTargetSnapshot::sourceRevisions($article, [], $lock)];
    }

    public function handle(AuditLogger $logger, ArticlePublicListReadCache $listCache): int
    {
        $execute = (bool) $this->option('execute');
        $guard = auth((string) config('admin.guard', 'admin'));
        $oldActor = $guard->user();
        try {
            $file = (string) $this->option('file');
            $sha = (string) $this->option('sha256');
            if (! is_file($file) || is_link($file) || preg_match('/\A[a-f0-9]{64}\z/', $sha) !== 1) {
                throw new RuntimeException('package_required');
            }
            $bytes = file_get_contents($file);
            if ($bytes === false || ! hash_equals($sha, hash('sha256', $bytes))) {
                throw new RuntimeException('package_bytes_drift');
            }
            $p = json_decode($bytes, true, 64, JSON_THROW_ON_ERROR);
            if (($p['schema'] ?? null) !== 'article_public_reader_metadata.v1') {
                throw new RuntimeException('package_schema_invalid');
            }
            if ($execute) {
                if (! hash_equals($sha, (string) $this->option('confirm')) || ! SchemaBaseline::hasTable('audit_logs')) {
                    throw new RuntimeException('execute_confirmation_or_audit_missing');
                }
                if (app()->environment('production')) {
                    $release = dirname(base_path()).'/REVISION';
                    $expected = (string) $this->option('deployed-sha');
                    if (preg_match('/\A[a-f0-9]{40}\z/', $expected) !== 1 || ! is_file($release)
                        || ! hash_equals($expected, trim((string) file_get_contents($release)))) {
                        throw new RuntimeException('production_release_drift');
                    }
                }
                $actor = AdminUser::query()->find((int) $this->option('admin-user-id'));
                if (! $actor instanceof AdminUser || (int) $actor->is_active !== 1 || $actor->locked_until?->isFuture()
                    || ! ($actor->hasPermission(PermissionNames::ADMIN_OWNER) || $actor->hasPermission(PermissionNames::ADMIN_CONTENT_PUBLISH))) {
                    throw new RuntimeException('operator_publish_permission_required');
                }
            }
            $reservedFaqHash = $this->option('article-15-visible-faq-body-sha256');
            $operation = function () use ($p, $sha, $execute, $logger, $reservedFaqHash): array {
                $query = Article::withoutGlobalScopes()->publiclyReadable()->whereKey((int) data_get($p, 'identity.id'))->whereNull('deleted_at');
                $article = ($execute ? $query->lockForUpdate() : $query)->first();
                if (! $article instanceof Article || (int) $article->org_id !== 0 || ((int) $article->id === 15 && $reservedFaqHash === null)
                    || $article->status !== 'published' || ! $article->is_public || ! $article->published_revision_id) {
                    throw new RuntimeException('ordinary_existing_public_article_required');
                }
                foreach (['id', 'org_id', 'slug', 'locale', 'published_revision_id', 'working_revision_id'] as $key) {
                    if ($article->getAttribute($key) !== data_get($p, 'identity.'.$key)) {
                        throw new RuntimeException('identity_or_pointer_drift');
                    }
                }
                $before = self::state($article, $execute);
                if (! hash_equals(Hash::hash($before), (string) ($p['before_sha256'] ?? ''))) {
                    throw new RuntimeException('before_state_drift');
                }
                $schema = data_get($p, 'candidate.schema_json');
                if ($schema !== null && ! is_array($schema)) {
                    throw new RuntimeException('candidate_schema_invalid');
                }
                $oldSchema = $article->seoMeta->schema_json;
                $oldTop = is_array($oldSchema) ? $oldSchema : [];
                $newTop = is_array($schema) ? $schema : [];
                $oldMetadata = array_replace_recursive((array) data_get($article->cover_image_variants, 'editorial_package_v1', []),
                    (array) ($oldTop['editorial_package_v1'] ?? []));
                $newMetadata = array_replace_recursive((array) data_get($article->cover_image_variants, 'editorial_package_v1', []),
                    (array) ($newTop['editorial_package_v1'] ?? []));
                unset($oldTop['editorial_package_v1'], $newTop['editorial_package_v1']);
                $protectedOld = $oldMetadata;
                $protectedNew = $newMetadata;
                foreach (['answer_surface_policy', 'answer_surface_visibility', 'answer_surface_v1'] as $field) {
                    unset($protectedOld[$field], $protectedNew[$field]);
                }
                if (Hash::hash($oldTop) !== Hash::hash($newTop) || Hash::hash($protectedOld) !== Hash::hash($protectedNew)) {
                    throw new RuntimeException('protected_metadata_changed');
                }
                $oldAnswer = (array) ($oldMetadata['answer_surface_v1'] ?? []);
                $newAnswer = (array) ($newMetadata['answer_surface_v1'] ?? []);
                $items = data_get($schema, 'editorial_package_v1.answer_surface_v1.faq_items', $newAnswer['faq_items'] ?? []);
                $oldItems = data_get($oldSchema, 'editorial_package_v1.answer_surface_v1.faq_items', $oldAnswer['faq_items'] ?? []);
                unset($oldAnswer['faq_items'], $newAnswer['faq_items']);
                if (Hash::hash($oldAnswer) !== Hash::hash($newAnswer) || ! is_array($items) || ! array_is_list($items)
                    || ! is_array($oldItems) || ! array_is_list($oldItems)) {
                    throw new RuntimeException('ordinary_faq_scope_invalid');
                }
                $hasExistingItemMetadata = collect($oldItems)->contains(static fn ($item): bool => is_array($item)
                    && array_diff(array_keys($item), ['key', 'id', 'question', 'answer', 'q', 'a']) !== []);
                $longFaqAnswerUpdate = (max(count($items), count($oldItems)) > 6 || $hasExistingItemMetadata)
                    && Hash::hash($items) !== Hash::hash($oldItems);
                if ($longFaqAnswerUpdate && (! $this->preservesExistingFaqInventory($oldItems, $items)
                    || ($oldMetadata['answer_surface_policy'] ?? null) !== ($newMetadata['answer_surface_policy'] ?? null)
                    || ($oldMetadata['answer_surface_visibility'] ?? null) !== ($newMetadata['answer_surface_visibility'] ?? null)
                    || (array) data_get($p, 'candidate.article_fields', []) !== [])) {
                    throw new RuntimeException('ordinary_faq_scope_invalid');
                }
                if (($oldMetadata['answer_surface_visibility'] ?? null) === 'disabled'
                    && ($newMetadata['answer_surface_visibility'] ?? null) !== 'disabled') {
                    throw new RuntimeException('disabled_surface_hold_preserved');
                }
                foreach ($items as $item) {
                    if (! is_array($item) || (! $longFaqAnswerUpdate && array_diff(array_keys($item), ['key', 'id', 'question', 'answer', 'q', 'a']) !== [])
                        || ($longFaqAnswerUpdate && (! is_string($item['question'] ?? $item['q'] ?? null)
                            || ! is_string($item['answer'] ?? $item['a'] ?? null)))
                        || trim((string) ($item['question'] ?? $item['q'] ?? '')) === ''
                        || trim((string) ($item['answer'] ?? $item['a'] ?? '')) === ''
                        || ($longFaqAnswerUpdate && mb_strlen($item['answer'] ?? $item['a']) > 10000)) {
                        throw new RuntimeException('visible_faq_item_invalid');
                    }
                }
                $fields = (array) data_get($p, 'candidate.article_fields', []);
                if (array_diff(array_keys($fields), ['author_name', 'cover_image_alt', 'related_test_slug', 'reading_minutes']) !== []) {
                    throw new RuntimeException('article_metadata_scope_invalid');
                }
                foreach ($fields as $key => $value) {
                    if ($key === 'reading_minutes') {
                        if ($value !== null && (! is_int($value) || $value < 1 || $value > 1440)) {
                            throw new RuntimeException('article_metadata_value_invalid');
                        }

                        continue;
                    }
                    if (! is_string($value) || trim($value) === '' || ($key === 'related_test_slug' && preg_match('/\A[a-z0-9][a-z0-9-]*\z/', $value) !== 1)) {
                        throw new RuntimeException('article_metadata_value_invalid');
                    }
                    if ($key === 'author_name' && $value !== ArticleBrandByline::editorialName((string) $article->locale)) {
                        throw new RuntimeException('localized_editorial_author_required');
                    }
                    if ($key === 'related_test_slug' && ! ScaleRegistry::withoutGlobalScopes()->where('org_id', 0)
                        ->where('is_active', true)->where('is_public', true)->where('primary_slug', $value)->exists()) {
                        throw new RuntimeException('canonical_public_test_required');
                    }
                }
                if ($reservedFaqHash !== null) {
                    $this->assertReservedVisibleFaq($article, $reservedFaqHash, $items, $fields, $oldMetadata, $newMetadata, $p['candidate']);
                }
                $provenancePlan = null;
                if (array_key_exists('published_provenance', $p['candidate'] ?? [])) {
                    if ($fields !== [] || ! Hash::sameValue($oldSchema, $schema)
                        || ! is_array($p['candidate']['published_provenance'])) {
                        throw new RuntimeException('published_provenance_separate_scope_required');
                    }
                    $provenancePlan = app(ArticlePublishedProvenanceBinder::class)->plan(
                        $article, $p['candidate']['published_provenance'], $execute);
                }
                if (! $execute) {
                    $preview = ['article_id' => $article->id, 'readonly' => true, 'faq_count' => count($items)];
                    if ($provenancePlan !== null) {
                        $preview['candidate_author_name'] = $article->author_name;
                        $preview['candidate_jsonld'] = $provenancePlan['jsonld'];
                        $preview['citation_count'] = count($provenancePlan['record']['citations']);
                    }
                    if (array_key_exists('author_name', $fields)) {
                        $candidate = clone $article;
                        $candidate->author_name = $fields['author_name'];
                        $preview['candidate_author_name'] = $candidate->author_name;
                        $preview['candidate_jsonld'] = app(ArticleSeoService::class)->generateJsonLd($candidate);
                    }

                    return $preview;
                }
                $counterparts = app(ArticleReviewedCounterpartService::class);
                $pair = $provenancePlan !== null && $counterparts->binding($article) !== null
                    ? $counterparts->lockForRevisionPublication($article) : null;
                $seo = $article->seoMeta;
                $seo->schema_json = $schema;
                $seo->save();
                if ($fields !== []) {
                    // Match the existing metadata updater: text provenance is immutable here.
                    $article->forceFill($fields)->saveQuietly();
                }
                if ($provenancePlan !== null) {
                    app(ArticlePublishedProvenanceBinder::class)->apply($provenancePlan);
                    $rollout = app(ArticleSeoGateRollout::class)->run([
                        'article_ids' => (string) $article->id, 'expected_slugs' => $article->slug,
                        'translation_group_id' => $article->translation_group_id, 'execute' => true,
                        'enable_article_schema' => true, 'enable_breadcrumb_schema' => true, 'hold_faq_schema' => true,
                        'no_publish' => true, 'no_search' => true, 'no_sitemap_llms_change' => true,
                        'no_content_change' => true, 'no_revalidation' => true,
                    ], false);
                    if (! ($rollout['ok'] ?? false)) {
                        throw new RuntimeException('published_provenance_schema_gate_failed');
                    }
                    $schema['editorial_package_v1']['article_schema_enabled'] = true;
                    $schema['editorial_package_v1']['breadcrumb_schema_enabled'] = true;
                    $schema['editorial_package_v1']['faq_schema_enabled'] = false;
                    unset($schema['editorial_package_v1']['schema_hold']);
                }
                $article->refresh();
                $after = self::state($article, true);
                $expected = $before;
                if ($provenancePlan !== null) {
                    // The binder verifies every selected revision field except the two additive metadata keys.
                    // All other historical revisions remain protected by the original full-state guard.
                    $withoutSelected = fn (array $history): array => array_values(array_filter($history,
                        fn (array $row): bool => $row['revision_id'] !== (int) $article->published_revision_id));
                    $expected['history'] = $withoutSelected($expected['history']);
                    $after['history'] = $withoutSelected($after['history']);
                }
                foreach ($fields as $key => $value) {
                    $expected['article'][$key] = $value;
                }
                // Compare decoded JSON separately: database serialization is driver-specific.
                foreach (['updated_at'] as $key) {
                    unset($expected['article'][$key], $after['article'][$key], $expected['seo'][$key], $after['seo'][$key]);
                }
                unset($expected['seo']['schema_json'], $after['seo']['schema_json']);
                if (Hash::hash($expected) !== Hash::hash($after) || Hash::hash($article->seoMeta->schema_json) !== Hash::hash($schema)) {
                    throw new RuntimeException('metadata_readback_failed');
                }
                if ($pair !== null) {
                    $counterparts->rebindAfterRevisionPublication($article, $pair);
                }
                $logger->log(Request::create('/console/articles/update-public-reader-metadata', 'POST'),
                    'article_public_reader_metadata_updated', 'article', (string) $article->id,
                    ['package_sha256' => $sha, 'before_sha256' => Hash::hash($before),
                        'before_schema_json' => $oldSchema, 'before_article_fields' => array_intersect_key($before['article'], $fields),
                        'actor' => 'delegated_cli', 'authorized_operator_id' => (int) $this->option('admin-user-id'),
                        ...($provenancePlan !== null ? ['published_provenance_binding' => $provenancePlan['record'],
                            'before_revision_metadata' => $provenancePlan['before_metadata'],
                            'after_provenance_sha256' => Hash::hash($provenancePlan['metadata'])] : []),
                        'editorial_attestation_created' => false], 'Operator-authorized native reader metadata update');
                event(new PublicAuthorityChanged('article', (string) $article->id, (string) $article->locale,
                    Hash::hash(self::state($article)), 'authority_revision'));

                return ['article_id' => $article->id, 'readonly' => false, 'readback_passed' => true, 'faq_count' => count($items),
                    'author_changed' => array_key_exists('author_name', $fields) && $fields['author_name'] !== ($before['article']['author_name'] ?? null)];
            };
            $result = $execute ? DB::transaction($operation) : $operation();
            if ($execute && ($result['author_changed'] ?? false)) {
                $listCache->invalidate();
            }
            unset($result['author_changed']);
            $this->line(json_encode(['ok' => true, ...$result], JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (Throwable $exception) {
            $error = $exception instanceof RuntimeException && preg_match('/\A[a-z_]+\z/', $exception->getMessage()) ? $exception->getMessage() : 'native_metadata_update_failed';
            $this->line(json_encode(['ok' => false, 'readonly' => ! $execute, 'error' => $error], JSON_THROW_ON_ERROR));

            return self::FAILURE;
        } finally {
            if ($execute) {
                $guard->forgetUser();
                if ($oldActor !== null) {
                    $guard->setUser($oldActor);
                }
            }
        }
    }

    private function assertReservedVisibleFaq(
        Article $article, mixed $bodySha, array $items, array $fields,
        array $oldMetadata, array $newMetadata, array $candidate,
    ): void {
        $revision = $article->publishedRevision;
        if ((int) $article->id !== 15 || $article->slug !== 'how-personality-shapes-attitude-toward-ai'
            || $article->locale !== 'zh-CN' || $article->working_revision_id !== $article->published_revision_id
            || $fields !== [] || array_diff(array_keys($candidate), ['article_fields', 'schema_json']) !== []
            || ! is_string($bodySha) || preg_match('/\A[a-f0-9]{64}\z/', $bodySha) !== 1
            || $revision === null || $revision->revision_status !== 'published'
            || $revision->article_id !== $article->id || $revision->locale !== $article->locale
            || ! hash_equals(hash('sha256', (string) $revision->getRawOriginal('content_md')), $bodySha)
            || ! app(CmsEditorialReviewAttestationService::class)->hasFormalArticleApproval($article, $revision)
            || ($oldMetadata['answer_surface_policy'] ?? null) !== ($newMetadata['answer_surface_policy'] ?? null)
            || ($oldMetadata['answer_surface_visibility'] ?? null) !== ($newMetadata['answer_surface_visibility'] ?? null)
            || ($newMetadata['answer_surface_policy'] ?? null) !== 'editor_supplied'
            || ! in_array($newMetadata['answer_surface_visibility'] ?? null, ['visible', 'public', 'body_faq_section'], true)
            || count($items) < 1 || count($items) > 6) {
            throw new RuntimeException('article_fifteen_visible_faq_scope_invalid');
        }

        $body = str_replace(["\r\n", "\r"], "\n", (string) $revision->getRawOriginal('content_md'));
        if (preg_match_all('/^## 常见问题[^\n]*\n([\s\S]*?)(?=^## |^:::|\z)/m', $body, $sections) !== 1) {
            throw new RuntimeException('article_fifteen_visible_faq_section_invalid');
        }
        $parts = preg_split('/^### ([^\n]+)\n/m', $sections[1][0], -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false || trim((string) array_shift($parts)) !== '' || count($parts) !== count($items) * 2) {
            throw new RuntimeException('article_fifteen_visible_faq_parity_failed');
        }
        $visible = [];
        foreach (array_chunk($parts, 2) as [$question, $answer]) {
            $question = trim($question);
            $answer = preg_replace('/\s+/u', ' ', trim($answer)) ?? '';
            if ($question === '' || $answer === '' || isset($visible[$question])) {
                throw new RuntimeException('article_fifteen_visible_faq_parity_failed');
            }
            $visible[$question] = $answer;
        }
        $expected = array_map(static fn ($question, $answer): array => ['question' => $question, 'answer' => $answer],
            array_keys($visible), array_values($visible));
        if (! Hash::sameValue($expected, $items)) {
            throw new RuntimeException('article_fifteen_visible_faq_parity_failed');
        }
    }

    /** Existing longer FAQ inventories may change answers without adding, removing, or moving questions. */
    private function preservesExistingFaqInventory(array $before, array $after): bool
    {
        if (count($before) !== count($after) || count($after) > 9) {
            return false;
        }

        foreach ($before as $index => $item) {
            if (! is_array($item) || ! is_array($after[$index])) {
                return false;
            }
            $candidate = $after[$index];
            $answerKey = array_key_exists('answer', $item) ? 'answer' : 'a';
            unset($item[$answerKey], $candidate[$answerKey]);
            if (Hash::hash($item) !== Hash::hash($candidate)) {
                return false;
            }
        }

        return true;
    }
}
