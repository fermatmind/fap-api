<?php

declare(strict_types=1);

namespace App\Domain\Career\Display;

use App\Services\Career\PublicCareerAuthorityResponseCache;

/**
 * Resolves the three unified public governance fields for Career Detail pages:
 * - publish_status: 'published' | 'unpublished' | 'withdrawn' | 'unknown'
 * - ai_link_eligible: bool (strictly fail-closed, default false, decoupled from UI rendering)
 * - verified_locales: list<string> (normalized public URL locales, default [])
 * Plus exact version/fingerprint binding metadata (qualification_binding).
 *
 * Public responses must never expose internal audit notes, defect drafts, or server paths.
 */
final class CareerPublicGovernanceResolver
{
    public const PUBLISH_STATUS_PUBLISHED = 'published';

    public const PUBLISH_STATUS_UNPUBLISHED = 'unpublished';

    public const PUBLISH_STATUS_WITHDRAWN = 'withdrawn';

    public const PUBLISH_STATUS_UNKNOWN = 'unknown';

    /** Canonical ordering for public URL locale codes. */
    private const CANONICAL_LOCALE_ORDER = ['en', 'zh', 'zh-TW'];

    /** Mapping between backend API content locale codes and public URL locale codes. */
    private const API_TO_PUBLIC_LOCALE = [
        'en' => 'en',
        'zh' => 'zh',
        'zh-cn' => 'zh',
        'zh-tw' => 'zh-TW',
    ];

    /**
     * Deterministic defect patterns identifying known fixture/sample leakage,
     * internal editorial test tags, or template shells without slug hardcoding.
     *
     * @var list<string>
     */
    private const LEAK_OR_SHELL_PATTERNS = [
        '/\b(?:G01|AA96|K01|L01|A2B1|RW-V1|AT26-V1|QH-V1)\b/u',
        '/\bQ1\s*=\s*5\b/u',
        '/\bT[1-4]\b.*(?:材料表|維護|维护|V1|V2)/u',
        '/\bS[1-3]\b.*(?:檔案|档案|宣告|R2)/u',
        '/(?:編輯|编辑)\s*G01\s*(?:試驗|试验)/u',
        '/(?:虛構|虚构)(?:材料|學習需求|学习需求|任務面積|任务面积|文字記錄|文字记录|觀察|观察)|three fictional observations|fictional task areas/iu',
        '/(?:甲乙丙|甲乙)(?:評分草稿|评分草稿|交接|記錄分工|记录分工|製作公布|制作公布)/u',
        '/(?:編輯示例|编辑示例)/u',
        '/Editorial mechanism boundary|synthesized materials|residual class|39-3019\/43-3041/iu',
        '/\banother occupation\b/iu',
        '/\bV\s+lesson plan\b|V教案|45\/54/iu',
        '/\bW\s+game paper cards\b|W(?:遊戲|游戏)(?:紙卡|纸卡)/iu',
        '/Read\s*>\s*quality audit|Check\s*>\s*reviewer field|Input\/Draft\/Review\/Handoff/iu',
        '/依(?:資料|资料)(?:類型|类型)整理|提示空白(?:欄位|栏位)/u',
    ];

    /**
     * Placeholder or empty-value tokens that disqualify a task cell.
     *
     * @var list<string>
     */
    private const PLACEHOLDER_CELL_VALUES = [
        '',
        '-',
        '—',
        '--',
        'n/a',
        'na',
        'none',
        'null',
        'tbd',
        'todo',
        '暂无数据',
        '暫無資料',
        'no data available',
        '数据待补充',
        '資料待補充',
    ];

    /**
     * Optional version- and fingerprint-bound verification verdict map.
     * Key format: "{canonical_slug}|{public_locale}|{contract_version}|{source_content_sha256}"
     * Value: 'clean' | 'anomaly' | 'hint' | 'excluded'
     *
     * @var array<string, string>|null
     */
    private ?array $verificationLedger;

