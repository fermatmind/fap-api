<?php

declare(strict_types=1);

use App\Models\LandingSurface;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->transition();
    }

    public function down(): void
    {
        // Never undo later editorial decisions on application rollback.
        // Recovery requires a separate reviewed forward migration using the actual before/after snapshots.
    }

    public function transition(bool $preview = false): array
    {
        $data = json_decode(file_get_contents(__DIR__.'/../data/mbti36_current_copy.json'), true, 64, JSON_THROW_ON_ERROR);
        $registry = Arr::pull($data, 'registry');

        return DB::transaction(function () use ($registry, $data, $preview) {
            $changes = [];
            $strict = app()->environment('production');

            foreach (['scales_registry', 'scales_registry_v2'] as $table) {
                if (! Schema::hasColumns($table, ['org_id', 'code', 'content_i18n_json', 'capabilities_json'])) {
                    if ($strict) {
                        throw new RuntimeException('Incomplete production MBTI data: '.$table);
                    }
                    if ($changes !== []) {
                        throw new RuntimeException('Partial registry');
                    }

                    return [];
                }
                $query = DB::table($table)->where('org_id', 0)->where('code', 'MBTI');
                $rows = $query->lockForUpdate()->get();
                if ($rows->isEmpty()) {
                    if ($strict) {
                        throw new RuntimeException('Incomplete production MBTI data: '.$table);
                    }
                    if ($changes !== []) {
                        throw new RuntimeException('Partial registry');
                    }

                    return [];
                }
                $row = $rows->sole();
                $updates = [];
                foreach (['content_i18n_json' => $registry, 'capabilities_json' => [
                    'forms' => [['mbti_144', 'mbti_93'], ['mbti_144', 'mbti_36']],
                ]] as $field => $diff) {
                    $before = json_decode($row->{$field} ?? '[]', true, 64, JSON_THROW_ON_ERROR);
                    $after = $this->patch($before, $diff);
                    if ($before !== $after) {
                        $updates[$field] = json_encode($after, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    }
                }
                if ($updates !== []) {
                    $changes[$table] = array_keys($updates);
                    if (! $preview && $query->update($updates) !== 1) {
                        throw new RuntimeException('Unexpected MBTI registry write count.');
                    }
                }
            }
            if (! Schema::hasTable('landing_surfaces')) {
                throw new RuntimeException('Missing landing_surfaces');
            } else {
                // Fresh databases can have seeded registries before public surfaces exist.
                if (! $strict && ! LandingSurface::withoutGlobalScopes()->where('org_id', 0)
                    ->whereIn('surface_key', ['tests', 'tests_category_personality', 'tests_category_career'])
                    ->publishedPublic()->exists()) {
                    return $changes;
                }
                foreach ($data as $key => $diff) {
                    [$surface, $locale] = explode('|', $key);
                    $rows = LandingSurface::withoutGlobalScopes()->where('org_id', 0)->where('surface_key', $surface)
                        ->where('locale', $locale)->publishedPublic()->lockForUpdate()->get();
                    if ($rows->isEmpty()) {
                        throw new RuntimeException('Missing published MBTI card: '.$key);
                    }
                    $item = $rows->sole();
                    $old = $item->payload_json;
                    $next = $this->patch($old, $diff);
                    if ($old !== $next) {
                        $changes[$key] = $item->id;
                        if (! $preview) {
                            $item->payload_json = $next;
                            $item->saveOrFail();
                        }
                    }
                }
            }

            return $changes;
        });
    }

    public function patch(array $value, array $diff): array
    {
        foreach ($diff as $key => [$old, $new]) {
            if (str_ends_with($key, '.questionsLabel') || str_ends_with($key, '.durationLabel')) {
                $card = Arr::get($value, substr($key, 0, strrpos($key, '.')), []);
                if (! str_contains((string) ($card['detailsHref'] ?? $card['href'] ?? ''), '/tests/mbti-personality-test-16-personality-types')) {
                    throw new RuntimeException('MBTI path drift: '.$key);
                }
            }
            if (! Arr::has($value, $key)) {
                throw new RuntimeException('MBTI path drift: '.$key);
            }
            $actual = Arr::get($value, $key);
            if ($actual !== $old && $actual !== $new) {
                throw new RuntimeException('MBTI value drift: '.$key);
            }
            if ($actual === $old) {
                Arr::set($value, $key, $new);
            }
        }

        return $value;
    }
};
