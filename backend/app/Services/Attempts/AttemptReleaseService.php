<?php

declare(strict_types=1);

namespace App\Services\Attempts;

use App\Exceptions\Api\ApiProblemException;
use App\Models\Attempt;
use App\Services\Assessment\Jung\JungBank;
use App\Services\Assessment\Scorers\Eq60ScorerV1NormedValidity;
use App\Services\Content\BigFivePackLoader;
use App\Services\Content\ContentPacksIndex;
use App\Services\Content\ContentPackV2Resolver;
use App\Services\Content\EnneagramPackLoader;
use App\Services\Content\Eq60PackLoader;
use App\Services\Content\RiasecPackLoader;
use App\Services\Iq\IqOwnerOriginal30BankService as Iq;
use Illuminate\Support\Facades\DB;

final class AttemptReleaseService
{
    private const COMPILED = [
        'BIG5_OCEAN' => ['big5_90', 90, 'v1-form-90'],
        'ENNEAGRAM' => ['enneagram_likert_105', 105, 'v1-likert-105'],
        'RIASEC' => ['riasec_60', 60, 'v1-standard-60'],
        'EQ_60' => ['eq_60', 60, 'v1'],
    ];

    /** @param array<string, mixed> $binding */
    public function resolve(array $binding, ?string $requested): ?array
    {
        $scale = $binding['scale_code'] = self::canonical($binding['scale_code']);
        $locale = $binding['locale'];
        if (! isset(self::COMPILED[$scale]) && ! JungBank::supports($scale) && ! in_array($scale, ['MBTI', Iq::SCALE_CODE], true)) {
            return null;
        }

        if ($requested === null && in_array(strtolower(str_replace('_', '-', $locale)), [
            'zh', 'zh-cn', 'zh-hans', 'zh-hant', 'zh-tw', 'zh-hk', 'en', 'en-us', 'en-gb',
        ], true)) {
            return null;
        }

        // Only server-published combinations may start. Never use a client-supplied path.
        $catalog = config('content_packs.assessment_releases', []);
        $form = $binding['form_code'];
        $entry = $catalog[$scale][$locale][$form] ?? null;
        if ($requested === null || $requested !== ($entry['current'] ?? null)) {
            throw new ApiProblemException(409, 'ASSESSMENT_RELEASE_MISMATCH', 'Reload the assessment in its original language.');
        }

        $version = $entry['versions'][$requested] ?? null;
        if (! is_array($version['binding'] ?? null) || ! is_array($version['items'] ?? null)) {
            throw new ApiProblemException(409, 'ASSESSMENT_RELEASE_UNAVAILABLE', 'Assessment version unavailable.');
        }
        $actual = $version['binding'] ?? [];
        ksort($actual);
        ksort($binding);
        $size = match ($scale) {
            'MBTI' => ['mbti_144' => 144, 'mbti_36' => 36][$form] ?? null,
            Iq::SCALE_CODE => $form === Iq::MIXED52_FORM_CODE ? 52 : null,
            JungBank::ARCHETYPES => $form === 'jung_archetypes_48' ? 48 : null,
            JungBank::FUNCTIONS => $form === 'jung_cognitive_functions_64' ? 64 : null,
            default => isset(self::COMPILED[$scale]) && self::COMPILED[$scale][0] === $form
                && self::COMPILED[$scale][2] === $binding['dir_version'] ? self::COMPILED[$scale][1] : null,
        };
        if (($version['newAttempt'] ?? false) !== true || ($version['oldRead'] ?? false) !== true
            || $actual !== $binding || count($version['items'] ?? []) !== $size) {
            throw new ApiProblemException(409, 'ASSESSMENT_RELEASE_UNAVAILABLE', 'Assessment version unavailable.');
        }

        $result = $version['free_result'] ?? [];
        if (($result['locale'] ?? null) !== $locale || ! is_string($result['revision'] ?? null) || trim($result['revision']) === '') {
            throw new ApiProblemException(409, 'ASSESSMENT_RELEASE_UNAVAILABLE', 'Original result unavailable.');
        }
        $files = $this->files($binding);
        $digest = $this->digest($version, $files);
        $items = $this->questions($binding, $files);
        if (count($items) !== $size || ! array_is_list($version['items'])) {
            throw new ApiProblemException(409, 'ASSESSMENT_RELEASE_MISMATCH', 'Question count mismatch.');
        }
        foreach ($version['items'] as $index => $item) {
            $source = $items[$index] ?? [];
            if (! is_string($item['title'] ?? null) || trim($item['title']) === ''
                || ($item['question_id'] ?? null) !== ($source['question_id'] ?? '')
                || ! is_array($item['options'] ?? null) || ! array_is_list($item['options'])
                || count($item['options']) !== count($source['options'] ?? [])) {
                throw new ApiProblemException(409, 'ASSESSMENT_RELEASE_MISMATCH', 'Question revision mismatch.');
            }
            foreach ($item['options'] as $number => $option) {
                if (! is_string($option['code'] ?? null) || $option['code'] === ''
                    || $option['code'] !== ($source['options'][$number]['code'] ?? null)
                    || ! is_string($option['label'] ?? null) || trim($option['label']) === '') {
                    throw new ApiProblemException(409, 'ASSESSMENT_RELEASE_MISMATCH', 'Option revision mismatch.');
                }
            }
        }

        return ['id' => $requested, 'digest' => $digest];
    }

