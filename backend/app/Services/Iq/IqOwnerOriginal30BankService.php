<?php

declare(strict_types=1);

namespace App\Services\Iq;

use App\DTO\Attempts\SubmitAttemptDTO;
use App\Exceptions\Api\ApiProblemException;
use App\Models\Attempt;
use App\Services\Attempts\AttemptReleaseService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;

final class IqOwnerOriginal30BankService
{
    public const MIXED52_SCORING_VERSION = 'iq_mixed_52_runtime_scoring_v1';

    public const SCALE_CODE = 'IQ_INTELLIGENCE_QUOTIENT';

    public const LEGACY_SCALE_CODE = 'IQ_RAVEN';

    public const BANK_ID = 'IQ_OWNER_ORIGINAL_30';

    public const FORM_CODE = 'IQ_OWNER_ORIGINAL_30';

    public const DIR_VERSION = 'IQ_INTELLIGENCE_QUOTIENT-CN-v0.3.0-DEMO';

    public const MERGED_FORM_CODE = 'IQ_MERGED_40';

    public const MIXED52_FORM_CODE = 'IQ_MIXED_52';

    public const MIXED52_EVENT_VERSION = 'IQ_MIXED_52-v1';

    public const MIXED52_DIMENSIONS = ['VSPR', 'VSI', 'NPR', 'LGR', 'VRB', 'WMR', 'PLN', 'ATN'];

    public function __construct(private readonly string $formCode = self::FORM_CODE) {}

    public function forRequest(?string $formCode, ?string $bankId = null): self
    {
        foreach ([$formCode, $bankId] as $candidate) {
            $normalized = strtoupper(trim((string) $candidate));
            if (in_array($normalized, [self::FORM_CODE, self::MERGED_FORM_CODE, self::MIXED52_FORM_CODE], true)) {
                return new self($normalized);
            }
        }

        return $this;
    }

    public function forAttempt(Attempt $attempt): self
    {
        $formCode = data_get($attempt->answers_summary_json, 'meta.form_code');
        $bankId = data_get($attempt->answers_summary_json, 'meta.bank_id');

        return $this->forRequest(is_string($formCode) ? $formCode : null, is_string($bankId) ? $bankId : null);
    }

    public function formCode(): string
    {
        return $this->formCode;
    }

    public const DELIVERY_MODE = 'current_question';

    private const PUBLIC_ASSET_SOURCE_PREFIX = 'assets/iq_owner_original_30/';

    private const PUBLIC_ASSET_ROUTE_PREFIX = 'iq_owner_original_30/';

    /**
     * @var list<string>
     */
    private const SAFE_DIMENSION_ALIASES = [
        'matrix_reasoning',
        'visual_reasoning',
        'pattern_recognition',
        'spatial_reasoning',
    ];

    /**
     * @return array<string,mixed>
     */
    public function startMetadata(string $packId, string $dirVersion): array
    {
        return [
            'form_code' => $this->formCode,
            'bank_id' => $this->formCode,
            'question_count' => $this->questionCount(),
            'question_delivery_mode' => self::DELIVERY_MODE,
            'question_delivery_contract' => 'attempt_current_question_v1',
            'question_delivery_endpoint' => '/api/v0.3/attempts/{attempt_id}/questions?index={index}',
            'owner_original_bank' => true,
            'owner_original_bank_pack_id' => $packId,
            'owner_original_bank_dir_version' => $dirVersion,
        ];
    }

    public function isOwnerOriginalRequest(?string $formCode, ?string $bankId = null): bool
    {
        $candidates = [
            $formCode,
            $bankId,
        ];

        foreach ($candidates as $candidate) {
            $normalized = strtoupper(trim((string) $candidate));
            if ($normalized === $this->formCode) {
                return true;
            }
        }

        return false;
    }

