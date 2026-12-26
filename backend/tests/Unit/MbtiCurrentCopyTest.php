<?php

declare(strict_types=1);

namespace Tests\Unit;

use Illuminate\Support\Arr;
use PHPUnit\Framework\TestCase;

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
            $output = $migration->patch($input, $diff, false);
            foreach ($diff as $key => [$old, $new]) {
                self::assertSame($new, Arr::get($output, $key));
            }
            self::assertSame($input['history'], $output['history']);
            self::assertSame($output, $migration->patch($output, $diff, false));
            self::assertSame($input, $migration->patch($output, $diff, true));
        }
        $other = ['test' => ['questionsLabel' => '93', 'href' => '/en/tests/another']];
        self::assertSame($other, $migration->patch($other, ['test.questionsLabel' => ['93', '36']], false));
        self::assertSame(['title' => 'edited'], $migration->patch(['title' => 'edited'], ['title' => ['93', '36']], false));
    }
}
