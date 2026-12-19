<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Domain\Career\Display\CareerContentV3AuthorityPackage;
use App\Domain\Career\Display\CareerContentV3CanonicalReader;
use App\Models\Occupation;
use App\Models\OccupationCrosswalk;
use App\Models\OccupationFamily;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class CareerConfirmReviewedOnetCrosswalksTest extends TestCase
{
    use RefreshDatabase;

    public function test_confirmation_is_atomic_idempotent_and_excludes_held_rows(): void
    {
        $a = $this->occupation('first-occupation', '15-2051.00');
        $b = $this->occupation('second-occupation', '13-2011.00');
        $held = $this->occupation('held-occupation', '29-1141.00');
        $rows = [];
        $entries = [];
        foreach ([$a, $b, $held] as $item) {
            $slug = $item->occupation->canonical_slug;
            $rows[] = [
                'slug' => $slug, 'onet' => $item->source_code, 'soc' => substr($item->source_code, 0, 7),
                'status' => $item->is($held) ? 'hold' : 'review_pass', 'reasons' => [],
                'official_core_task_ids' => [1, 2], 'bilingual_task_counts' => [3, 3],
                'title_evidence' => 'official_title', 'vector' => [1, 2, 3, 4, 5, 6],
            ];
            $entries[$slug] = ['en' => [], 'zh-CN' => []];
        }
        for ($i = count($rows); $i < 618; $i++) {
            $slug = 'held-'.$i;
            $rows[] = ['slug' => $slug, 'status' => 'hold'];
            $entries[$slug] = ['en' => [], 'zh-CN' => []];
        }
        $manifestHash = str_repeat('a', 64);
        $this->mock(CareerContentV3CanonicalReader::class, function ($reader) use ($manifestHash, $entries): void {
            $reader->shouldReceive('authority')->andReturn(['manifest' => ['aggregate_sha256' => $manifestHash], 'entries' => $entries]);
            $reader->shouldReceive('hasPublicBody')->andReturn(true);
        });
        $file = tempnam(sys_get_temp_dir(), 'career-mapping-');
        try {
            $bytes = json_encode(['career_manifest_sha256' => $manifestHash, 'review_pass' => 2, 'rows' => $rows], JSON_THROW_ON_ERROR);
            file_put_contents($file, $bytes);
            $args = ['--report' => $file, '--sha256' => hash('sha256', $bytes)];
            $run = fn (array $options = []): int => Artisan::call('career:confirm-reviewed-onet-crosswalks', $options + $args);

            $this->assertSame(1, $run(['--sha256' => str_repeat('b', 64)]));
            $this->assertSame(0, $run());
            $this->assertSame('directory_candidate', $a->fresh()->mapping_type);

            $b->update(['source_code' => '13-2021.00']);
            $this->assertSame(1, $run(['--apply' => true]));
            $this->assertSame('directory_candidate', $a->fresh()->mapping_type);

            $b->update(['source_code' => '13-2011.00']);
            $this->assertSame(0, $run(['--apply' => true]));
            $this->assertSame('direct_match', $a->fresh()->mapping_type);
            $this->assertSame('direct_match', $b->fresh()->mapping_type);
            $this->assertSame('directory_candidate', $held->fresh()->mapping_type);
            $this->assertSame(0, $run(['--apply' => true]));
            $this->assertSame([], json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)['changed_or_planned']);
        } finally {
            unlink($file);
        }
    }

    public function test_batch_three_binds_the_live_body_and_confirms_only_matching_rows(): void
    {
        $original = json_decode(file_get_contents(database_path('data/career_onet_crosswalk_review_batch3_wave1_20261128.json')), true, flags: JSON_THROW_ON_ERROR);
        $authority = app(CareerContentV3CanonicalReader::class)->authority();
        $report = $original;
        $report['career_manifest_sha256'] = $authority['manifest']['aggregate_sha256'];
        $reviewed = [];
        foreach ($report['rows'] as &$row) {
            if ($row['status'] !== 'review_pass') {
                continue;
            }

            $entry = $authority['entries'][$row['slug']];
            // Positive fixtures can reuse unchanged evidence only.
            if ($row['body_fingerprints']['en'] !== $entry['en']['source_content_sha256']
                || $row['body_fingerprints']['zh-CN'] !== $entry['zh-CN']['source_content_sha256']) {
                $row['status'] = 'hold';

                continue;
            }
            $reviewed[] = $row;
        }
        unset($row);
        $report['review_pass'] = count($reviewed);
        $eligible = $this->occupation($reviewed[0]['slug'], $reviewed[0]['onet']);
        $changed = $this->occupation($reviewed[1]['slug'], $reviewed[1]['onet']);
        $changed->update(['confidence_score' => 0.4]);

        $path = tempnam(sys_get_temp_dir(), 'career-batch-three-');
        try {
            file_put_contents($path, json_encode($report, JSON_THROW_ON_ERROR));
            $args = ['--report' => $path, '--sha256' => hash_file('sha256', $path)];
            $this->assertSame(0, Artisan::call('career:confirm-reviewed-onet-crosswalks', $args));
            $receipt = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame([$reviewed[0]['slug']], $receipt['changed_or_planned']);
            $this->assertSame('live_mapping_status_differs', $receipt['held'][$reviewed[1]['slug']]);
            $this->assertSame('directory_candidate', $eligible->fresh()->mapping_type);

            $this->assertSame(0, Artisan::call('career:confirm-reviewed-onet-crosswalks', $args + ['--apply' => true]));
            $this->assertSame('direct_match', $eligible->fresh()->mapping_type);
            $this->assertSame('directory_candidate', $changed->fresh()->mapping_type);

            $this->assertSame(0, Artisan::call('career:confirm-reviewed-onet-crosswalks', $args + ['--apply' => true]));
            $receipt = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame([], $receipt['changed_or_planned']);
            $this->assertSame([$reviewed[0]['slug']], $receipt['already_confirmed_slugs']);

            $original['career_manifest_sha256'] = $report['career_manifest_sha256'];
            file_put_contents($path, json_encode($original, JSON_THROW_ON_ERROR));
            $this->assertSame(1, Artisan::call('career:confirm-reviewed-onet-crosswalks', [
                '--report' => $path,
                '--sha256' => hash_file('sha256', $path),
            ]));
            $this->assertStringContainsString('Invalid mapping evidence', Artisan::output());
        } finally {
            unlink($path);
        }
    }

    private const RECHECK = 'data/career_onet_crosswalk_review_batch51_recheck_20261219.json';

    public function test_batch_five_dry_run_binds_unchanged_evidence_and_is_idempotent(): void
    {
        $report = json_decode(file_get_contents(database_path(self::RECHECK)), true, flags: JSON_THROW_ON_ERROR);
        $reader = app(CareerContentV3CanonicalReader::class);
        $authority = $reader->authority();
        $sameRelease = $report['career_manifest_sha256'] === $authority['manifest']['aggregate_sha256'];
        $this->assertCount(8, $report['rows']);
        $eligible = [];
        $stale = [];
        foreach ($report['rows'] as &$row) {
            $crosswalk = $this->occupation($row['slug'], $row['onet']);
            if ($this->matchesBodies($row, $authority['entries'])) {
                $eligible[] = $crosswalk;
            } else {
                $row['status'] = 'hold';
                $stale[] = $crosswalk;
            }
        }
        unset($row);
        if ($sameRelease) {
            $this->assertSame([], $stale);
            $original = database_path(self::RECHECK);
            $this->assertSame(0, Artisan::call('career:confirm-reviewed-onet-crosswalks', [
                '--report' => $original,
                '--sha256' => hash_file('sha256', $original),
            ]));
            $this->assertSame(8, json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)['selected']);
        }

        // Only the temporary test copy follows future releases. Never refresh row fingerprints.
        $report['career_manifest_sha256'] = $authority['manifest']['aggregate_sha256'];
        $report['review_pass'] = count($eligible);

        $path = tempnam(sys_get_temp_dir(), 'career-batch-five-');
        try {
            file_put_contents($path, json_encode($report, JSON_THROW_ON_ERROR));
            $args = ['--report' => $path, '--sha256' => hash_file('sha256', $path)];
            if ($eligible === []) {
                $this->assertSame(1, Artisan::call('career:confirm-reviewed-onet-crosswalks', $args + ['--apply' => true]));
                $this->assertStringContainsString('Reviewed selection count does not match.', Artisan::output());
                foreach ($stale as $item) {
                    $this->assertSame('directory_candidate', $item->fresh()->mapping_type);
                }

                return;
            }
            $this->assertSame(0, Artisan::call('career:confirm-reviewed-onet-crosswalks', $args));
            $receipt = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame(count($eligible), $receipt['selected']);
            $this->assertCount(count($eligible), $receipt['changed_or_planned']);
            $this->assertSame([], $receipt['held']);
            foreach ([...$eligible, ...$stale] as $item) {
                $this->assertSame('directory_candidate', $item->fresh()->mapping_type);
            }

            $invalidReport = $report;
            $index = array_search('review_pass', array_column($report['rows'], 'status'), true);
            $coreId = $report['rows'][$index]['official_core_task_ids'][0];
            $invalidReport['rows'][$index]['task_bindings']['zh-CN'][$coreId] = '/blocks/0/items/0/data/entries/999';
            file_put_contents($path, json_encode($invalidReport, JSON_THROW_ON_ERROR));
            $this->assertSame(1, Artisan::call('career:confirm-reviewed-onet-crosswalks', [
                '--report' => $path,
                '--sha256' => hash_file('sha256', $path),
                '--apply' => true,
            ]));

            $this->assertSame('Invalid mapping evidence for '.$report['rows'][$index]['slug'].'.', trim(Artisan::output()));
            foreach ($eligible as $item) {
                $this->assertSame('directory_candidate', $item->fresh()->mapping_type);
            }

            file_put_contents($path, json_encode($report, JSON_THROW_ON_ERROR));
            $this->assertSame(0, Artisan::call('career:confirm-reviewed-onet-crosswalks', $args + ['--apply' => true]));
            foreach ($eligible as $item) {
                $this->assertSame('direct_match', $item->fresh()->mapping_type);
            }
            foreach ($stale as $item) {
                $this->assertSame('directory_candidate', $item->fresh()->mapping_type);
            }

            $this->assertSame(0, Artisan::call('career:confirm-reviewed-onet-crosswalks', $args + ['--apply' => true]));
            $receipt = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame([], $receipt['changed_or_planned']);
            $this->assertSame(count($eligible), $receipt['already_confirmed']);
        } finally {
            unlink($path);
        }
    }

    private function matchesBodies(array $row, array $entries): bool
    {
        foreach (['en', 'zh-CN'] as $locale) {
            if ($row['body_fingerprints'][$locale] !== $entries[$row['slug']][$locale]['source_content_sha256']) {
                return false;
            }
        }

        return true;
    }

    public static function historicalBatches(): array
    {
        return [['batch51'], ['batch51_wave2']];
    }

    #[DataProvider('historicalBatches')]
    public function test_batch_five_rejects_stale_evidence_before_any_write(string $batch): void
    {
        $path = database_path("data/career_onet_crosswalk_review_{$batch}_20261111.json");
        $report = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $this->bindHistoricalManifest($report['career_manifest_sha256']);
        $entries = app(CareerContentV3CanonicalReader::class)->authority()['entries'];
        $selected = [];
        $firstStale = null;
        foreach ($report['rows'] as $row) {
            $selected[] = $this->occupation($row['slug'], $row['onet']);
            if ($row['status'] === 'review_pass' && ! $this->matchesBodies($row, $entries)) {
                $firstStale ??= $row['slug'];
            }
        }
        $this->assertNotNull($firstStale, 'Historical rejection sample must include stale evidence.');
        $this->assertSame(1, Artisan::call('career:confirm-reviewed-onet-crosswalks', [
            '--report' => $path,
            '--sha256' => hash_file('sha256', $path),
            '--apply' => true,
        ]));
        $this->assertSame("Invalid mapping evidence for {$firstStale}.", trim(Artisan::output()));
        foreach ($selected as $item) {
            $this->assertSame('directory_candidate', $item->fresh()->mapping_type);
        }
    }

    private function bindHistoricalManifest(string $hash): void
    {
        $authority = app(CareerContentV3CanonicalReader::class)->authority();
        if ($authority['manifest']['aggregate_sha256'] === $hash) {
            return;
        }

        // Historical reports pin the release-wide aggregate. The reader still checks
        // the installed pages and the command still verifies each selected fingerprint.
        $authority['manifest']['aggregate_sha256'] = $hash;
        $reader = Mockery::mock(CareerContentV3CanonicalReader::class, [app(CareerContentV3AuthorityPackage::class)])->makePartial();
        $reader->shouldReceive('authority')->andReturn($authority);
        $this->instance(CareerContentV3CanonicalReader::class, $reader);
    }

    private function occupation(string $slug, string $code): OccupationCrosswalk
    {
        $family = OccupationFamily::query()->firstOrCreate(['canonical_slug' => 'mapping-family'], ['title_en' => 'Family', 'title_zh' => '职业族']);
        $job = Occupation::query()->create([
            'family_id' => $family->id, 'canonical_slug' => $slug, 'entity_level' => 'market_child',
            'truth_market' => 'US', 'display_market' => 'CN', 'crosswalk_mode' => 'directory_draft',
            'canonical_title_en' => $slug, 'canonical_title_zh' => $slug, 'search_h1_zh' => $slug,
        ]);
        $job->crosswalks()->create([
            'source_system' => 'us_soc', 'source_code' => substr($code, 0, 7),
            'source_title' => $slug, 'mapping_type' => 'direct_match', 'confidence_score' => 1.0,
        ]);

        return $job->crosswalks()->create([
            'source_system' => 'onet_soc_2019', 'source_code' => $code,
            'source_title' => $slug, 'mapping_type' => 'directory_candidate', 'confidence_score' => 0.5,
        ]);
    }
}
