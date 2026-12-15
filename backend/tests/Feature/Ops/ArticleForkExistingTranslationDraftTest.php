<?php

declare(strict_types=1);

namespace Tests\Feature\Ops;

use App\Console\Commands\ArticleForkExistingTranslationDraft;
use App\Console\Commands\ArticleForkPrivateTranslationLinks as Locks;
use App\Models\Article;
use App\Models\ArticleSeoMeta;
use App\Models\ArticleTranslationRevision;
use App\Models\AuditLog;
use App\Services\Audit\AuditLogger;
use App\Support\ArticleSourceTargetSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

final class ArticleForkExistingTranslationDraftTest extends TestCase
{
    use RefreshDatabase;

    private static function readerPublishedPairs(): array
    {
        return [[59, 199], [136, 204], [150, 238], [155, 215]];
    }

    public static function existingAndStalePairs(): array
    {
        return [...array_map(static fn (array $pair): array => [...$pair, false], self::readerPublishedPairs()), ...array_map(static fn (array $pair): array => [...$pair, false, true], self::readerPublishedPairs()), ...array_map(static fn (array $pair): array => [...$pair, false, true], self::cms5RebasePairs()), ...array_map(static fn (array $pair): array => [...$pair, false, true], self::cms2RebasePairs()), [3, 188, false], [11, 26, false], [4, 191, false], [4, 191, true], [12, 27, true], [13, 29, true], [14, 28, true], [15, 24, true], [16, 25, true], [10, 202, false, true], [40, 41, false, true], [40, 41, false, true, true], [8, 200, false], [46, 47, false], [48, 49, false], [58, 192, false], [1, 186, false], [162, 222, false], [184, 253, false]];
    }

    #[DataProvider('existingAndStalePairs')]
    public function test_read_fork_restore_preserve_public_projection_and_history(int $sourceId, int $targetId, bool $privateSourceDraft, bool $privateTargetDraft = false, bool $independent = false): void
    {
        [$s,$t,$old] = $this->pair($sourceId, $targetId);
        if ($privateSourceDraft) {
            $draft = $s->publishedRevision->replicate();
            $draft->forceFill(['revision_number' => 2, 'revision_status' => 'draft', 'content_md' => 'Unpublished source edit.'])->save();
            $s->forceFill(['working_revision_id' => $draft->id])->saveQuietly();
        }
        if ($sourceId >= 12 && $sourceId <= 16) {
            $s->publishedRevision->forceFill(['source_version_hash' => str_repeat('e', 64)])->saveQuietly();
        }
        $publishedId = (int) $old->id;
        if ($privateTargetDraft) {
            $old = $this->privateWorkingDraft($t, $old);
        }
        if ($independent) {
            $old->forceFill(['source_version_hash' => $s->source_version_hash, 'translated_from_version_hash' => $s->source_version_hash])->saveQuietly();
        }
        // Build the lock from persisted values after all draft and revision writes.
        $s->refresh();
        $t->refresh();
        $initialCount = ArticleTranslationRevision::count();
        [$file,$sha] = $this->package($s, $t, $independent);
        try {
            $source = Locks::sourceHash($s);
            $target = Locks::targetHash($s);
            $row = $t->getAttributes();
            $history = ArticleSourceTargetSnapshot::sourceRevisions($t);
            $seo = $t->seoMeta->getAttributes();
            $this->assertSame(0, $this->callCommand($file, $sha), Artisan::output());
            $this->assertSame(0, $this->callCommand($file, $sha), Artisan::output());
            $this->assertSame($target, Locks::targetHash($s));
            $this->assertSame($initialCount, ArticleTranslationRevision::count());
            $this->assertSame(0, AuditLog::count());
            $this->assertSame(0, $this->callCommand($file, $sha, $this->execute($sha, 0, $targetId)));
            $result = json_decode(Artisan::output(), true);
            $new = ArticleTranslationRevision::findOrFail($result['after']['new_revision_id']);
            $this->assertSame($initialCount + 1, ArticleTranslationRevision::count());
            $this->assertSame($history, ArticleSourceTargetSnapshot::sourceRevisions($t, [(int) $new->id]));
            $this->assertSame($source, Locks::sourceHash($s->fresh()));
            $this->assertSame($seo, $t->fresh()->seoMeta->getAttributes());
            $after = $t->fresh()->getAttributes();
            foreach (['working_revision_id', 'updated_at'] as $key) {
                unset($row[$key],$after[$key]);
            }$this->assertSame($row, $after);
            $this->assertSame((int) $old->id, $new->supersedes_revision_id);
            $this->assertSame('machine_draft', $new->revision_status);
            $this->assertSame($s->source_version_hash, $new->translated_from_version_hash);
            if ($independent) {
                $this->assertSame($old->translated_from_version_hash, $new->translated_from_version_hash);
                $this->assertSame('published_english_editorial_adaptation', $new->authority_metadata_json['draft_origin']);
                $this->assertSame($publishedId, $new->authority_metadata_json['adapted_from_revision_id']);
                $this->assertSame('pending', $new->authority_metadata_json['source_fidelity_review_state']);
            } else {
                $this->assertNotSame($old->translated_from_version_hash, $new->translated_from_version_hash);
            }
            $this->assertSame('Fresh complete candidate.', $new->content_md);
            $this->assertSame($source, $new->authority_metadata_json['source_snapshot_hash']);
            $this->assertSame($s->publishedRevision->source_version_hash, $new->authority_metadata_json['source_published_version_hash']);
            $this->assertSame(! in_array($sourceId, [12, 13, 14, 15, 16], true), $new->authority_metadata_json['source_published_hash_matches_current']);
            foreach (['reviewed_by', 'reviewed_at', 'approved_at', 'published_at', 'authority_source_hash', 'authority_package_sha256'] as $key) {
                $this->assertNull($new->$key, $key);
            }
            $audit = $result['after']['audit_id'];
            $this->assertFalse(AuditLog::findOrFail($audit)->meta_json['human_review_completed']);
            $this->assertSame(1, $this->callCommand($file, $sha));
            $fork = Locks::targetHash($s);
            $this->assertSame(0, $this->callCommand($file, $sha, ['--restore-audit-id' => $audit]));
            $this->assertSame($fork, Locks::targetHash($s));
            $this->assertSame(0, $this->callCommand($file, $sha, $this->execute($sha, $audit, $targetId)));
            $this->assertSame((int) $old->id, (int) $t->fresh()->working_revision_id);
            $this->assertSame($publishedId, (int) $t->fresh()->published_revision_id);
            $this->assertSame('archived', $new->fresh()->revision_status);
            $this->assertSame($history, ArticleSourceTargetSnapshot::sourceRevisions($t, [(int) $new->id]));
            $this->assertSame(2, AuditLog::count());
            $this->assertSame($source, Locks::sourceHash($s->fresh()));
        } finally {
            unlink($file);
        }
    }

