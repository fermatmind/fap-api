<?php

declare(strict_types=1);

namespace App\Services\Content;

use App\Exceptions\Api\ApiProblemException;

/** Project copy after the shared source cache. Attempts and scoring keep the source identity. */
final class TaiwanQuestionBank
{
    private const FORMS = [
        'mbti_36' => 'MBTI',
        'mbti_93' => 'MBTI',
        'mbti_144' => 'MBTI',
        'big5_90' => 'BIG5_OCEAN',
        'enneagram_likert_105' => 'ENNEAGRAM',
        'eq_60' => 'EQ_60',
        'riasec_60' => 'RIASEC',
        'jung_archetypes_48' => 'JUNG_ARCHETYPES',
    ];

    public static function display(array $payload, mixed $displayLocale): array
    {
        $form = $payload['form_code'] ?? (($payload['scale_code'] ?? '') === 'EQ_60' ? 'eq_60' : '');
        // Apply reviewed wording after cache reads, before validating the translation digest.
        // The scoring packs also identify historical reports and must remain immutable.
        if (($payload['locale'] ?? null) === 'zh-CN' && in_array($form, ['big5_90', 'eq_60'], true)
            && ($payload['scale_code'] ?? null) === self::FORMS[$form]) {
            $payload = self::revisePrompt($payload, $form);
        }
        if ($displayLocale !== 'zh-TW') {
            return $payload;
        }
        if (! isset(self::FORMS[$form]) || ($payload['locale'] ?? null) !== 'zh-CN') {
            throw self::unavailable();
        }
        $path = resource_path("i18n/questions/zh-TW/{$form}.json");
        $copy = is_readable($path) ? json_decode((string) file_get_contents($path), true) : null;
        $items = $payload['questions']['items'] ?? [];
        if (($copy['form'] ?? null) !== $form || ($copy['scale'] ?? null) !== self::FORMS[$form]
            || ($payload['scale_code'] ?? null) !== self::FORMS[$form]
            || ! is_array($copy['items'] ?? null) || count($items) !== count($copy['items'])) {
            throw self::unavailable();
        }

        $source = [];
        foreach ($items as $i => $item) {
            $id = $item['question_id'];
            $source[$id] = $item['text_zh'] ?? $item['text'];
            $items[$i] = self::replaceText($item, self::label($copy['items'][$id] ?? null));
            if ($form !== 'eq_60') {
                $items[$i]['options'] = self::options($item['options'] ?? [], $copy);
            }
        }
        // Do not pair translations with a revised or duplicated prompt under an old ID.
        ksort($source, SORT_STRING);
        if (count($source) !== count($items) || hash('sha256', json_encode($source, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) !== ($copy['source_sha256'] ?? null)) {
            throw self::unavailable();
        }
        $payload['questions']['items'] = $items;
        $payload['display_locale'] = 'zh-TW';
        if ($form === 'big5_90') {
            foreach ($payload['meta']['validity_items'] as $i => $check) {
                $payload['meta']['validity_items'][$i]['text'] = self::label($copy['validity'][$check['item_id']] ?? null);
            }
            $payload['meta']['disclaimer_text'] = self::label($copy['disclaimer'] ?? null);
        }
        if ($form === 'eq_60' || $form === 'riasec_60') {
            $payload['meta']['option_anchors'] = self::options($payload['meta']['option_anchors'] ?? [], $copy);
        }
        if ($form === 'eq_60') {
            foreach (['title', 'subtitle'] as $key) {
                $payload['meta']['landing'][$key] = self::label($copy['landing'][$key] ?? null);
            }
            foreach (['consent', 'disclaimer'] as $key) {
                $payload['meta']['landing'][$key]['text'] = self::label($copy['landing'][$key] ?? null);
            }
        }

        return $payload;
    }

    private static function revisePrompt(array $payload, string $form): array
    {
        $path = resource_path('i18n/questions/zh-CN/revisions.json');
        $revisions = is_readable($path) ? json_decode((string) file_get_contents($path), true) : null;
        $revision = $revisions[$form] ?? null;
        if (! is_array($revision)) {
            return $payload;
        }

        foreach ($payload['questions']['items'] ?? [] as $i => $item) {
            if ((string) $item['question_id'] === $revision['id']
                && ($item['text_zh'] ?? $item['text']) === $revision['source']) {
                $payload['questions']['items'][$i] = self::replaceText($item, self::label($revision['text']));
                break;
            }
        }

        return $payload;
    }

    private static function options(array $rows, array $copy): array
    {
        if (count($rows) !== count($copy['options'] ?? []) || count(array_unique(array_column($rows, 'code'))) !== 5) {
            throw self::unavailable();
        }
        foreach ($rows as $i => $option) {
            $rows[$i] = self::replaceText($option, self::label($copy['options'][$option['code']] ?? null));
        }

        return $rows;
    }

    private static function replaceText(array $row, string $label): array
    {
        foreach (['text', 'text_zh', 'label'] as $key) {
            if (isset($row[$key])) {
                $row[$key] = $label;
            }
        }

        return $row;
    }

    private static function label(mixed $value): string
    {
        if (! is_string($value) || trim($value) === '') {
            throw self::unavailable();
        }

        return $value;
    }

    private static function unavailable(): ApiProblemException
    {
        return new ApiProblemException(503, 'QUESTION_COPY_UNAVAILABLE', '繁體題目暫時無法載入，請稍後再試。');
    }
}
