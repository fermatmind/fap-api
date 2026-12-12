<?php

declare(strict_types=1);

namespace App\Services\Assessment;

use Illuminate\Validation\ValidationException;

/** Immutable 60-item form. The key and item metadata stay on the server. */
final class DiscLikertScorer
{
    public const FORM = 'disc_likert_60';

    public const VERSION = '2.0.0';

    public const SCORING = 'disc_likert_v2.0.0';

    public const MAPPING = 'disc_topband_v1';

    public const AXES = ['D', 'I', 'S', 'C'];

    private ?array $items = null;

    public function questions(): array
    {
        if ($this->items === null) {
            $bank = json_decode(file_get_contents(base_path('content_assets/web_report/disc60.json')), true, 512, JSON_THROW_ON_ERROR);
            $this->items = self::validateBank($bank);
        }

        return $this->items;
    }

    public static function validateBank(array $bank): array
    {
        $items = $bank['questions'] ?? [];
        if (($bank['form_code'] ?? null) !== self::FORM || ($bank['version'] ?? null) !== self::VERSION
            || ! is_array($items) || ! array_is_list($items) || count($items) !== 60) {
            throw new \LogicException('Unexpected DISC bank identity.');
        }
        $cells = $reversals = [];
        foreach ($items as $index => $item) {
            $axis = $item['direction'] ?? '';
            $context = $item['context'] ?? 0;
            if (($item['id'] ?? '') !== sprintf('DISC_L60_%03d', $index + 1)
                || ! in_array($axis, self::AXES, true) || ! is_int($context) || $context < 1 || $context > 5
                || ! is_bool($item['reverse'] ?? null) || trim($item['intent'] ?? '') === ''
                || ($index > 0 && ($items[$index - 1]['direction'] === $axis || ($items[$index - 1]['reverse'] && $item['reverse'])))) {
                throw new \LogicException('Unexpected DISC key at index '.$index);
            }
            foreach (['zh', 'en', 'zh-TW'] as $locale) {
                if (trim($item['text'][$locale] ?? '') === '') {
                    throw new \LogicException('Missing DISC item translation.');
                }
            }
            $cells[$axis][$context] = ($cells[$axis][$context] ?? 0) + 1;
            $reversals[$axis] = ($reversals[$axis] ?? 0) + (int) $item['reverse'];
        }
        foreach (self::AXES as $axis) {
            if (($reversals[$axis] ?? 0) !== 4 || count($cells[$axis]) !== 5 || array_unique(array_values($cells[$axis])) !== [3]) {
                throw new \LogicException('Unbalanced DISC bank.');
            }
        }

        return $items;
    }

    public function score(array $answers, ?int $activeMs = null): array
    {
        if (count($answers) !== 60) {
            throw ValidationException::withMessages(['answers' => 'Answer all 60 items.']);
        }
        $raw = array_fill_keys(self::AXES, 0);
        $frequencies = array_fill(1, 5, 0);
        $run = $longest = 0;
        $last = null;
        foreach ($this->questions() as $item) {
            $choice = $answers[$item['id']] ?? null;
            if (! in_array($choice, ['1', '2', '3', '4', '5'], true)) {
                throw ValidationException::withMessages(['answers' => 'Invalid DISC response.']);
            }
            $run = $choice === $last ? $run + 1 : 1;
            $longest = max($longest, $run);
            $last = $choice;
            $frequencies[$choice]++;
            $raw[$item['direction']] += $item['reverse'] ? 6 - (int) $choice : (int) $choice;
        }
        $peak = max($frequencies);
        $fast = $activeMs !== null && $activeMs < 120000;
        $flags = array_keys(array_filter([
            'straight_line' => $peak === 60,
            'repeated' => $peak >= 55,
            'long_run' => $longest >= 30,
            'extreme' => $frequencies[1] + $frequencies[5] >= 55,
            'fast' => $fast,
        ]));
        $level = $peak === 60 || ($fast && $peak >= 55) ? 'low_information' : ($flags ? 'review' : 'standard');

        return self::classify($raw) + ['quality' => ['level' => $level, 'flags' => $flags]];
    }

    /** Integer comparisons preserve the 6.25 point rule even at display rounding boundaries. */
    public static function classify(array $raw): array
    {
        $maximum = max($raw);
        $exact = $near = $scores = [];
        foreach (self::AXES as $axis) {
            $value = $raw[$axis] ?? null;
            if (! is_int($value) || $value < 15 || $value > 75) {
                throw new \InvalidArgumentException('Invalid DISC raw total.');
            }
            $scores[$axis] = ($value - 15) * 100 / 60;
            if ($maximum === $value) {
                $exact[] = $axis;
            }
            if (($maximum - $value) * 100 <= 375) {
                $near[] = $axis;
            }
        }

        return [
            'form_code' => self::FORM,
            'form_version' => self::VERSION,
            'scoring_version' => self::SCORING,
            'mapping_version' => self::MAPPING,
            'raw_sums' => $raw,
            'scores_100' => $scores,
            'exact_leaders' => $exact,
            'interpretation_leaders' => $near,
            'profile_id' => (count($near) === 1 ? 'single-' : 'tied-').strtolower(implode('-', $near)),
            'profile_shape' => match (count($near)) {
                1 => 'single', 2 => 'two_close', 3 => 'three_close', 4 => 'low_differentiation',
            },
        ];
    }
}
