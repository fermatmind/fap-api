<?php

namespace App\Http\Controllers\API\V0_3;

use App\Exceptions\Api\ApiProblemException;
use App\Http\Controllers\Controller;
use App\Services\Assessment\Jung\JungBank;
use App\Services\BigFive\BigFiveFormCatalog;
use App\Services\Content\BigFivePackLoader;
use App\Services\Content\ClinicalComboPackLoader;
use App\Services\Content\EnneagramPackLoader;
use App\Services\Content\Eq60PackLoader;
use App\Services\Content\QuestionsService;
use App\Services\Content\RiasecPackLoader;
use App\Services\Content\Sds20PackLoader;
use App\Services\Content\TaiwanQuestionBank;
use App\Services\Enneagram\EnneagramFormCatalog;
use App\Services\Enneagram\EnneagramTechnicalNoteService;
use App\Services\Iq\IqOwnerOriginal30BankService;
use App\Services\Mbti\MbtiFormCatalog;
use App\Services\Riasec\RiasecFormCatalog;
use App\Services\Riasec\RiasecTechnicalNoteService;
use App\Services\Scale\PublicScaleInputGuard;
use App\Services\Scale\ScaleCodeInputGuard;
use App\Services\Scale\ScaleCodeResponseProjector;
use App\Services\Scale\ScaleIdentityResolver;
use App\Services\Scale\ScaleRegistry;
use App\Support\CacheKeys;
use App\Support\OrgContext;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class ScalesController extends Controller
{
    private const CACHE_DEBUG_HEADER = 'X-FAP-Cache';

    public function __construct(
        private ScaleRegistry $registry,
        private ScaleIdentityResolver $identityResolver,
        private ScaleCodeResponseProjector $responseProjector,
        private ScaleCodeInputGuard $inputGuard,
        private PublicScaleInputGuard $publicInputGuard,
        private OrgContext $orgContext,
        private MbtiFormCatalog $mbtiFormCatalog,
        private BigFiveFormCatalog $bigFiveFormCatalog,
        private EnneagramFormCatalog $enneagramFormCatalog,
        private RiasecFormCatalog $riasecFormCatalog,
    ) {}

    /**
     * GET /api/v0.3/scales
     */
    public function index(Request $request): JsonResponse
    {
        $orgId = $this->orgContext->orgId();
        $items = $this->registry->listVisible($orgId);

        return response()->json([
            'ok' => true,
            'items' => $items,
        ]);
    }

    /**
     * GET /api/v0.3/scales/{scale_code}
     */
    public function show(Request $request, string $scale_code): JsonResponse
    {
        $orgId = $this->orgContext->orgId();
        $code = $this->publicInputGuard->normalizeScaleCode($scale_code);
        if ($code === null) {
            return response()->json([
                'ok' => false,
                'error_code' => 'SCALE_REQUIRED',
                'message' => 'scale_code is required.',
            ], 400);
        }
        $this->inputGuard->assertAccepted($code);

        $row = $this->registry->getByCode($code, $orgId);
        if (! $row) {
            return response()->json([
                'ok' => false,
                'error_code' => 'NOT_FOUND',
                'message' => 'scale not found.',
            ], 404);
        }

        $scaleCodeMeta = $this->buildScaleCodeMeta($code, $row);

        return response()->json(array_merge([
            'ok' => true,
            'scale_code' => $scaleCodeMeta['scale_code'],
            'item' => $row,
        ], $scaleCodeMeta));
    }

    /**
     * GET /api/v0.3/scales/{scale_code}/technical-note
     */
    public function technicalNote(
        Request $request,
        string $scale_code,
        EnneagramTechnicalNoteService $enneagramTechnicalNoteService,
        RiasecTechnicalNoteService $riasecTechnicalNoteService
    ): JsonResponse {
        $orgId = $this->orgContext->orgId();
        $code = $this->publicInputGuard->normalizeScaleCode($scale_code);
        if ($code === null) {
            return response()->json([
                'ok' => false,
                'error_code' => 'SCALE_REQUIRED',
                'message' => 'scale_code is required.',
            ], 400);
        }
        $this->inputGuard->assertAccepted($code);

        $row = $this->registry->getByCode($code, $orgId);
        if (! $row) {
            return response()->json([
                'ok' => false,
                'error_code' => 'NOT_FOUND',
                'message' => 'scale not found.',
            ], 404);
        }

        $resolvedScaleCode = strtoupper(trim((string) ($row['code'] ?? $code)));
        if (! in_array($resolvedScaleCode, ['ENNEAGRAM', 'RIASEC'], true)) {
            return response()->json([
                'ok' => false,
                'error_code' => 'SCALE_NOT_SUPPORTED',
                'message' => 'technical note contract is only available for ENNEAGRAM or RIASEC.',
            ], 422);
        }

        $scaleCodeMeta = $this->buildScaleCodeMeta($code, $row);
        $locale = trim((string) $request->query('locale', $request->header('X-FAP-Locale', 'zh-CN')));
        if (! in_array($locale, ['en', 'zh', 'zh-CN'], true)) {
            return response()->json(['ok' => false, 'error_code' => 'INVALID_LOCALE'], 422);
        }
        $locale = $locale === 'en' ? 'en' : 'zh-CN';
        $contract = $resolvedScaleCode === 'RIASEC'
            ? $riasecTechnicalNoteService->contract($locale)
            : $enneagramTechnicalNoteService->contract($locale);

        return response()->json(array_merge([
            'ok' => true,
            'scale_code' => $scaleCodeMeta['scale_code'],
        ], $scaleCodeMeta, $contract));
    }

    /**
     * GET /api/v0.3/scales/{scale_code}/questions
     */
    public function questions(
        Request $request,
        string $scale_code,
        QuestionsService $questionsService,
        BigFivePackLoader $bigFivePackLoader,
        ClinicalComboPackLoader $clinicalPackLoader,
        Sds20PackLoader $sds20PackLoader,
        Eq60PackLoader $eq60PackLoader,
        EnneagramPackLoader $enneagramPackLoader,
        RiasecPackLoader $riasecPackLoader
    ): JsonResponse {
        try {
            $orgId = $this->orgContext->orgId();
            $code = $this->publicInputGuard->normalizeScaleCode($scale_code);
            if ($code === null) {
                return response()->json([
                    'ok' => false,
                    'error_code' => 'SCALE_REQUIRED',
                    'message' => 'scale_code is required.',
                ], 400);
            }
            $this->inputGuard->assertAccepted($code);

            $row = $this->registry->getByCode($code, $orgId);
            if (! $row) {
                return response()->json([
                    'ok' => false,
                    'error_code' => 'NOT_FOUND',
                    'message' => 'scale not found.',
                ], 404);
            }
            $resolvedScaleCode = strtoupper(trim((string) ($row['code'] ?? $code)));
            $scaleCodeMeta = $this->buildScaleCodeMeta($code, $row);

            if (config('content_packs.iq_forms.default_form_code') === IqOwnerOriginal30BankService::MIXED52_FORM_CODE
                && in_array($resolvedScaleCode, [IqOwnerOriginal30BankService::SCALE_CODE, IqOwnerOriginal30BankService::LEGACY_SCALE_CODE], true)) {
                $requestedForm = strtoupper((string) $this->requestedFormCode($request));
                if (in_array($requestedForm, [IqOwnerOriginal30BankService::FORM_CODE, IqOwnerOriginal30BankService::MERGED_FORM_CODE], true)) {
                    throw new ApiProblemException(410, 'FORM_RETIRED', 'This assessment form no longer accepts new attempts.');
                }

                throw new ApiProblemException(409, 'IQ_ATTEMPT_REQUIRED', 'Start an IQ attempt to load its current question.');
            }

            $packId = (string) ($row['default_pack_id'] ?? '');
            $dirVersion = (string) ($row['default_dir_version'] ?? '');
            $resolvedFormCode = null;
            $resolvedQuestionCount = 0;
            if ($resolvedScaleCode === 'MBTI') {
                $resolvedForm = $this->mbtiFormCatalog->resolve(
                    $this->requestedFormCode($request),
                    $packId
                );
                $packId = (string) ($resolvedForm['pack_id'] ?? $packId);
                $dirVersion = (string) ($resolvedForm['dir_version'] ?? $dirVersion);
                $resolvedFormCode = (string) ($resolvedForm['form_code'] ?? 'mbti_144');
            } elseif ($resolvedScaleCode === 'BIG5_OCEAN') {
                $resolvedForm = $this->bigFiveFormCatalog->resolveActive(
                    $this->requestedFormCode($request),
                    $packId
                );
                $packId = (string) ($resolvedForm['pack_id'] ?? $packId);
                $dirVersion = (string) ($resolvedForm['dir_version'] ?? $dirVersion);
                $resolvedFormCode = (string) ($resolvedForm['form_code'] ?? 'big5_90');
                $resolvedQuestionCount = (int) ($resolvedForm['question_count'] ?? 0);
            } elseif ($resolvedScaleCode === 'ENNEAGRAM') {
                $resolvedForm = $this->enneagramFormCatalog->resolveActive(
                    $this->requestedFormCode($request),
                    $packId
                );
                $packId = (string) ($resolvedForm['pack_id'] ?? $packId);
                $dirVersion = (string) ($resolvedForm['dir_version'] ?? $dirVersion);
                $resolvedFormCode = (string) ($resolvedForm['form_code'] ?? 'enneagram_likert_105');
                $resolvedQuestionCount = (int) ($resolvedForm['question_count'] ?? 0);
            } elseif ($resolvedScaleCode === 'RIASEC') {
                $resolvedForm = $this->riasecFormCatalog->resolve(
                    $this->requestedFormCode($request),
                    $packId
                );
                $packId = (string) ($resolvedForm['pack_id'] ?? $packId);
                $dirVersion = (string) ($resolvedForm['dir_version'] ?? $dirVersion);
                $resolvedFormCode = (string) ($resolvedForm['form_code'] ?? 'riasec_60');
                $resolvedQuestionCount = (int) ($resolvedForm['question_count'] ?? 0);
            }
            if ($packId === '' || $dirVersion === '') {
                return response()->json([
                    'ok' => false,
                    'error_code' => 'PACK_NOT_CONFIGURED',
                    'message' => 'scale pack not configured.',
                ], 503);
            }

            $region = $this->publicInputGuard->normalizeRequestedRegion(
                $request,
                (string) ($row['default_region'] ?? config('content_packs.default_region', 'GLOBAL'))
            );
            $locale = $this->publicInputGuard->normalizeRequestedLocale(
                $request,
                (string) ($row['default_locale'] ?? config('content_packs.default_locale', 'en'))
            );
            $this->publicInputGuard->assertSafeContentIdentifier($packId, 'pack_id');
            $this->publicInputGuard->assertSafeContentIdentifier($dirVersion, 'dir_version');

            if (JungBank::supports($resolvedScaleCode)) {
                $bank = new JungBank($resolvedScaleCode);
                $form = $this->requestedFormCode($request);
                if ($form !== null && $form !== '' && $form !== $bank->data['formCode']) {
                    throw new ApiProblemException(422, 'INVALID_FORM', 'Invalid Jung form.');
                }
                if (! in_array($locale, ['zh-CN', 'en'], true)) {
                    throw new ApiProblemException(422, 'INVALID_LOCALE', 'Unsupported Jung locale.');
                }

                return response()->json(TaiwanQuestionBank::display([
                    'ok' => true,
                    'scale_code' => $resolvedScaleCode,
                    'region' => $region,
                    'locale' => $locale,
                    'pack_id' => $packId,
                    'dir_version' => $dirVersion,
                    'content_package_version' => $bank->data['itemBankVersion'],
                    'form_code' => $bank->data['formCode'],
                    'questions' => ['schema' => 'fap.questions.v1', 'items' => $bank->questions($locale)],
                    'meta' => ['question_count' => count($bank->data['items']), 'content_manifest_hash' => $bank->hash],
                ] + $scaleCodeMeta, $request->query('display_locale')));
            }

            $assetsBaseUrlOverride = $request->attributes->get('assets_base_url');
            $assetsBaseUrlOverride = is_string($assetsBaseUrlOverride) ? $assetsBaseUrlOverride : null;

            $cacheStore = Cache::store((string) config(
                'content_packs.questions_response_cache_store',
                config('content_packs.mbti_response_cache_store', 'hot_redis')
            ));
            $cacheTtl = max(1, (int) config(
                'content_packs.questions_response_cache_ttl_seconds',
                config('content_packs.mbti_questions_cache_ttl_seconds', 600)
            ));
            $cacheKey = null;
            if ($this->shouldCacheQuestionsResponse($resolvedScaleCode)) {
                $cacheKey = CacheKeys::scaleQuestions(
                    $orgId,
                    $resolvedScaleCode,
                    $code,
                    $packId,
                    $dirVersion,
                    $resolvedFormCode,
                    $locale,
                    $region,
                    $assetsBaseUrlOverride
                );
                $cached = $cacheStore->get($cacheKey);
                if (is_array($cached)) {
                    $this->logCacheEvent('questions_hit', $cacheKey, [
                        'org_id' => $orgId,
                        'scale_code' => $resolvedScaleCode,
                        'requested_scale_code' => $code,
                        'form_code' => $resolvedFormCode,
                        'locale' => $locale,
                        'region' => $region,
                    ]);

                    return $this->cacheableJson($cached, 'hit');
                }
            }

            if ($resolvedScaleCode === 'BIG5_OCEAN') {
                $version = $dirVersion !== '' ? $dirVersion : (string) ($row['default_dir_version'] ?? BigFivePackLoader::PACK_VERSION);
                $normalizedLocale = $this->normalizeBigFiveLocale($locale);
                $compiledMin = $bigFivePackLoader->readCompiledJson('questions.min.compiled.json', $version);
                $compiled = null;
                $questionsDoc = null;
                $contentPackageVersion = $version;
                $policyCompiled = $bigFivePackLoader->readCompiledJson('policy.compiled.json', $version);
                $legalCompiled = $bigFivePackLoader->readCompiledJson('legal.compiled.json', $version);

                if (is_array($compiledMin)) {
                    $questionsDoc = $this->buildBigFiveQuestionsDocFromMin($compiledMin, $normalizedLocale, $resolvedQuestionCount);
                    $contentPackageVersion = (string) ($compiledMin['pack_version'] ?? $version);
                }

                if (! is_array($questionsDoc)) {
                    $compiled = $bigFivePackLoader->readCompiledJson('questions.compiled.json', $version);
                    if (! is_array($compiled)) {
                        return response()->json([
                            'ok' => false,
                            'error_code' => 'COMPILED_MISSING',
                            'message' => 'BIG5_OCEAN compiled questions missing.',
                        ], 503);
                    }

                    $questionsDocByLocale = is_array($compiled['questions_doc_by_locale'] ?? null)
                        ? $compiled['questions_doc_by_locale']
                        : [];
                    $questionsDoc = $questionsDocByLocale[$normalizedLocale] ?? ($compiled['questions_doc'] ?? null);
                    if (! is_array($questionsDoc)) {
                        return response()->json([
                            'ok' => false,
                            'error_code' => 'COMPILED_INVALID',
                            'message' => 'BIG5_OCEAN compiled questions invalid.',
                        ], 503);
                    }
                    $contentPackageVersion = (string) ($compiled['pack_version'] ?? $version);
                }

                $policy = is_array($policyCompiled['policy'] ?? null) ? $policyCompiled['policy'] : [];
                $legal = is_array($legalCompiled['legal'] ?? null) ? $legalCompiled['legal'] : [];
                $validityItemsRaw = is_array($policy['validity_items'] ?? null) ? $policy['validity_items'] : [];
                $validityItems = [];
                foreach ($validityItemsRaw as $item) {
                    if (! is_array($item)) {
                        continue;
                    }
                    $itemId = trim((string) ($item['item_id'] ?? ''));
                    if ($itemId === '') {
                        continue;
                    }
                    $prompt = $normalizedLocale === 'zh-CN'
                        ? trim((string) ($item['prompt_zh'] ?? ''))
                        : trim((string) ($item['prompt_en'] ?? ''));

                    $validityItems[] = [
                        'item_id' => $itemId,
                        'text' => $prompt,
                        'required' => (bool) ($item['required'] ?? false),
                    ];
                }

                $disclaimerTexts = is_array($legal['texts'] ?? null) ? $legal['texts'] : [];
                $policyDisclaimerTexts = is_array($policy['disclaimer'] ?? null) ? $policy['disclaimer'] : [];
                $disclaimerText = trim((string) ($disclaimerTexts[$normalizedLocale] ?? ''));
                if ($disclaimerText === '') {
                    $disclaimerText = trim((string) ($policyDisclaimerTexts[$normalizedLocale] ?? ''));
                }

                $disclaimerVersion = trim((string) ($legal['disclaimer_version'] ?? ''));
                if ($disclaimerVersion === '') {
                    $disclaimerVersion = 'BIG5_OCEAN_'.$version;
                }
                $disclaimerHash = trim((string) ($legal['hash'] ?? ''));
                if ($disclaimerHash === '') {
                    $disclaimerHash = hash('sha256', $disclaimerVersion.'|'.$disclaimerText);
                }

                $payload = [
                    'ok' => true,
                    'scale_code' => $scaleCodeMeta['scale_code'],
                    'region' => $region,
                    'locale' => $normalizedLocale,
                    'pack_id' => $packId,
                    'dir_version' => $dirVersion,
                    'content_package_version' => $contentPackageVersion,
                    'form_code' => $resolvedFormCode,
                    'questions' => $questionsDoc,
                    'meta' => [
                        'validity_items' => $validityItems,
                        'disclaimer_version' => $disclaimerVersion,
                        'disclaimer_hash' => $disclaimerHash,
                        'disclaimer_text' => $disclaimerText,
                    ],
                ] + $scaleCodeMeta;

                return $this->cacheQuestionsPayload($payload, $cacheStore, $cacheKey, $cacheTtl, [
                    'org_id' => $orgId,
                    'scale_code' => $resolvedScaleCode,
                    'requested_scale_code' => $code,
                    'form_code' => $resolvedFormCode,
                    'locale' => $normalizedLocale,
                    'region' => $region,
                ]);
            }

            if ($resolvedScaleCode === 'ENNEAGRAM') {
                $version = $dirVersion !== '' ? $dirVersion : EnneagramPackLoader::PACK_VERSION;
                $doc = $enneagramPackLoader->loadQuestionsDoc($locale, $version);
                $localeResolved = (string) ($doc['locale_resolved'] ?? $enneagramPackLoader->normalizeLocale($locale));

                $payload = [
                    'ok' => true,
                    'scale_code' => $scaleCodeMeta['scale_code'],
                    'region' => $region,
                    'locale' => $localeResolved,
                    'pack_id' => $packId,
                    'dir_version' => $dirVersion,
                    'content_package_version' => $version,
                    'form_code' => $resolvedFormCode,
                    'questions' => [
                        'schema' => 'fap.questions.v1',
                        'items' => is_array($doc['items'] ?? null) ? $doc['items'] : [],
                    ],
                    'meta' => [
                        'locale_requested' => (string) ($doc['locale_requested'] ?? $locale),
                        'locale_resolved' => $localeResolved,
                        'question_count' => $resolvedQuestionCount,
                    ],
                ] + $scaleCodeMeta;

                return $this->cacheQuestionsPayload($payload, $cacheStore, $cacheKey, $cacheTtl, [
                    'org_id' => $orgId,
                    'scale_code' => $resolvedScaleCode,
                    'requested_scale_code' => $code,
                    'form_code' => $resolvedFormCode,
                    'locale' => $localeResolved,
                    'region' => $region,
                ]);
            }

            if ($resolvedScaleCode === 'RIASEC') {
                $version = $dirVersion !== '' ? $dirVersion : RiasecPackLoader::PACK_VERSION;
                $doc = $riasecPackLoader->loadQuestionsDoc($locale, $version);
                $localeResolved = (string) ($doc['locale_resolved'] ?? $riasecPackLoader->normalizeLocale($locale));

                $payload = [
                    'ok' => true,
                    'scale_code' => $scaleCodeMeta['scale_code'],
                    'region' => $region,
                    'locale' => $localeResolved,
                    'pack_id' => $packId,
                    'dir_version' => $dirVersion,
                    'content_package_version' => $version,
                    'form_code' => $resolvedFormCode,
                    'questions' => [
                        'schema' => 'fap.questions.v1',
                        'items' => is_array($doc['items'] ?? null) ? $doc['items'] : [],
                    ],
                    'meta' => [
                        'locale_requested' => (string) ($doc['locale_requested'] ?? $locale),
                        'locale_resolved' => $localeResolved,
                        'question_count' => $resolvedQuestionCount,
                        'form_kind' => (string) ($doc['form_kind'] ?? ''),
                        'option_anchors' => is_array($doc['option_anchors'] ?? null) ? $doc['option_anchors'] : [],
                        'dimension_codes' => is_array($doc['dimension_codes'] ?? null) ? $doc['dimension_codes'] : ['R', 'I', 'A', 'S', 'E', 'C'],
                    ],
                ] + $scaleCodeMeta;

                return $this->cacheQuestionsPayload($payload, $cacheStore, $cacheKey, $cacheTtl, [
                    'org_id' => $orgId,
                    'scale_code' => $resolvedScaleCode,
                    'requested_scale_code' => $code,
                    'form_code' => $resolvedFormCode,
                    'locale' => $localeResolved,
                    'region' => $region,
                ]);
            }

            if ($resolvedScaleCode === 'CLINICAL_COMBO_68') {
                $version = (string) ($row['default_dir_version'] ?? ClinicalComboPackLoader::PACK_VERSION);
                $doc = $clinicalPackLoader->loadQuestionsDoc($locale, $version);
                $consent = $clinicalPackLoader->loadConsent((string) ($doc['locale_resolved'] ?? $locale), $version);
                $privacyAddendum = $clinicalPackLoader->loadPrivacyAddendum((string) ($doc['locale_resolved'] ?? $locale), $version);
                $crisisResources = $clinicalPackLoader->loadCrisisResources((string) ($doc['locale_resolved'] ?? $locale), $region, $version);

                return response()->json([
                    'ok' => true,
                    'scale_code' => $scaleCodeMeta['scale_code'],
                    'region' => $region,
                    'locale' => (string) ($doc['locale_resolved'] ?? 'zh-CN'),
                    'pack_id' => $packId,
                    'dir_version' => $dirVersion,
                    'content_package_version' => $version,
                    'questions' => [
                        'schema' => 'fap.questions.v1',
                        'items' => is_array($doc['items'] ?? null) ? $doc['items'] : [],
                    ],
                    'meta' => [
                        'locale_requested' => (string) ($doc['locale_requested'] ?? $locale),
                        'locale_resolved' => (string) ($doc['locale_resolved'] ?? 'zh-CN'),
                        'modules' => is_array($doc['modules'] ?? null) ? $doc['modules'] : [],
                        'disclaimer_text' => (string) ($doc['disclaimer_text'] ?? ''),
                        'consent' => $consent,
                        'privacy_addendum' => $privacyAddendum,
                        'crisis_resources' => $crisisResources,
                    ],
                ] + $scaleCodeMeta);
            }

            if ($resolvedScaleCode === 'SDS_20') {
                $version = (string) ($row['default_dir_version'] ?? Sds20PackLoader::PACK_VERSION);
                $doc = $sds20PackLoader->loadQuestionsDoc($locale, $version);
                $localeResolved = (string) ($doc['locale_resolved'] ?? $sds20PackLoader->normalizeLocale($locale));
                $landing = $sds20PackLoader->loadLanding($localeResolved, $version);
                $sourceCatalog = $sds20PackLoader->loadSourceCatalog($version);
                $optionsFormat = $sds20PackLoader->loadOptionsFormat($localeResolved, $version);

                return response()->json([
                    'ok' => true,
                    'scale_code' => $scaleCodeMeta['scale_code'],
                    'region' => $region,
                    'locale' => $localeResolved,
                    'pack_id' => $packId,
                    'dir_version' => $dirVersion,
                    'content_package_version' => $version,
                    'questions' => [
                        'schema' => 'fap.questions.v1',
                        'items' => is_array($doc['items'] ?? null) ? $doc['items'] : [],
                    ],
                    'options' => [
                        'format' => $optionsFormat,
                    ],
                    'meta' => [
                        'locale_requested' => (string) ($doc['locale_requested'] ?? $locale),
                        'locale_resolved' => $localeResolved,
                        'consent' => [
                            'required' => (bool) data_get($landing, 'consent.required', true),
                            'version' => (string) data_get($landing, 'consent.version', ''),
                            'hash' => (string) data_get($landing, 'consent.hash', ''),
                            'text' => (string) data_get($landing, 'consent.text', ''),
                        ],
                        'disclaimer' => [
                            'version' => (string) data_get($landing, 'disclaimer.version', ''),
                            'hash' => (string) data_get($landing, 'disclaimer.hash', ''),
                            'text' => (string) data_get($landing, 'disclaimer.text', ''),
                        ],
                        'source' => [
                            'items' => $sourceCatalog,
                        ],
                    ],
                ] + $scaleCodeMeta);
            }

            if ($resolvedScaleCode === 'EQ_60') {
                $version = (string) ($row['default_dir_version'] ?? Eq60PackLoader::PACK_VERSION);
                $doc = $eq60PackLoader->loadQuestionsDoc($locale, $version);
                $localeResolved = (string) ($doc['locale_resolved'] ?? $eq60PackLoader->normalizeLocale($locale));
                $landing = $eq60PackLoader->loadLanding($version);
                $localizedLanding = is_array($landing[$localeResolved] ?? null) ? (array) $landing[$localeResolved] : [];
                $reportAssets = $eq60PackLoader->loadReportAssets($version);
                $seoGeoAssets = (array) data_get($reportAssets, 'assets.seo_geo_authority.assets', []);
                $seoGeoAuthorityAsset = is_array($seoGeoAssets['eq.seo_geo_authority.en_landing.default'] ?? null)
                    ? (array) $seoGeoAssets['eq.seo_geo_authority.en_landing.default']
                    : [];
                $seoGeoAuthority = is_array($seoGeoAuthorityAsset[$localeResolved] ?? null) ? (array) $seoGeoAuthorityAsset[$localeResolved] : [];
                $seoGeoPublicPage = (array) data_get($reportAssets, 'assets.seo_geo_authority.public_page', []);

                $payload = [
                    'ok' => true,
                    'scale_code' => $scaleCodeMeta['scale_code'],
                    'region' => $region,
                    'locale' => $localeResolved,
                    'pack_id' => $packId,
                    'dir_version' => $dirVersion,
                    'content_package_version' => $version,
                    'questions' => [
                        'schema' => 'fap.questions.v1',
                        'items' => is_array($doc['items'] ?? null) ? $doc['items'] : [],
                    ],
                    'meta' => [
                        'locale_requested' => (string) ($doc['locale_requested'] ?? $locale),
                        'locale_resolved' => $localeResolved,
                        'option_anchors' => is_array($doc['option_anchors'] ?? null) ? $doc['option_anchors'] : [],
                        'dimension_codes' => is_array($doc['dimension_codes'] ?? null) ? $doc['dimension_codes'] : ['SA', 'ER', 'EM', 'RM'],
                        'landing' => [
                            'title' => (string) ($localizedLanding['title'] ?? ''),
                            'subtitle' => (string) ($localizedLanding['subtitle'] ?? ''),
                            'consent' => is_array($localizedLanding['consent'] ?? null) ? $localizedLanding['consent'] : [],
                            'disclaimer' => is_array($localizedLanding['disclaimer'] ?? null) ? $localizedLanding['disclaimer'] : [],
                        ],
                        'seo_geo_authority' => $this->projectEqSeoGeoAuthority($seoGeoAuthority, $seoGeoPublicPage),
                    ],
                ] + $scaleCodeMeta;

                return $this->cacheQuestionsPayload($payload, $cacheStore, $cacheKey, $cacheTtl, [
                    'org_id' => $orgId,
                    'scale_code' => $resolvedScaleCode,
                    'requested_scale_code' => $code,
                    'form_code' => $resolvedFormCode,
                    'locale' => $localeResolved,
                    'region' => $region,
                ]);
            }

            $loaded = $questionsService->loadByPack($packId, $dirVersion, $assetsBaseUrlOverride);
            if (! ($loaded['ok'] ?? false)) {
                $error = (string) ($loaded['error_code'] ?? $loaded['error'] ?? 'READ_FAILED');
                $status = $error === 'NOT_FOUND' ? 404 : 503;

                return response()->json([
                    'ok' => false,
                    'error_code' => $error,
                    'message' => (string) ($loaded['message'] ?? 'failed to load questions'),
                ], $status);
            }

            $payload = [
                'ok' => true,
                'scale_code' => $scaleCodeMeta['scale_code'],
                'region' => $region,
                'locale' => $locale,
                'pack_id' => $packId,
                'dir_version' => $dirVersion,
                'content_package_version' => (string) ($loaded['content_package_version'] ?? ''),
                'form_code' => $resolvedFormCode,
                'questions' => $resolvedScaleCode === 'MBTI'
                    ? $this->projectMbtiQuestionsForLocale((array) ($loaded['questions'] ?? []), $dirVersion, $locale)
                    : $loaded['questions'],
            ] + $scaleCodeMeta;

            return $this->cacheQuestionsPayload($payload, $cacheStore, $cacheKey, $cacheTtl, [
                'org_id' => $orgId,
                'scale_code' => $resolvedScaleCode,
                'requested_scale_code' => $code,
                'form_code' => $resolvedFormCode,
                'locale' => $locale,
                'region' => $region,
            ]);
        } catch (\Throwable $e) {
            if ($e instanceof ApiProblemException || $e instanceof ValidationException) {
                throw $e;
            }

            report($e);

            return response()->json([
                'ok' => false,
                'error_code' => 'QUESTIONS_UNAVAILABLE',
                'message' => 'questions unavailable.',
                'details' => [],
            ], 503);
        }
    }

    private function normalizeBigFiveLocale(string $locale): string
    {
        return str_starts_with(strtolower($locale), 'zh') ? 'zh-CN' : 'en';
    }

    /**
     * @param  array<string, mixed>  $questionsDoc
     * @return array<string, mixed>
     */
    private function projectMbtiQuestionsForLocale(array $questionsDoc, string $dirVersion, string $locale): array
    {
        if (str_starts_with(strtolower(trim($locale)), 'zh')) {
            return $questionsDoc;
        }

        $i18nPath = base_path('../content_packages/default/CN_MAINLAND/zh-CN/'.$dirVersion.'/questions_i18n.en.json');
        if (! File::exists($i18nPath) || ! File::isFile($i18nPath)) {
            return $questionsDoc;
        }

        $decoded = json_decode(File::get($i18nPath), true);
        if (! is_array($decoded)) {
            return $questionsDoc;
        }

        $items = is_array($decoded['items'] ?? null) ? $decoded['items'] : [];
        $optionText = is_array($decoded['option_text'] ?? null) ? $decoded['option_text'] : [];
        if ($items === []) {
            return $questionsDoc;
        }

        foreach (['items', 'questions', 'data'] as $key) {
            if (isset($questionsDoc[$key]) && is_array($questionsDoc[$key])) {
                $questionsDoc[$key] = $this->projectMbtiQuestionListToEnglish($questionsDoc[$key], $items, $optionText);

                return $questionsDoc;
            }
        }

        if ($this->isList($questionsDoc)) {
            return $this->projectMbtiQuestionListToEnglish($questionsDoc, $items, $optionText);
        }

        return $questionsDoc;
    }

    /**
     * @param  array<int|string, mixed>  $questions
     * @param  array<string, mixed>  $items
     * @param  array<string, mixed>  $optionText
     * @return array<int|string, mixed>
     */
    private function projectMbtiQuestionListToEnglish(array $questions, array $items, array $optionText): array
    {
        foreach ($questions as $index => $question) {
            if (! is_array($question)) {
                continue;
            }

            $questionId = trim((string) ($question['question_id'] ?? $question['id'] ?? ''));
            $textEn = trim((string) ($items[$questionId] ?? ''));
            if ($questionId !== '' && $textEn !== '') {
                $question['text_zh'] = (string) ($question['text_zh'] ?? $question['text'] ?? '');
                $question['text_en'] = $textEn;
                $question['text'] = $textEn;
            }

            if (isset($question['options']) && is_array($question['options'])) {
                foreach ($question['options'] as $optionIndex => $option) {
                    if (! is_array($option)) {
                        continue;
                    }

                    $code = trim((string) ($option['code'] ?? ''));
                    $optionEn = trim((string) ($optionText[$code] ?? ''));
                    if ($code !== '' && $optionEn !== '') {
                        $option['text_zh'] = (string) ($option['text_zh'] ?? $option['text'] ?? '');
                        $option['text_en'] = $optionEn;
                        $option['text'] = $optionEn;
                    }
                    $question['options'][$optionIndex] = $option;
                }
            }

            $questions[$index] = $question;
        }

        return $this->isList($questions) ? array_values($questions) : $questions;
    }

    private function isList(array $items): bool
    {
        return $items === [] || array_keys($items) === range(0, count($items) - 1);
    }

    private function requestedFormCode(Request $request): ?string
    {
        foreach (['form_code', 'form'] as $key) {
            $value = $request->query($key);
            if (! is_scalar($value)) {
                continue;
            }

            $normalized = trim((string) $value);
            if ($normalized !== '') {
                return $normalized;
            }
        }

        return null;
    }

    /**
     * @param  array<string,mixed>  $compiledMin
     * @return array<string,mixed>|null
     */
    private function buildBigFiveQuestionsDocFromMin(
        array $compiledMin,
        string $normalizedLocale,
        int $expectedCount = 0
    ): ?array {
        $questionIndex = is_array($compiledMin['question_index'] ?? null) ? $compiledMin['question_index'] : [];
        $textsByLocale = is_array($compiledMin['texts_by_locale'] ?? null) ? $compiledMin['texts_by_locale'] : [];
        $questionOptionSetRef = is_array($compiledMin['question_option_set_ref'] ?? null)
            ? $compiledMin['question_option_set_ref']
            : [];
        $optionSets = is_array($compiledMin['option_sets'] ?? null) ? $compiledMin['option_sets'] : [];

        $zhTexts = is_array($textsByLocale['zh-CN'] ?? null) ? $textsByLocale['zh-CN'] : [];
        $enTexts = is_array($textsByLocale['en'] ?? null) ? $textsByLocale['en'] : [];

        if ($questionIndex === [] || $zhTexts === [] || $enTexts === []) {
            return null;
        }
        if ($expectedCount > 0 && count($questionIndex) !== $expectedCount) {
            return null;
        }

        ksort($questionIndex, SORT_NUMERIC);

        $normalizedIndex = [];
        $seenQuestionIds = [];
        foreach ($questionIndex as $indexKeyRaw => $meta) {
            if (! is_array($meta)) {
                return null;
            }

            $qid = (int) ($meta['question_id'] ?? $indexKeyRaw);
            if ($qid <= 0 || isset($seenQuestionIds[$qid])) {
                return null;
            }
            $seenQuestionIds[$qid] = true;

            $normalizedIndex[] = [
                'question_id' => $qid,
                'index_key' => (string) $indexKeyRaw,
                'meta' => $meta,
            ];
        }
        if ($normalizedIndex === []) {
            return null;
        }

        $items = [];
        $order = 1;
        foreach ($normalizedIndex as $row) {
            $qid = (int) ($row['question_id'] ?? 0);
            $indexKey = (string) ($row['index_key'] ?? '');
            $meta = is_array($row['meta'] ?? null) ? $row['meta'] : [];

            $dimension = strtoupper(trim((string) ($meta['dimension'] ?? '')));
            $facetCode = strtoupper(trim((string) ($meta['facet_code'] ?? '')));
            $direction = (int) ($meta['direction'] ?? 0);

            $textZh = trim((string) ($zhTexts[(string) $qid] ?? $zhTexts[$qid] ?? $zhTexts[$indexKey] ?? ''));
            $textEn = trim((string) ($enTexts[(string) $qid] ?? $enTexts[$qid] ?? $enTexts[$indexKey] ?? ''));
            if (
                $textZh === ''
                || $textEn === ''
                || $dimension === ''
                || $facetCode === ''
                || ! in_array($direction, [1, -1], true)
            ) {
                return null;
            }

            $setId = (string) (
                $questionOptionSetRef[(string) $qid]
                ?? $questionOptionSetRef[$qid]
                ?? $questionOptionSetRef[$indexKey]
                ?? 'LIKERT5'
            );
            $rawOptionSet = is_array($optionSets[$setId] ?? null) ? $optionSets[$setId] : [];
            $options = $this->buildBigFiveQuestionOptionsForLocale($rawOptionSet, $normalizedLocale);
            if ($options === []) {
                return null;
            }

            $items[] = [
                'question_id' => (string) $qid,
                'order' => $order,
                'dimension' => $dimension,
                'facet_code' => $facetCode,
                'text' => $normalizedLocale === 'zh-CN' ? $textZh : $textEn,
                'text_zh' => $textZh,
                'text_en' => $textEn,
                'direction' => $direction,
                'options' => $options,
            ];
            $order++;
        }

        return [
            'schema' => 'fap.questions.v1',
            'items' => $items,
        ];
    }

    /**
     * @param  list<array<string,mixed>>  $rawOptionSet
     * @return list<array<string,mixed>>
     */
    private function buildBigFiveQuestionOptionsForLocale(array $rawOptionSet, string $normalizedLocale): array
    {
        $options = [];
        foreach ($rawOptionSet as $opt) {
            if (! is_array($opt)) {
                continue;
            }

            $code = trim((string) ($opt['code'] ?? ''));
            $score = (int) ($opt['score'] ?? 0);
            $labelZh = trim((string) ($opt['label_zh'] ?? $opt['text_zh'] ?? ''));
            $labelEn = trim((string) ($opt['label_en'] ?? $opt['text_en'] ?? ''));

            if ($code === '' || $labelZh === '' || $labelEn === '') {
                return [];
            }

            if ($normalizedLocale === 'zh-CN') {
                $options[] = [
                    'code' => $code,
                    'score' => $score,
                    'text' => $labelZh,
                    'text_en' => $labelEn,
                ];

                continue;
            }

            $options[] = [
                'code' => $code,
                'score' => $score,
                'text' => $labelEn,
                'text_zh' => $labelZh,
                'text_en' => $labelEn,
            ];
        }

        return $options;
    }

    /**
     * @param  array<string,mixed>  $row
     * @return array{
     *     requested_scale_code:string,
     *     scale_code:string,
     *     scale_code_legacy:string,
     *     scale_code_v2:string,
     *     scale_uid:?string,
     *     pack_id_v2:?string,
     *     dir_version_v2:?string,
     *     resolved_from_alias:bool
     * }
     */
    private function buildScaleCodeMeta(string $requestedScaleCode, array $row): array
    {
        $requested = strtoupper(trim($requestedScaleCode));
        $legacyCode = strtoupper(trim((string) ($row['code'] ?? $requested)));
        $identity = $this->identityResolver->resolveByAnyCode($requested);
        if (! is_array($identity) || ! ((bool) ($identity['is_known'] ?? false))) {
            $identity = $this->identityResolver->resolveByAnyCode($legacyCode);
        }

        $isKnown = is_array($identity) && ((bool) ($identity['is_known'] ?? false));
        $resolvedV1 = $isKnown
            ? strtoupper(trim((string) ($identity['scale_code_v1'] ?? $legacyCode)))
            : $legacyCode;
        $resolvedV2 = $isKnown
            ? strtoupper(trim((string) ($identity['scale_code_v2'] ?? $legacyCode)))
            : $legacyCode;
        $scaleUid = $isKnown ? trim((string) ($identity['scale_uid'] ?? '')) : '';
        $packIdV2 = $isKnown ? $this->trimOrNull($identity['pack_id_v2'] ?? null) : null;
        $dirVersionV2 = $isKnown ? $this->trimOrNull($identity['dir_version_v2'] ?? null) : null;
        $responseCodes = $this->responseProjector->project(
            $legacyCode,
            $resolvedV2,
            $scaleUid !== '' ? $scaleUid : null
        );
        $primaryScaleCode = $requested === $resolvedV2 && $requested !== $resolvedV1
            ? $resolvedV2
            : $responseCodes['scale_code'];

        return [
            'requested_scale_code' => $requested,
            'scale_code' => $primaryScaleCode,
            'scale_code_legacy' => $responseCodes['scale_code_legacy'],
            'scale_code_v2' => $responseCodes['scale_code_v2'],
            'scale_uid' => $responseCodes['scale_uid'],
            'pack_id_v2' => $packIdV2 ?? $this->trimOrNull($row['default_pack_id'] ?? null),
            'dir_version_v2' => $dirVersionV2 ?? $this->trimOrNull($row['default_dir_version'] ?? null),
            'resolved_from_alias' => $requested !== $resolvedV1,
        ];
    }

    private function trimOrNull(mixed $value): ?string
    {
        $trimmed = trim((string) $value);

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * @param  array<string,mixed>  $localizedAsset
     * @param  array<string,mixed>  $publicPage
     * @return array<string,mixed>
     */
    private function projectEqSeoGeoAuthority(array $localizedAsset, array $publicPage): array
    {
        return [
            'schema' => 'eq.seo_geo_authority.public.v1',
            'authority_source' => (string) ($publicPage['authority_source'] ?? 'backend_content_pack'),
            'canonical_path' => (string) ($publicPage['canonical_path'] ?? ''),
            'alternate_paths' => array_values(array_map(
                static fn ($path): string => trim((string) $path),
                array_filter((array) ($publicPage['alternate_paths'] ?? []), static fn ($path): bool => trim((string) $path) !== '')
            )),
            'indexability_state' => (string) ($publicPage['indexability_state'] ?? ''),
            'sitemap_eligible' => (bool) ($publicPage['sitemap_eligible'] ?? false),
            'llms_eligible' => (bool) ($publicPage['llms_eligible'] ?? false),
            'llms_full_eligible' => (bool) ($publicPage['llms_full_eligible'] ?? false),
            'meta_title' => (string) ($localizedAsset['meta_title'] ?? ''),
            'meta_description' => (string) ($localizedAsset['meta_description'] ?? ''),
            'h1' => (string) ($localizedAsset['h1'] ?? ''),
            'dek' => (string) ($localizedAsset['dek'] ?? ''),
            'entity_summary' => (string) ($localizedAsset['entity_summary'] ?? ''),
            'content_modules' => array_values(array_filter((array) ($localizedAsset['content_modules'] ?? []), 'is_array')),
            'faq' => array_values(array_filter((array) ($localizedAsset['faq'] ?? []), 'is_array')),
            'structured_data' => is_array($localizedAsset['structured_data'] ?? null) ? $localizedAsset['structured_data'] : [],
            'llms_summary' => (string) ($localizedAsset['llms_summary'] ?? ''),
            'claim_boundary' => (string) ($localizedAsset['claim_boundary'] ?? ''),
            'source_authority' => (string) ($localizedAsset['source_authority'] ?? ''),
            'no_go_claims' => array_values(array_map(
                static fn ($claim): string => trim((string) $claim),
                array_filter((array) ($localizedAsset['no_go_claims'] ?? []), static fn ($claim): bool => trim((string) $claim) !== '')
            )),
        ];
    }

    /**
     * @param  array<string,mixed>  $payload
     */
    private function cacheQuestionsPayload(
        array $payload,
        CacheRepository $cacheStore,
        ?string $cacheKey,
        int $cacheTtl,
        array $context = []
    ): JsonResponse {
        if ($cacheKey !== null) {
            $cacheStore->put($cacheKey, $payload, $cacheTtl);
            $this->logCacheEvent('questions_miss', $cacheKey, $context + [
                'ttl' => $cacheTtl,
            ]);
        }

        return $this->cacheableJson($payload, 'miss');
    }

    private function shouldCacheQuestionsResponse(string $scaleCode): bool
    {
        return in_array(strtoupper(trim($scaleCode)), [
            'MBTI',
            'BIG5_OCEAN',
            'ENNEAGRAM',
            'RIASEC',
            'EQ_60',
            'IQ_RAVEN',
            'IQ_INTELLIGENCE_QUOTIENT',
        ], true);
    }

    /**
     * @param  array<string,mixed>  $payload
     */
    private function cacheableJson(array $payload, string $state): JsonResponse
    {
        $response = response()->json(TaiwanQuestionBank::display($payload, request()->query('display_locale')));
        $maxAge = max(0, (int) config('content_packs.questions_public_cache_max_age_seconds', 300));
        $staleWhileRevalidate = max(0, (int) config('content_packs.questions_public_cache_stale_while_revalidate_seconds', 600));
        $cacheControl = 'public, max-age='.$maxAge;
        if ($staleWhileRevalidate > 0) {
            $cacheControl .= ', stale-while-revalidate='.$staleWhileRevalidate;
        }
        $response->headers->set('Cache-Control', $cacheControl);
        if ($this->shouldExposeCacheState()) {
            $response->headers->set(self::CACHE_DEBUG_HEADER, $state);
        }

        return $response;
    }

    private function shouldExposeCacheState(): bool
    {
        return app()->environment(['local', 'testing']) || (bool) config('app.debug', false);
    }

    /**
     * @param  array<string,mixed>  $context
     */
    private function logCacheEvent(string $event, string $cacheKey, array $context = []): void
    {
        if (! (bool) config('content_packs.debug_log', false)) {
            return;
        }

        Log::info('scale.questions.cache.'.$event, ['cache_key' => $cacheKey] + $context);
    }
}
