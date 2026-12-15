<?php

declare(strict_types=1);

namespace App\Services\Report\Pdf;

use App\Exceptions\Api\ApiProblemException;
use App\Models\Attempt;
use App\Models\PersonalityResultIntroduction;
use App\Models\ReportSnapshot;
use App\Models\Result;
use App\Services\BigFive\BigFiveReadingCopyProjection;
use App\Services\Cms\MbtiTraitExplanations;
use App\Services\Cms\PersonalityDesktopCloneContentService;
use App\Services\Iq\IqBetaReferenceScore;
use App\Services\Iq\IqOwnerOriginal30BankService;
use App\Services\Report\Pdf\Mbti\MbtiPdfPayloadBuilder;
use App\Services\Report\ReportAccess;
use App\Services\Report\TaiwanResultCopy;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;
use Throwable;

final class ReportPdfDocumentService
{
    private const MBTI_PDF_SURFACE_VERSION = 'mbti.pdf_surface.v5';

    public const MBTI_RESULT_PAGE_SNAPSHOT_SURFACE = 'mbti_result_page_snapshot';

    public const MBTI_RESULT_PAGE_SNAPSHOT_SURFACE_VERSION = 'mbti.result_page_snapshot.v4';

    public const MBTI_RESULT_PAGE_SNAPSHOT_RENDER_VERSION = 'mbti.snapshot.print_layout.v1';

    public const MBTI_RESULT_PAGE_SNAPSHOT_PRINT_ASSET_HASH = 'sha256:845eb8bb158e07c265c33fa90569bee0c6fcd44bdcb9947773f2a0773ebdb72c';

    public const MBTI_TRADITIONAL_RESULT_PAGE_PRINT_ASSET_HASH = 'sha256:bb02dd0fa8083cc6d1476afbd8c4781cfaaff7d3998a37a40ad987f42dc7a973';

    public const RESULT_PAGE_EXPORT_ENGINE = 'gotenberg_chromium';

    public function __construct(
        private readonly ReportPdfArtifactStore $artifactStore,
        private readonly MbtiPdfPayloadBuilder $mbtiPdfPayloadBuilder,
        private readonly GotenbergChromiumPdfClient $gotenbergChromiumPdfClient,
        private readonly ResultPagePdfTokenService $resultPagePdfTokenService,
    ) {}

    public function normalizeVariant(string $variant): string
    {
        $variant = strtolower(trim($variant));

        return in_array($variant, ['free', 'full'], true) ? $variant : 'free';
    }

    public static function mbtiReportPdfSurfaceManifestHash(string $baseHash): string
    {
        $baseHash = trim($baseHash) !== '' ? trim($baseHash) : 'nohash';
        $suffix = '-'.self::MBTI_PDF_SURFACE_VERSION;

        return str_ends_with($baseHash, $suffix) ? $baseHash : $baseHash.$suffix;
    }

    public static function supportsTraditionalBigFivePdf(Attempt $attempt): bool
    {
        return strtoupper(trim((string) $attempt->scale_code)) === 'BIG5_OCEAN'
            && in_array(strtolower(trim((string) $attempt->locale)), ['zh', 'zh-cn'], true);
    }

    public static function supportsTraditionalIqPdf(Attempt $attempt): bool
    {
        return ReportAccess::isIqScale((string) $attempt->scale_code)
            && $attempt->locale === 'zh-CN';
    }

    public static function supportsTraditionalReportPdf(Attempt $attempt): bool
    {
        return self::supportsTraditionalBigFivePdf($attempt) || self::supportsTraditionalIqPdf($attempt)
            || (CompleteAssessmentPdf::supports((string) $attempt->scale_code)
                && str_starts_with(strtolower((string) $attempt->locale), 'zh'));
    }

    public static function supportsTraditionalMbtiResultPagePdf(Attempt $attempt): bool
    {
        return strtoupper(trim((string) $attempt->scale_code)) === 'MBTI'
            && str_starts_with(strtolower(trim((string) $attempt->locale)), 'zh');
    }

    public static function mbtiResultPageExportManifestHash(
        string $baseHash,
        string $locale,
        string $entitlement,
        string $variant
    ): string {
        $baseHash = trim($baseHash) !== '' ? trim($baseHash) : 'nohash';
        $locale = $locale === 'zh-TW' ? 'zh-TW' : (str_starts_with(strtolower(trim($locale)), 'zh') ? 'zh' : 'en');
        $entitlement = strtolower(trim($entitlement)) === 'unlocked' ? 'unlocked' : 'locked';
        $variant = strtolower(trim($variant));
        $variant = in_array($variant, ['free', 'full'], true) ? $variant : 'free';

        return implode('-', [
            $baseHash,
            self::MBTI_RESULT_PAGE_SNAPSHOT_SURFACE_VERSION,
            self::MBTI_RESULT_PAGE_SNAPSHOT_RENDER_VERSION,
            self::sanitizeManifestSegmentValue(self::mbtiResultPageSnapshotPrintAssetHash($locale)),
            self::RESULT_PAGE_EXPORT_ENGINE,
            preg_replace('/[^a-z0-9_.-]+/i', '_', $locale) ?: 'locale',
            $entitlement,
            $variant,
        ]);
    }

    public function fileName(string $scaleCode, string $attemptId): string
    {
        $scaleSlug = strtolower((string) preg_replace('/[^a-z0-9]+/i', '_', $scaleCode));

        return trim($scaleSlug, '_').'_report_'.$attemptId.'.pdf';
    }

    public function fileNameForAttempt(Attempt $attempt, array $gate = [], ?Result $result = null): string
    {
        $metadata = $this->metadata($attempt, $gate, $result);
        $hint = trim((string) ($metadata['filename_hint'] ?? ''));

        return $hint !== '' ? $hint : $this->fileName((string) ($attempt->scale_code ?? 'report'), (string) $attempt->id);
    }