    public function test_unscoped_legacy_source_hash_is_rejected_without_writes(): void
    {
        [$s,$t] = $this->pair();
        $s->publishedRevision->forceFill(['source_version_hash' => str_repeat('e', 64)])->saveQuietly();
        [$file,$sha] = $this->package($s, $t);
        try {
            $before = Locks::targetHash($s);
            $this->assertSame(1, $this->callCommand($file, $sha));
            $this->assertSame($before, Locks::targetHash($s));
            $this->assertSame(2, ArticleTranslationRevision::count());
            $this->assertSame(0, AuditLog::count());
        } finally {
            unlink($file);
        }
    }

    public function test_bad_package_confirmation_copy_and_source_fields_are_no_write(): void
    {
        [$s,$t] = $this->pair();
        [$file,$sha] = $this->package($s, $t);
        try {
            $before = Locks::targetHash($s);
            $this->assertSame(1, $this->callCommand($file, str_repeat('a', 64)));
            $this->assertSame(1, $this->callCommand($file, $sha, ['--execute' => true, '--confirm' => 'wrong']));
            $p = json_decode(file_get_contents($file), true);
            foreach ([['source_id' => 3], ['source_fields_sha256' => [...$p['source_fields_sha256'], 'content_md' => str_repeat('a', 64)]], ['translation' => [...$p['translation'], 'seo_title' => str_repeat('x', 61)]], ['translation' => [...$p['translation'], 'content_md' => 'English __FM_TOKEN_0001__']], ['translation' => [...$p['translation'], 'content_md' => '中文']], ['extra' => true]] as $change) {
                file_put_contents($file, json_encode([...$p, ...$change]));
                $this->assertSame(1, $this->callCommand($file, hash_file('sha256', $file)));
                $this->assertSame($before, Locks::targetHash($s));
            }
            $this->assertSame(0, AuditLog::count());
        } finally {
            unlink($file);
        }
    }

