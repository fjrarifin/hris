<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('frontend_menus')) {
            return;
        }

        $now = now();

        DB::table('frontend_menus')->insertOrIgnore([
            [
                'key' => 'hr-talent-csat',
                'label' => 'Survei CSAT & NPS',
                'path' => '/hr/talent/csat',
                'icon' => 'i-lucide-star',
                'allowed_levels' => '0,1,2',
                'sort_order' => 47,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'key' => 'staff-team-csat',
                'label' => 'CSAT & NPS Tim',
                'path' => '/staff/team-csat',
                'icon' => 'i-lucide-star',
                'allowed_levels' => '3',
                'sort_order' => 83,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        if (! Schema::hasTable('roles') || ! Schema::hasTable('frontend_menu_role_access')) {
            return;
        }

        $hrMenuId = DB::table('frontend_menus')->where('key', 'hr-talent-csat')->value('id');
        $staffMenuId = DB::table('frontend_menus')->where('key', 'staff-team-csat')->value('id');

        if ($hrMenuId) {
            $hrRoleIds = DB::table('roles')
                ->whereIn('level', [1, 2])
                ->pluck('id');

            foreach ($hrRoleIds as $roleId) {
                DB::table('frontend_menu_role_access')->insertOrIgnore([
                    'role_id' => $roleId,
                    'frontend_menu_id' => $hrMenuId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        if ($staffMenuId) {
            $staffRoleIds = DB::table('roles')
                ->where('level', 3)
                ->pluck('id');

            foreach ($staffRoleIds as $roleId) {
                DB::table('frontend_menu_role_access')->insertOrIgnore([
                    'role_id' => $roleId,
                    'frontend_menu_id' => $staffMenuId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('frontend_menus')) {
            return;
        }

        $menuIds = DB::table('frontend_menus')
            ->whereIn('key', ['hr-talent-csat', 'staff-team-csat'])
            ->pluck('id');

        if ($menuIds->isNotEmpty() && Schema::hasTable('frontend_menu_role_access')) {
            DB::table('frontend_menu_role_access')
                ->whereIn('frontend_menu_id', $menuIds)
                ->delete();
        }

        DB::table('frontend_menus')
            ->whereIn('key', ['hr-talent-csat', 'staff-team-csat'])
            ->delete();
    }
};
