<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FrontendMenu;
use App\Models\FrontendMenuUserAccess;
use App\Models\Role;
use App\Models\User;
use App\Services\HrdAuditLogService;
use App\Support\FrontendNavigation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class NavigationController extends Controller
{
    public function __construct(private readonly FrontendNavigation $navigation) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $this->navigation->menusFor($request->user()),
        ]);
    }

    public function access(): JsonResponse
    {
        $allMenus = FrontendMenu::query()
            ->with('userAccess')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $allMenuKeys = $allMenus->pluck('key')->values()->all();

        $roleMenuMap = DB::table('frontend_menu_role_access')
            ->join('frontend_menus', 'frontend_menus.id', '=', 'frontend_menu_role_access.frontend_menu_id')
            ->get(['frontend_menu_role_access.role_id', 'frontend_menus.key'])
            ->groupBy('role_id')
            ->map(fn ($rows) => $rows->pluck('key')->values()->all());

        $userCountsByRole = User::query()
            ->select('role_id', DB::raw('COUNT(*) as total'))
            ->whereNotNull('role_id')
            ->groupBy('role_id')
            ->pluck('total', 'role_id');

        $roles = Role::query()
            ->orderBy('level')
            ->orderByDesc('is_system')
            ->orderBy('name')
            ->get()
            ->map(function (Role $role) use ($roleMenuMap, $userCountsByRole, $allMenuKeys) {
                $isItAdmin = (int) $role->level === 0 || $role->slug === 'it_admin';

                return [
                    'id' => $role->id,
                    'slug' => $role->slug ?: "role_{$role->id}",
                    'name' => $role->name,
                    'description' => $role->description,
                    'level' => (int) $role->level,
                    'is_active' => (bool) $role->is_active,
                    'is_system' => (bool) $role->is_system || $isItAdmin,
                    'users_count' => (int) ($userCountsByRole[$role->id] ?? 0),
                    'menu_keys' => $isItAdmin
                        ? $allMenuKeys
                        : array_values(array_unique($roleMenuMap->get($role->id, []))),
                ];
            })
            ->values();

        $rolesById = $roles->keyBy('id');

        $menus = $allMenus->map(fn (FrontendMenu $menu) => [
            'id' => $menu->id,
            'key' => $menu->key,
            'label' => $menu->label,
            'path' => $menu->path,
            'icon' => $menu->icon,
            'sort_order' => (int) $menu->sort_order,
            'group' => $this->resolveMenuGroup($menu->key),
            'is_locked' => in_array($menu->key, array_merge(['dashboard'], FrontendNavigation::LOCKED_ADMIN_MENUS), true),
            'is_admin_only' => in_array($menu->key, FrontendNavigation::LOCKED_ADMIN_MENUS, true),
            'allowed_levels' => array_map(
                'intval',
                array_filter(
                    array_map('trim', explode(',', (string) $menu->allowed_levels)),
                    fn (string $level) => $level !== ''
                )
            ),
            'is_active' => (bool) $menu->is_active,
            'user_access' => $menu->userAccess->map(fn (FrontendMenuUserAccess $access) => [
                'user_id' => $access->user_id,
                'is_allowed' => (bool) $access->is_allowed,
            ])->values(),
        ])->values();

        $users = User::query()
            ->orderBy('name')
            ->get(['id', 'username', 'name', 'email', 'level', 'role_id', 'is_active'])
            ->map(function (User $user) use ($rolesById) {
                $role = $user->role_id ? $rolesById->get($user->role_id) : null;

                return [
                    'id' => $user->id,
                    'username' => $user->username,
                    'name' => $user->name,
                    'email' => $user->email,
                    'level' => (int) $user->level,
                    'role_id' => $user->role_id ? (int) $user->role_id : null,
                    'role_slug' => $role['slug'] ?? null,
                    'role_name' => $role['name'] ?? null,
                    'is_active' => (bool) $user->is_active,
                ];
            })
            ->values();

        return response()->json([
            'roles' => $roles,
            'menus' => $menus,
            'menu_groups' => $this->menuGroups(),
            'users' => $users,
            'levels' => [
                ['value' => 0, 'label' => 'IT Administrator'],
                ['value' => 1, 'label' => 'Administrator'],
                ['value' => 2, 'label' => 'HRD'],
                ['value' => 3, 'label' => 'Karyawan'],
            ],
        ]);
    }

    public function saveRole(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'slug' => ['required', 'string', 'max:60', 'regex:/^[a-z][a-z0-9_]*$/', 'not_in:it_admin'],
            'name' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:255'],
            'level' => ['required', 'integer', Rule::in([1, 2, 3])],
            'is_active' => ['required', 'boolean'],
            'menu_keys' => ['present', 'array'],
            'menu_keys.*' => [
                'string',
                'distinct',
                Rule::notIn(FrontendNavigation::LOCKED_ADMIN_MENUS),
                Rule::exists('frontend_menus', 'key'),
            ],
        ]);

        $existing = Role::query()->where('slug', $validated['slug'])->first();
        $beforeAudit = $existing ? app(HrdAuditLogService::class)->snapshot($existing) : null;

        $role = DB::transaction(function () use ($validated, $existing): Role {
            $level = $existing && $existing->is_system ? (int) $existing->level : (int) $validated['level'];

            $role = Role::query()->updateOrCreate(
                ['slug' => $validated['slug']],
                [
                    'name' => trim($validated['name']),
                    'description' => isset($validated['description']) && trim((string) $validated['description']) !== ''
                        ? trim((string) $validated['description'])
                        : null,
                    'level' => $level,
                    'is_active' => (bool) $validated['is_active'],
                    'is_system' => $existing ? (bool) $existing->is_system : false,
                ]
            );

            $menuKeys = collect($validated['menu_keys'])
                ->push('dashboard')
                ->unique()
                ->reject(fn (string $key) => in_array($key, FrontendNavigation::LOCKED_ADMIN_MENUS, true))
                ->values();

            $menuIds = FrontendMenu::query()
                ->whereIn('key', $menuKeys)
                ->pluck('id')
                ->all();

            $role->frontendMenus()->sync($menuIds);

            if ($role->is_system && in_array((int) $role->level, [1, 2, 3], true)) {
                $this->syncLegacyAllowedLevelsForSystemRole((int) $role->level, $menuIds);
            }

            return $role->fresh();
        });

        app(HrdAuditLogService::class)->record(
            $request,
            'Role Master',
            $existing ? 'updated' : 'created',
            "{$role->name} ({$role->slug})",
            $beforeAudit,
            [
                'role' => $role->toArray(),
                'menu_keys' => $validated['menu_keys'],
            ],
            Role::class,
            $role->id
        );

        return response()->json([
            'message' => $existing
                ? "Role '{$role->name}' berhasil diperbarui."
                : "Role baru '{$role->name}' berhasil dibuat.",
            'role' => $role,
        ]);
    }

    public function deleteRole(Request $request, Role $role): JsonResponse
    {
        abort_if(
            $role->is_system || (int) $role->level === 0 || $role->slug === 'it_admin',
            422,
            'Role bawaan sistem tidak dapat dihapus. Nonaktifkan status role bila tidak digunakan.'
        );

        $assignedCount = $role->users()->count();
        abort_if(
            $assignedCount > 0,
            422,
            "Role masih dipakai oleh {$assignedCount} pengguna. Pindahkan pengguna ke role lain terlebih dahulu di menu Role Akses."
        );

        $beforeAudit = app(HrdAuditLogService::class)->snapshot($role);
        $roleName = $role->name;
        $roleId = $role->id;

        DB::transaction(function () use ($role): void {
            $role->frontendMenus()->detach();
            $role->delete();
        });

        app(HrdAuditLogService::class)->record(
            $request,
            'Role Master',
            'deleted',
            $roleName,
            $beforeAudit,
            null,
            Role::class,
            $roleId
        );

        return response()->json([
            'message' => "Role '{$roleName}' berhasil dihapus.",
        ]);
    }

    public function assignUserRole(Request $request, User $user): JsonResponse
    {
        $validated = $request->validate([
            'role_id' => [
                'required',
                'integer',
                Rule::exists('roles', 'id')->where('is_active', true),
            ],
            'is_active' => ['required', 'boolean'],
        ]);

        $targetRole = Role::query()->findOrFail($validated['role_id']);

        if ((int) $request->user()->id === (int) $user->id) {
            abort_if((int) $targetRole->level !== 0, 422, 'Anda tidak dapat menurunkan role akun Anda sendiri.');
            abort_if(! $validated['is_active'], 422, 'Anda tidak dapat menonaktifkan akun Anda sendiri.');
        }

        $beforeAudit = [
            'role_id' => $user->role_id,
            'level' => (int) $user->level,
            'is_active' => (bool) $user->is_active,
        ];

        $roleChanged = (int) $user->role_id !== (int) $targetRole->id
            || (int) $user->level !== (int) $targetRole->level;

        DB::transaction(function () use ($user, $targetRole, $validated, $request, $roleChanged): void {
            $user->forceFill([
                'role_id' => $targetRole->id,
                'level' => (int) $targetRole->level,
                'is_active' => (bool) $validated['is_active'],
            ])->save();

            if ((int) $request->user()->id !== (int) $user->id && (! $user->is_active || $roleChanged)) {
                $user->tokens()->delete();
            }
        });

        app(HrdAuditLogService::class)->record(
            $request,
            'Role Akses',
            'updated',
            "{$user->username} -> {$targetRole->name}",
            $beforeAudit,
            [
                'role_id' => $targetRole->id,
                'role_slug' => $targetRole->slug,
                'level' => (int) $targetRole->level,
                'is_active' => (bool) $validated['is_active'],
            ],
            User::class,
            $user->id
        );

        return response()->json([
            'message' => "Role pengguna '{$user->name}' diperbarui ke '{$targetRole->name}'.",
        ]);
    }

    public function bulkAssignUserRole(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'role_id' => [
                'required',
                'integer',
                Rule::exists('roles', 'id')->where('is_active', true),
            ],
            'user_ids' => ['required', 'array', 'min:1', 'max:200'],
            'user_ids.*' => ['integer', 'distinct', 'exists:users,id'],
        ]);

        $targetRole = Role::query()->findOrFail($validated['role_id']);
        abort_if(
            (int) $targetRole->level === 0 || $targetRole->slug === 'it_admin',
            422,
            'Role IT Administrator tidak dapat ditetapkan secara massal. Ubah satuan pada tabel pengguna.'
        );

        $actorId = (int) $request->user()->id;

        $targets = User::query()
            ->whereIn('id', $validated['user_ids'])
            ->where('id', '!=', $actorId)
            ->where('level', '!=', 0)
            ->get();

        abort_if($targets->isEmpty(), 422, 'Tidak ada pengguna yang memenuhi syarat untuk perubahan massal (akun IT Administrator dilindungi).');

        DB::transaction(function () use ($targets, $targetRole): void {
            $ids = $targets->pluck('id')->all();

            User::query()
                ->whereIn('id', $ids)
                ->update([
                    'role_id' => $targetRole->id,
                    'level' => (int) $targetRole->level,
                ]);

            DB::table('personal_access_tokens')
                ->where('tokenable_type', (new User)->getMorphClass())
                ->whereIn('tokenable_id', $ids)
                ->delete();
        });

        app(HrdAuditLogService::class)->record(
            $request,
            'Role Akses',
            'bulk_updated',
            "Bulk assign {$targets->count()} user -> {$targetRole->name}",
            null,
            [
                'role_id' => $targetRole->id,
                'role_slug' => $targetRole->slug,
                'user_ids' => $targets->pluck('id')->values()->all(),
            ],
            Role::class,
            $targetRole->id
        );

        return response()->json([
            'message' => "{$targets->count()} pengguna berhasil dipindahkan ke role '{$targetRole->name}'.",
        ]);
    }

    public function update(Request $request, FrontendMenu $frontendMenu): JsonResponse
    {
        $validated = $request->validate([
            'label' => ['sometimes', 'required', 'string', 'max:100'],
            'sort_order' => ['sometimes', 'required', 'integer', 'min:0', 'max:9999'],
            'allowed_levels' => ['sometimes', 'required', 'array'],
            'allowed_levels.*' => ['integer', Rule::in([0, 1, 2, 3])],
            'is_active' => ['required', 'boolean'],
        ]);

        $isLockedAdmin = in_array($frontendMenu->key, FrontendNavigation::LOCKED_ADMIN_MENUS, true);

        if ($frontendMenu->key === 'dashboard') {
            $validated['allowed_levels'] = [0, 1, 2, 3];
            $validated['is_active'] = true;
        }

        if ($isLockedAdmin) {
            $validated['allowed_levels'] = [0];
            $validated['is_active'] = true;
        }

        $beforeAudit = app(HrdAuditLogService::class)->snapshot($frontendMenu);

        $payload = [
            'is_active' => (bool) $validated['is_active'],
        ];

        if (array_key_exists('label', $validated)) {
            $payload['label'] = trim($validated['label']);
        }

        if (array_key_exists('sort_order', $validated)) {
            $payload['sort_order'] = (int) $validated['sort_order'];
        }

        if (array_key_exists('allowed_levels', $validated)) {
            $payload['allowed_levels'] = implode(',', array_unique($validated['allowed_levels']));
        }

        $frontendMenu->update($payload);

        app(HrdAuditLogService::class)->record(
            $request,
            'Pengaturan Menu',
            'updated',
            $frontendMenu->label,
            $beforeAudit,
            $frontendMenu->fresh(),
            FrontendMenu::class,
            $frontendMenu->id
        );

        return response()->json([
            'message' => 'Pengaturan menu berhasil diperbarui.',
        ]);
    }

    public function updateUserAccess(Request $request, FrontendMenu $frontendMenu, User $user): JsonResponse
    {
        abort_if(
            in_array($frontendMenu->key, array_merge(['dashboard'], FrontendNavigation::LOCKED_ADMIN_MENUS), true),
            422,
            'Menu wajib tidak dapat dioverride.'
        );

        $validated = $request->validate([
            'is_allowed' => ['nullable', 'boolean'],
        ]);

        $beforeAccess = FrontendMenuUserAccess::query()
            ->where('frontend_menu_id', $frontendMenu->id)
            ->where('user_id', $user->id)
            ->first();

        if (! array_key_exists('is_allowed', $validated) || $validated['is_allowed'] === null) {
            FrontendMenuUserAccess::query()
                ->where('frontend_menu_id', $frontendMenu->id)
                ->where('user_id', $user->id)
                ->delete();
        } else {
            FrontendMenuUserAccess::updateOrCreate(
                [
                    'frontend_menu_id' => $frontendMenu->id,
                    'user_id' => $user->id,
                ],
                ['is_allowed' => $validated['is_allowed']]
            );
        }

        $afterAccess = FrontendMenuUserAccess::query()
            ->where('frontend_menu_id', $frontendMenu->id)
            ->where('user_id', $user->id)
            ->first();

        app(HrdAuditLogService::class)->record(
            $request,
            'Akses Menu User',
            $afterAccess ? ($beforeAccess ? 'updated' : 'created') : 'deleted',
            "{$user->username} - {$frontendMenu->label}",
            $beforeAccess,
            $afterAccess,
            FrontendMenuUserAccess::class,
            $user->id
        );

        return response()->json([
            'message' => 'Akses khusus user berhasil diperbarui.',
        ]);
    }

    /**
     * @param  array<int, int>  $allowedMenuIds
     */
    private function syncLegacyAllowedLevelsForSystemRole(int $level, array $allowedMenuIds): void
    {
        $levelStr = (string) $level;
        $menus = FrontendMenu::query()
            ->whereNotIn('key', array_merge(['dashboard'], FrontendNavigation::LOCKED_ADMIN_MENUS))
            ->get(['id', 'allowed_levels']);

        foreach ($menus as $menu) {
            $levels = array_values(array_filter(
                array_map('trim', explode(',', (string) $menu->allowed_levels)),
                fn (string $v) => $v !== ''
            ));

            $shouldHave = in_array((int) $menu->id, $allowedMenuIds, true);
            $has = in_array($levelStr, $levels, true);

            if ($shouldHave && ! $has) {
                $levels[] = $levelStr;
                sort($levels);
                $menu->update(['allowed_levels' => implode(',', array_unique($levels))]);
            } elseif (! $shouldHave && $has) {
                $levels = array_values(array_filter($levels, fn (string $v) => $v !== $levelStr));
                $menu->update(['allowed_levels' => implode(',', $levels)]);
            }
        }
    }

    private function resolveMenuGroup(string $key): string
    {
        if (in_array($key, ['role-master', 'menu-access', 'user-management', 'it-active-sessions', 'audit-logs'], true)) {
            return 'it_access';
        }
        if (in_array($key, ['it-fingerspot', 'it-service-toggles', 'it-push-notifications', 'it-neo-knowledge'], true)) {
            return 'it_system';
        }
        if (in_array($key, ['it-event-absen', 'it-visitors'], true)) {
            return 'it_operations';
        }
        if (in_array($key, ['employees', 'hr-contracts', 'hr-holding-employees', 'hr-master-business-units', 'hr-master-divisions', 'hr-master-departments', 'hr-master-units', 'hr-master-positions'], true)) {
            return 'hr_employees';
        }
        if (in_array($key, ['attendance', 'hr-overtime-recap', 'hr-permission-recap', 'hr-leave-balances', 'hr-leave-adjustments', 'hr-ph-adjustments', 'hr-extra-off-adjustments', 'hr-attendance-minimum', 'hr-attendance-corrections', 'hr-schedules'], true)) {
            return 'hr_attendance';
        }
        if (in_array($key, ['payroll', 'hr-payroll-master', 'hr-payroll-process'], true)) {
            return 'hr_payroll';
        }
        if (str_starts_with($key, 'hr-approval-')) {
            return 'hr_approvals';
        }
        if (str_starts_with($key, 'hr-talent-')) {
            return 'hr_talent';
        }
        if (str_starts_with($key, 'hr-recruitment-')) {
            return 'hr_recruitment';
        }
        if (str_starts_with($key, 'staff-')) {
            return 'staff_ess';
        }

        return 'general';
    }

    /**
     * @return array<int, array{id: string, label: string}>
     */
    private function menuGroups(): array
    {
        return [
            ['id' => 'general', 'label' => 'Umum & Dashboard'],
            ['id' => 'it_access', 'label' => 'IT: Akses & Pengguna'],
            ['id' => 'it_system', 'label' => 'IT: Sistem & Integrasi'],
            ['id' => 'it_operations', 'label' => 'IT: Operasional & Event'],
            ['id' => 'hr_employees', 'label' => 'HRD: Karyawan & Master'],
            ['id' => 'hr_attendance', 'label' => 'HRD: Absensi & Jadwal'],
            ['id' => 'hr_payroll', 'label' => 'HRD: Payroll'],
            ['id' => 'hr_approvals', 'label' => 'HRD: Approval Pengajuan'],
            ['id' => 'hr_talent', 'label' => 'HRD: Talent & KPI'],
            ['id' => 'hr_recruitment', 'label' => 'HRD: Recruitment'],
            ['id' => 'staff_ess', 'label' => 'Portal Karyawan (ESS)'],
        ];
    }
}
