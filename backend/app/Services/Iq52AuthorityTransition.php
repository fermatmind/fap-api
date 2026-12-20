<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\LandingSurface;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class Iq52AuthorityTransition
{
    public static function run(array $targets, bool $dryRun): int
    {
        // Only the reviewed legacy records may transition automatically. A newer
        // locale-specific opt-out must survive a repeated import.
        $old = [
            'en' => 'd353d3230689bc96359e229788f106ac75220f2e3ed80e6ed1f01f93d35908b2',
            'zh-CN' => 'a9722be8220dd943e1e55df2ef57b090c30a4b6a0c8701d1951d6935d70662b6',
        ];
        $old['zh-TW'] = $old['zh-CN'];
        $digest = static fn (array $value): string => hash('sha256', json_encode(
            Arr::sortRecursive($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        ));
        $approved = [
            'en' => '444b3aec29ba20c52f33daf185c773ada78bfad4a5949d4f949e839b1dd10588',
            'zh-CN' => 'c95ae45c5f9b04692237dc6fd740b6f9ca67d0f383b4d75a07e699252e1a685b',
            'zh-TW' => '0f1c165c22d1cc81a4cc5b61b1c6550be13760b82fb506850ec3965b7c19b10e',
        ];

        return DB::transaction(function () use ($targets, $approved, $dryRun, $old, $digest) {
            $pending = [];
            foreach ($old as $locale => $expected) {
                $target = $targets[$locale];
                if ($digest($target) !== $approved[$locale] || $target['locale'] !== $locale || $target['form_code'] !== 'IQ_MIXED_52'
                    || config('content_packs.iq_forms.default_form_code') !== $target['form_code']) {
                    throw new RuntimeException("Invalid IQ52 target: $locale");
                }
                $query = LandingSurface::withoutGlobalScopes()->where('org_id', 0)->where('surface_key', 'tests')
                    ->where('locale', $locale)->publishedPublic()->where('is_indexable', true);
                $surface = ($dryRun ? $query : $query->lockForUpdate())->sole();
                $payload = $surface->payload_json;
                $current = $digest($payload['seo']['iq_ramp_authority'] ?? []);
                if ($current === $digest($target)) {
                    continue;
                }
                if ($current !== $expected) {
                    throw new RuntimeException("IQ authority drift: $locale");
                }
                $pending[] = [$surface, $payload, $target];
            }
            foreach ($pending as [$surface,$payload,$target]) {
                if (! $dryRun) {
                    $payload['seo']['iq_ramp_authority'] = $target;
                    $surface->payload_json = $payload;
                    $surface->saveOrFail();
                }
            }

            return count($pending);
        });
    }
}