    public function isOwnerOriginalAttempt(Attempt $attempt): bool
    {
        $scaleCode = strtoupper(trim((string) ($attempt->scale_code ?? '')));
        if (! in_array($scaleCode, [self::SCALE_CODE, self::LEGACY_SCALE_CODE], true)) {
            return false;
        }

        $formCode = data_get($attempt->answers_summary_json, 'meta.form_code');
        $bankId = data_get($attempt->answers_summary_json, 'meta.bank_id');

        return $this->isOwnerOriginalRequest(
            is_string($formCode) || is_numeric($formCode) ? (string) $formCode : null,
            is_string($bankId) || is_numeric($bankId) ? (string) $bankId : null
        );
    }

    /**
     * @return array<string,mixed>
     */
    public function publicQuestionPayload(Attempt $attempt, int $index, ?Request $request = null): array
    {
        $items = $this->items();
        $locale = $this->publicLocale($request, $attempt);
        $count = count($items);
        if ($index < 0 || $index >= $count) {
            throw new ApiProblemException(422, 'IQ_QUESTION_INDEX_INVALID', 'question index is out of range.');
        }

        $item = $items[$index] ?? null;
        if (! is_array($item)) {
            throw new ApiProblemException(500, 'IQ_OWNER_BANK_INVALID', 'owner IQ bank item is invalid.');
        }

        $version = app(AttemptReleaseService::class)->pinned($attempt);
        $public = $this->publicItem($item, $this->publicRequestOrigin(), (string) $attempt->id, $locale);
        if ($version !== null) {
            $locale = (string) $attempt->locale;
            $release = data_get($attempt->answers_summary_json, 'assessment_release.id');
            if ($request && ($request->query('locale', $locale) !== $locale || $request->query('release', $release) !== $release)) {
                throw new ApiProblemException(409, 'ASSESSMENT_RELEASE_MISMATCH', 'Restore the original assessment.');
            }
            $copy = $version['items'][$index] ?? [];
            if (($copy['question_id'] ?? null) !== $public['question_id'] || empty($copy['title'])
                || array_column($copy['options'] ?? [], 'code') !== array_column($public['options'], 'code')) {
                throw new ApiProblemException(409, 'ASSESSMENT_RELEASE_UNAVAILABLE', 'Question revision unavailable.');
            }
            $public['title'] = $copy['title'];
            $public['stem']['accessibility_label'] = $copy['stem']['accessibility_label'] ?? '';
            foreach ($public['options'] as $key => $option) {
                $label = $copy['options'][$key]['label'] ?? '';
                if (! is_string($label) || trim($label) === '') {
                    throw new ApiProblemException(409, 'ASSESSMENT_RELEASE_UNAVAILABLE', 'Option revision unavailable.');
                }
                $public['options'][$key]['label'] = $label;
                $public['options'][$key]['accessibility_label'] = $label;
            }
        }

        return [
            'ok' => true,
            'schema_version' => 'fm.iq.question_delivery.v1',
            ...($version !== null ? ['release' => $release] : []),
            'locale' => $locale,
            'attempt_id' => (string) $attempt->id,
            'scale_code' => self::SCALE_CODE,
            'scale_code_legacy' => self::LEGACY_SCALE_CODE,
            'bank_id' => $this->formCode,
            'form_code' => $this->formCode,
            'pack_id' => (string) ($attempt->pack_id ?? ''),
            'dir_version' => (string) ($attempt->dir_version ?? self::DIR_VERSION),
            'content_package_version' => (string) ($attempt->content_package_version ?? ''),
            'question_count' => $count,
            'delivery' => [
                'mode' => self::DELIVERY_MODE,
                'index' => $index,
                'window_size' => 1,
                'has_previous' => $index > 0,
                'has_next' => $index < $count - 1,
            ],
            'questions' => [
                'schema_version' => 'fm.iq.owner_image_bank.items.public.v1',
                'items' => [$public],
            ],
            'meta' => [
                'source' => 'attempt_bound_owner_bank',
                'public_payload' => true,
            ],
        ];
    }