    public function pinned(Attempt $attempt): ?array
    {
        $meta = data_get($attempt->answers_summary_json, 'meta', []);
        $pin = data_get($attempt->answers_summary_json, 'assessment_release');
        if ($pin === null) {
            return null;
        }
        $catalog = config('content_packs.assessment_releases', []);
        $version = $catalog[self::canonical($attempt->scale_code)][$attempt->locale][$meta['form_code'] ?? '']['versions'][$pin['id'] ?? ''] ?? null;
        if (($version['oldRead'] ?? false) !== true || ($pin['digest'] ?? null) !== $this->digest($version)) {
            throw new ApiProblemException(409, 'ASSESSMENT_RELEASE_UNAVAILABLE', 'Original assessment version unavailable.');
        }

        foreach ($version['binding'] as $key => $expected) {
            $actual = match ($key) {
                'form_code' => $meta['form_code'] ?? null,
                'scale_code' => self::canonical($attempt->scale_code),
                default => $attempt->getAttribute($key),
            };
            if ($actual !== $expected) {
                throw new ApiProblemException(409, 'ASSESSMENT_RELEASE_MISMATCH', 'Stored version does not match the assessment.');
            }
        }

        return $version;
    }

    private static function canonical(string $scale): string
    {
        return $scale === Iq::LEGACY_SCALE_CODE ? Iq::SCALE_CODE : $scale;
    }

    private function files(array $binding): array
    {
        if ($binding['scale_code'] === Iq::SCALE_CODE && $binding['form_code'] === Iq::MIXED52_FORM_CODE) {
            $dir = resource_path('iq_mixed52/banks/'.Iq::MIXED52_FORM_CODE);

            return [$dir.'/items.json', $dir.'/scoring_spec.json', $dir.'/answer_key.json'];
        }

        $scale = $binding['scale_code'];
        if (JungBank::supports($scale)) {
            return [base_path("content_packs/$scale/v1/bank.json")];
        }
        if (isset(self::COMPILED[$scale])) {
            $loader = match ($scale) {
                'BIG5_OCEAN' => BigFivePackLoader::class,
                'ENNEAGRAM' => EnneagramPackLoader::class,
                'EQ_60' => Eq60PackLoader::class,
                'RIASEC' => RiasecPackLoader::class,
            };
            try {
                // The general loader permits a disk fallback when the active manifest
                // disappears. A pinned release must not silently change authority.
                $active = DB::table('content_pack_activations')->where('pack_id', $scale)
                    ->where('pack_version', $binding['dir_version'])->exists();
                $dir = app($loader)->compiledDir($binding['dir_version']);
                if ($active && app(ContentPackV2Resolver::class)->resolveActiveCompiledPath($scale, $binding['dir_version']) !== $dir) {
                    throw new ApiProblemException(409, 'ASSESSMENT_RELEASE_UNAVAILABLE', 'Version source unavailable.');
                }
            } catch (\RuntimeException $error) {
                throw new ApiProblemException(409, 'ASSESSMENT_RELEASE_UNAVAILABLE', 'Version source unavailable.');
            }

            return [$dir.'/questions.compiled.json', $dir.'/manifest.json', ...($scale === 'EQ_60' ? [$dir.'/options.compiled.json'] : []),
                $dir.'/policy.compiled.json',
                ...($scale === 'BIG5_OCEAN' ? [$dir.'/norms.compiled.json', $dir.'/questions.min.compiled.json'] : []),
            ];
        }

        $found = app(ContentPacksIndex::class)->find($binding['pack_id'], $binding['dir_version']);
        $item = $found['item'] ?? [];
        if (empty($item['questions_path']) || empty($item['manifest_path'])) {
            throw new ApiProblemException(409, 'ASSESSMENT_RELEASE_UNAVAILABLE', 'Question source unavailable.');
        }

        return [$item['questions_path'], dirname($item['manifest_path']).'/scoring_spec.json'];
    }

