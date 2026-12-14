<?php

declare(strict_types=1);

namespace App\Services\Riasec;

use App\Services\Content\RiasecLocalizedSourceContract;
use App\Services\Content\RiasecPrivateResultCompileService;
use App\Services\Content\RiasecPrivateResultPackLoader;
use RuntimeException;

final class RiasecPrivateResultSourceRepository
{
    /** @var array<string,array<string,mixed>> */
    private array $loaded = [];

    private array $reportAuthorities = [];

    private bool $taiwanCareer = false;

    public function __construct(private readonly ?RiasecPrivateResultPackLoader $loader = null) {}

    /** The same compiled pack contains separate Taiwan assets. Never change the shared reader. */
    public function forTaiwanCareer(): self
    {
        $reader = clone $this;
        $reader->taiwanCareer = true;

        return $reader;
    }

    public function isTaiwanCareer(): bool
    {
        return $this->taiwanCareer;
    }

    /** @return array<string,mixed> */
    public function runtimeCopy(string $locale = 'zh-CN'): array
    {
        $decoded = $this->asset('runtime_surface_copy_v1.'.$locale.'.json', $locale);
        if (! is_array($decoded)
            || ($decoded['schema_version'] ?? null) !== 'riasec.runtime_surface_copy.v1'
            || ($decoded['locale'] ?? null) !== ($this->taiwanCareer ? 'zh-TW' : $locale)
            || ($decoded['frontend_fallback_allowed'] ?? true) !== false) {
            throw new RuntimeException('RIASEC canonical runtime surface copy is missing or invalid.');
        }

        return $decoded;
    }

    public function get(string $path, mixed $default = null, string $locale = 'zh-CN'): mixed
    {
        return data_get($this->runtimeCopy($locale), $path, $default);
    }

    /** @return array<string,mixed>|list<array<string,mixed>> */
    public function asset(string $filename, string $locale = 'zh-CN'): array
    {
        $pack = $this->loaded($locale);
        $assets = $pack['assets'];
        if ($this->taiwanCareer && $locale !== 'en') {
            $filename = RiasecLocalizedSourceContract::target($filename, 'zh-TW');
            $assets = $pack['payload']['assets'];
            $asset = $assets[$filename] ?? null;
            if (! is_array($asset) || ($asset['locale'] ?? $asset[0]['locale'] ?? null) !== 'zh-TW') {
                throw new RuntimeException("Missing Career94 Taiwan asset: {$filename}");
            }
        }
        $asset = $assets[$filename] ?? null;
        if (! is_array($asset)) {
            throw new RuntimeException("RIASEC canonical runtime asset is missing: {$filename}");
        }

        return $asset;
    }

    /** Missing optional locale assets in an older valid release are unavailable, never file fallbacks. */
    public function optionalAsset(string $filename, string $locale): array
    {
        try {
            return $this->loaded($locale)['assets'][$filename] ?? [];
        } catch (RuntimeException $exception) {
            if ($exception->getMessage() !== 'RIASEC_PRIVATE_RESULT_LOCALE_UNAVAILABLE') {
                throw $exception;
            }

            return [];
        }
    }

    public function traditionalDimensionReadings(): array
    {
        $asset = $this->loaded()['payload']['assets']['dimension_deep_copy_v1.zh-TW.json'] ?? [];

        return array_column($asset['dimensions'] ?? [], 'activity_reading_by_band', 'dimension_code');
    }

    /** @return array<string,mixed> */
    public function authority(): array
    {
        return $this->loaded()['authority'];
    }

    /** Valid package provenance only; the projection checks each report instance separately. */
    public function reportSourceAuthority(string $locale): ?array
    {
        if (! array_key_exists($locale, $this->reportAuthorities)) {
            $this->reportAuthorities[$locale] = RiasecPrivateResultPackLoader::reportSourceAuthority($this->loaded()['payload'], $locale);
        }

        return $this->reportAuthorities[$locale];
    }

    /** Old immutable packages retain their existing inline copy, never new report authority. */
    public function englishReportCopy(string $path, mixed $legacy): mixed
    {
        $loaded = $this->loaded();
        if (! in_array($loaded['payload']['compiler']['version'] ?? null, ['1.9.0', '1.10.0'], true)) {
            return $legacy;
        }
        $value = data_get($this->asset(RiasecEnglishReportSourceContract::SURFACE_ASSET, 'en'), $path);
        if ($value === null) {
            throw new RuntimeException('RIASEC_EN_REPORT_COPY_MISSING:'.$path);
        }

        return $value;
    }

    /** @return array{assets:array<string,mixed>,authority:array<string,mixed>,payload:array<string,mixed>} */
    private function loaded(string $locale = 'zh-CN'): array
    {
        $locale = str_starts_with(strtolower($locale), 'zh') ? 'zh-CN' : $locale;
        if (isset($this->loaded[$locale])) {
            return $this->loaded[$locale];
        }
        if ($this->loader !== null) {
            return $this->loaded[$locale] = $this->loader->load($locale);
        }
        if (function_exists('app') && app()->bound('env')) {
            return $this->loaded[$locale] = app(RiasecPrivateResultPackLoader::class)->load($locale);
        }

        $payload = (new RiasecPrivateResultCompileService)->compile()['payload'];

        return $this->loaded[$locale] = RiasecPrivateResultPackLoader::localeProjection($payload, $locale);
    }
}
