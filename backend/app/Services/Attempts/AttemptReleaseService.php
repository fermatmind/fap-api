<?php

declare(strict_types=1);

namespace App\Services\Attempts;

use App\Exceptions\Api\ApiProblemException;
use App\Models\Attempt;
use App\Services\Content\ContentPacksIndex;
use App\Services\Iq\IqOwnerOriginal30BankService as Iq;

final class AttemptReleaseService
{
    /** @param array<string, mixed> $binding */
    public function resolve(array $binding, ?string $requested): ?array
    {
        $scale = $binding['scale_code'] = self::canonical($binding['scale_code']);
        $locale = $binding['locale'];
        if (! in_array($scale, ['MBTI', Iq::SCALE_CODE], true)) {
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
        $size = ['mbti_144' => 144, 'mbti_36' => 36, Iq::MIXED52_FORM_CODE => 52][$form] ?? null;
        if (($version['newAttempt'] ?? false) !== true || ($version['oldRead'] ?? false) !== true
            || $actual !== $binding || count($version['items'] ?? []) !== $size) {
            throw new ApiProblemException(409, 'ASSESSMENT_RELEASE_UNAVAILABLE', 'Assessment version unavailable.');
        }

        $items = $this->questions($binding);
        foreach ($version['items'] as $index => $item) {
            $source = $items[$index] ?? [];
            if (! is_string($item['title'] ?? null) || trim($item['title']) === ''
                || ($item['question_id'] ?? null) !== ($source['question_id'] ?? '')
                || ! is_array($item['options'] ?? null) || ! array_is_list($item['options'])
                || array_column($item['options'], 'code') !== array_column($source['options'] ?? [], 'code')) {
                throw new ApiProblemException(409, 'ASSESSMENT_RELEASE_MISMATCH', 'Question revision mismatch.');
            }
            foreach ($item['options'] as $option) {
                if (! is_string($option['label'] ?? null) || trim($option['label']) === '') {
                    throw new ApiProblemException(409, 'ASSESSMENT_RELEASE_MISMATCH', 'Option revision mismatch.');
                }
            }
        }

        return ['id' => $requested, 'digest' => $this->digest($version)];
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

        $found = app(ContentPacksIndex::class)->find($binding['pack_id'], $binding['dir_version']);
        $item = $found['item'] ?? [];
        if (empty($item['questions_path']) || empty($item['manifest_path'])) {
            throw new ApiProblemException(409, 'ASSESSMENT_RELEASE_UNAVAILABLE', 'Question source unavailable.');
        }

        return [$item['questions_path'], dirname($item['manifest_path']).'/scoring_spec.json'];
    }

    private function questions(array $binding): array
    {
        $path = $this->files($binding)[0];

        return json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR)['items'];
    }

    private function digest(array $version): string
    {
        unset($version['newAttempt'], $version['oldRead']);

        foreach ($this->files($version['binding']) as $file) {
            if (! is_readable($file)) {
                throw new ApiProblemException(409, 'ASSESSMENT_RELEASE_UNAVAILABLE', 'Version source unavailable.');
            }
            $version['sourceDigests'][] = hash_file('sha256', $file);
        }

        return hash('sha256', json_encode($version, JSON_THROW_ON_ERROR));
    }
}
