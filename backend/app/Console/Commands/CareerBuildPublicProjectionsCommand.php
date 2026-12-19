<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Career\Display\CareerContentV3CanonicalReader;
use App\Domain\Career\Display\CareerJobDetailCanonicalCacheReader;
use App\Domain\Career\Display\CareerPageProjector;
use App\Services\Career\CareerFilePageReader;
use App\Support\PublicProjectionCache;
use Illuminate\Console\Command;

/**
 * Release-time generator for lightweight public career detail projections (career.detail.page.v2).
 * Pre-computes validated read-only projections into PublicProjectionCache and/or a versioned
 * manifest directory so runtime requests avoid cold projection assembly.
 */
final class CareerBuildPublicProjectionsCommand extends Command
{
    protected $signature = 'career:build-public-projections
        {--slug= : Optional single canonical slug filter}
        {--locale= : Optional single locale filter (en, zh-CN, zh-TW)}
        {--warm-cache : Store content-addressed v2 projections in PublicProjectionCache}
        {--output-dir= : Optional directory to emit versioned read-only projection files and manifest.json}
        {--dry-run : Validate and report byte savings without writing cache or files}';

    protected $description = 'Pre-generate lightweight career.detail.page.v2 public projections from installed career/current assets.';

    public function handle(
        CareerContentV3CanonicalReader $reader,
        CareerPageProjector $projector,
        CareerJobDetailCanonicalCacheReader $codec,
    ): int {
        $authority = $reader->authority();
        $slugFilter = $this->option('slug');
        $localeFilter = $this->option('locale');
        $warmCache = (bool) $this->option('warm-cache');
        $outputDir = is_string($this->option('output-dir')) && trim($this->option('output-dir')) !== ''
            ? rtrim(trim($this->option('output-dir')), '/')
            : null;
        $dryRun = (bool) $this->option('dry-run');

        $entries = [];
        foreach ($authority['entries'] ?? [] as $slug => $localeMap) {
            if (is_string($slugFilter) && $slugFilter !== '' && $slug !== $slugFilter) {
                continue;
            }
            foreach ($localeMap as $locale => $entry) {
                if (is_string($localeFilter) && $localeFilter !== '' && $locale !== $localeFilter) {
                    continue;
                }
                $entries[] = [$slug, $locale, $entry];
            }
        }

        if ($entries === []) {
            $this->error('No matching career entries found.');

            return self::FAILURE;
        }

        $totalV1Bytes = 0;
        $totalV2Bytes = 0;
        $manifestItems = [];

        if (! $dryRun && $outputDir !== null && ! is_dir($outputDir)) {
            mkdir($outputDir, 0755, true);
        }

        foreach ($entries as [$slug, $locale, $entry]) {
            $v1 = $projector->read($slug, $locale);
            $v2 = $projector->projectLightweight($v1);
            $v1Json = json_encode($v1, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $v2Json = json_encode($v2, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $v1Bytes = strlen($v1Json);
            $v2Bytes = strlen($v2Json);
            $totalV1Bytes += $v1Bytes;
            $totalV2Bytes += $v2Bytes;
            $v2Sha = hash('sha256', $v2Json);

            if (! $dryRun && $warmCache) {
                PublicProjectionCache::forever(
                    CareerFilePageReader::cacheKey($v2),
                    $codec->encode($v2),
                );
            }

            if (! $dryRun && $outputDir !== null) {
                $localeDir = $outputDir.'/shards/'.$locale;
                if (! is_dir($localeDir)) {
                    mkdir($localeDir, 0755, true);
                }
                file_put_contents($localeDir.'/'.$slug.'.json', $v2Json);
            }

            $manifestItems[] = [
                'canonical_slug' => $slug,
                'locale' => $locale,
                'source_content_sha256' => $v2['source_content_sha256'],
                'projection_sha256' => $v2Sha,
                'v1_bytes' => $v1Bytes,
                'v2_bytes' => $v2Bytes,
                'shard_path' => "shards/{$locale}/{$slug}.json",
            ];
        }

        if (! $dryRun && $outputDir !== null) {
            $manifest = [
                'contract_version' => CareerPageProjector::LIGHTWEIGHT_VERSION,
                'generated_at' => gmdate('c'),
                'count' => count($manifestItems),
                'items' => $manifestItems,
            ];
            $manifestJson = json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
            $tmp = $outputDir.'/manifest.json.tmp.'.getmypid();
            file_put_contents($tmp, $manifestJson);
            rename($tmp, $outputDir.'/manifest.json');
        }

        $savedPct = $totalV1Bytes > 0 ? round(100 * ($totalV1Bytes - $totalV2Bytes) / $totalV1Bytes, 1) : 0.0;
        $this->info(sprintf(
            'Projected %d pages (%s): v1=%dB -> v2=%dB (saved %.1f%%).',
            count($manifestItems),
            $dryRun ? 'dry-run' : 'written',
            $totalV1Bytes,
            $totalV2Bytes,
            $savedPct,
        ));

        return self::SUCCESS;
    }
}