    /**
     * @param  array<string,mixed>  $gate
     * @return array<string,mixed>
     */
    public function metadata(Attempt $attempt, array $gate = [], ?Result $result = null): array
    {
        $scaleCode = strtoupper(trim((string) ($attempt->scale_code ?? '')));
        if (ReportAccess::isIqScale($scaleCode)) {
            $merged = (int) $attempt->question_count === 40;

            return [
                'pdf_surface_version' => IqReportPdfRenderer::SURFACE_VERSION,
                'scale_code' => $scaleCode,
                'form_code' => $merged ? IqOwnerOriginal30BankService::MERGED_FORM_CODE : IqReportPdfProjection::BANK,
                'form_label' => $merged ? ($attempt->locale === 'zh-CN' ? '40题版' : '40-item form') : ($attempt->locale === 'zh-CN' ? '原创30题' : 'Original 30 items'),
                'filename_hint' => 'fermatmind-iq-'.($merged ? '40' : 'original30').'-'.($attempt->locale === 'zh-CN' ? 'zh' : 'en').'.pdf',
                'report_schema_version' => 'iq.report.v1',
            ];
        }

        if ($scaleCode === 'RIASEC') {
            return $this->riasecMetadata($attempt, $gate);
        }

        if ($scaleCode === 'MBTI') {
            $date = $attempt->submitted_at?->format('Y-m-d')
                ?? $attempt->created_at?->format('Y-m-d')
                ?? now()->format('Y-m-d');

            return [
                'pdf_surface_version' => self::MBTI_PDF_SURFACE_VERSION,
                'scale_code' => 'MBTI',
                'form_code' => null,
                'form_label' => null,
                'filename_hint' => sprintf('fermatmind-mbti-report-%s.pdf', $date),
                'report_schema_version' => null,
                'projection_version' => null,
                'report_engine_version' => null,
                'interpretation_context_id' => null,
                'content_release_hash' => null,
                'content_snapshot_status' => null,
                'snapshot_binding_v1' => [],
                'compare_compatibility_group' => null,
                'cross_form_comparable' => null,
            ];
        }

        if ($scaleCode === 'BIG5_OCEAN') {
            $authority = data_get($gate, 'report._meta.big5_private_result_authority');

            return [
                'pdf_surface_version' => BigFiveReportPdfRenderer::SURFACE_VERSION,
                'scale_code' => 'BIG5_OCEAN',
                'form_code' => null,
                'form_label' => null,
                'filename_hint' => $this->fileName('BIG5_OCEAN', (string) $attempt->id),
                'report_schema_version' => data_get($gate, 'report.schema_version'),
                'projection_version' => null,
                'report_engine_version' => null,
                'interpretation_context_id' => null,
                'content_release_hash' => is_array($authority) ? ($authority['source_hash'] ?? null) : null,
                'content_snapshot_status' => is_array($authority) ? ($authority['mode'] ?? null) : null,
                'snapshot_binding_v1' => [],
                'compare_compatibility_group' => null,
                'cross_form_comparable' => null,
                'big5_private_result_authority' => is_array($authority) ? $authority : [],
            ];
        }

        if ($scaleCode === 'EQ_60') {
            $authority = data_get($gate, 'report._meta.eq60_private_result_authority');
            $snapshotBinding = data_get($gate, 'report._meta.snapshot_binding_v1');

            return [
                'pdf_surface_version' => 'eq60.private_result_pdf.v1',
                'scale_code' => 'EQ_60',
                'form_code' => data_get($snapshotBinding, 'form_code'),
                'form_label' => null,
                'filename_hint' => $this->fileName('EQ_60', (string) $attempt->id),
                'report_schema_version' => data_get($gate, 'report.schema_version'),
                'projection_version' => null,
                'report_engine_version' => data_get($gate, 'report.methodology.report_version'),
                'interpretation_context_id' => data_get($gate, 'report.interpretation.core_formulation_id'),
                'content_release_hash' => data_get($authority, 'source_hash'),
                'content_snapshot_status' => data_get($authority, 'mode'),
                'canonical_release_id' => data_get($authority, 'release_id'),
                'canonical_source_hash' => data_get($authority, 'source_hash'),
                'canonical_compiled_hash' => data_get($authority, 'compiled_hash'),
                'snapshot_binding_v1' => is_array($snapshotBinding) ? $snapshotBinding : [],
                'compare_compatibility_group' => null,
                'cross_form_comparable' => null,
                'eq60_private_result_authority' => is_array($authority) ? $authority : [],
            ];
        }

        if ($scaleCode !== 'ENNEAGRAM') {
            return [
                'pdf_surface_version' => 'report_pdf.surface.v1',
                'scale_code' => $scaleCode !== '' ? $scaleCode : 'UNKNOWN',
                'form_code' => null,
                'form_label' => null,
                'filename_hint' => $this->fileName((string) ($attempt->scale_code ?? 'report'), (string) $attempt->id),
                'report_schema_version' => null,
                'projection_version' => null,
                'report_engine_version' => null,
                'interpretation_context_id' => null,
                'content_release_hash' => null,
                'content_snapshot_status' => null,
                'snapshot_binding_v1' => [],
                'compare_compatibility_group' => null,
                'cross_form_comparable' => null,
            ];
        }

        $report = is_array($gate['report'] ?? null) ? $gate['report'] : [];
        if ($report === []) {
            $snapshot = ReportSnapshot::query()
                ->where('org_id', (int) ($attempt->org_id ?? 0))
                ->where('attempt_id', (string) $attempt->id)
                ->where('status', 'ready')
                ->first();
            if ($snapshot instanceof ReportSnapshot) {
                $report = is_array($snapshot->report_full_json) ? $snapshot->report_full_json : [];
                if ($report === []) {
                    $report = is_array($snapshot->report_json) ? $snapshot->report_json : [];
                }
            }
        }

        $resultJson = is_array($result?->result_json ?? null) ? $result?->result_json : [];
        $reportV2 = $this->extractEnneagramReportV2($report);
        $projectionV2 = $this->extractEnneagramProjectionV2($report, $resultJson);
        $snapshotBinding = $this->extractSnapshotBinding($report);
        $formCode = trim((string) (
            data_get($reportV2, 'form.form_code')
            ?? data_get($projectionV2, 'form.form_code')
            ?? $attempt->form_code
        ));
        $date = $attempt->submitted_at?->format('Y-m-d')
            ?? $attempt->created_at?->format('Y-m-d')
            ?? now()->format('Y-m-d');

        return [
            'pdf_surface_version' => 'enneagram.pdf_surface.v1',
            'scale_code' => 'ENNEAGRAM',
            'form_code' => $formCode !== '' ? $formCode : null,
            'form_label' => $this->enneagramFormLabel($formCode),
            'filename_hint' => $this->enneagramFileNameHint($formCode, $date),
            'report_schema_version' => data_get($reportV2, 'schema_version') ?? data_get($snapshotBinding, 'report_schema_version'),
            'projection_version' => data_get($projectionV2, 'algorithmic_meta.projection_version') ?? data_get($snapshotBinding, 'projection_version'),
            'report_engine_version' => data_get($reportV2, 'provenance.report_engine_version') ?? data_get($projectionV2, 'algorithmic_meta.report_engine_version'),
            'interpretation_context_id' => data_get($reportV2, 'provenance.interpretation_context_id')
                ?? data_get($projectionV2, 'content_binding.interpretation_context_id')
                ?? data_get($snapshotBinding, 'interpretation_context_id'),
            'content_release_hash' => data_get($reportV2, 'provenance.content_release_hash')
                ?? data_get($projectionV2, 'content_binding.content_release_hash')
                ?? data_get($snapshotBinding, 'content_release_hash'),
            'content_snapshot_status' => data_get($reportV2, 'provenance.content_snapshot_status')
                ?? data_get($projectionV2, 'content_binding.content_snapshot_status')
                ?? data_get($snapshotBinding, 'content_snapshot_status'),
            'canonical_release_id' => data_get($snapshotBinding, 'canonical_release_id'),
            'canonical_source_hash' => data_get($snapshotBinding, 'canonical_source_hash'),
            'canonical_compiled_hash' => data_get($snapshotBinding, 'canonical_compiled_hash'),
            'snapshot_binding_v1' => $snapshotBinding,
            'compare_compatibility_group' => data_get($projectionV2, 'methodology.compare_compatibility_group')
                ?? data_get($snapshotBinding, 'compare_compatibility_group'),
            'cross_form_comparable' => data_get($projectionV2, 'methodology.cross_form_comparable')
                ?? data_get($snapshotBinding, 'cross_form_comparable'),
        ];
    }

    /**
     * @param  array<string,mixed>  $gate
     * @return array<string,mixed>
     */
    private function riasecMetadata(Attempt $attempt, array $gate): array
    {
        $report = is_array($gate['report'] ?? null) ? $gate['report'] : [];
        if ($report === []) {
            $snapshot = ReportSnapshot::query()
                ->where('org_id', (int) ($attempt->org_id ?? 0))
                ->where('attempt_id', (string) $attempt->id)
                ->where('status', 'ready')
                ->first();
            if ($snapshot instanceof ReportSnapshot) {
                $report = is_array($snapshot->report_full_json) ? $snapshot->report_full_json : [];
                if ($report === []) {
                    $report = is_array($snapshot->report_json) ? $snapshot->report_json : [];
                }
            }
        }

        $projectionV2 = is_array(data_get($report, '_meta.riasec_public_projection_v2'))
            ? data_get($report, '_meta.riasec_public_projection_v2')
            : [];
        $snapshotBinding = $this->extractSnapshotBinding($report);
        $authority = data_get($report, '_meta.riasec_private_result_authority');
        $formCode = trim((string) (
            data_get($projectionV2, 'form.form_code')
            ?? data_get($snapshotBinding, 'form_code')
            ?? $attempt->form_code
        ));
        $date = $attempt->submitted_at?->format('Y-m-d')
            ?? $attempt->created_at?->format('Y-m-d')
            ?? now()->format('Y-m-d');

        return [
            'pdf_surface_version' => 'riasec.pdf_surface.v1',
            'scale_code' => 'RIASEC',
            'form_code' => $formCode !== '' ? $formCode : null,
            'form_label' => $this->riasecFormLabel($formCode),
            'filename_hint' => $this->riasecFileNameHint($formCode, $date),
            'report_schema_version' => data_get($report, 'schema_version'),
            'projection_version' => data_get($projectionV2, 'schema_version'),
            'report_engine_version' => data_get($snapshotBinding, 'report_engine_version'),
            'interpretation_context_id' => null,
            'content_release_hash' => is_array($authority) ? ($authority['source_hash'] ?? null) : null,
            'content_snapshot_status' => is_array($authority) ? ($authority['mode'] ?? null) : null,
            'snapshot_binding_v1' => $snapshotBinding,
            'compare_compatibility_group' => data_get($projectionV2, 'form.compare_compatibility_group'),
            'cross_form_comparable' => false,
            'riasec_private_result_authority' => is_array($authority) ? $authority : [],
        ];
    }

    public function resolveArtifactPath(Attempt $attempt, string $variant, ?Result $result = null, ?array $gate = null): string
    {
        // IQ artifacts include the authorized report projection; only getOrGenerate can resolve that path.
        if (ReportAccess::isIqScale((string) $attempt->scale_code)) {
            throw new \LogicException('IQ PDF paths require a complete report gate.');
        }

        return $this->artifactStore->path(
            (string) ($attempt->scale_code ?? 'UNKNOWN'),
            (string) $attempt->id,
            $gate !== null && strtoupper(trim((string) $attempt->scale_code)) === 'BIG5_OCEAN'
                ? $this->bigFiveReadingManifest($this->artifactManifestHash($attempt, $variant, $result), (array) ($gate['report'] ?? []))[0]
                : $this->artifactManifestHash($attempt, $variant, $result),
            $this->normalizeVariant($variant)
        );
    }