    public function test_audit_failure_rolls_back_and_concurrent_seo_change_is_rejected(): void
    {
        [$s,$t] = $this->pair();
        [$file,$sha] = $this->package($s, $t);
        try {
            $this->mock(AuditLogger::class)->shouldReceive('log')->once()->andThrow(new RuntimeException('audit failed'));
            $before = Locks::targetHash($s);
            $this->assertSame(1, $this->callCommand($file, $sha, $this->execute($sha)));
            $this->assertSame($before, Locks::targetHash($s));
            ArticleSeoMeta::where('article_id', $t->id)->update(['seo_title' => 'Concurrent SEO']);
            $before = Locks::targetHash($s);
            $this->assertSame(1, $this->callCommand($file, $sha, $this->execute($sha)));
            $this->assertSame($before, Locks::targetHash($s));
            $this->assertSame(2, ArticleTranslationRevision::count());
            $this->assertSame(0, AuditLog::count());
        } finally {
            unlink($file);
        }
    }

    public function test_restore_refuses_historical_drift_and_reviewed_draft(): void
    {
        [$s,$t,$old] = $this->pair();
        [$file,$sha] = $this->package($s, $t);
        try {
            $this->assertSame(0, $this->callCommand($file, $sha, $this->execute($sha)));
            $r = json_decode(Artisan::output(), true);
            $new = $t->fresh()->workingRevision;
            $old->forceFill(['excerpt' => 'Old edit'])->saveQuietly();
            $before = Locks::targetHash($s);
            $this->assertSame(1, $this->callCommand($file, $sha, $this->execute($sha, $r['after']['audit_id'])));
            $this->assertSame($before, Locks::targetHash($s));
            $new->forceFill(['reviewed_at' => now(), 'revision_status' => 'human_review'])->saveQuietly();
            $this->assertSame(1, $this->callCommand($file, $sha, ['--restore-audit-id' => $r['after']['audit_id']]));
            $this->assertSame((int) $new->id, (int) $t->fresh()->working_revision_id);
            $this->assertSame(1, AuditLog::count());
        } finally {
            unlink($file);
        }
    }

    public function test_source_content_or_published_version_drift_is_rejected(): void
    {
        [$s,$t] = $this->pair();
        [$file,$sha] = $this->package($s, $t);
        try {
            $s->forceFill(['content_md' => 'Changed source body'])->saveQuietly();
            $this->assertSame(1, $this->callCommand($file, $sha));
            [$next,$digest] = $this->package($s->fresh(), $t);
            try {
                $this->assertSame(1, $this->callCommand($next, $digest));
            } finally {
                unlink($next);
            }$this->assertSame(0, AuditLog::count());
        } finally {
            unlink($file);
        }
    }

    public function test_duplicate_english_identity_refuses_fork(): void
    {
        [$s, $t, $old] = $this->pair();
        [$file, $sha] = $this->package($s, $t);
        try {
            Article::forceCreate(['id' => 192, 'org_id' => 0, 'slug' => 'another-slug', 'locale' => 'en',
                'translation_group_id' => $s->translation_group_id, 'source_locale' => 'zh-CN',
                'source_article_id' => $s->id, 'translated_from_article_id' => $s->id,
                'translation_status' => 'machine_draft', 'title' => 'Other candidate', 'content_md' => 'Other private body', 'status' => 'draft']);
            $count = ArticleTranslationRevision::count();
            $this->assertSame(1, $this->callCommand($file, $sha));
            $this->assertSame($count, ArticleTranslationRevision::count());
            $this->assertSame(0, AuditLog::count());
            $this->assertSame((int) $old->id, (int) $t->fresh()->working_revision_id);
        } finally {
            unlink($file);
        }
    }

    public static function cms2RebasePairs(): array
    {
        return [[84, 85], [15, 24], [16, 25], [12, 27], [14, 28], [13, 29], [11, 26], [46, 47], [48, 49], [58, 192], [8, 200], [37, 39], [64, 65], [68, 69], [70, 71], [72, 73], [74, 75], [3, 188], [52, 189], [51, 190], [4, 191]];
    }

    public static function cms5RebasePairs(): array
    {
        return ['cms5 source5' => [5, 195], 'cms5 source6' => [6, 196], 'cms5 source7' => [7, 198], 'cms5 source9' => [9, 201], 'cms5 source50' => [50, 197]];
    }

    public static function privateRebasePairs(): array
    {
        return [[10, 202], [40, 41], ...self::cms2RebasePairs(), ...self::cms5RebasePairs()];
    }