    public function questionCount(): int
    {
        return count($this->items());
    }

    /**
     * @return array<string,mixed>
     */
    public function runtimeScoringSpec(): array
    {
        $scoringSpec = $this->readJson('scoring_spec.json');
        $answerKeyDoc = $this->readJson('answer_key.json');
        $version = match ($this->formCode) {
            self::MIXED52_FORM_CODE => self::MIXED52_SCORING_VERSION,
            self::MERGED_FORM_CODE => 'iq_merged_40_runtime_scoring_v1',
            default => 'iq_owner_original_30_runtime_scoring_v1',
        };
        $answers = $answerKeyDoc['answers'] ?? null;
        if (! is_array($answers)) {
            throw new ApiProblemException(500, 'IQ_OWNER_ANSWER_KEY_INVALID', 'owner IQ answer key is invalid.');
        }

        $runtimeItems = [];
        foreach ($this->items() as $item) {
            $runtimeItems[] = $this->runtimeScoringItem($item, $answers);
        }

        if (count($runtimeItems) !== $this->questionCount()) {
            throw new ApiProblemException(500, 'IQ_OWNER_ANSWER_KEY_INVALID', 'owner IQ runtime scoring item count is invalid.');
        }

        return [
            'schema_version' => 'fm.iq.runtime_scoring_spec.v1',
            'version' => $version,
            'scoring_spec_version' => $version,
            'scale_code' => self::SCALE_CODE,
            'driver_type' => 'iq_test',
            'engine_version' => $this->formCode === self::FORM_CODE ? 'owner_original_30_runtime_scoring_v1' : $version,
            'scoring_engine_version' => 'iq_scoring_v2',
            'scoring_mode' => 'scored',
            'answer_key_version' => (string) ($answerKeyDoc['answer_key_version'] ?? 'owner_original_30_answer_key_2026_06_23'),
            'norm_table_version' => 'unavailable',
            'item_bank' => [
                'bank_id' => $this->formCode,
                'schema_version' => 'fm.iq.owner_image_bank.items.v1',
                'status' => 'owner_original_runtime_scoring_bound',
                'production_ready' => false,
                'canonical_scale_code' => self::SCALE_CODE,
                'item_count' => count($runtimeItems),
                'option_codes' => ['A', 'B', 'C', 'D', 'E', 'F'],
            ],
            'quality_rules' => [
                'speeding_seconds_lt' => 30,
                'straightlining_run_len_gte' => 8,
                'abnormal_quality_policy' => 'review_with_caution',
            ],
            'raw_score' => is_array($scoringSpec['raw_score'] ?? null) ? $scoringSpec['raw_score'] : [
                'min' => 0,
                'max' => count($runtimeItems),
                'correct_item_value' => 1,
                'incorrect_item_value' => 0,
            ],
            'dimension_counts' => is_array($scoringSpec['dimension_counts'] ?? null) ? $scoringSpec['dimension_counts'] : [],
            'norm_policy' => is_array($scoringSpec['norm_policy'] ?? null) ? $scoringSpec['norm_policy'] : [],
            'public_payload_policy' => [
                'may_emit_answer_key' => false,
                'may_emit_solution_rule' => false,
                'may_emit_scoring_key' => false,
            ],
            'runtime_binding' => [
                'enabled' => true,
                'bound_by_pr' => 'IQ-OWNER-30-SCORING-RUNTIME-BIND-01',
                'mode' => 'backend_private_answer_key',
            ],
            'items' => $runtimeItems,
            'schema' => 'fap.report.rules.v1',
        ];
    }

    /** @return list<array{item_id: string, question_id: string, dimension: string, difficulty: int, options_count: int}> */
    public function shadowItemDefinitions(): array
    {
        $optionCodes = $this->optionCodesByQuestionId();

        return array_map(static fn (array $item): array => [
            'item_id' => $item['item_id'],
            'question_id' => $item['question_id'],
            'dimension' => $item['dimension'],
            'difficulty' => (int) substr($item['difficulty_level'], strlen('level_')),
            'options_count' => count($optionCodes[$item['question_id']] ?? []),
        ], $this->runtimeScoringSpec()['items']);
    }

