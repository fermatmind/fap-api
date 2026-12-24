<?php

declare(strict_types=1);

namespace Tests\Sre;

use App\Models\AdminUser;
use App\Models\LandingSurface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class HistoricalAuthorityMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_article_grant_excludes_owner_and_only_assigns_one_scoped_permission(): void
    {
        $migration = require database_path('migrations/2026_12_11_210000_grant_scoped_article_publication.php');
        $actor = AdminUser::create(['email' => 'scope@example.test', 'name' => 'Scoped publisher', 'password' => bcrypt('test'), 'is_active' => true]);
        config(['review_governance.delegated_blog.admin_user_id' => $actor->id,
            'review_governance.solo_owner_admin_user_id' => $actor->id]);
        $migration->up();
        $this->assertDatabaseMissing('role_user', ['admin_user_id' => $actor->id]);
        config(['review_governance.solo_owner_admin_user_id' => $actor->id + 1]);
        $migration->up();
        $migration->up();
        $roles = DB::table('role_user')->where('admin_user_id', $actor->id)->pluck('role_id');
        $this->assertCount(1, $roles);
        $this->assertDatabaseHas('roles', ['id' => $roles[0], 'name' => 'ArticleAutomationPublisher']);
        $this->assertSame(['admin.article.automation.publish'], DB::table('permissions')
            ->join('permission_role', 'permissions.id', '=', 'permission_role.permission_id')
            ->where('role_id', $roles[0])->pluck('permissions.name')->all());
    }

    public function test_iq52_keeps_other_fields_and_is_repeatable(): void
    {
        $this->artisan('landing-surfaces:import-local-baseline', ['--upsert' => true])->assertSuccessful();
        $legacy = json_decode(file_get_contents(base_path('tests/Fixtures/iq/legacy-taiwan-authority.json')), true, 32, JSON_THROW_ON_ERROR);
        $surface = LandingSurface::withoutGlobalScopes()->create([
            'surface_key' => 'tests', 'locale' => 'zh-TW', 'org_id' => 0,
            'title' => '測驗', 'schema_version' => 'tests.v1', 'status' => 'published',
            'is_public' => true, 'is_indexable' => true,
            'payload_json' => ['seo' => ['iq_ramp_authority' => $legacy], 'hero' => ['title' => 'unchanged']],
        ]);
        $migration = require database_path('migrations/2026_12_20_163600_sync_iq52_public_search_authority.php');
        $migration->up();
        $first = $surface->fresh()->payload_json;
        $this->assertSame('IQ_MIXED_52', $first['seo']['iq_ramp_authority']['form_code']);
        $this->assertSame('unchanged', $first['hero']['title']);
        $migration->up();
        $this->assertSame($first, $surface->fresh()->payload_json);
    }
}