    private function questions(array $binding, array $files): array
    {
        $scale = $binding['scale_code'];
        if (JungBank::supports($scale)) {
            return array_map(static fn ($item) => ['question_id' => $item['id'], 'options' => array_map(static fn ($code) => ['code' => (string) $code], range(1, 5))], (new JungBank($scale))->data['items']);
        }
        $path = $files[0];
        if (isset(self::COMPILED[$scale])) {
            // Use only IDs and option codes from the compiled authority. Text comes exclusively from the release.
            $items = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR)['questions_doc_by_locale']['en']['items'];
            if ($scale === 'EQ_60') {
                $anchors = json_decode(file_get_contents($files[2]), true, flags: JSON_THROW_ON_ERROR)['option_anchors_by_locale']['en'];
                $items = array_map(static fn ($item) => ['question_id' => $item['question_id'], 'options' => $anchors], $items);
            }

            return $items;
        }

        return json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR)['items'];
    }

    public function requireCompiledSource(string $scale): void
    {
        if (JungBank::supports($scale)) {
            $bankPath = base_path("content_packs/$scale/v1/bank.json");
            if (! is_file($bankPath) || ! is_readable($bankPath)) {
                throw new ApiProblemException(409, 'ASSESSMENT_RELEASE_UNAVAILABLE', 'Version source unavailable.');
            }
        }
        if (! isset(self::COMPILED[$scale])) {
            return;
        }
        foreach ($this->files(['scale_code' => $scale, 'dir_version' => self::COMPILED[$scale][2]]) as $path) {
            if (! is_file($path) || ! is_readable($path)) {
                throw new ApiProblemException(409, 'ASSESSMENT_RELEASE_UNAVAILABLE', 'Version source unavailable.');
            }
        }
    }

    public function eqNorms(string $locale, string $region, string $dir): array
    {
        try {
            $policy = app(Eq60PackLoader::class)->loadPolicy($dir);
        } catch (\RuntimeException $error) {
            throw new ApiProblemException(409, 'ASSESSMENT_RELEASE_UNAVAILABLE', 'Version source unavailable.');
        }

        return app(Eq60ScorerV1NormedValidity::class)->scoringNorms(compact('locale', 'region'), $policy);
    }

    private function digest(array $version, ?array $files = null): string
    {
        unset($version['newAttempt'], $version['oldRead']);

        foreach (($files ?? $this->files($version['binding'])) as $file) {
            if (! is_readable($file)) {
                throw new ApiProblemException(409, 'ASSESSMENT_RELEASE_UNAVAILABLE', 'Version source unavailable.');
            }
            $version['sourceDigests'][] = hash_file('sha256', $file);
        }

        $binding = $version['binding'];
        if ($binding['scale_code'] === 'EQ_60') {
            $version['norms'] = $this->eqNorms($binding['locale'], $binding['region'], $binding['dir_version']);
            if ($version['norms']['norms']['version'] !== $binding['norm_version']) {
                throw new ApiProblemException(409, 'ASSESSMENT_RELEASE_MISMATCH', 'Norm version unavailable.');
            }
        }

        return hash('sha256', json_encode($version, JSON_THROW_ON_ERROR));
    }
}