    #[DataProvider('privateRebasePairs')]
    public function test_private_rebase_refuses_reviewed_current_or_unscoped_drafts_without_writes(int $sourceId, int $targetId): void
    {
        [$s, $t, $public] = $this->pair($sourceId, $targetId);
        $old = $this->privateWorkingDraft($t, $public);
        foreach ([['reviewed_at' => now()], ['revision_status' => 'human_review'], ['translated_from_version_hash' => $s->source_version_hash]] as $change) {
            $original = $old->getAttributes();
            $old->forceFill($change)->saveQuietly();
            [$file, $sha] = $this->package($s, $t);
            try {
                $before = Locks::targetHash($s);
                $this->assertSame(1, $this->callCommand($file, $sha, $this->execute($sha, 0, $targetId)));
                $this->assertSame($before, Locks::targetHash($s));
                $this->assertSame(0, AuditLog::count());
            } finally {
                unlink($file);
                $old->forceFill($original)->saveQuietly();
            }
        }
        [$file, $sha] = $this->package($s, $t);
        try {
            $p = json_decode(file_get_contents($file), true);
            $outside = $p;
            $outside['source_id'] = 9;
            $outside['target_id'] = 197;
            file_put_contents($file, json_encode($outside));
            $this->assertSame(1, $this->callCommand($file, hash_file('sha256', $file)));
            $this->assertContains('package_invalid', json_decode(Artisan::output(), true)['errors']);
            $p['schema'] = 'fermat_existing_article_translation_draft_v1';
            unset($p['target_published_revision_id']);
            file_put_contents($file, json_encode($p));
            $this->assertSame(1, $this->callCommand($file, hash_file('sha256', $file)));
            $this->assertSame($old->id, $t->fresh()->working_revision_id);
            $this->assertSame($public->id, $t->fresh()->published_revision_id);
        } finally {
            unlink($file);
        }
    }

    public function test_independent_candidate_rejects_tag_drift_without_writes(): void
    {
        [$source, $target, $public] = $this->pair(40, 41);
        $old = $this->privateWorkingDraft($target, $public);
        $old->forceFill(['source_version_hash' => $source->source_version_hash, 'translated_from_version_hash' => $source->source_version_hash])->saveQuietly();
        foreach ([11, 27, 70, 71, 72] as $tagId) {
            DB::table('article_tag_map')->insert(['org_id' => 0, 'article_id' => 41, 'tag_id' => $tagId]);
        }
        [$file, $sha] = $this->package($source, $target, true);
        try {
            $this->assertSame(0, $this->callCommand($file, $sha));
            DB::table('article_tag_map')->where('article_id', 41)->where('tag_id', 72)->delete();
            $before = Locks::targetHash($source);
            $count = ArticleTranslationRevision::count();
            $this->assertSame(1, $this->callCommand($file, $sha, $this->execute($sha, 0, 41)));
            $this->assertContains('published_target_lock_invalid', json_decode(Artisan::output(), true)['errors']);
            $this->assertSame($before, Locks::targetHash($source));
            $this->assertSame($count, ArticleTranslationRevision::count());
            $this->assertSame(0, AuditLog::count());
        } finally {
            unlink($file);
        }
    }

    public function test_independent_current_source_candidate_refuses_public_title_changes(): void
    {
        [$source, $target, $public] = $this->pair(40, 41);
        $old = $this->privateWorkingDraft($target, $public);
        $old->forceFill(['source_version_hash' => $source->source_version_hash, 'translated_from_version_hash' => $source->source_version_hash])->saveQuietly();
        [$file, $sha] = $this->package($source, $target, true);
        try {
            $package = json_decode(file_get_contents($file), true);
            $valid = $package;
            $package['target_tags_sha256'] = str_repeat('a', 64);
            file_put_contents($file, json_encode($package));
            $this->assertSame(1, $this->callCommand($file, hash_file('sha256', $file)));
            $this->assertContains('published_target_lock_invalid', json_decode(Artisan::output(), true)['errors']);
            $package = $valid;
            $package['translation']['title'] = 'Unauthorized changed title';
            file_put_contents($file, json_encode($package));
            $before = Locks::targetHash($source);
            $this->assertSame(1, $this->callCommand($file, hash_file('sha256', $file)));
            $this->assertSame($before, Locks::targetHash($source));
            $this->assertSame(0, AuditLog::count());
            $package['source_id'] = 10;
            $package['target_id'] = 202;
            file_put_contents($file, json_encode($package));
            $this->assertSame(1, $this->callCommand($file, hash_file('sha256', $file)));
            $this->assertContains('package_invalid', json_decode(Artisan::output(), true)['errors']);
        } finally {
            unlink($file);
        }
    }