    /** @param array<string, string>|null $verificationLedger */
    public function __construct(?array $verificationLedger = null)
    {
        $this->verificationLedger = $verificationLedger;
    }

    public static function toPublicLocale(string $locale): ?string
    {
        $normalized = strtolower(trim($locale));

        return self::API_TO_PUBLIC_LOCALE[$normalized] ?? null;
    }

    /**
     * Normalize and deduplicate a list of locale codes into canonical public URL codes.
     *
     * @param  list<string>  $locales
     * @return list<string>
     */
    public static function normalizePublicLocales(array $locales): array
    {
        $present = [];
        foreach ($locales as $locale) {
            if (! is_string($locale)) {
                continue;
            }
            $mapped = self::toPublicLocale($locale);
            if ($mapped !== null) {
                $present[$mapped] = true;
            }
        }

        $ordered = [];
        foreach (self::CANONICAL_LOCALE_ORDER as $canonical) {
            if (isset($present[$canonical])) {
                $ordered[] = $canonical;
                unset($present[$canonical]);
            }
        }
        // Preserve any future added locales in deterministic sorted order.
        if ($present !== []) {
            $extra = array_keys($present);
            sort($extra, SORT_STRING);
            foreach ($extra as $locale) {
                $ordered[] = $locale;
            }
        }

        return $ordered;
    }

    /**
     * Resolve authoritative publish_status from publication projection metadata.
     * Never derives published status from URL presence, HTTP 200, or file existence alone.
     *
     * @param  array<string, mixed>|null  $projection
     */
    public function resolvePublishStatus(
        ?array $projection,
        PublicCareerAuthorityResponseCache $publication,
        bool $localeFileAvailable,
    ): string {
        if (! is_array($projection)) {
            return self::PUBLISH_STATUS_UNKNOWN;
        }

        $state = strtolower(trim((string) (
            $projection['runtime_publish_state']
            ?? $projection['publish_status']
            ?? $projection['status']
            ?? ''
        )));

        if (in_array($state, ['withdrawn', 'revoked', 'removed', 'retired', 'deleted', 'tombstoned'], true)) {
            return self::PUBLISH_STATUS_WITHDRAWN;
        }

        if (! $publication->jobDetailProjectionItemIsPublished($projection)) {
            return $state === '' ? self::PUBLISH_STATUS_UNKNOWN : self::PUBLISH_STATUS_UNPUBLISHED;
        }

        if (! $localeFileAvailable) {
            return self::PUBLISH_STATUS_UNPUBLISHED;
        }

        return self::PUBLISH_STATUS_PUBLISHED;
    }

    /**
     * Resolve strictly verified equivalent public locales for one canonical career slug.
     * Never treats zh-CN as zh-TW and never fills all site locales blindly.
     *
     * @return list<string>
     */
    public function resolveVerifiedLocales(
        string $slug,
        CareerContentV3CanonicalReader $content,
        PublicCareerAuthorityResponseCache $publication,
    ): array {
        $authority = $content->authority();
        $slugEntries = $authority['entries'][$slug] ?? null;
        if (! is_array($slugEntries)) {
            return [];
        }

        $verified = [];
        foreach (['en' => 'en', 'zh-CN' => 'zh', 'zh-TW' => 'zh-TW'] as $apiLocale => $publicLocale) {
            if (! isset($slugEntries[$apiLocale]) || ! is_array($slugEntries[$apiLocale])) {
                continue;
            }
            $entrySlug = (string) ($slugEntries[$apiLocale]['canonical_slug'] ?? $slug);
            if ($entrySlug !== $slug) {
                continue;
            }
            $publicationLocale = $apiLocale === 'zh-TW' ? 'zh-CN' : $apiLocale;
            try {
                $projection = $publication->filePagePublication($slug, $publicationLocale);
                if (! $publication->jobDetailProjectionItemIsPublished($projection)) {
                    continue;
                }
                if (! $content->hasPublicBody($slug, $apiLocale)) {
                    continue;
                }
            } catch (\Throwable) {
                continue;
            }
            $verified[] = $publicLocale;
        }

        return self::normalizePublicLocales($verified);
    }

