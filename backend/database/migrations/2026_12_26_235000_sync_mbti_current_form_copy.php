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
        $this->transition(false);
    }

    public function down(): void
    {
        // Never undo later editorial decisions on application rollback.
        // A reviewed data reversal can use transition(true, true) before applying.
    }

    public function transition(bool $rollback, bool $preview = false): array
    {
        $data = json_decode(file_get_contents(__DIR__.'/../data/mbti36_current_copy.json'), true, 64, JSON_THROW_ON_ERROR);
        $registry = Arr::pull($data, 'registry');

        return DB::transaction(function () use ($registry, $data, $rollback, $preview) {
            $changes = [];
            foreach (['scales_registry', 'scales_registry_v2'] as $table) {
                if (! Schema::hasColumns($table, ['org_id', 'code', 'content_i18n_json', 'capabilities_json'])) {
                    continue;
                }
                $query = DB::table($table)->where('org_id', 0)->where('code', 'MBTI');
                $rows = $query->lockForUpdate()->get();
                if ($rows->isEmpty()) {
                    continue;
                }
                $row = $rows->sole();
                $updates = [];
                foreach (['content_i18n_json' => $registry, 'capabilities_json' => [
                    'forms' => [['mbti_144', 'mbti_93'], ['mbti_144', 'mbti_36']],
                ]] as $field => $diff) {
                    $before = json_decode($row->{$field} ?? '[]', true, 64, JSON_THROW_ON_ERROR);
                    $after = $this->patch($before, $diff, $rollback);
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
            if (Schema::hasTable('landing_surfaces')) {
                foreach ($data as $key => $diff) {
                    [$surface, $locale] = explode('|', $key);
                    $rows = LandingSurface::withoutGlobalScopes()->where('org_id', 0)->where('surface_key', $surface)
                        ->where('locale', $locale)->publishedPublic()->lockForUpdate()->get();
                    if ($rows->isEmpty()) {
                        continue;
                    }
                    $item = $rows->sole();
                    $old = $item->payload_json;
                    $next = $this->patch($old, $diff, $rollback);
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

    public function patch(array $value, array $diff, bool $rollback): array
    {
        foreach ($diff as $key => [$old, $new]) {
            if (str_ends_with($key, '.questionsLabel') || str_ends_with($key, '.durationLabel')) {
                $card = Arr::get($value, substr($key, 0, strrpos($key, '.')), []);
                if (! str_contains((string) ($card['detailsHref'] ?? $card['href'] ?? ''), '/tests/mbti-personality-test-16-personality-types')) {
                    continue;
                }
            }
            if (! Arr::has($value, $key)) {
                continue;
            }
            $actual = Arr::get($value, $key);
            if ($actual === ($rollback ? $new : $old)) {
                Arr::set($value, $key, $rollback ? $old : $new);
            }
        }

        return $value;
    }
};