    public function validateSubmit(Attempt $attempt, SubmitAttemptDTO $dto): void
    {
        if (! $this->isOwnerOriginalAttempt($attempt)) {
            return;
        }

        $expected = $this->optionCodesByQuestionId();
        $seen = [];

        foreach ($dto->answers as $answer) {
            if (! is_array($answer)) {
                continue;
            }

            $questionId = trim((string) ($answer['question_id'] ?? ''));
            $code = strtoupper(trim((string) ($answer['code'] ?? $answer['option_code'] ?? '')));

            if ($questionId === '' || ! array_key_exists($questionId, $expected)) {
                throw new ApiProblemException(422, 'IQ_OWNER_SUBMIT_UNKNOWN_QUESTION', 'submitted IQ question_id is not in the attempt-bound bank.');
            }

            if (array_key_exists($questionId, $seen)) {
                throw new ApiProblemException(422, 'IQ_OWNER_SUBMIT_DUPLICATE_QUESTION', 'submitted IQ answers contain duplicate question_id values.');
            }
            $seen[$questionId] = true;

            if ($code === '' || ! in_array($code, $expected[$questionId], true)) {
                throw new ApiProblemException(422, 'IQ_OWNER_SUBMIT_INVALID_OPTION', 'submitted IQ option code is invalid for the question.');
            }
        }

        $missing = array_diff(array_keys($expected), array_keys($seen));
        if ($missing !== []) {
            throw new ApiProblemException(422, 'IQ_OWNER_SUBMIT_MISSING_QUESTION', 'submitted IQ answers must include every attempt-bound question.');
        }
    }