    public function readArtifact(Attempt $attempt, string $variant, ?Result $result = null, ?array $gate = null): ?string
    {
        // IQ cache reads require the current full gate, owned by getOrGenerate.
        if (ReportAccess::isIqScale((string) $attempt->scale_code)) {
            return null;
        }

        $variant = $this->normalizeVariant($variant);
        $manifestHash = $this->artifactManifestHash($attempt, $variant, $result);
        if ($gate !== null && strtoupper(trim((string) $attempt->scale_code)) === 'BIG5_OCEAN') {
            [$manifestHash] = $this->bigFiveReadingManifest($manifestHash, (array) ($gate['report'] ?? []));
        }
        $path = $this->artifactStore->path(
            (string) ($attempt->scale_code ?? 'UNKNOWN'),
            (string) $attempt->id,
            $manifestHash,
            $variant
        );
        $candidates = array_merge([
            $path,
        ], $this->artifactStore->legacyPaths(
            (string) ($attempt->scale_code ?? 'UNKNOWN'),
            (string) $attempt->id,
            $manifestHash,
            $variant
        ));
        $cached = $this->artifactStore->getFirst($candidates);
        if (is_string($cached) && $cached !== '') {
            if (! $this->legacyDrainEnabled() && ! $this->artifactStore->exists($path)) {
                $this->artifactStore->put($path, $cached);
            }

            return $cached;
        }

        return null;
    }

