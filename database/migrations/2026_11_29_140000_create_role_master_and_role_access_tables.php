<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('roles')) {
            Schema::table('roles', function (Blueprint $table) {
                if (! Schema::hasColumn('roles', 'slug')) {
                    $table->string('slug', 60)->nullable()->unique()->after('id');
                }
                if (! Schema::hasColumn('roles', 'description')) {
                    $table->string('description', 255)->nullable()->after('name');
                }
                if (! Schema::hasColumn('roles', 'is_active')) {
                    $table->boolean('is_active')->default(true)->after('level');
                }
                if (! Schema::hasColumn('roles', 'is_system')) {
                    $table->boolean('is_system')->default(false)->after('is_active');
                }
            });
        }

        if (Schema::hasTable('users') && ! Schema::hasColumn('users', 'role_id')) {
            Schema::table('users', function (Blueprint $table) {
                $table->foreignId('role_id')
                    ->nullable()
                    ->after('level')
                    ->constrained('roles')
                    ->nullOnDelete();
            });
        }

        if (! Schema::hasTable('frontend_menu_role_access')) {
            Schema::create('frontend_menu_role_access', function (Blueprint $table) {
                $table->id();
                $table->foreignId('role_id')->constrained('roles')->cascadeOnDelete();
                $table->foreignId('frontend_menu_id')->constrained('frontend_menus')->cascadeOnDelete();
                $table->timestamps();

                $table->unique(['role_id', 'frontend_menu_id'], 'frontend_menu_role_unique');
            });
        }

        $now = now();

        if (Schema::hasTable('frontend_menus')) {
            DB::table('frontend_menus')->updateOrInsert(
                ['key' => 'role-master'],
                [
                    'label' => 'Role Master',
                    'path' => '/access/roles',
                    'icon' => 'i-lucide-shield',
                    'allowed_levels' => '0',
                    'sort_order' => 88,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            );

            DB::table('frontend_menus')->where('key', 'menu-access')->update([
                'label' => 'Role Akses',
                'icon' => 'i-lucide-user-cog',
                'allowed_levels' => '0',
                'sort_order' => 90,
                'is_active' => true,
                'updated_at' => $now,
            ]);
        }

        $systemRoles = [
            0 => [
                'slug' => 'it_admin',
                'name' => 'IT Administrator',
                'description' => 'Akses penuh seluruh modul HRIS, Role Master, Role Akses, dan pengaturan sistem IT.',
            ],
            1 => [
                'slug' => 'admin',
                'name' => 'Administrator',
                'description' => 'Akses administrasi operasional lintas modul yang ditentukan.',
            ],
            2 => [
                'slug' => 'hrd',
                'name' => 'HRD',
                'description' => 'Pengelolaan karyawan, absensi, cuti, payroll, talent, dan rekrutmen.',
            ],
            3 => [
                'slug' => 'karyawan',
                'name' => 'Karyawan',
                'description' => 'Portal Employee Self-Service (ESS) untuk karyawan dan atasan.',
            ],
        ];

        $roleIdsByLevel = [];

        if (Schema::hasTable('roles')) {
            foreach ($systemRoles as $level => $meta) {
                $existing = DB::table('roles')
                    ->where('slug', $meta['slug'])
                    ->orWhere(fn ($q) => $q->whereNull('slug')->where('level', $level))
                    ->orderBy('id')
                    ->first();

                if ($existing) {
                    DB::table('roles')->where('id', $existing->id)->update([
                        'slug' => $meta['slug'],
                        'name' => $meta['name'],
                        'description' => $existing->description ?: $meta['description'],
                        'level' => $level,
                        'is_active' => true,
                        'is_system' => true,
                        'updated_at' => $now,
                    ]);
                    $roleIdsByLevel[$level] = (int) $existing->id;
                } else {
                    $roleIdsByLevel[$level] = (int) DB::table('roles')->insertGetId([
                        'slug' => $meta['slug'],
                        'name' => $meta['name'],
                        'description' => $meta['description'],
                        'level' => $level,
                        'is_active' => true,
                        'is_system' => true,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }
        }

        if (Schema::hasTable('frontend_menus') && Schema::hasTable('frontend_menu_role_access') && $roleIdsByLevel !== []) {
            $menus = DB::table('frontend_menus')->get(['id', 'key', 'allowed_levels']);

            foreach ($menus as $menu) {
                $levels = array_filter(
                    array_map('trim', explode(',', (string) $menu->allowed_levels)),
                    fn (string $lvl) => $lvl !== ''
                );

                // IT Admin (level 0) always gets all menus
                if (isset($roleIdsByLevel[0])) {
                    DB::table('frontend_menu_role_access')->updateOrInsert(
                        ['role_id' => $roleIdsByLevel[0], 'frontend_menu_id' => $menu->id],
                        ['created_at' => $now, 'updated_at' => $now]
                    );
                }

                foreach ($levels as $lvlStr) {
                    $lvl = (int) $lvlStr;
                    if ($lvl === 0 || ! isset($roleIdsByLevel[$lvl])) {
                        continue;
                    }

                    DB::table('frontend_menu_role_access')->updateOrInsert(
                        ['role_id' => $roleIdsByLevel[$lvl], 'frontend_menu_id' => $menu->id],
                        ['created_at' => $now, 'updated_at' => $now]
                    );
                }
            }
        }

        if (Schema::hasTable('users') && Schema::hasColumn('users', 'role_id') && $roleIdsByLevel !== []) {
            foreach ($roleIdsByLevel as $level => $roleId) {
                DB::table('users')
                    ->whereNull('role_id')
                    ->where('level', $level)
                    ->update(['role_id' => $roleId]);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('frontend_menus')) {
            DB::table('frontend_menus')->where('key', 'role-master')->delete();
            DB::table('frontend_menus')->where('key', 'menu-access')->update([
                'label' => 'Akses Menu',
            ]);
        }

        Schema::dropIfExists('frontend_menu_role_access');

        if (Schema::hasTable('users') && Schema::hasColumn('users', 'role_id')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropConstrainedForeignId('role_id');
            });
        }

        if (Schema::hasTable('roles')) {
            Schema::table('roles', function (Blueprint $table) {
                $drop = [];
                foreach (['slug', 'description', 'is_active', 'is_system'] as $col) {
                    if (Schema::hasColumn('roles', $col)) {
                        $drop[] = $col;
                    }
                }
                if ($drop !== []) {
                    $table->dropColumn($drop);
                }
            });
        }
    }
};
