<?php

declare(strict_types=1);

namespace App\Services\Report;

use App\Exceptions\Api\ApiProblemException;
use App\Models\Attempt;

/** Exact report messages. Keep the source-bound report and the access decision intact. */
final class TaiwanResultCopy
{
    public const VERSION = 'tw-results-v1';

    private const SCALES = ['BIG5_OCEAN', 'ENNEAGRAM', 'EQ_60', 'RIASEC', 'JUNG_ARCHETYPES', 'DISC_BEHAVIOR'];

    private array $messages = [];

    private array $translated = [];

    private array $templates = [];

    public static function supports(string $scale): bool
    {
        return in_array($scale, self::SCALES, true) || ReportAccess::isIqScale($scale);
    }

    public static function enabled(?Attempt $attempt): bool
    {
        return $attempt !== null && self::supports((string) $attempt->scale_code)
            && data_get($attempt->answers_summary_json, 'meta.result_copy_version') === self::VERSION;
    }

    public function __construct(string $scale)
    {
        if (! self::supports($scale)) {
            throw new \InvalidArgumentException('Unsupported result copy');
        }
        foreach ([ReportAccess::isIqScale($scale) ? 'IQ' : $scale, 'common'] as $name) {
            $path = resource_path('i18n/result/zh-TW/'.$name.'.json');
            if (! is_readable($path)) {
                continue;
            }
            $data = json_decode((string) file_get_contents($path), true);
            if (is_array($data)) {
                $this->messages += array_filter($data, static fn ($v) => is_string($v) && trim($v) !== '');
            }
        }
        foreach ($this->messages as $source => $target) {
            if (! preg_match_all('/\{\{?[a-z_.0-9]+\}\}?/', $source, $slots)) {
                continue;
            }
            $pattern = preg_quote($source, '~');
            foreach ($slots[0] as $slot) {
                $pattern = str_replace(preg_quote($slot, '~'), '([\p{Han}A-Za-z0-9.,%/+ 、-]{1,100}?)', $pattern);
            }
            $this->templates[] = ['~^'.$pattern.'$~uD', $slots[0], $target];
        }
        $this->translated = array_fill_keys(array_values($this->messages), true);
    }

    public function revision(): string
    {
        return hash('sha256', json_encode($this->messages, JSON_THROW_ON_ERROR));
    }

    /** Only send translations of text already present in this authorized, redacted response. */
    public static function attach(?Attempt $attempt, array $payload): array
    {
        if (! self::enabled($attempt)) {
            return $payload;
        }
        $catalog = new self((string) $attempt->scale_code);
        $copy = [];
        array_walk_recursive($payload, static function ($value) use (&$copy, $catalog) {
            if (is_string($value) && preg_match('/\p{Han}/u', $value)) {
                $target = $catalog->lookup($value);
                if ($target !== null) {
                    $copy[$value] = $target;
                }
            }
        });
        $payload['result_copy_zh_tw_v1'] = (object) $copy;

        return $payload;
    }

    private function lookup(string $text): ?string
    {
        if (isset($this->messages[$text])) {
            return $this->messages[$text];
        }
        if (isset($this->translated[$text]) || ! preg_match('/\p{Han}/u', $text)) {
            return $text;
        }
        if (preg_match('/^(\d+) 题$/uD', $text, $matches)) {
            return $matches[1].' 題';
        }
        $rendered = $this->renderTemplate($text);
        if ($rendered !== null) {
            return $rendered;
        }
        // Composite score headings contain independently authored labels and numeric values.
        $parts = explode(' · ', $text);
        if (count($parts) < 2) {
            return null;
        }
        foreach ($parts as $i => $part) {
            $parts[$i] = $this->lookup($part);
            if ($parts[$i] === null) {
                return null;
            }
        }

        return implode(' · ', $parts);
    }

    // Only bind known labels and measured values. Unknown prose must never reach a translation.
    private function renderTemplate(string $text): ?string
    {
        foreach ($this->templates as [$pattern, $slots, $target]) {
            if (! preg_match($pattern, $text, $captures)) {
                continue;
            }
            $bindings = [];
            foreach ($slots as $i => $slot) {
                $value = $captures[$i + 1];
                $labels = isset($this->messages[$value]) ? [$value] : explode('、', $value);
                foreach ($labels as &$label) {
                    if (preg_match('/\p{Han}/u', $label)) {
                        if (! isset($this->messages[$label])) {
                            continue 3;
                        }
                        $label = $this->messages[$label];
                    }
                }
                unset($label);
                $bindings[$slot] = implode('、', $labels);
            }

            return strtr($target, $bindings);
        }

        return null;
    }

    public function text(string $text): string
    {
        return $this->lookup($text) ?? throw new ApiProblemException(503, 'REPORT_COPY_UNAVAILABLE', '繁體報告暫時無法載入，請稍後再試。', headers: ['Cache-Control' => 'private, no-store']);
    }
}
