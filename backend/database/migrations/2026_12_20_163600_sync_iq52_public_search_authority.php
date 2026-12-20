<?php

declare(strict_types=1);

use App\Models\LandingSurface;
use App\Services\Iq52AuthorityTransition;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        // Empty installs have no published baseline to transition.
        if (! LandingSurface::withoutGlobalScopes()->where('org_id', 0)->where('surface_key', 'tests')->whereIn('locale', ['en', 'zh-CN', 'zh-TW'])->exists()) {
            return;
        }
        $targets = json_decode(file_get_contents(__DIR__.'/../data/iq52_authority_20261220.json'), true, 64, JSON_THROW_ON_ERROR);
        Iq52AuthorityTransition::run($targets, true);
        Iq52AuthorityTransition::run($targets, false);
    }

    public function down(): void
    {
        // Never overwrite a later editorial decision on application rollback.
    }
};