    private function privateWorkingDraft(Article $target, ArticleTranslationRevision $public): ArticleTranslationRevision
    {
        $draft = $public->replicate();
        $draft->forceFill(['revision_number' => 2, 'revision_status' => 'machine_draft',
            'source_version_hash' => $public->translated_from_version_hash, 'reviewed_by' => null,
            'reviewed_at' => null, 'approved_at' => null, 'published_at' => null,
            'authority_source_hash' => null, 'authority_package_sha256' => null,
            'authority_metadata_json' => ['editorial_review_state' => 'pending']])->save();
        $target->forceFill(['working_revision_id' => $draft->id])->saveQuietly();

        return $draft;
    }

    public static function localizedPairs(): array
    {
        return [[37, 39, true], [40, 41, true], [46, 47, false], [48, 49, false]];
    }

    #[DataProvider('localizedPairs')]
    public function test_localized_pair_rejects_unknown_source_or_target_slug_without_writes(int $sourceId, int $targetId, bool $privateTargetDraft): void
    {
        [$s, $t, $public] = $this->pair($sourceId, $targetId);
        if ($privateTargetDraft) {
            $this->privateWorkingDraft($t, $public);
        }
        foreach ([$s, $t] as $row) {
            $slug = $row->slug;
            $row->forceFill(['slug' => 'unknown-localized-slug'])->saveQuietly();
            [$file, $sha] = $this->package($s->fresh(), $t->fresh());
            try {
                $source = Locks::sourceHash($s->fresh());
                $target = Locks::targetHash($s->fresh());
                $count = ArticleTranslationRevision::count();
                $this->assertSame(1, $this->callCommand($file, $sha));
                $this->assertSame(1, $this->callCommand($file, $sha, $this->execute($sha, 0, $targetId)));
                $this->assertContains('target_identity_invalid', json_decode(Artisan::output(), true)['errors']);
                $this->assertSame($source, Locks::sourceHash($s->fresh()));
                $this->assertSame($target, Locks::targetHash($s->fresh()));
                $this->assertSame($count, ArticleTranslationRevision::count());
                $this->assertSame(0, AuditLog::count());
            } finally {
                unlink($file);
                $row->forceFill(['slug' => $slug])->saveQuietly();
            }
        }
    }

    private function pair(int $sourceId = 4, int $targetId = 191): array
    {
        $s = Article::forceCreate(['id' => $sourceId, 'org_id' => 0, 'slug' => 'existing-test-'.$sourceId, 'locale' => 'zh-CN', 'translation_group_id' => 'existing-test-'.$sourceId, 'source_locale' => 'zh-CN', 'translation_status' => 'source', 'title' => 'Source title', 'excerpt' => 'Source summary', 'content_md' => 'Current source body', 'status' => 'published', 'is_public' => true]);
        $sr = ArticleTranslationRevision::create(['org_id' => 0, 'article_id' => $s->id, 'source_article_id' => $s->id, 'translation_group_id' => $s->translation_group_id, 'locale' => 'zh-CN', 'source_locale' => 'zh-CN', 'revision_number' => 1, 'revision_status' => 'source', 'source_version_hash' => $s->source_version_hash, 'title' => $s->title, 'excerpt' => $s->excerpt, 'content_md' => $s->content_md]);
        $s->forceFill(['working_revision_id' => $sr->id, 'published_revision_id' => $sr->id])->saveQuietly();
        ArticleSeoMeta::create(['org_id' => 0, 'article_id' => $s->id, 'locale' => 'zh-CN', 'seo_title' => 'Source SEO', 'seo_description' => 'Source SEO description']);
        $t = Article::forceCreate(['id' => $targetId, 'org_id' => 0, 'slug' => $s->slug, 'locale' => 'en', 'translation_group_id' => $s->translation_group_id, 'source_locale' => 'zh-CN', 'translation_status' => 'published', 'source_article_id' => $s->id, 'translated_from_article_id' => $s->id, 'translated_from_version_hash' => str_repeat('a', 64), 'title' => 'Old title', 'excerpt' => 'Old summary', 'content_md' => 'Old public body', 'status' => 'published', 'is_public' => true, 'is_indexable' => true, 'sitemap_eligible' => true, 'llms_eligible' => true, 'published_at' => now()]);
        $old = ArticleTranslationRevision::create(['org_id' => 0, 'article_id' => $t->id, 'source_article_id' => $s->id, 'translation_group_id' => $s->translation_group_id, 'locale' => 'en', 'source_locale' => 'zh-CN', 'revision_number' => 1, 'revision_status' => 'published', 'title' => $t->title, 'excerpt' => $t->excerpt, 'content_md' => $t->content_md, 'translated_from_version_hash' => str_repeat('a', 64), 'reviewed_by' => 1, 'reviewed_at' => now(), 'approved_at' => now(), 'published_at' => now(), 'authority_source_hash' => str_repeat('b', 64), 'authority_package_sha256' => str_repeat('c', 64)]);
        $t->forceFill(['working_revision_id' => $old->id, 'published_revision_id' => $old->id])->saveQuietly();
        ArticleSeoMeta::create(['org_id' => 0, 'article_id' => $t->id, 'locale' => 'en', 'seo_title' => 'Public SEO', 'seo_description' => 'Public description', 'is_indexable' => true]);

        $localized = [37 => ['mbti-vs-holland-career-choice', 'mbti-vs-holland-code-career-choice'],
            40 => ['riasec-holland-career-interest-test-explained', 'what-is-riasec-holland-code-career-interest-test'],
            46 => ['career-interest-vs-personality-test-differences', 'career-interest-test-vs-personality-test'],
            48 => ['career-confusion-test-map', 'choose-career-using-personality-tests'],
        ];
        if (isset($localized[$sourceId])) {
            $s->forceFill(['slug' => $localized[$sourceId][0]])->saveQuietly();
            $t->forceFill(['slug' => $localized[$sourceId][1]])->saveQuietly();
        }

        return [$s->fresh(), $t->fresh(), $old->fresh()];
    }