    /**
     * @return array{absolute_path: string, content_type: string}
     */
    public function publicAsset(string $path): array
    {
        $absolutePath = $this->publicAssetAbsolutePath($path);

        return [
            'absolute_path' => $absolutePath,
            'content_type' => $this->contentTypeForAsset($absolutePath),
        ];
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function items(): array
    {
        $doc = $this->readJson('items.json');
        $items = $doc['items'] ?? null;
        if (! is_array($items)) {
            throw new ApiProblemException(500, 'IQ_OWNER_BANK_INVALID', 'owner IQ bank items are invalid.');
        }

        return array_values(array_filter($items, 'is_array'));
    }

    /**
     * @return array<string,array<int,string>>
     */
    private function optionCodesByQuestionId(): array
    {
        $map = [];
        foreach ($this->items() as $item) {
            $questionId = trim((string) ($item['question_id'] ?? ''));
            $options = is_array($item['options'] ?? null) ? $item['options'] : [];
            $codes = [];
            foreach ($options as $option) {
                if (! is_array($option)) {
                    continue;
                }
                $code = strtoupper(trim((string) ($option['code'] ?? '')));
                if ($code !== '') {
                    $codes[] = $code;
                }
            }
            if ($questionId !== '') {
                $map[$questionId] = array_values(array_unique($codes));
            }
        }

        return $map;
    }

    /**
     * @param  array<string,mixed>  $item
     * @param  array<string,mixed>  $answers
     * @return array<string,mixed>
     */
    private function runtimeScoringItem(array $item, array $answers): array
    {
        $itemId = strtoupper(trim((string) ($item['item_id'] ?? '')));
        $questionId = strtoupper(trim((string) ($item['question_id'] ?? '')));
        $answer = is_array($answers[$itemId] ?? null) ? $answers[$itemId] : null;

        if ($itemId === '' || $questionId === '' || ! is_array($answer)) {
            throw new ApiProblemException(500, 'IQ_OWNER_ANSWER_KEY_INVALID', 'owner IQ answer key is missing an item.');
        }

        $answerQuestionId = strtoupper(trim((string) ($answer['question_id'] ?? '')));
        $correctAnswer = strtoupper(trim((string) ($answer['correct_answer'] ?? '')));
        $dimension = strtoupper(trim((string) ($answer['dimension'] ?? '')));
        if (
            $answerQuestionId !== $questionId
            || preg_match('/^[A-F]$/', $correctAnswer) !== 1
            || ! in_array($dimension, $this->formCode === self::MIXED52_FORM_CODE
                ? self::MIXED52_DIMENSIONS : ['VSPR', 'VSI', 'NPR'], true)
        ) {
            throw new ApiProblemException(500, 'IQ_OWNER_ANSWER_KEY_INVALID', 'owner IQ answer key has invalid item data.');
        }

        return [
            'item_id' => $itemId,
            'question_id' => $questionId,
            'dimension' => $dimension,
            'correct_answer' => $correctAnswer,
            'raw_points' => 1.0,
            'item_family' => $this->formCode === self::FORM_CODE
                ? 'owner_original_30_visual_reasoning' : strtolower($this->formCode),
            'difficulty_level' => 'level_'.max(1, (int) ($answer['difficulty_level'] ?? 1)),
            'solution_rule' => 'backend_private_owner_answer_key',
            'distractor_logic' => 'owner_original_six_option_bank',
            'assets' => $this->runtimeScoringAssets($item),
            'asset_hashes' => is_array($item['asset_hashes'] ?? null) ? $item['asset_hashes'] : [],
            'generator_metadata' => [
                'source' => 'owner_original_backend_private_runtime_contract',
                'bank_id' => $this->formCode,
                'runtime_binding' => true,
            ],
        ];
    }

    /**
     * @param  array<string,mixed>  $item
     * @return array<string,mixed>
     */
    private function runtimeScoringAssets(array $item): array
    {
        $options = [];
        foreach (($item['options'] ?? []) as $option) {
            if (! is_array($option)) {
                continue;
            }

            $code = strtoupper(trim((string) ($option['code'] ?? '')));
            $image = trim((string) data_get($option, 'assets.image', ''));
            if ($code !== '' && $image !== '') {
                $options[$code] = $image;
            }
        }

        return [
            'stem' => trim((string) data_get($item, 'stem.assets.image', '')),
            'options' => $options,
        ];
    }

    private function publicLocale(?Request $request, Attempt $attempt): string
    {
        $requested = trim((string) ($request?->query('locale') ?? ''));
        $locale = strtolower(str_replace('_', '-', $requested !== '' ? $requested : (string) ($attempt->locale ?? 'zh-CN')));

        if ($this->formCode === self::MIXED52_FORM_CODE && in_array($locale, ['zh-tw', 'zh-hant', 'zh-hk'], true)) {
            return 'zh-TW';
        }

        return str_starts_with($locale, 'en') ? 'en' : 'zh-CN';
    }

    /**
     * @param  array<string,mixed>  $item
     * @return array<string,mixed>
     */
    private function publicItem(array $item, string $publicAssetOrigin, string $attemptId, string $locale): array
    {
        $sequence = (int) ($item['sequence'] ?? 0);
        $options = [];
        foreach (($item['options'] ?? []) as $option) {
            if (is_array($option)) {
                $options[] = $this->onlyPublicOptionFields($option, $publicAssetOrigin, $attemptId, $locale, $sequence);
            }
        }

        return [
            'schema_version' => (string) ($item['schema_version'] ?? 'fm.iq.owner_image_bank.item.v1'),
            'scale_code' => self::SCALE_CODE,
            'bank_id' => $this->formCode,
            'question_id' => (string) ($item['question_id'] ?? ''),
            'item_id' => (string) ($item['item_id'] ?? ''),
            'sequence' => (int) ($item['sequence'] ?? 0),
            'order' => (int) ($item['sequence'] ?? 0),
            'safe_dimension_aliases' => $this->safeDimensionAliases($item),
            'title' => match ($locale) {
                'en' => $this->formCode === self::FORM_CODE
                    ? 'Choose the appropriate shape to replace the missing shape.' : (string) $item['title'],
                'zh-TW' => (string) ($item['title_tw'] ?? $item['title_zh'] ?? ''),
                default => (string) ($item['title_zh'] ?? $item['title'] ?? ''),
            },
            ...(isset($item['memory_stimulus']) ? ['memory_stimulus' => (string) $item['memory_stimulus']] : []),
            'stem' => $this->onlyPublicMediaFields(
                is_array($item['stem'] ?? null) ? $item['stem'] : [],
                $publicAssetOrigin,
                $attemptId,
                $locale === 'en' ? 'Question '.$sequence.' diagram.' : (string) data_get($item, 'stem.accessibility_label', '')
            ),
            'options' => $options,
        ];
    }

    /**
     * @param  array<string,mixed>  $item
     * @return list<string>
     */
    private function safeDimensionAliases(array $item): array
    {
        $aliases = is_array($item['safe_dimension_aliases'] ?? null)
            ? $item['safe_dimension_aliases']
            : [];

        $safe = [];
        foreach ($aliases as $alias) {
            $alias = strtolower(trim((string) $alias));
            if (in_array($alias, self::SAFE_DIMENSION_ALIASES, true)) {
                $safe[] = $alias;
            }
        }

        return array_values(array_unique($safe));
    }

    /**
     * @param  array<string,mixed>  $option
     * @return array<string,mixed>
     */
    private function onlyPublicOptionFields(array $option, string $publicAssetOrigin, string $attemptId, string $locale, int $sequence): array
    {
        return [
            'code' => strtoupper(trim((string) ($option['code'] ?? ''))),
            'label' => (string) ($option[match ($locale) {
                'zh-TW' => 'label_tw',
                'zh-CN' => 'label_zh',
                default => 'label',
            }] ?? $option['label'] ?? $option['code'] ?? ''),
            ...$this->onlyPublicMediaFields($option, $publicAssetOrigin, $attemptId,
                $locale === 'en' ? 'Option '.strtoupper((string) ($option['code'] ?? '')).' for question '.$sequence.'.'
                    : (string) ($option['accessibility_label'] ?? '')),
        ];
    }

    /**
     * @param  array<string,mixed>  $media
     * @return array<string,mixed>
     */
    private function onlyPublicMediaFields(array $media, string $publicAssetOrigin, string $attemptId, ?string $accessibilityLabel = null): array
    {
        $assets = is_array($media['assets'] ?? null) ? $media['assets'] : [];
        $publicUrl = $this->publicAssetUrl(
            is_string($assets['image'] ?? null) ? (string) $assets['image'] : '',
            $publicAssetOrigin,
            $attemptId,
            (string) ($media['sha256'] ?? '')
        );

        return [
            'type' => (string) ($media['type'] ?? 'image'),
            'media_type' => (string) ($media['media_type'] ?? 'image/webp'),
            ...($publicUrl !== null ? [
                'src' => $publicUrl,
                'public_url' => $publicUrl,
            ] : []),
            'width' => (int) ($media['width'] ?? 0),
            'height' => (int) ($media['height'] ?? 0),
            'sha256' => (string) ($media['sha256'] ?? ''),
            'accessibility_label' => $accessibilityLabel ?? (string) ($media['accessibility_label'] ?? ''),
        ];
    }

    private function publicAssetUrl(string $assetPath, string $publicAssetOrigin, string $attemptId, string $sha256): ?string
    {
        $routePath = $this->publicRoutePathForAsset($assetPath);
        if ($routePath === null || $attemptId === '') {
            return null;
        }

        $version = preg_match('/\A(?:sha256:)?([a-f0-9]{64})\z/D', $sha256, $matches) === 1
            ? '&v='.$matches[1] : '';

        return $publicAssetOrigin.'/api/v0.3/iq-owner-original-30/assets/'.$this->encodePublicPath($routePath)
            .'?attempt_id='.rawurlencode($attemptId)
            .$version;
    }

    private function publicRequestOrigin(): string
    {
        return $this->formCode === self::MIXED52_FORM_CODE ? '' : rtrim((string) config('app.url'), '/');
    }

    private function publicRoutePathForAsset(string $assetPath): ?string
    {
        $normalized = $this->normalizeAssetPath($assetPath);
        if ($normalized === null || ! str_starts_with($normalized, $this->formCode === self::FORM_CODE ? self::PUBLIC_ASSET_SOURCE_PREFIX : 'assets/'.strtolower($this->formCode).'/')) {
            return null;
        }

        return substr($normalized, strlen('assets/'));
    }

    private function publicAssetAbsolutePath(string $routePath): string
    {
        $normalized = $this->normalizeAssetPath($routePath);
        if ($normalized === null || ! str_starts_with($normalized, $this->formCode === self::FORM_CODE ? self::PUBLIC_ASSET_ROUTE_PREFIX : strtolower($this->formCode).'/')) {
            throw new ApiProblemException(404, 'IQ_OWNER_ASSET_NOT_FOUND', 'owner IQ asset not found.');
        }

        $assetRoot = realpath($this->assetDir());
        $assetPath = realpath($this->assetDir().'/'.$normalized);

        if ($assetRoot === false || $assetPath === false || ! str_starts_with($assetPath, $assetRoot.DIRECTORY_SEPARATOR)) {
            throw new ApiProblemException(404, 'IQ_OWNER_ASSET_NOT_FOUND', 'owner IQ asset not found.');
        }

        if (! is_file($assetPath)) {
            throw new ApiProblemException(404, 'IQ_OWNER_ASSET_NOT_FOUND', 'owner IQ asset not found.');
        }

        return $assetPath;
    }

    private function normalizeAssetPath(string $path): ?string
    {
        $normalized = str_replace('\\', '/', trim($path));
        $normalized = ltrim($normalized, '/');
        if ($normalized === '' || str_contains($normalized, "\0") || str_contains($normalized, '..')) {
            return null;
        }

        return $normalized;
    }

    private function encodePublicPath(string $path): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $path)));
    }

    private function contentTypeForAsset(string $path): string
    {
        return match (strtolower((string) pathinfo($path, PATHINFO_EXTENSION))) {
            'webp' => 'image/webp',
            'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'svg' => 'image/svg+xml',
            default => 'application/octet-stream',
        };
    }

    /**
     * @return array<string,mixed>
     */
    private function readJson(string $file): array
    {
        $path = $this->bankDir().'/'.$file;
        if (! File::exists($path)) {
            throw new ApiProblemException(500, 'IQ_OWNER_BANK_MISSING', 'owner IQ bank file is missing.');
        }

        $decoded = json_decode((string) File::get($path), true);
        if (! is_array($decoded)) {
            throw new ApiProblemException(500, 'IQ_OWNER_BANK_INVALID', 'owner IQ bank file is invalid.');
        }

        return $decoded;
    }

    private function bankDir(): string
    {
        return $this->packageDir().'/banks/'.$this->formCode;
    }

    private function assetDir(): string
    {
        return $this->packageDir().'/assets';
    }

    private function packageDir(): string
    {
        if ($this->formCode === self::MIXED52_FORM_CODE) {
            return resource_path('iq_mixed52');
        }

        if ($this->formCode === self::MERGED_FORM_CODE) {
            return resource_path('iq_merged40');
        }

        $snapshot = resource_path('iq_owner_original30');
        if (File::isDirectory($snapshot) || app()->environment(['production', 'staging'])) {
            return $snapshot;
        }

        return base_path('../content_packages/default/CN_MAINLAND/zh-CN/'.self::DIR_VERSION);
    }
}