    /**
     * Deterministic automated defect scan over ai_impact_table and task rows.
     * Returns internal reason codes (for unit tests/offline audits only; never exposed publicly).
     *
     * @param  array<string, mixed>  $page
     * @return list<string>
     */
    public static function detectAiTaskDefects(array $page): array
    {
        $defects = [];
        $aiImpact = $page['display']['components']['ai_impact_table'] ?? null;
        if (! is_array($aiImpact)) {
            return ['missing_ai_impact_table'];
        }

        $heading = is_string($aiImpact['heading'] ?? null) ? trim($aiImpact['heading']) : '';
        $answer = is_string($aiImpact['answer'] ?? null) ? trim($aiImpact['answer']) : '';
        if ($heading === '' || $answer === '') {
            $defects[] = 'missing_ai_summary';
        }

        $taskRows = $aiImpact['task_rows'] ?? null;
        if (! is_array($taskRows) || ! array_is_list($taskRows) || count($taskRows) < 4) {
            $defects[] = 'insufficient_or_missing_task_rows';

            return $defects;
        }

        $requiredCols = ['工作方向', '任务', '当前变化', '人的控制点'];
        $seenRowFingerprints = [];
        $changeValueCounts = [];
        $corpusParts = [$heading, $answer];

        foreach ($taskRows as $row) {
            if (! is_array($row)) {
                $defects[] = 'malformed_task_row';

                continue;
            }
            $cells = [];
            foreach ($requiredCols as $col) {
                $val = is_string($row[$col] ?? null) ? trim($row[$col]) : '';
                if ($val === '' || in_array(strtolower($val), self::PLACEHOLDER_CELL_VALUES, true)) {
                    $defects[] = 'empty_or_placeholder_task_cell';
                }
                $cells[$col] = $val;
                $corpusParts[] = $val;
            }
            if ($cells['工作方向'] !== '' && $cells['工作方向'] === $cells['任务']) {
                $defects[] = 'duplicate_direction_and_task_cell';
            }
            $rowFp = $cells['工作方向'].'|'.$cells['任务'];
            if (isset($seenRowFingerprints[$rowFp])) {
                $defects[] = 'duplicate_task_row';
            }
            $seenRowFingerprints[$rowFp] = true;

            $changeKey = strtolower($cells['当前变化']);
            if ($changeKey !== '') {
                $changeValueCounts[$changeKey] = ($changeValueCounts[$changeKey] ?? 0) + 1;
            }
        }

        foreach ($changeValueCounts as $changeKey => $count) {
            if ($count === count($taskRows) && count($taskRows) >= 4 && mb_strlen($changeKey) >= 30) {
                $defects[] = 'repeated_change_column_template';
                break;
            }
        }

        $corpus = implode("\n", $corpusParts);
        foreach (self::LEAK_OR_SHELL_PATTERNS as $pattern) {
            if (preg_match($pattern, $corpus) === 1) {
                $defects[] = 'sample_leak_or_template_shell';
                break;
            }
        }

        return array_values(array_unique($defects));
    }