    private function package(Article $s, Article $t, bool $independent = false): array
    {
        $fields = [];
        foreach (['title', 'excerpt', 'content_md', 'seo_title', 'seo_description'] as $k) {
            $fields[$k] = hash('sha256', (string) (in_array($k, ['seo_title', 'seo_description'], true) ? $s->seoMeta?->$k : $s->$k));
        }
        $p = ['schema' => 'fermat_existing_article_translation_draft_v1', 'source_id' => (int) $s->id, 'target_id' => (int) $t->id, 'working_revision_id' => (int) $t->working_revision_id, 'source_published_revision_id' => (int) $s->published_revision_id, 'source_snapshot_hash' => Locks::sourceHash($s), 'target_snapshot_hash' => Locks::targetHash($s), 'source_fields_sha256' => $fields, 'translation' => ['title' => 'Fresh English title', 'excerpt' => 'Fresh summary', 'content_md' => 'Fresh complete candidate.', 'seo_title' => 'Fresh SEO', 'seo_description' => 'Fresh SEO description']];
        if ((int) $t->working_revision_id !== (int) $t->published_revision_id) {
            $p['schema'] = 'fermat_existing_article_translation_rebase_v2';
            $p['target_published_revision_id'] = (int) $t->published_revision_id;
        }
        if ($independent) {
            $p['schema'] = 'fermat_existing_article_translation_independent_v3';
            $p['target_tags_sha256'] = ArticleForkExistingTranslationDraft::targetTagsHash($t);
            foreach (['title', 'excerpt', 'seo_title', 'seo_description'] as $field) {
                $p['translation'][$field] = (string) (in_array($field, ['seo_title', 'seo_description'], true)
                    ? ($t->publishedRevision->$field ?? $t->seoMeta?->$field) : $t->publishedRevision->$field);
            }
        }
        $file = tempnam(sys_get_temp_dir(), 'existing-draft-');
        file_put_contents($file, json_encode($p));

        return [$file, hash_file('sha256', $file)];
    }

    private function execute(string $sha, int $audit = 0, int $targetId = 191): array
    {
        return ['--execute' => true, '--confirm' => sprintf('%s existing Article translation draft for target %d with package %s%s.', $audit ? 'Restore' : 'Fork', $targetId, $sha, $audit ? ' and audit '.$audit : ''), ...$audit ? ['--restore-audit-id' => $audit] : []];
    }

    private function callCommand(string $file, string $sha, array $args = []): int
    {
        return Artisan::call('articles:fork-existing-translation-draft', ['--file' => $file, '--sha256' => $sha, '--json' => true, ...isset($args['--execute']) ? [] : ['--dry-run' => true], ...$args]);
    }
}
