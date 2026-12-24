<?php

declare(strict_types=1);

namespace Tests\Sre;

use PhpParser\Error;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Expression;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class MigrationPurityGateTest extends TestCase
{
    // Only the reviewed, already shipped bytes covered by HistoricalAuthorityMigrationTest.
    private const REVIEWED_DATA_MIGRATIONS = [
        '2026_12_11_210000_grant_scoped_article_publication.php' => '69faec52fd24e20d291ce4a5d52047f456f40a7c157e769e86054a50a8c0ff3f',
        '2026_12_20_163600_sync_iq52_public_search_authority.php' => '882a5cb2378325b3b2390b3f3a6fa6b05598f15369c8aae93ed023c567ab4524',
    ];

    /**
     * @var list<string>
     */
    private const LEGACY_FILE_ALLOWLIST = [
        // ReviewedZhReliabilityIndexabilityMigrationTest covers exact copy/readiness, isolation and atomic audit rollback.
        '2026_10_21_220000_activate_reviewed_zh_reliability_indexability.php',
        // IqArticleHreflangMigrationTest covers pinned bilingual authority, native gates and atomic metadata-only writes.
        '2026_10_15_080000_activate_iq_article_hreflang.php',
        // ReviewedChineseArticleDiscoverabilityMigrationTest covers native review, source locks and metadata-only rollback.
        '2026_10_15_060000_activate_reviewed_c07_c11_chinese_indexability.php',
        // Exact reviewed English259/P853 metadata only; focused test covers approval, source and cache recovery.
        '2026_10_15_091000_activate_reviewed_c07_english_indexability.php',
        // IqEnglishArticleDiscoverabilityMigrationTest covers exact scope, source/review checks and atomic rollback.
        '2026_10_15_030000_activate_iq_english_article_indexability.php',
        '2026_02_13_020000_add_identity_unique_to_idempotency_keys.php',
        '2026_02_14_235000_add_is_active_to_organization_members_table.php',
        '2026_04_23_000100_add_article_translation_contract_v1.php',
        '2026_04_23_010000_create_article_translation_revisions_table.php',
        '2026_04_23_020000_reconcile_article_working_revisions_for_editor_cutover.php',
        '2026_04_23_030000_repair_article_published_revision_pointers.php',
        '2026_04_23_040000_consolidate_article_translation_canonical_owners.php',
        '2026_04_23_050000_add_multilingual_contract_to_cms_content_tables.php',
        '2026_04_24_100000_create_cms_translation_revisions.php',
        '2026_04_24_160000_normalize_support_article_public_paths.php',
        '2026_04_24_170000_normalize_help_content_page_public_paths.php',
        '2026_05_06_010000_add_org_scope_to_personality_profile_children.php',
        '2026_05_27_000100_backfill_homepage_recommended_en_article_media_taxonomy.php',
        '2026_06_11_000100_add_article_sitemap_llms_eligibility_fields.php',
        '2026_06_23_000100_expand_content_release_id_columns.php',
        '2026_06_23_000200_expand_content_release_action_column.php',
        '2026_08_10_120000_converge_assessment_catalog_product_truth.php',
        '2026_08_13_120000_unify_wechat_report_unlock_to_199.php',
        '2026_08_13_130000_add_wechat_membership_skus.php',
        // Published bounded content migration; its transaction and scope are covered by MbtiLandingContentMigrationTest.
        '2026_09_05_120000_publish_mbti_landing_zh_content.php',
        // Bounded publications: AssessmentFaqContentMigrationTest covers exact scope and transaction rollback.
        '2026_09_06_140000_publish_assessment_faq_zh.php',
        // AssessmentIntroContentMigrationTest covers locale/tenant preservation and conflict rollback.
        '2026_09_06_150000_publish_assessment_intro_zh.php',
        // AssessmentMethodsPublicationTest covers the six-page scope and conflict rollback.
        '2026_09_06_160000_publish_assessment_methods_zh.php',
        // AssessmentEntryPublicationTest covers the six-page scope and conflict rollback.
        '2026_09_06_170000_publish_assessment_entry_zh.php',
        // BigFiveLandingSurfaceMigrationTest covers identity, conflict rejection, and rollback compatibility.
        '2026_09_06_180000_publish_big_five_landing_surface_zh.php',
        // AssessmentEnglishLandingPublicationTest covers source binding, tenant preservation and atomic conflict rejection.
        '2026_09_07_160000_publish_assessment_landing_en.php',
        // MbtiLandingCopyRefinementTest covers exact scope, idempotence, tenant/locale preservation, and atomic conflict rejection.
        '2026_09_08_090000_refine_mbti_landing_copy_zh.php',
        // RiasecEnneagramLandingCopyRefinementTest covers exact scope, idempotence, preservation, and atomic conflict rejection.
        '2026_09_08_100000_refine_riasec_enneagram_landing_copy_zh.php',
        // AssessmentProfessionalIntrosTest covers six-scale field scope, idempotence, and atomic conflict rollback.
        '2026_09_08_120000_refine_assessment_professional_intros_zh.php',
        // MbtiMethodConsolidationPublicationTest covers exact target fields, two-registry parity, idempotence, and mixed-state rollback.
        '2026_09_20_090000_consolidate_mbti_method_content_zh.php',
        // MbtiEnglishMethodConsolidationPublicationTest covers exact target fields, locale preservation, idempotence, and mixed-state rollback.
        '2026_09_20_100000_consolidate_mbti_method_content_en.php',
        // RiasecEnglishParityPublicationTest covers the two exact fields, two-registry parity, idempotence, and atomic rollback.
        '2026_09_21_010000_align_riasec_english_landing_parity.php',
        // EnneagramBilingualLandingCopyTest covers exact fields, tenant preservation, idempotence and bilingual conflict rollback.
        '2026_10_15_130000_refine_enneagram_bilingual_landing_copy.php',
        // EnneagramContextLinksTest covers exact bilingual FAQ links, atomic conflicts and post-commit cache closeout.
        '2026_10_16_120000_link_enneagram_landing_context_articles.php',
        // EnneagramContextLinksTest proves exact method-link scope, idempotence and bilingual rollback.
        '2026_10_16_170000_link_enneagram_public_technical_note.php',
    ];

    private const BASELINE_CUTOFF_MIGRATION = '2026_04_21_000000';

    /**
     * @var list<array{keyword: string, regex: string}>
     */
    private const FORBIDDEN_PATTERNS = [
        ['keyword' => 'DB::table(', 'regex' => '/\bDB::table\s*\(/'],
        ['keyword' => '->update(', 'regex' => '/->update\s*\(/'],
        ['keyword' => '->insert(', 'regex' => '/->insert\s*\(/'],
        ['keyword' => '->delete(', 'regex' => '/->delete\s*\(/'],
        ['keyword' => 'upsert(', 'regex' => '/\bupsert\s*\(/'],
        ['keyword' => 'insertOrIgnore(', 'regex' => '/\binsertOrIgnore\s*\(/'],
        ['keyword' => 'truncate(', 'regex' => '/\btruncate\s*\(/'],
        ['keyword' => 'DB::statement(', 'regex' => '/\bDB::statement\s*\(/'],
        ['keyword' => 'DB::select(', 'regex' => '/\bDB::select\s*\(/'],
        ['keyword' => 'groupBy(', 'regex' => '/\bgroupBy\s*\(/'],
        ['keyword' => 'having(', 'regex' => '/\bhaving\s*\(/'],
        ['keyword' => 'join(', 'regex' => '/\bjoin\s*\(/'],
        ['keyword' => 'cursor()', 'regex' => '/\bcursor\s*\(/'],
        ['keyword' => 'chunkById(', 'regex' => '/\bchunkById\s*\(/'],
        ['keyword' => '::query()', 'regex' => '/::query\s*\(/'],
        ['keyword' => '::where(', 'regex' => '/::where\s*\(/'],
        ['keyword' => 'Model::', 'regex' => '/\bModel::/'],
        ['keyword' => 'use App\\Models\\', 'regex' => '/^\s*use\s+App\\\\Models\\\\/'],
        ['keyword' => 'App\\Models\\', 'regex' => '/\bApp\\\\Models\\\\/'],
        ['keyword' => 'new App\\Models\\...(', 'regex' => '/\bnew\s+\\\\?App\\\\Models\\\\[A-Za-z_][A-Za-z0-9_]*\s*\(/'],
    ];

    /**
     * @var list<string>
     */
    private const DB_GUARD_ALLOWLIST = [
        '/\bALTER\s+TABLE\b.*\bMODIFY\s+COLUMN\b/is',
        '/\bSHOW\s+INDEX\b/i',
        '/\binformation_schema\b/i',
        '/\bpg_indexes\b/i',
        '/\bPRAGMA\s+index_list\s*\(/i',
        '/\bDB::raw\s*\(/i',
    ];

    private const LOOKAHEAD_LINES = 6;

    #[Test]
    public function migrations_must_remain_schema_only_and_not_contain_data_backfills(): void
    {
        $violations = [];
        $seen = [];

        $reviewed = self::REVIEWED_DATA_MIGRATIONS;
        foreach ($this->migrationFiles() as $filePath) {
            $name = basename($filePath);
            if (isset($reviewed[$name])) {
                $this->assertFalse(is_link($filePath), $name);
                $this->assertSame($reviewed[$name], hash_file('sha256', $filePath), $name);
                unset($reviewed[$name]);

                continue;
            }

            if (basename($filePath) < self::BASELINE_CUTOFF_MIGRATION) {
                continue;
            }

            if (in_array(basename($filePath), self::LEGACY_FILE_ALLOWLIST, true)) {
                continue;
            }

            $source = file_get_contents($filePath);
            $this->assertIsString($source, 'unable to read migration file: '.$filePath);

            $cleanSource = $this->stripCommentsPreservingLineNumbers($source);
            $lines = preg_split('/\R/', $cleanSource);
            if (! is_array($lines)) {
                continue;
            }

            $modelAliases = $this->modelAliases($lines);
            $violations = array_merge(
                $violations,
                $this->collectForbiddenPatternViolations($filePath, $lines, $seen)
            );
            $violations = array_merge(
                $violations,
                $this->collectModelAliasViolations($filePath, $lines, $modelAliases, $seen)
            );
        }

        $this->assertSame([], $reviewed, 'Missing reviewed migration');
        $this->assertSame(
            [],
            $violations,
            "migration purity gate violations:\n".implode("\n", $violations)
        );
    }

    /**
     * @param  array<int, string>  $lines
     * @param  array<string, bool>  $seen
     * @return list<string>
     */
    private function collectForbiddenPatternViolations(string $filePath, array $lines, array &$seen): array
    {
        $violations = [];

        foreach ($lines as $lineIndex => $line) {
            foreach (self::FORBIDDEN_PATTERNS as $rule) {
                if (preg_match($rule['regex'], $line) !== 1) {
                    continue;
                }

                $snippet = $this->statementSnippet($lines, $lineIndex);
                if ($this->isAllowlisted($rule['keyword'], $snippet)) {
                    continue;
                }

                $violationKey = sprintf('%s|%d|%s', $filePath, $lineIndex + 1, $rule['keyword']);
                if (isset($seen[$violationKey])) {
                    continue;
                }
                $seen[$violationKey] = true;

                $violations[] = sprintf(
                    'file=%s line=%d keyword=%s snippet=%s',
                    basename($filePath),
                    $lineIndex + 1,
                    $rule['keyword'],
                    $this->truncateSnippet($snippet)
                );
            }
        }

        return $violations;
    }

    /**
     * @param  array<int, string>  $lines
     * @param  list<string>  $modelAliases
     * @param  array<string, bool>  $seen
     * @return list<string>
     */
    private function collectModelAliasViolations(
        string $filePath,
        array $lines,
        array $modelAliases,
        array &$seen
    ): array {
        if ($modelAliases === []) {
            return [];
        }

        $violations = [];

        foreach ($lines as $lineIndex => $line) {
            foreach ($modelAliases as $alias) {
                $quoted = preg_quote($alias, '/');
                $isNewModel = preg_match('/\bnew\s+'.$quoted.'\s*\(/', $line) === 1;
                $isStaticModelCall = preg_match('/\b'.$quoted.'::/', $line) === 1;

                if (! $isNewModel && ! $isStaticModelCall) {
                    continue;
                }

                $keyword = $isNewModel ? "new {$alias}(" : "{$alias}::";
                $violationKey = sprintf('%s|%d|%s', $filePath, $lineIndex + 1, $keyword);
                if (isset($seen[$violationKey])) {
                    continue;
                }
                $seen[$violationKey] = true;

                $violations[] = sprintf(
                    'file=%s line=%d keyword=%s snippet=%s',
                    basename($filePath),
                    $lineIndex + 1,
                    $keyword,
                    $this->truncateSnippet($this->statementSnippet($lines, $lineIndex))
                );
            }
        }

        return $violations;
    }

    /**
     * @param  array<int, string>  $lines
     * @return list<string>
     */
    private function modelAliases(array $lines): array
    {
        $aliases = [];

        foreach ($lines as $line) {
            if (preg_match(
                '/^\s*use\s+App\\\\Models\\\\([A-Za-z_][A-Za-z0-9_]*)(?:\s+as\s+([A-Za-z_][A-Za-z0-9_]*))?\s*;/',
                $line,
                $matches
            ) !== 1) {
                continue;
            }

            $explicitAlias = $matches[2] ?? '';
            $aliases[] = $explicitAlias !== '' ? $explicitAlias : $matches[1];
        }

        return array_values(array_unique($aliases));
    }

    private function isAllowlisted(string $keyword, string $snippet): bool
    {
        if ($keyword === 'DB::table(' && $this->isReadOnlyDuplicatePrecondition($snippet)) {
            return true;
        }
        if (! in_array($keyword, ['DB::select(', 'DB::statement('], true)) {
            return false;
        }

        foreach (self::DB_GUARD_ALLOWLIST as $allowPattern) {
            if (preg_match($allowPattern, $snippet) === 1) {
                return true;
            }
        }

        return false;
    }

    private function isReadOnlyDuplicatePrecondition(string $snippet): bool
    {
        try {
            $nodes = (new ParserFactory)->createForNewestSupportedVersion()->parse('<?php '.$snippet);
        } catch (Error) {
            return false;
        }
        if (count($nodes ?? []) !== 1 || ! $nodes[0] instanceof Expression
            || ! $nodes[0]->expr instanceof Assign
            || ! $nodes[0]->expr->var instanceof Variable
            || ! is_string($nodes[0]->expr->var->name)) {
            return false;
        }
        $call = $nodes[0]->expr->expr;
        $arguments = [];
        foreach (['first', 'havingRaw', 'groupByRaw', 'selectRaw'] as $method) {
            if (! $call instanceof MethodCall
                || ! $call->name instanceof Identifier || $call->name->toString() !== $method
                || count($call->args) !== ($method === 'first' ? 0 : 1)) {
                return false;
            }
            if ($method !== 'first') {
                if (! $call->args[0]->value instanceof String_) {
                    return false;
                }
                $arguments[$method] = preg_replace('/\s+/', ' ', trim($call->args[0]->value->value));
            }
            $call = $call->var;
        }
        if (! $call instanceof StaticCall
            || ! $call->class instanceof Name || $call->class->toString() !== 'DB'
            || ! $call->name instanceof Identifier || $call->name->toString() !== 'table'
            || count($call->args) !== 1) {
            return false;
        }
        $table = $call->args[0]->value;
        if (! $table instanceof String_
            && ! ($table instanceof ClassConstFetch
                && $table->class instanceof Name && $table->class->toString() === 'self'
                && $table->name instanceof Identifier)) {
            return false;
        }
        // Accept only a bounded duplicate-existence aggregate, never arbitrary raw SQL or callbacks.
        $column = '[A-Za-z_][A-Za-z0-9_]*';
        $expression = '(?:'.$column.'|LOWER\(TRIM\('.$column.'\)\))';
        if (preg_match('/^('.$expression.') AS '.$column.', COUNT\(\*\) AS '.$column.'$/iD', $arguments['selectRaw'], $match) !== 1) {
            return false;
        }

        return strcasecmp($match[1], $arguments['groupByRaw']) === 0
            && preg_match('/^COUNT\(\*\) > 1$/iD', $arguments['havingRaw']) === 1;
    }

    #[Test]
    public function duplicate_preconditions_do_not_authorize_dml_backfills_or_side_effects(): void
    {
        $read = "\$duplicate = DB::table(self::TABLE)->selectRaw('LOWER(TRIM(canonical_slug)) AS slug, COUNT(*) AS aggregate')->groupByRaw('LOWER(TRIM(canonical_slug))')->havingRaw('COUNT(*) > 1')->first();";
        $this->assertTrue($this->isReadOnlyDuplicatePrecondition($read));
        foreach ([
            str_replace('->first()', "->update(['canonical_slug' => 'replaced'])", $read),
            str_replace('->first()', '->delete()', $read),
            str_replace('->first()', '->insert([])', $read),
            str_replace('->first()', '->upsert([], [])', $read),
            str_replace('->first()', '->truncate()', $read),
            str_replace('LOWER(TRIM(canonical_slug))', 'SLEEP(10)', $read),
            str_replace('COUNT(*) > 1', 'COUNT(*) > 1; DELETE FROM users', $read),
            str_replace('self::TABLE', 'sideEffect()', $read),
            str_replace('$duplicate =', '$state[sideEffect()] =', $read),
            str_replace('->first()', '->first()->save()', $read),
            $read.' DB::table(self::TABLE)->delete();',
            str_replace('->first()', '->first(function () { sideEffect(); })', $read),
        ] as $unsafe) {
            $this->assertFalse($this->isAllowlisted('DB::table(', $unsafe), $unsafe);
        }
    }

    /**
     * @param  array<int, string>  $lines
     */
    private function statementSnippet(array $lines, int $startLine): string
    {
        $lineCount = count($lines);
        $endLine = min($lineCount - 1, $startLine + self::LOOKAHEAD_LINES - 1);
        $parts = [];

        for ($i = $startLine; $i <= $endLine; $i++) {
            $parts[] = trim($lines[$i]);
            if (str_contains($lines[$i], ';')) {
                break;
            }
        }

        return preg_replace('/\s+/', ' ', trim(implode(' ', $parts))) ?? '';
    }

    private function stripCommentsPreservingLineNumbers(string $source): string
    {
        $tokens = token_get_all($source);
        $clean = '';

        foreach ($tokens as $token) {
            if (is_string($token)) {
                $clean .= $token;

                continue;
            }

            $tokenId = $token[0];
            $tokenText = $token[1];

            if ($tokenId === T_COMMENT || $tokenId === T_DOC_COMMENT) {
                $clean .= str_repeat("\n", substr_count($tokenText, "\n"));

                continue;
            }

            $clean .= $tokenText;
        }

        return $clean;
    }

    private function truncateSnippet(string $snippet): string
    {
        if (strlen($snippet) <= 220) {
            return $snippet;
        }

        return substr($snippet, 0, 217).'...';
    }

    /**
     * @return list<string>
     */
    private function migrationFiles(): array
    {
        $files = glob(base_path('database/migrations/*.php'));

        if (! is_array($files)) {
            return [];
        }

        sort($files);

        return array_values($files);
    }
}