    /**
     * Evaluate fail-closed ai_link_eligible boolean bound to exact entity, locale,
     * content version, and source_content_sha256 fingerprint.
     *
     * @param  array<string, mixed>  $page
     */
    public function evaluateAiLinkEligible(
        string $slug,
        string $apiLocale,
        string $publishStatus,
        bool $indexable,
        array $page,
        ?array $verificationLedgerOverride = null,
    ): bool {
        // 1. Must be formally published and indexable.
        if ($publishStatus !== self::PUBLISH_STATUS_PUBLISHED || ! $indexable) {
            return false;
        }

        // 2. Identity & locale consistency.
        $publicLocale = self::toPublicLocale($apiLocale);
        if ($publicLocale === null) {
            return false;
        }
        $pageSlug = (string) ($page['subject']['canonical_slug'] ?? '');
        $pageLocale = (string) ($page['locale'] ?? '');
        $sourceHash = (string) ($page['source_content_sha256'] ?? '');
        $contentState = (string) ($page['content']['content_state'] ?? '');
        if (
            $pageSlug !== $slug
            || $pageLocale !== $apiLocale
            || preg_match('/\A[a-f0-9]{64}\z/', $sourceHash) !== 1
            || $contentState !== 'enhanced'
        ) {
            return false;
        }

        // 3. Automated deterministic defect scan must have zero hits.
        if (self::detectAiTaskDefects($page) !== []) {
            return false;
        }

        // 4. Version- and fingerprint-bound verification evidence required (fail-closed).
        $ledger = $verificationLedgerOverride ?? $this->verificationLedger;
        $version = $page['contract_version'] ?? null;
        if (! in_array($version, [CareerPageProjector::VERSION, CareerPageProjector::LIGHTWEIGHT_VERSION], true)) {
            return false;
        }
        if ($ledger === null) {
            return self::approvedAssessmentLink($slug, $publicLocale, $version, $sourceHash);
        }

        $bindingKey = "{$slug}|{$publicLocale}|{$version}|{$sourceHash}";
        $verdict = $ledger[$bindingKey] ?? null;

        return $verdict === 'clean';
    }

    // Frozen owner approval for the public self-assessment link only. Never derive
    // approvals from the current content manifest. An explicit empty ledger denies all.
    private static function approvedAssessmentLink(string $slug, string $locale, string $version, string $hash): bool
    {
        static $approvals = null;
        if ($approvals === null) {
            $path = dirname(__DIR__, 4).'/resources/career/ai-link-approvals.v1.json';
            $bytes = @file_get_contents($path);
            $approvals = is_string($bytes) && hash('sha256', $bytes) === '3afd590cd7052c2e57bc38bdfff4712d91e08a487116104a8c35c9d4859f0592'
                ? json_decode($bytes, true)
                : [];
        }

        return in_array($version, $approvals['contracts'] ?? [], true)
            && ($approvals['approved'][$slug.'|'.$locale] ?? null) === $hash;
    }

    /**
     * Build the unified public governance envelope attached to career detail responses.
     *
     * @param  array<string, mixed>  $page
     * @param  array<string, mixed>|null  $projection
     * @return array{
     *   publish_status: string,
     *   ai_link_eligible: bool,
     *   verified_locales: list<string>,
     *   qualification_binding: array{
     *     entity_id: string,
     *     locale: string,
     *     content_version: string,
     *     content_fingerprint: string
     *   }
     * }
     */
    public function resolveForCareerPage(
        string $slug,
        string $apiLocale,
        string $contentVersion,
        array $page,
        ?array $projection,
        bool $indexable,
        bool $localeFileAvailable,
        CareerContentV3CanonicalReader $content,
        PublicCareerAuthorityResponseCache $publication,
        ?array $verificationLedgerOverride = null,
    ): array {
        $publishStatus = $this->resolvePublishStatus($projection, $publication, $localeFileAvailable);
        $verifiedLocales = $this->resolveVerifiedLocales($slug, $content, $publication);
        $publicLocale = self::toPublicLocale($apiLocale) ?? $apiLocale;
        $aiLinkEligible = in_array($publicLocale, $verifiedLocales, true)
            && ($page['contract_version'] ?? null) === $contentVersion
            && $this->evaluateAiLinkEligible(
                $slug,
                $apiLocale,
                $publishStatus,
                $indexable,
                $page,
                $verificationLedgerOverride,
            );

        return [
            'publish_status' => $publishStatus,
            'ai_link_eligible' => $aiLinkEligible,
            'verified_locales' => $verifiedLocales,
            'qualification_binding' => [
                'entity_id' => $slug,
                'locale' => $publicLocale,
                'content_version' => $contentVersion,
                'content_fingerprint' => (string) ($page['source_content_sha256'] ?? ''),
            ],
        ];
    }
}
