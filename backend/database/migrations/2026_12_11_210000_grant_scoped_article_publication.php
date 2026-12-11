<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $actor = (int) config('review_governance.delegated_blog.admin_user_id');
        $owner = (int) config('review_governance.solo_owner_admin_user_id');
        if ($actor <= 0 || $actor === $owner || ! DB::table('admin_users')->where('id', $actor)->where('is_active', 1)->exists()) {
            return;
        }

        DB::transaction(function () use ($actor): void {
            $name = 'ArticleAutomationPublisher';
            $permissionName = 'admin.article.automation.publish';
            $now = now();
            DB::table('permissions')->insertOrIgnore([
                'name' => $permissionName, 'description' => 'Publish scoped Article requests authenticated by the registered service key',
                'created_at' => $now, 'updated_at' => $now,
            ]);
            DB::table('roles')->insertOrIgnore([
                'name' => $name, 'description' => 'Article publication service', 'created_at' => $now, 'updated_at' => $now,
            ]);
            $role = DB::table('roles')->where('name', $name)->value('id');
            $permission = DB::table('permissions')->where('name', $permissionName)->value('id');
            if (DB::table('permission_role')->where('role_id', $role)->where('permission_id', '!=', $permission)->exists()) {
                throw new RuntimeException('Article service role has unrelated permissions.');
            }
            DB::table('permission_role')->insertOrIgnore(['role_id' => $role, 'permission_id' => $permission]);
            DB::table('role_user')->insertOrIgnore(['role_id' => $role, 'admin_user_id' => $actor]);
        });
    }

    public function down(): void
    {
        // Forward-only data migration. Revocation removes the dedicated role assignment.
    }
};
