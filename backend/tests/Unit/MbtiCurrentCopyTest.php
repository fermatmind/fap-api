<?php

declare(strict_types=1);

namespace Tests\Unit;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class MbtiCurrentCopyTest extends TestCase
{
    public function test_exact_copy_preserves_history_and_rejects_other_cards(): void
    {
        $root = dirname(__DIR__, 2).'/database';
        $migration = require $root.'/migrations/2026_12_26_235000_sync_mbti_current_form_copy.php';
        $data = json_decode(file_get_contents($root.'/data/mbti36_current_copy.json'), true, 64, JSON_THROW_ON_ERROR);
        foreach ($data as $diff) {
            $input = ['history' => ['mbti_93' => 'resume']];
            foreach ($diff as $key => [$old]) {
                Arr::set($input, $key, $old);
                if (str_ends_with($key, '.questionsLabel')) {
                    Arr::set($input, str_replace('.questionsLabel', '.href', $key), '/en/tests/mbti-personality-test-16-personality-types');
                }
            }
            $output = $migration->patch($input, $diff);
            foreach ($diff as $key => [$old, $new]) {
                self::assertSame($new, Arr::get($output, $key));
            }
            self::assertSame($input['history'], $output['history']);
            self::assertSame($output, $migration->patch($output, $diff));

        }
        $other = ['test' => ['questionsLabel' => '93', 'href' => '/en/tests/another']];
        foreach ([[$other, ['test.questionsLabel' => ['93', '36']]], [[], ['title' => ['93', '36']]], [['title' => 'edited'], ['title' => ['93', '36']]]] as [$value,$diff]) {
            try {
                $migration->patch($value, $diff);
                self::fail('Expected drift');
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('drift', $e->getMessage());
            }
        }
    }

    public function test_conflict_rolls_back_and_down_never_reverts_existing_or_later_copy(): void
    {
        $root = dirname(__DIR__, 2).'/database';
        $migration = require $root.'/migrations/2026_12_26_235000_sync_mbti_current_form_copy.php';
        $diff = json_decode(file_get_contents($root.'/data/mbti36_current_copy.json'), true, 64, JSON_THROW_ON_ERROR)['registry'];
        $input = [];
        foreach ($diff as $key => [$old]) {
            Arr::set($input, $key, $old);
        }
        $first = array_key_first($diff);
        Arr::set($input, $first, $diff[$first][1]);
        config(['database.connections.mbti_test' => ['driver' => 'sqlite', 'database' => ':memory:']]);
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection('mbti_test');
        try {
            foreach (['scales_registry', 'scales_registry_v2'] as $table) {
                DB::statement("CREATE TABLE $table (org_id integer, code text, content_i18n_json text, capabilities_json text)");
                DB::table($table)->insert(['org_id' => 0, 'code' => 'MBTI', 'content_i18n_json' => json_encode($input), 'capabilities_json' => json_encode(['forms' => ['mbti_144', 'mbti_93']])]);
            }
            DB::table('scales_registry_v2')->update(['content_i18n_json' => '{}']);
            try {
                $migration->transition();
                self::fail('Expected rollback');
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('drift', $e->getMessage());
            }
            self::assertSame(json_encode($input), DB::table('scales_registry')->value('content_i18n_json'));
            DB::table('scales_registry_v2')->update(['content_i18n_json' => json_encode($input)]);
            DB::statement('CREATE TABLE landing_surfaces (org_id integer, surface_key text, locale text, status text, is_public integer)');
            self::assertCount(2, $migration->transition(false));
            self::assertSame([], $migration->transition(false));
            $this->app->detectEnvironment(fn () => 'production');
            try {
                $migration->transition();
                self::fail('Expected missing production card');
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('Missing published MBTI card', $e->getMessage());
            } finally {
                $this->app->detectEnvironment(fn () => 'testing');
            }
            DB::table('scales_registry')->update(['content_i18n_json' => json_encode($input)]);
            $migration->down();
            self::assertSame(json_encode($input), DB::table('scales_registry')->value('content_i18n_json'));
            DB::table('scales_registry')->update(['content_i18n_json' => '{"edited":true}']);
            $migration->down();
            self::assertSame('{"edited":true}', DB::table('scales_registry')->value('content_i18n_json'));
        } finally {
            DB::setDefaultConnection($default);
        }
    }
}
