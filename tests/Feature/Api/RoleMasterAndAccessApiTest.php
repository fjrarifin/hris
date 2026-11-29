<?php

namespace Tests\Feature\Api;

use App\Models\FrontendMenu;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RoleMasterAndAccessApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'notifications',
            'personal_access_tokens',
            'hrd_audit_logs',
            'frontend_menu_user_access',
            'frontend_menu_role_access',
            'frontend_menus',
            'users',
            'roles',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('roles', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->unsignedTinyInteger('level');
            $table->timestamps();
        });

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('username')->unique();
            $table->string('name');
            $table->string('email')->nullable()->unique();
            $table->string('password');
            $table->unsignedTinyInteger('level')->default(3);
            $table->boolean('is_active')->default(true);
            $table->boolean('must_change_password')->default(false);
            $table->timestamps();
        });

        Schema::create('frontend_menus', function (Blueprint $table): void {
            $table->id();
            $table->string('key')->unique();
            $table->string('label');
            $table->string('path');
            $table->string('icon')->nullable();
            $table->string('allowed_levels')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('frontend_menu_user_access', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('frontend_menu_id')->constrained('frontend_menus')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->boolean('is_allowed');
            $table->timestamps();
            $table->unique(['frontend_menu_id', 'user_id']);
        });

        Schema::create('hrd_audit_logs', function (Blueprint $table): void {
            $table->id();
            $table->string('module')->nullable();
            $table->string('action')->nullable();
            $table->string('subject_type')->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('subject_label')->nullable();
            $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->string('actor_name')->nullable();
            $table->string('actor_username')->nullable();
            $table->json('changes')->nullable();
            $table->json('before_snapshot')->nullable();
            $table->json('after_snapshot')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('occurred_at')->nullable();
            $table->timestamps();
        });

        Schema::create('notifications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->morphs('notifiable');
            $table->text('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });

        Schema::create('personal_access_tokens', function (Blueprint $table): void {
            $table->id();
            $table->morphs('tokenable');
            $table->string('name');
            $table->string('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });

        $now = now();
        DB::table('frontend_menus')->insert([
            ['key' => 'dashboard', 'label' => 'Dashboard', 'path' => '/dashboard', 'allowed_levels' => '0,1,2,3', 'sort_order' => 10, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['key' => 'employees', 'label' => 'Karyawan', 'path' => '/employees', 'allowed_levels' => '0,1,2', 'sort_order' => 20, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['key' => 'payroll', 'label' => 'Payroll', 'path' => '/payroll', 'allowed_levels' => '1,2', 'sort_order' => 30, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['key' => 'menu-access', 'label' => 'Akses Menu', 'path' => '/access/menus', 'allowed_levels' => '0', 'sort_order' => 90, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['key' => 'user-management', 'label' => 'Kelola User', 'path' => '/it/users', 'allowed_levels' => '0', 'sort_order' => 91, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['key' => 'it-active-sessions', 'label' => 'Sesi Login Aktif', 'path' => '/it/active-sessions', 'allowed_levels' => '0', 'sort_order' => 92, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['key' => 'audit-logs', 'label' => 'Log Perubahan', 'path' => '/it/audit-logs', 'allowed_levels' => '0', 'sort_order' => 93, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['key' => 'it-fingerspot', 'label' => 'Mesin Fingerspot', 'path' => '/it/fingerspot', 'allowed_levels' => '0', 'sort_order' => 94, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['key' => 'it-service-toggles', 'label' => 'Layanan Terjadwal', 'path' => '/it/service-toggles', 'allowed_levels' => '0', 'sort_order' => 95, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['key' => 'it-event-absen', 'label' => 'Absen Event', 'path' => '/it/event-absen', 'allowed_levels' => '0,1,2', 'sort_order' => 96, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['key' => 'it-visitors', 'label' => 'Buku Tamu / Visitor', 'path' => '/it/visitors', 'allowed_levels' => '0,1,2', 'sort_order' => 97, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);

        $migration = require database_path('migrations/2026_11_29_140000_create_role_master_and_role_access_tables.php');
        $migration->up();
    }

    private function createUser(array $overrides = []): User
    {
        return User::query()->create(array_merge([
            'name' => 'Test User',
            'username' => 'user_'.uniqid(),
            'email' => 'user_'.uniqid().'@example.test',
            'password' => Hash::make('password123'),
            'level' => 2,
            'is_active' => true,
            'must_change_password' => false,
        ], $overrides));
    }

    public function test_it_navigation_returns_restructured_it_groups_after_dashboard(): void
    {
        $itRole = Role::query()->where('slug', 'it_admin')->firstOrFail();
        $itUser = $this->createUser([
            'name' => 'IT Admin',
            'username' => 'itadmin_nav',
            'level' => 0,
            'role_id' => $itRole->id,
        ]);

        Sanctum::actingAs($itUser);

        $response = $this->getJson('/api/navigation')->assertOk();
        $items = collect($response->json('data'));

        $this->assertSame('dashboard', $items->get(0)['key'] ?? null);
        $this->assertSame('it-access', $items->get(1)['key'] ?? null);
        $this->assertSame('it-system', $items->get(2)['key'] ?? null);
        $this->assertSame('it-operations', $items->get(3)['key'] ?? null);

        $accessChildKeys = collect($items->get(1)['children'] ?? [])->pluck('key')->all();
        $this->assertContains('role-master', $accessChildKeys);
        $this->assertContains('menu-access', $accessChildKeys);
        $this->assertContains('user-management', $accessChildKeys);
        $this->assertContains('it-active-sessions', $accessChildKeys);
        $this->assertContains('audit-logs', $accessChildKeys);

        $systemChildKeys = collect($items->get(2)['children'] ?? [])->pluck('key')->all();
        $this->assertContains('it-service-toggles', $systemChildKeys);
        $this->assertContains('it-fingerspot', $systemChildKeys);

        $opsChildKeys = collect($items->get(3)['children'] ?? [])->pluck('key')->all();
        $this->assertContains('it-event-absen', $opsChildKeys);
        $this->assertContains('it-visitors', $opsChildKeys);
    }

    public function test_role_master_crud_and_role_access_enforcement(): void
    {
        $itRole = Role::query()->where('slug', 'it_admin')->firstOrFail();
        $hrRole = Role::query()->where('slug', 'hrd')->firstOrFail();

        $itUser = $this->createUser([
            'name' => 'IT Admin',
            'username' => 'itadmin_crud',
            'level' => 0,
            'role_id' => $itRole->id,
        ]);

        $targetUser = $this->createUser([
            'name' => 'Recruiter Staff',
            'username' => 'recruiter_01',
            'level' => 2,
            'role_id' => $hrRole->id,
        ]);

        Sanctum::actingAs($itUser);

        // 1. Access payload includes roles, menus, menu_groups, users
        $this->getJson('/api/navigation/access')
            ->assertOk()
            ->assertJsonStructure(['roles', 'menus', 'menu_groups', 'users', 'levels']);

        // 2. Create custom role with only employees menu
        $createRes = $this->postJson('/api/navigation/access/roles', [
            'slug' => 'hr_recruiter_custom',
            'name' => 'HR Recruiter Custom',
            'description' => 'Hanya akses data karyawan',
            'level' => 2,
            'is_active' => true,
            'menu_keys' => ['employees'],
        ])->assertOk();

        $customRoleId = $createRes->json('role.id');
        $this->assertNotNull($customRoleId);

        // 3. Assign user to custom role
        $this->putJson("/api/navigation/access/users/{$targetUser->id}/role", [
            'role_id' => $customRoleId,
            'is_active' => true,
        ])->assertOk();

        $targetUser->refresh();
        $this->assertSame((int) $customRoleId, (int) $targetUser->role_id);
        $this->assertSame(2, (int) $targetUser->level);

        // 4. Verify navigation enforcement for target user
        $nav = app(\App\Support\FrontendNavigation::class);
        $this->assertTrue($nav->canAccess($targetUser, 'dashboard'));
        $this->assertTrue($nav->canAccess($targetUser, 'employees'));
        $this->assertFalse($nav->canAccess($targetUser, 'payroll'));

        // 5. Deleting role still assigned to user must be blocked
        $this->deleteJson("/api/navigation/access/roles/{$customRoleId}")
            ->assertStatus(422);

        // 6. Bulk assign user back to HRD role
        $this->postJson('/api/navigation/access/users/bulk-role', [
            'role_id' => $hrRole->id,
            'user_ids' => [$targetUser->id, $itUser->id],
        ])->assertOk();

        $targetUser->refresh();
        $itUser->refresh();
        $this->assertSame((int) $hrRole->id, (int) $targetUser->role_id);
        // IT Admin must remain protected
        $this->assertSame((int) $itRole->id, (int) $itUser->role_id);

        // 7. Now deleting custom role succeeds
        $this->deleteJson("/api/navigation/access/roles/{$customRoleId}")
            ->assertOk();

        // 8. Deleting system role is always blocked
        $this->deleteJson("/api/navigation/access/roles/{$hrRole->id}")
            ->assertStatus(422);
    }

    public function test_system_menu_settings_can_be_updated_and_locked_menus_stay_active(): void
    {
        $itRole = Role::query()->where('slug', 'it_admin')->firstOrFail();
        $itUser = $this->createUser([
            'name' => 'IT Admin',
            'username' => 'itadmin_menu',
            'level' => 0,
            'role_id' => $itRole->id,
        ]);

        Sanctum::actingAs($itUser);

        $roleMasterMenu = FrontendMenu::query()->where('key', 'role-master')->firstOrFail();
        $this->putJson("/api/navigation/access/{$roleMasterMenu->id}", [
            'label' => 'Role Master',
            'sort_order' => 88,
            'is_active' => false,
        ])->assertOk();

        $this->assertTrue((bool) $roleMasterMenu->fresh()->is_active);
    }
}