    /**
     * @param  array<string,mixed>  $gate
     * @return array{binary:string,storage_path:string,variant:string,locked:bool,manifest_hash:string,cached:bool}
     */
    public function getOrGenerate(Attempt $attempt, array $gate, ?Result $result = null, ?string $displayLocale = null): array
    {
        if ($displayLocale !== null && ($displayLocale !== 'zh-TW' || ! self::supportsTraditionalReportPdf($attempt))) {
            throw new \InvalidArgumentException('Unsupported report PDF display locale.');
        }

        // Both MBTI actions must render the same authorized, ready print surface.
        // The legacy v2 token is not accepted by the current private print route.
        // Engine failure must not substitute legacy copy or technical card tags.
        if (strtoupper(trim((string) $attempt->scale_code)) === 'MBTI') {
            return $this->getOrGenerateMbtiResultPageExport($attempt, $gate, $result);
        }

        $iqView = null;
        if (ReportAccess::isIqScale((string) $attempt->scale_code)) {
            if (! $result instanceof Result) {
                throw new ApiProblemException(409, 'IQ_PDF_NOT_AVAILABLE', 'A scored original-30 result is required.', headers: ['Cache-Control' => 'private, no-store']);
            }
            // Qualify before cache reads; blocked, partial or revoked access never reaches an artifact.
            $iqView = app(IqReportPdfProjection::class)->project($attempt, $result, $gate);
        }

        $variant = $this->normalizeVariant((string) ($gate['variant'] ?? 'free'));
        $locked = (bool) ($gate['locked'] ?? true);
        $manifestHash = $this->resolveManifestHash($attempt, $result);
        $report = is_array($gate['report'] ?? null) ? $gate['report'] : [];
        $catalog = $displayLocale === 'zh-TW' && TaiwanResultCopy::enabled($attempt)
            ? new TaiwanResultCopy((string) $attempt->scale_code) : null;
        $completeHtml = null;
        if (CompleteAssessmentPdf::supports((string) $attempt->scale_code) && ! $locked && $variant === 'full') {
            $completeHtml = app(CompleteAssessmentPdf::class)->html($attempt, $gate, $displayLocale);
            $manifestHash = hash('sha256', $manifestHash.'|'.CompleteAssessmentPdf::VERSION.'|'.$completeHtml);
        }
        if (strtoupper(trim((string) $attempt->scale_code)) === 'BIG5_OCEAN') {
            // Resolve approved reading copy before looking up an artifact. Gate-selected body and
            // its read revision are part of the cache identity, including partial/locked sections.
            [$manifestHash, $report] = $this->bigFiveReadingManifest($manifestHash, $report);
            if ($displayLocale === 'zh-TW') {
                $manifestHash = hash('sha256', $manifestHash.'|zh-TW|v1|'.($catalog?->revision() ?? BigFiveTaiwanPdfCopy::revision()));
            }
        }
        if ($iqView !== null) {
            $manifestHash = hash('sha256', json_encode([$manifestHash, $iqView], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            if ($displayLocale === 'zh-TW') {
                $manifestHash = hash('sha256', $manifestHash.'|zh-TW|'.IqReportPdfRenderer::TAIWAN_COPY_VERSION.'|'.($catalog?->revision() ?? BigFiveTaiwanPdfCopy::revision()));
            }
        }
        $path = $this->artifactStore->path(
            (string) ($attempt->scale_code ?? 'UNKNOWN'),
            (string) $attempt->id,
            $manifestHash,
            $variant
        );
        $candidates = array_merge([
            $path,
        ], $this->artifactStore->legacyPaths(
            (string) ($attempt->scale_code ?? 'UNKNOWN'),
            (string) $attempt->id,
            $manifestHash,
            $variant
        ));
        $scaleCode = strtoupper(trim((string) ($attempt->scale_code ?? '')));
        $bypassCache = $scaleCode === 'MBTI' && $locked;
        if (! $bypassCache) {
            $cached = $this->artifactStore->getFirst($candidates);
            if (is_string($cached) && $cached !== '') {
                if (! $this->legacyDrainEnabled() && ! $this->artifactStore->exists($path)) {
                    $this->artifactStore->put($path, $cached);
                }

                return [
                    'binary' => $cached,
                    'storage_path' => $path,
                    'variant' => $variant,
                    'locked' => $locked,
                    'manifest_hash' => $manifestHash,
                    'cached' => true,
                ];
            }
        }

        $sections = array_map(
            'strval',
            array_values(
                array_filter(
                    array_column((array) ($report['sections'] ?? []), 'key'),
                    static fn ($value): bool => is_string($value) && trim($value) !== ''
                )
            )
        );
        $normsStatus = strtoupper(trim((string) (
            data_get($gate, 'norms.status')
            ?? data_get($result?->result_json, 'normed_json.norms.status', '')
        )));
        $qualityLevel = strtoupper(trim((string) (
            data_get($gate, 'quality.level')
            ?? data_get($result?->result_json, 'quality.level')
            ?? data_get($result?->result_json, 'normed_json.quality.level', '')
        )));
        $qualityPolicy = is_array($report['quality'] ?? null) ? $report['quality'] : [];
        $normEvidence = is_array($report['norms'] ?? null) ? $report['norms'] : [];

        $pdfBinary = match (true) {
            $completeHtml !== null => app(CompleteAssessmentPdf::class)->render($completeHtml),
            ReportAccess::isIqScale($scaleCode) => app(IqReportPdfRenderer::class)->render($iqView, $displayLocale, $catalog),
            $scaleCode === 'BIG5_OCEAN' => app(BigFiveReportPdfRenderer::class)->render($report, $displayLocale ?? (string) $attempt->locale, $locked, $catalog),
            default => $this->buildDocument(
                (string) $attempt->id,
                (string) ($attempt->scale_code ?? ''),
                $locked,
                $variant,
                $normsStatus,
                $qualityLevel,
                $sections,
                $qualityPolicy,
                $normEvidence,
            ),
        };
        $this->artifactStore->put($path, $pdfBinary);

        return [
            'binary' => $pdfBinary,
            'storage_path' => $path,
            'variant' => $variant,
            'locked' => $locked,
            'manifest_hash' => $manifestHash,
            'cached' => false,
        ];
    }

    /** @return array{string,array<string,mixed>} */
    private function bigFiveReadingManifest(string $base, array $report): array
    {
        $view = app(BigFiveReadingCopyProjection::class)->project($report);
        if ($view !== null && ($view['status'] ?? null) !== 'ready') {
            throw new \RuntimeException('BIG5_READING_COPY_UNAVAILABLE');
        }
        $reading = $view['report'] ?? $report;
        $digest = hash('sha256', json_encode([
            BigFiveReadingCopyProjection::REVISION,
            $reading['sections'] ?? [], $reading['norms'] ?? [], $reading['quality'] ?? [],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return [$base.'-'.BigFiveReadingCopyProjection::REVISION.'-'.$digest, $reading];
    }

    public function resolveManifestHash(Attempt $attempt, ?Result $result = null): string
    {
        if (ReportAccess::isIqScale((string) $attempt->scale_code)) {
            // Base identity; getOrGenerate additionally binds the emitted safe projection.
            return hash('sha256', json_encode([
                IqReportPdfRenderer::SURFACE_VERSION, IqBetaReferenceScore::MODEL_VERSION,
                $attempt->locale, $attempt->question_count, $result?->result_json, $result?->normed_json,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }

        $hash = $this->baseContentManifestHash($attempt, $result);

        if (strtoupper((string) $attempt->scale_code) === 'BIG5_OCEAN') {
            return $hash.'-'.BigFiveReportPdfRenderer::SURFACE_VERSION;
        }

        if (strtoupper(trim((string) ($attempt->scale_code ?? ''))) === 'MBTI') {
            return self::mbtiReportPdfSurfaceManifestHash($hash);
        }

        return $hash;
    }

    private function artifactManifestHash(Attempt $attempt, string $variant, ?Result $result): string
    {
        if (strtoupper(trim((string) $attempt->scale_code)) === 'MBTI') {
            $variant = $this->normalizeVariant($variant);

            return $this->resolveResultPageExportArtifact($attempt, [
                'variant' => $variant,
                'locked' => $variant !== 'full',
            ], $result)['manifest_hash'];
        }

        return $this->resolveManifestHash($attempt, $result);
    }

    /**
     * @param  array<string,mixed>  $gate
     * @return array{
     *   binary:string,
     *   storage_path:string,
     *   variant:string,
     *   locked:bool,
     *   manifest_hash:string,
     *   cached:bool,
     *   engine:string,
     *   surface:string,
     *   surface_version:string,
     *   trace_id:string
     * }
     */
    public function getOrGenerateMbtiResultPageExport(Attempt $attempt, array $gate, ?Result $result = null, ?string $displayLocale = null): array
    {
        $scaleCode = strtoupper(trim((string) ($attempt->scale_code ?? '')));
        if ($scaleCode !== 'MBTI') {
            throw new \RuntimeException('Result-page PDF export is only available for MBTI attempts.');
        }

        if ($displayLocale !== null
            && ($displayLocale !== 'zh-TW' || ! self::supportsTraditionalMbtiResultPagePdf($attempt))) {
            throw new \InvalidArgumentException('Unsupported PDF display locale.');
        }

        if (($gate['generating'] ?? false) || ($gate['snapshot_error'] ?? false)
            || data_get($gate, 'meta.generating', false) || data_get($gate, 'meta.snapshot_error', false)) {
            throw new ResultPagePdfExportException(
                $this->newMbtiResultPageExportTraceId($attempt), 'REPORT_NOT_READY', 'Report is not ready for PDF export.'
            );
        }

        $variant = $this->normalizeVariant((string) ($gate['variant'] ?? 'free'));
        $locked = (bool) ($gate['locked'] ?? true);
        $traceId = $this->newMbtiResultPageExportTraceId($attempt);
        if (! $locked && $variant === 'full' && array_key_exists('modules_allowed', $gate)
            && array_diff(ReportAccess::allDefaultModulesOffered('MBTI'), (array) $gate['modules_allowed']) !== []) {
            throw new ResultPagePdfExportException($traceId, 'PDF_CONTENT_UNAVAILABLE', 'Complete report modules are unavailable.');
        }
        $artifact = $this->resolveResultPageExportArtifact($attempt, $gate, $result, $displayLocale);
        $manifestHash = $artifact['manifest_hash'];
        $path = $this->artifactStore->path('MBTI', (string) $attempt->id, $manifestHash, $variant);

        $cached = $this->artifactStore->get($path);
        if (is_string($cached) && $cached !== '') {
            return [
                'binary' => $cached,
                'storage_path' => $path,
                'variant' => $variant,
                'locked' => $locked,
                'manifest_hash' => $manifestHash,
                'cached' => true,
                'engine' => self::RESULT_PAGE_EXPORT_ENGINE,
                'surface' => self::MBTI_RESULT_PAGE_SNAPSHOT_SURFACE,
                'surface_version' => self::MBTI_RESULT_PAGE_SNAPSHOT_SURFACE_VERSION,
                'render_version' => self::MBTI_RESULT_PAGE_SNAPSHOT_RENDER_VERSION,
                'print_asset_hash' => self::mbtiResultPageSnapshotPrintAssetHash($displayLocale),
                'trace_id' => $traceId,
            ];
        }

        if ($attempt->locale === 'en' && ! $locked && $variant === 'full' && ! $artifact['has_published_clone']) {
            throw new ResultPagePdfExportException(
                $traceId, 'PDF_CONTENT_UNAVAILABLE', 'The published English print content is unavailable.'
            );
        }

        $pdfBinary = $this->buildMbtiResultPageExportDocument($attempt, $gate, $traceId, $displayLocale);
        $currentManifestHash = $this->resolveResultPageExportArtifact($attempt, $gate, $result, $displayLocale)['manifest_hash'];
        if (! hash_equals($manifestHash, $currentManifestHash)) {
            throw new ResultPagePdfExportException(
                $traceId, 'pdf_content_revision_changed', 'Published report content changed during PDF generation.'
            );
        }
        $this->artifactStore->put($path, $pdfBinary);

        return [
            'binary' => $pdfBinary,
            'storage_path' => $path,
            'variant' => $variant,
            'locked' => $locked,
            'manifest_hash' => $manifestHash,
            'cached' => false,
            'engine' => self::RESULT_PAGE_EXPORT_ENGINE,
            'surface' => self::MBTI_RESULT_PAGE_SNAPSHOT_SURFACE,
            'surface_version' => self::MBTI_RESULT_PAGE_SNAPSHOT_SURFACE_VERSION,
            'render_version' => self::MBTI_RESULT_PAGE_SNAPSHOT_RENDER_VERSION,
            'print_asset_hash' => self::mbtiResultPageSnapshotPrintAssetHash($displayLocale),
            'trace_id' => $traceId,
        ];
    }

    /**
     * @param  array<string,mixed>  $gate
     * @return array{manifest_hash:string,has_published_clone:bool}
     */
    private function resolveResultPageExportArtifact(Attempt $attempt, array $gate, ?Result $result, ?string $displayLocale = null): array
    {
        $baseHash = $this->baseContentManifestHash($attempt, $result);
        $rawLocale = strtolower(trim((string) ($attempt->locale ?? '')));
        $apiLocale = str_starts_with($rawLocale, 'zh') ? 'zh-CN' : 'en';
        $result = Result::query()->where('org_id', (int) $attempt->org_id)->where('attempt_id', $attempt->id)->first() ?? $result;
        // Bind immutable result/form values as well as the live reader content.
        // A changed score, quality envelope or version cannot reuse an earlier PDF.
        $baseHash = hash('sha256', json_encode([
            $baseHash,
            $attempt->only(['form_code', 'question_count', 'content_package_version', 'scoring_spec_version']),
            $result?->only(['type_code', 'scores_pct', 'axis_states', 'result_json', 'content_package_version', 'scoring_spec_version', 'report_engine_version']),
        ], JSON_THROW_ON_ERROR));
        $content = app(PersonalityDesktopCloneContentService::class)->getPublishedByType(
            (string) ($result?->type_code ?? ''), (int) $attempt->org_id, 'MBTI', $apiLocale
        );
        $contentHash = $content['_meta']['content_hash'] ?? null;
        if (is_string($contentHash) && $contentHash !== '') {
            $introHash = PersonalityResultIntroduction::publishedFor((string) $result?->type_code, $apiLocale)?->content_hash;
            $traitHash = $apiLocale === 'zh-CN'
                ? (app(MbtiTraitExplanations::class)->published()['content_hash'] ?? null)
                : null;
            $baseHash = hash('sha256', json_encode([$baseHash, $contentHash, $introHash, $traitHash], JSON_THROW_ON_ERROR));
        } else {
            $baseHash = hash('sha256', json_encode([$baseHash, null, null, null], JSON_THROW_ON_ERROR));
        }
        $locale = str_starts_with($rawLocale, 'zh') ? 'zh' : 'en';
        $variant = $this->normalizeVariant((string) ($gate['variant'] ?? 'free'));
        $entitlement = ((bool) ($gate['locked'] ?? true)) ? 'locked' : 'unlocked';

        return [
            'manifest_hash' => self::mbtiResultPageExportManifestHash($baseHash, $displayLocale ?? $locale, $entitlement, $variant),
            'has_published_clone' => $content !== null,
        ];
    }

    public static function mbtiResultPageSnapshotPrintAssetHash(?string $displayLocale = null): string
    {
        if ($displayLocale === 'zh-TW') {
            return self::MBTI_TRADITIONAL_RESULT_PAGE_PRINT_ASSET_HASH;
        }

        $configured = trim((string) config('gotenberg.result_print_asset_hash', ''));

        return $configured !== '' ? $configured : self::MBTI_RESULT_PAGE_SNAPSHOT_PRINT_ASSET_HASH;
    }

    private function sanitizeManifestSegment(string $value): string
    {
        return self::sanitizeManifestSegmentValue($value);
    }

    private static function sanitizeManifestSegmentValue(string $value): string
    {
        return preg_replace('/[^a-z0-9_.-]+/i', '_', trim($value)) ?: 'unset';
    }

    private function baseContentManifestHash(Attempt $attempt, ?Result $result = null): string
    {
        $summary = is_array($attempt->answers_summary_json ?? null) ? $attempt->answers_summary_json : [];
        $meta = is_array($summary['meta'] ?? null) ? $summary['meta'] : [];
        $hash = trim((string) ($meta['pack_release_manifest_hash'] ?? ''));
        if ($hash !== '') {
            return $hash;
        }

        $resultPayload = is_array($result?->result_json ?? null) ? $result?->result_json : [];
        $hash = trim((string) (
            data_get($resultPayload, 'version_snapshot.content_manifest_hash')
            ?? data_get($resultPayload, 'normed_json.version_snapshot.content_manifest_hash')
            ?? data_get($resultPayload, 'content_manifest_hash')
            ?? ''
        ));

        return $hash !== '' ? $hash : 'nohash';
    }

    /**
     * @param  array<string,mixed>  $report
     * @return array<string,mixed>
     */
    private function extractEnneagramReportV2(array $report): array
    {
        $candidates = [
            data_get($report, 'report._meta.enneagram_report_v2'),
            data_get($report, '_meta.enneagram_report_v2'),
            data_get($report, 'enneagram_report_v2'),
        ];

        foreach ($candidates as $candidate) {
            if (is_array($candidate) && (string) ($candidate['schema_version'] ?? '') === 'enneagram.report.v2') {
                return $candidate;
            }
        }

        return [];
    }

    /**
     * @param  array<string,mixed>  $report
     * @param  array<string,mixed>  $resultJson
     * @return array<string,mixed>
     */
    private function extractEnneagramProjectionV2(array $report, array $resultJson): array
    {
        $candidates = [
            data_get($report, 'report._meta.enneagram_public_projection_v2'),
            data_get($report, '_meta.enneagram_public_projection_v2'),
            data_get($report, 'enneagram_public_projection_v2'),
            data_get($resultJson, 'enneagram_public_projection_v2'),
        ];

        foreach ($candidates as $candidate) {
            if (is_array($candidate) && (string) ($candidate['schema_version'] ?? '') === 'enneagram.public_projection.v2') {
                return $candidate;
            }
        }

        return [];
    }

    /**
     * @param  array<string,mixed>  $report
     * @return array<string,mixed>
     */
    private function extractSnapshotBinding(array $report): array
    {
        $binding = data_get($report, '_meta.snapshot_binding_v1');

        return is_array($binding) ? $binding : [];
    }

    private function enneagramFormLabel(string $formCode): ?string
    {
        return match (trim($formCode)) {
            'enneagram_likert_105' => 'E105 五点量表版',
            'enneagram_forced_choice_144' => 'FC144 二选一迫选版',
            default => null,
        };
    }

    private function riasecFormLabel(string $formCode): ?string
    {
        return match (trim($formCode)) {
            'riasec_60' => 'RIASEC 60Q',
            'riasec_140' => 'RIASEC 140Q',
            default => null,
        };
    }

    private function riasecFileNameHint(string $formCode, string $date): string
    {
        $suffix = match (trim($formCode)) {
            'riasec_140' => '140q',
            default => '60q',
        };

        return 'riasec_'.$suffix.'_report_'.$date.'.pdf';
    }

    private function enneagramFileNameHint(string $formCode, string $date): string
    {
        $slug = match (trim($formCode)) {
            'enneagram_likert_105' => 'e105',
            'enneagram_forced_choice_144' => 'fc144',
            default => 'unknown',
        };

        return sprintf('fermatmind-enneagram-%s-%s.pdf', $slug, $date);
    }

    private function buildMbtiDocument(Attempt $attempt, ?Result $result, bool $locked): string
    {
        if ($locked) {
            $isChinese = str_starts_with(strtolower(trim((string) ($attempt->locale ?? ''))), 'zh');

            return $this->buildSimplePdfDocument(
                $isChinese ? '费马测试 MBTI 报告' : 'FermatMind MBTI Report',
                [$isChinese ? '完整报告将在解锁后提供。' : 'The full report is available after access is unlocked.']
            );
        }

        $locale = strtolower(trim((string) ($attempt->locale ?? '')));
        $isChinese = str_starts_with($locale, 'zh');
        $payload = $this->mbtiPdfPayload($attempt, $result);
        $document = is_array($payload['document'] ?? null) ? $payload['document'] : [];
        $type = is_array($payload['type'] ?? null) ? $payload['type'] : [];
        $axisScores = is_array($payload['axis_scores'] ?? null) ? $payload['axis_scores'] : [];
        $resultPageSections = is_array($payload['result_page_sections'] ?? null) ? $payload['result_page_sections'] : [];
        $typeCode = strtoupper(trim((string) ($type['type_code'] ?? '')));
        $typeCode = $typeCode !== '' && $typeCode !== 'UNKNOWN' ? $typeCode : ($isChinese ? '待确认' : 'Pending');
        $typeName = trim((string) ($type['type_name'] ?? ''));
        $tagline = trim((string) ($type['tagline'] ?? ''));
        $displayType = trim(implode(' · ', array_filter([$typeCode, $typeName, $tagline])));
        $date = $attempt->submitted_at?->format('Y-m-d')
            ?? $attempt->created_at?->format('Y-m-d')
            ?? now()->format('Y-m-d');
        $title = trim((string) ($document['title'] ?? ''));
        if ($title === '') {
            $title = $isChinese ? 'MBTI 完整人格报告' : 'MBTI Full Personality Report';
        }
        $subtitle = trim((string) ($document['subtitle'] ?? ''));
        $summary = $isChinese
            ? [
                '人格类型' => $displayType !== '' ? $displayType : $typeCode,
                '报告日期' => $date,
                '报告范围' => '类型画像、维度解释、结果页核心模块、职业、成长、关系与使用边界',
            ]
            : [
                'Personality type' => $displayType !== '' ? $displayType : $typeCode,
                'Report date' => $date,
                'Report scope' => 'Type portrait, dimensions, result-page sections, career, growth, relationships, and use boundaries',
            ];
        $chapters = $this->mbtiDocumentChapters($document);

        return $this->buildMpdfHtmlDocument(
            $title,
            $subtitle,
            $summary,
            $chapters,
            $axisScores,
            $resultPageSections,
            $isChinese ? 'FermatMind · 费马测试' : 'FermatMind',
            $isChinese
        );
    }

    /**
     * @param  array<string,mixed>  $gate
     */
    private function buildMbtiResultPageExportDocument(Attempt $attempt, array $gate, string $traceId, ?string $displayLocale): string
    {
        if (! $this->gotenbergChromiumPdfClient->enabled()) {
            throw new \RuntimeException('Gotenberg result-page PDF engine is disabled.');
        }

        $printUrl = $this->mbtiSnapshotResultPrintUrl($attempt, $gate, $displayLocale);
        if ($printUrl === null) {
            throw new \RuntimeException('Gotenberg result-page print URL is not configured.');
        }

        $options = [
            'printBackground' => true,
            'preferCssPageSize' => true,
            'emulatedMediaType' => 'print',
            'waitForExpression' => 'window.__FERMAT_PDF_READY__ === true',
            'skipNetworkIdleEvent' => true,
            'skipNetworkAlmostIdleEvent' => true,
            'failOnHttpStatusCodes' => '[400,599]',
            'extraHttpHeaders' => json_encode([
                'X-Fermat-Pdf-Trace' => $traceId,
            ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        ];

        $wireFormFields = $this->gotenbergChromiumPdfClient->normalizedUrlFormFieldsForDiagnostics($printUrl, $options);
        $this->logMbtiResultPageGotenbergRequest($attempt, $printUrl, $wireFormFields, $traceId);

        try {
            return $this->gotenbergChromiumPdfClient->convertUrl($printUrl, $options, $traceId);
        } catch (Throwable $e) {
            throw new ResultPagePdfExportException(
                $traceId,
                $this->classifyResultPagePdfExportFailure($e),
                'Gotenberg result-page PDF export failed.',
                $e,
            );
        }
    }

    private function newMbtiResultPageExportTraceId(Attempt $attempt): string
    {
        $attemptId = preg_replace('/[^A-Za-z0-9-]+/', '', (string) $attempt->id) ?: 'unknown';

        return sprintf(
            'mbti-result-page-pdf-%s-%s-%s',
            $attemptId,
            now()->utc()->format('Ymd\THis\Z'),
            Str::lower(Str::random(8)),
        );
    }

    /**
     * @param  array<string,string>  $wireFormFields
     */
    private function logMbtiResultPageGotenbergRequest(Attempt $attempt, string $printUrl, array $wireFormFields, string $traceId): void
    {
        $parts = parse_url($printUrl) ?: [];

        Log::info('MBTI_RESULT_PAGE_PDF_GOTENBERG_REQUEST', [
            'event' => 'MBTI_RESULT_PAGE_PDF_GOTENBERG_REQUEST',
            'attempt_id' => (string) $attempt->id,
            'surface' => self::MBTI_RESULT_PAGE_SNAPSHOT_SURFACE_VERSION,
            'engine' => self::RESULT_PAGE_EXPORT_ENGINE,
            'print_url_host' => (string) ($parts['host'] ?? ''),
            'print_url_path' => (string) ($parts['path'] ?? ''),
            'wait_for_expression' => (string) ($wireFormFields['waitForExpression'] ?? ''),
            'wait_for_selector' => (string) ($wireFormFields['waitForSelector'] ?? ''),
            'wait_delay' => (string) ($wireFormFields['waitDelay'] ?? ''),
            'skip_network_idle_event' => (string) ($wireFormFields['skipNetworkIdleEvent'] ?? ''),
            'skip_network_almost_idle_event' => (string) ($wireFormFields['skipNetworkAlmostIdleEvent'] ?? ''),
            'fail_on_http_status_codes' => (string) ($wireFormFields['failOnHttpStatusCodes'] ?? ''),
            'print_background' => (string) ($wireFormFields['printBackground'] ?? ''),
            'prefer_css_page_size' => (string) ($wireFormFields['preferCssPageSize'] ?? ''),
            'emulated_media_type' => (string) ($wireFormFields['emulatedMediaType'] ?? ''),
            'client_timeout_seconds' => (int) config('gotenberg.timeout_seconds', 60),
            'gotenberg_trace' => $traceId,
        ]);
    }

    private function classifyResultPagePdfExportFailure(Throwable $e): string
    {
        $messages = [];
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            $messages[] = strtolower($current->getMessage());
        }

        $message = implode(' ', $messages);
        if (
            str_contains($message, 'timeout')
            || str_contains($message, 'timed out')
            || str_contains($message, 'time limit')
            || str_contains($message, 'curl error 28')
        ) {
            return 'PDF_GENERATION_TIMEOUT';
        }

        return 'RESULT_PAGE_PDF_EXPORT_FAILED';
    }

    /**
     * @param  array<string,mixed>  $gate
     */
    private function mbtiSnapshotResultPrintUrl(Attempt $attempt, array $gate, ?string $displayLocale): ?string
    {
        $baseUrl = rtrim(trim((string) config('gotenberg.result_print_base_url', '')), '/');
        if ($baseUrl === '') {
            return null;
        }

        $rawLocale = strtolower(trim((string) ($attempt->locale ?? '')));
        $locale = str_starts_with($rawLocale, 'zh') ? 'zh' : 'en';
        $attemptId = trim((string) $attempt->id);
        if ($attemptId === '') {
            return null;
        }

        $path = strtr('/{locale}/result/{attempt_id}/print', [
            '{locale}' => rawurlencode($locale),
            '{attempt_id}' => rawurlencode($attemptId),
        ]);

        $url = $baseUrl.'/'.ltrim($path, '/');
        if (self::MBTI_RESULT_PAGE_SNAPSHOT_SURFACE_VERSION !== '') {
            $pdfToken = $this->resultPagePdfTokenService->issueForMbtiResultPageExport($attempt, $gate, $locale, displayLocale: $displayLocale);
            $separator = str_contains($url, '?') ? '&' : '?';
            $url .= $separator.http_build_query([
                'pdf' => '1',
                'surface' => self::MBTI_RESULT_PAGE_SNAPSHOT_SURFACE_VERSION,
                ...($displayLocale === null ? [] : ['display_locale' => $displayLocale]),
                'pdf_token' => $pdfToken,
                'result_access_token' => $pdfToken,
            ], '', '&', PHP_QUERY_RFC3986);
        }

        return $url;
    }

    /**
     * @return array<string,mixed>
     */
    private function mbtiPdfPayload(Attempt $attempt, ?Result $result): array
    {
        $payload = $this->mbtiPdfPayloadBuilder->build($attempt, $result);
        $mbtiPayload = $payload[MbtiPdfPayloadBuilder::PAYLOAD_KEY] ?? [];

        return is_array($mbtiPayload) ? $mbtiPayload : [];
    }

    /**
     * @param  array<string,mixed>  $document
     * @return list<array{heading:string,body:list<string>,bullets:list<string>,chapter_key:string}>
     */
    private function mbtiDocumentChapters(array $document): array
    {
        $chapters = [];
        $sourceChapters = is_array($document['chapters'] ?? null) ? $document['chapters'] : [];
        foreach ($sourceChapters as $chapter) {
            if (! is_array($chapter)) {
                continue;
            }

            $heading = trim((string) ($chapter['title'] ?? ''));
            if ($heading === '') {
                continue;
            }

            $chapters[] = [
                'chapter_key' => trim((string) ($chapter['chapter_key'] ?? 'chapter')),
                'heading' => $heading,
                'body' => $this->stringList($chapter['body'] ?? []),
                'bullets' => $this->stringList($chapter['bullets'] ?? []),
            ];
        }

        return $chapters;
    }

    /**
     * @param  list<string>  $sections
     * @param  array<string,mixed>  $qualityPolicy
     * @param  array<string,mixed>  $normEvidence
     */
    private function buildDocument(
        string $attemptId,
        string $scaleCode,
        bool $locked,
        string $variant,
        string $normsStatus,
        string $qualityLevel,
        array $sections,
        array $qualityPolicy = [],
        array $normEvidence = [],
    ): string {
        $normalizedScale = strtoupper($scaleCode);
        $lines = [
            'Scale: '.$normalizedScale,
            'Variant: '.strtolower($variant),
            'Locked: '.($locked ? 'true' : 'false'),
        ];
        if ($normalizedScale !== 'ENNEAGRAM') {
            array_unshift($lines, 'Attempt ID: '.$attemptId);
        }

        if ($normsStatus !== '') {
            $lines[] = 'Norms Status: '.strtoupper($normsStatus);
        }
        if ($qualityLevel !== '') {
            $lines[] = 'Quality Level: '.strtoupper($qualityLevel);
        }
        foreach (['notice_title', 'notice_body', 'notice_why'] as $field) {
            $value = trim((string) ($qualityPolicy[$field] ?? ''));
            if ($value !== '') {
                $lines[] = $value;
            }
        }
        if (($normEvidence['comparison_allowed'] ?? false) === true) {
            $lines[] = trim((string) ($normEvidence['sample_label'] ?? ''));
            $lines[] = 'Norm version: '.trim((string) ($normEvidence['norm_version'] ?? ''));
            $lines[] = 'Sample: '.(int) ($normEvidence['sample_n'] ?? 0);
            $lines[] = trim((string) ($normEvidence['percentile_explanation'] ?? ''));
        } else {
            $lines[] = trim((string) ($normEvidence['unavailable_explanation'] ?? ''));
        }
        if ($sections !== []) {
            $lines[] = 'Sections: '.implode(', ', $sections);
        }

        return $this->buildSimplePdfDocument('FermatMind Report', $lines);
    }

    /**
     * @param  list<string>  $lines
     */
    private function buildSimplePdfDocument(string $title, array $lines): string
    {
        $title = $this->sanitizePdfText($title);
        $stream = "BT\n/F1 14 Tf\n1 0 0 1 40 800 Tm\n(".$title.") Tj\n/F1 10 Tf\n";

        $y = 780;
        foreach ($lines as $line) {
            $line = $this->sanitizePdfText($line);
            if ($line === '') {
                continue;
            }
            $stream .= "1 0 0 1 40 {$y} Tm\n(".$line.") Tj\n";
            $y -= 14;
            if ($y < 48) {
                break;
            }
        }
        $stream .= "ET\n";

        $objects = [
            "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n",
            "2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n",
            "3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>\nendobj\n",
            "4 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>\nendobj\n",
            "5 0 obj\n<< /Length ".strlen($stream)." >>\nstream\n".$stream."endstream\nendobj\n",
        ];

        $offsets = [0];
        $pdf = "%PDF-1.4\n";
        foreach ($objects as $index => $object) {
            $offsets[$index + 1] = strlen($pdf);
            $pdf .= $object;
        }

        $startXref = strlen($pdf);
        $pdf .= "xref\n0 6\n";
        $pdf .= "0000000000 65535 f \n";
        for ($i = 1; $i <= 5; $i++) {
            $pdf .= sprintf('%010d 00000 n ', $offsets[$i])."\n";
        }
        $pdf .= "trailer\n<< /Size 6 /Root 1 0 R >>\n";
        $pdf .= "startxref\n".$startXref."\n%%EOF\n";

        return $pdf;
    }

    /**
     * @param  array<string,string>  $summary
     * @param  list<array{heading:string,body:list<string>}>  $sections
     */
    private function buildFormalPdfDocument(
        string $title,
        array $summary,
        array $sections,
        string $footer,
        bool $useCjkFont
    ): string {
        $pages = [];
        $operations = [];
        $pageNumber = 1;
        $y = 792;

        $addPage = function () use (&$pages, &$operations, &$pageNumber, &$y, $footer, $useCjkFont): void {
            if ($operations !== []) {
                $this->appendPdfText($operations, 48, 34, $footer.' · '.$pageNumber, 8, $useCjkFont);
                $pages[] = implode('', $operations);
                $pageNumber++;
            }

            $operations = [];
            $y = 792;
        };

        $writeLine = function (string $text, int $size = 10, int $indent = 0, int $gap = 15) use (&$operations, &$y, $addPage, $useCjkFont): void {
            if ($y < 72) {
                $addPage();
            }

            $this->appendPdfText($operations, 48 + $indent, $y, $text, $size, $useCjkFont);
            $y -= $gap;
        };

        $writeLine($title, 20, 0, 28);
        foreach ($summary as $label => $value) {
            $writeLine($label.': '.$value, 10, 0, 15);
        }

        $y -= 10;
        foreach ($sections as $section) {
            $heading = trim($section['heading']);
            if ($heading !== '') {
                $writeLine($heading, 13, 0, 20);
            }

            foreach ($section['body'] as $paragraph) {
                foreach ($this->wrapPdfText($paragraph, $useCjkFont ? 34 : 88) as $line) {
                    $writeLine($line, 10, 10, 15);
                }

                $y -= 3;
            }

            $y -= 8;
        }

        $addPage();

        return $this->buildPdfFromPageStreams($pages, $useCjkFont);
    }

    /**
     * @param  array<string,string>  $summary
     * @param  list<array{heading:string,body:list<string>,bullets:list<string>,chapter_key:string}>  $sections
     * @param  list<array<string,mixed>>  $axisScores
     * @param  list<array<string,mixed>>  $resultPageSections
     */
    private function buildMpdfHtmlDocument(
        string $title,
        string $subtitle,
        array $summary,
        array $sections,
        array $axisScores,
        array $resultPageSections,
        string $footer,
        bool $isChinese
    ): string {
        $tempDir = storage_path('framework/cache/mpdf');
        if (! is_dir($tempDir)) {
            mkdir($tempDir, 0775, true);
        }

        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4',
            'autoScriptToLang' => true,
            'autoLangToFont' => true,
            'tempDir' => $tempDir,
            'margin_left' => 18,
            'margin_right' => 18,
            'margin_top' => 18,
            'margin_bottom' => 16,
            'margin_footer' => 8,
        ]);
        $mpdf->SetCompression(false);
        $mpdf->SetTitle($title);
        $mpdf->SetAuthor('FermatMind');
        $mpdf->SetCreator('FermatMind Report PDF');
        $mpdf->SetHTMLHeader(
            '<table width="100%" style="color:#64748b;font-size:8.5pt;">'
            .'<tr><td width="50%" align="left">FermatMind MBTI</td>'
            .'<td width="50%" align="right">'.$this->escapeHtml($title).'</td></tr></table>'
        );
        $mpdf->SetHTMLFooter(
            '<table width="100%" style="border-top:1px solid #d9eadf;color:#64748b;font-size:9pt;padding-top:6px;">'
            .'<tr><td width="50%" align="left">'.$this->escapeHtml($footer).'</td>'
            .'<td width="50%" align="right">{PAGENO} / {nbpg}</td></tr></table>'
        );
        $mpdf->WriteHTML($this->mbtiReportHtml($title, $subtitle, $summary, $sections, $axisScores, $resultPageSections, $isChinese));

        return $mpdf->Output('', Destination::STRING_RETURN);
    }

    /**
     * @param  array<string,string>  $summary
     * @param  list<array{heading:string,body:list<string>,bullets:list<string>,chapter_key:string}>  $sections
     * @param  list<array<string,mixed>>  $axisScores
     * @param  list<array<string,mixed>>  $resultPageSections
     */
    private function mbtiReportHtml(
        string $title,
        string $subtitle,
        array $summary,
        array $sections,
        array $axisScores,
        array $resultPageSections,
        bool $isChinese
    ): string {
        $fontStack = $isChinese
            ? 'sans-serif'
            : 'DejaVu Sans, Arial, sans-serif';
        $html = '<html><head><meta charset="utf-8"><style>'
            .'@page{margin:18mm 18mm 18mm 18mm;}'
            .'body{font-family:'.$fontStack.';color:#172033;font-size:11.5pt;line-height:1.58;}'
            .'.cover{height:230mm;border-top:7px solid #14946f;padding-top:28mm;background:#f3fbf7;}'
            .'.brand{font-size:10pt;letter-spacing:.08em;text-transform:uppercase;color:#14946f;font-weight:bold;margin-bottom:18mm;}'
            .'h1{font-size:30pt;line-height:1.12;margin:0 0 10mm 0;color:#0f172a;}'
            .'.subtitle{font-size:13pt;color:#475569;width:82%;margin-bottom:16mm;}'
            .'.summary{background:#ffffff;border:1px solid #bfe9d0;border-radius:8px;padding:12px 15px;margin:12px 0 18px 0;}'
            .'.summary-row{margin:5px 0;}'
            .'.label{font-weight:bold;color:#315047;}'
            .'.toc-title{font-size:12pt;color:#14946f;font-weight:bold;margin:20mm 0 5mm;}'
            .'.toc-item{border-bottom:1px solid #e2e8f0;padding:5px 0;color:#334155;}'
            .'.chapter{page-break-before:always;}'
            .'.chapter:first-of-type{page-break-before:always;}'
            .'.chapter-kicker{font-size:9pt;letter-spacing:.08em;text-transform:uppercase;color:#14946f;font-weight:bold;margin-bottom:6px;}'
            .'h2{font-size:20pt;margin:0 0 10px 0;color:#123d34;border-bottom:2px solid #d9eadf;padding-bottom:7px;}'
            .'p{margin:0 0 9px 0;}'
            .'ul{margin:0 0 0 18px;padding:0;}'
            .'li{margin:5px 0;}'
            .'h3{font-size:13.5pt;margin:0 0 5px 0;color:#123d34;}'
            .'.card{border:1px solid #d9eadf;border-radius:8px;padding:10px 12px;margin:0 0 10px 0;background:#ffffff;page-break-inside:avoid;}'
            .'.card-desc{color:#334155;margin-bottom:6px;}'
            .'.tag{display:inline-block;margin:3px 4px 0 0;padding:2px 7px;border-radius:10px;background:#eef8f2;color:#15745b;font-size:8.5pt;}'
            .'.axis-grid{margin:12px 0 18px 0;}'
            .'.axis{margin:0 0 10px 0;}'
            .'.axis-label{font-size:9.5pt;color:#475569;margin-bottom:3px;}'
            .'.axis-track{height:8px;background:#e2e8f0;border-radius:4px;}'
            .'.axis-fill{height:8px;background:#14946f;border-radius:4px;}'
            .'.axis-poles{width:100%;font-size:8.5pt;color:#64748b;margin-top:2px;}'
            .'.boundary{margin-top:14px;padding:10px 12px;background:#f8fafc;border-left:4px solid #14946f;color:#475569;}'
            .'</style></head><body>';
        $html .= '<div class="cover">';
        $html .= '<div class="brand">FermatMind</div>';
        $html .= '<h1>'.$this->escapeHtml($title).'</h1>';
        if ($subtitle !== '') {
            $html .= '<p class="subtitle">'.$this->escapeHtml($subtitle).'</p>';
        }
        $html .= '<div class="summary">';
        foreach ($summary as $label => $value) {
            $html .= '<div class="summary-row"><span class="label">'.$this->escapeHtml($label).':</span> '.$this->escapeHtml($value).'</div>';
        }
        $html .= '</div>';
        $html .= '<div class="toc-title">'.$this->escapeHtml($isChinese ? '报告章节' : 'Report sections').'</div>';
        foreach ($sections as $index => $section) {
            $html .= '<div class="toc-item">'.($index + 1).'. '.$this->escapeHtml((string) $section['heading']).'</div>';
        }
        foreach ($resultPageSections as $index => $section) {
            $title = trim((string) ($section['title'] ?? ''));
            if ($title !== '') {
                $html .= '<div class="toc-item">'.(count($sections) + $index + 1).'. '.$this->escapeHtml($title).'</div>';
            }
        }
        $html .= '</div>';

        foreach ($sections as $index => $section) {
            $chapterKey = (string) ($section['chapter_key'] ?? '');
            $html .= '<div class="chapter">';
            $html .= '<div class="chapter-kicker">'.$this->escapeHtml($isChinese ? '第 '.($index + 1).' 章' : 'Chapter '.($index + 1)).'</div>';
            $html .= '<h2>'.$this->escapeHtml((string) $section['heading']).'</h2>';
            if ($chapterKey === 'dimension_explanation' && $axisScores !== []) {
                $html .= '<div class="axis-grid">';
                foreach ($axisScores as $axis) {
                    $axisCode = $this->escapeHtml((string) ($axis['axis'] ?? ''));
                    $axisName = trim((string) ($axis['label'] ?? ''));
                    $leftLabel = trim((string) ($axis['left_label'] ?? ''));
                    $rightLabel = trim((string) ($axis['right_label'] ?? ''));
                    $state = trim((string) ($axis['state'] ?? ''));
                    $percent = max(0, min(100, (int) round((float) ($axis['percent'] ?? 0))));
                    $labelParts = array_filter([$axisName !== '' ? $axisName : $axisCode, $axisCode, $state]);
                    $label = implode(' · ', $labelParts);
                    $html .= '<div class="axis">';
                    $html .= '<div class="axis-label">'.$this->escapeHtml($label).' · '.$percent.'%</div>';
                    $html .= '<div class="axis-track"><div class="axis-fill" style="width:'.$percent.'%;"></div></div>';
                    if ($leftLabel !== '' || $rightLabel !== '') {
                        $html .= '<table class="axis-poles"><tr><td align="left">'.$this->escapeHtml($leftLabel).'</td><td align="right">'.$this->escapeHtml($rightLabel).'</td></tr></table>';
                    }
                    $html .= '</div>';
                }
                $html .= '</div>';
            }
            $html .= '<ul>';
            foreach ($section['body'] as $paragraph) {
                $html .= '<li>'.$this->escapeHtml($paragraph).'</li>';
            }
            foreach ($section['bullets'] as $bullet) {
                $html .= '<li>'.$this->escapeHtml($bullet).'</li>';
            }
            $html .= '</ul>';
            $html .= '</div>';
        }

        foreach ($resultPageSections as $index => $section) {
            $title = trim((string) ($section['title'] ?? ''));
            $cards = is_array($section['cards'] ?? null) ? $section['cards'] : [];
            if ($title === '' || $cards === []) {
                continue;
            }

            $html .= '<div class="chapter">';
            $html .= '<div class="chapter-kicker">'.$this->escapeHtml($isChinese ? '结果页模块 '.($index + 1) : 'Result page section '.($index + 1)).'</div>';
            $html .= '<h2>'.$this->escapeHtml($title).'</h2>';
            foreach ($cards as $card) {
                if (! is_array($card)) {
                    continue;
                }

                $cardTitle = trim((string) ($card['title'] ?? ''));
                $description = trim((string) ($card['description'] ?? ''));
                $bullets = $this->stringList($card['bullets'] ?? []);
                $tips = $this->stringList($card['tips'] ?? []);
                $tags = $this->stringList($card['tags'] ?? []);
                if ($cardTitle === '' && $description === '' && $bullets === [] && $tips === []) {
                    continue;
                }

                $html .= '<div class="card">';
                if ($cardTitle !== '') {
                    $html .= '<h3>'.$this->escapeHtml($cardTitle).'</h3>';
                }
                if ($description !== '') {
                    $html .= '<p class="card-desc">'.$this->escapeHtml($description).'</p>';
                }
                if ($bullets !== [] || $tips !== []) {
                    $html .= '<ul>';
                    foreach (array_merge($bullets, $tips) as $line) {
                        $html .= '<li>'.$this->escapeHtml($line).'</li>';
                    }
                    $html .= '</ul>';
                }
                foreach ($tags as $tag) {
                    $html .= '<span class="tag">'.$this->escapeHtml($tag).'</span>';
                }
                $html .= '</div>';
            }
            $html .= '</div>';
        }

        $html .= '<div class="boundary">'.$this->escapeHtml($isChinese
            ? '本报告用于自我理解和讨论，不用于诊断、录用筛选、升学录取或结果保证。'
            : 'This report supports reflection and discussion. It is not a diagnosis, hiring screen, admission predictor, or outcome guarantee.').'</div>';

        return $html.'</body></html>';
    }

    /**
     * @return list<string>
     */
    private function stringList(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $out = [];
        foreach ($value as $item) {
            $line = is_scalar($item) ? trim((string) $item) : '';
            if ($line !== '') {
                $out[] = $line;
            }
        }

        return $out;
    }

    /**
     * @param  list<string>  $operations
     */
    private function appendPdfText(array &$operations, int $x, int $y, string $text, int $size, bool $useCjkFont): void
    {
        if ($useCjkFont) {
            $operations[] = sprintf("BT /F2 %d Tf 1 0 0 1 %d %d Tm <%s> Tj ET\n", $size, $x, $y, $this->utf16Hex($text));

            return;
        }

        $operations[] = sprintf("BT /F1 %d Tf 1 0 0 1 %d %d Tm (%s) Tj ET\n", $size, $x, $y, $this->sanitizePdfText($text));
    }

    /**
     * @param  list<string>  $pages
     */
    private function buildPdfFromPageStreams(array $pages, bool $includeCjkFont): string
    {
        $objects = [
            1 => "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n",
        ];
        $objects[3] = "3 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>\nendobj\n";
        if ($includeCjkFont) {
            $objects[4] = "4 0 obj\n<< /Type /Font /Subtype /Type0 /BaseFont /STSong-Light /Encoding /UniGB-UCS2-H /DescendantFonts [5 0 R] >>\nendobj\n";
            $objects[5] = "5 0 obj\n<< /Type /Font /Subtype /CIDFontType0 /BaseFont /STSong-Light /CIDSystemInfo << /Registry (Adobe) /Ordering (GB1) /Supplement 2 >> /FontDescriptor 6 0 R >>\nendobj\n";
            $objects[6] = "6 0 obj\n<< /Type /FontDescriptor /FontName /STSong-Light /Flags 6 /FontBBox [0 -200 1000 900] /ItalicAngle 0 /Ascent 880 /Descent -120 /CapHeight 700 /StemV 80 >>\nendobj\n";
        }

        $nextObjectId = $includeCjkFont ? 7 : 4;
        $pageObjectIds = [];
        foreach ($pages as $stream) {
            $pageObjectId = $nextObjectId++;
            $contentObjectId = $nextObjectId++;
            $pageObjectIds[] = $pageObjectId;

            $fontResources = '/F1 3 0 R';
            if ($includeCjkFont) {
                $fontResources .= ' /F2 4 0 R';
            }

            $objects[$pageObjectId] = sprintf(
                "%d 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << %s >> >> /Contents %d 0 R >>\nendobj\n",
                $pageObjectId,
                $fontResources,
                $contentObjectId
            );
            $objects[$contentObjectId] = sprintf(
                "%d 0 obj\n<< /Length %d >>\nstream\n%sendstream\nendobj\n",
                $contentObjectId,
                strlen($stream),
                $stream
            );
        }

        $objects[2] = sprintf(
            "2 0 obj\n<< /Type /Pages /Kids [%s] /Count %d >>\nendobj\n",
            implode(' ', array_map(static fn (int $id): string => $id.' 0 R', $pageObjectIds)),
            count($pageObjectIds)
        );
        ksort($objects);

        $offsets = [0];
        $pdf = "%PDF-1.4\n";
        foreach ($objects as $index => $object) {
            $offsets[$index] = strlen($pdf);
            $pdf .= $object;
        }

        $maxObjectId = max(array_keys($objects));
        $startXref = strlen($pdf);
        $pdf .= "xref\n0 ".($maxObjectId + 1)."\n";
        $pdf .= "0000000000 65535 f \n";
        for ($i = 1; $i <= $maxObjectId; $i++) {
            $pdf .= sprintf('%010d 00000 n ', $offsets[$i] ?? 0)."\n";
        }
        $pdf .= "trailer\n<< /Size ".($maxObjectId + 1)." /Root 1 0 R >>\n";
        $pdf .= "startxref\n".$startXref."\n%%EOF\n";

        return $pdf;
    }

    /**
     * @return list<string>
     */
    private function wrapPdfText(string $text, int $limit): array
    {
        $text = trim($text);
        if ($text === '') {
            return [];
        }

        $lines = [];
        while ($this->textLength($text) > $limit) {
            $lines[] = $this->textSlice($text, 0, $limit);
            $text = trim($this->textSlice($text, $limit));
        }
        if ($text !== '') {
            $lines[] = $text;
        }

        return $lines;
    }

    private function utf16Hex(string $value): string
    {
        $encoded = mb_convert_encoding($value, 'UTF-16BE', 'UTF-8');

        return strtoupper(bin2hex($encoded));
    }

    private function textLength(string $value): int
    {
        return mb_strlen($value, 'UTF-8');
    }

    private function textSlice(string $value, int $start, ?int $length = null): string
    {
        return mb_substr($value, $start, $length, 'UTF-8');
    }

    private function escapeHtml(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function sanitizePdfText(string $value): string
    {
        $value = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $value);

        return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $value) ?? '';
    }

    private function legacyDrainEnabled(): bool
    {
        return (bool) config('storage_rollout.legacy_drain_enabled', false);
    }
}
