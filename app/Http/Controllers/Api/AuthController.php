<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Karyawan;
use App\Models\User;
use App\Support\FrontendNavigation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

class AuthController extends Controller
{
    private const DEFAULT_FIRST_LOGIN_PASSWORD = '12345678';

    private const PASSWORD_CHANGE_INTERVAL_DAYS = 30;

    private const PORTAL_TOKEN_NAME = 'hris-fe';

    private const MOBILE_TOKEN_NAME = 'hris-mobile';

    public function __construct(private readonly FrontendNavigation $navigation) {}

    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'username' => ['required', 'string'],
            'password' => ['required', 'string'],
            'client' => ['nullable', 'string', 'in:web,mobile'],
        ]);

        $identifier = $this->normalizeLoginIdentifier($credentials['username']);

        $result = DB::transaction(function () use ($credentials, $identifier, $request): array {
            $tokenName = ($credentials['client'] ?? 'web') === 'mobile'
                ? self::MOBILE_TOKEN_NAME
                : self::PORTAL_TOKEN_NAME;
            $user = User::query()
                ->where('username', $identifier)
                ->lockForUpdate()
                ->first();

            if (! $user) {
                $user = $this->provisionEmployeeAccount($identifier, $credentials['password']);
            }

            if (! $user || ! Hash::check($credentials['password'], $user->password)) {
                throw ValidationException::withMessages([
                    'username' => ['Username atau password salah.'],
                ]);
            }

            if (! $user->is_active) {
                throw ValidationException::withMessages([
                    'username' => ['Akun ini sedang dinonaktifkan. Hubungi IT.'],
                ]);
            }

            $idleMinutes = $this->tokenIdleMinutes($tokenName);

            if ($idleMinutes > 0) {
                $idleCutoff = now()->subMinutes($idleMinutes);
                $user->tokens()
                    ->where('name', $tokenName)
                    ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                    ->where(fn ($query) => $query
                        ->where(fn ($inner) => $inner->whereNull('last_used_at')->where('created_at', '<=', $idleCutoff))
                        ->orWhere('last_used_at', '<=', $idleCutoff))
                    ->delete();
            }

            $activeToken = $user->tokens()
                ->where('name', $tokenName)
                ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->orderByDesc('last_used_at')
                ->orderByDesc('created_at')
                ->first();

            if ($activeToken) {
                return [
                    'active_session' => $this->serializeActiveSession($activeToken),
                ];
            }

            $expiresAt = $tokenName === self::MOBILE_TOKEN_NAME && (int) config('sanctum.mobile_expiration', 0) > 0
                ? now()->addMinutes((int) config('sanctum.mobile_expiration'))
                : null;
            $token = $user->createToken($tokenName, ['*'], $expiresAt);
            $token->accessToken->forceFill([
                'device_name' => $this->deviceName($request->userAgent()),
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ])->save();

            if (Schema::hasColumn('users', 'last_seen_at')) {
                $user->forceFill(['last_seen_at' => now()])->save();
            }

            return [
                'user' => $user,
                'token' => $token->plainTextToken,
            ];
        });

        if (isset($result['active_session'])) {
            return response()->json([
                'code' => 'ACTIVE_SESSION_EXISTS',
                'message' => 'Akun ini sedang login pada perangkat lain.',
                'active_session' => $result['active_session'],
            ], 409);
        }

        return response()->json([
            'token' => $result['token'],
            ...$this->sessionPayload($result['user']),
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json($this->sessionPayload($request->user()));
    }

    public function changePassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'regex:/[A-Za-z]/', 'regex:/[0-9]/', 'confirmed'],
        ], [
            'password.min' => 'Password baru minimal 8 karakter.',
            'password.regex' => 'Password baru harus memiliki minimal 1 huruf dan 1 angka.',
            'password.confirmed' => 'Konfirmasi password harus sama dengan password baru.',
        ]);

        $user = DB::transaction(function () use ($request, $validated): User {
            $user = User::query()->lockForUpdate()->findOrFail($request->user()->id);
            $availability = $this->passwordChangeAvailability($user);

            if (! $availability['can_change_password']) {
                throw ValidationException::withMessages([
                    'password' => [
                        'Password hanya dapat diganti 1 kali dalam 30 hari. Anda dapat mengganti kembali pada '.$availability['password_change_available_label'].'.',
                    ],
                ]);
            }

            if (! Hash::check($validated['current_password'], $user->password)) {
                throw ValidationException::withMessages([
                    'current_password' => ['Password saat ini tidak sesuai.'],
                ]);
            }

            $user->update([
                'password' => Hash::make($validated['password']),
                'must_change_password' => false,
                'password_changed_at' => now(),
            ]);

            return $user->fresh();
        });

        return response()->json([
            'message' => 'Password berhasil diperbarui.',
            ...$this->sessionPayload($user),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();

        return response()->json([
            'message' => 'Logout berhasil.',
        ]);
    }

    private function sessionPayload(User $user): array
    {
        $employee = $user->karyawan;

        return [
            'user' => [
                'id' => $user->id,
                'username' => $user->username,
                'name' => $user->name,
                'email' => $user->email,
                'position' => $employee?->jabatan ?: $employee?->posisi,
                'level' => (int) $user->level,
                'level_label' => $this->navigation->levelLabel($user),
                'photo' => $user->photo,
                'photo_url' => $this->publicFileUrl($user->photo),
                'allow_mobile_attendance' => (bool) $user->allow_mobile_attendance,
                'allow_work_order' => (bool) $user->allow_work_order,
                'attendance_radius_required' => $employee?->requiresAttendanceRadius() ?? true,
                'requires_selfie_approval' => $employee?->requiresSelfieAttendanceApproval() ?? false,
                'has_mobile_device_token' => $user->mobileDeviceTokens()->exists(),
                'must_change_password' => $this->mustChangePassword($user),
                ...$this->passwordChangeAvailability($user),
            ],
            'dashboard_path' => $this->navigation->dashboardPath($user),
            'menus' => $this->navigation->menusFor($user),
        ];
    }

    private function publicFileUrl(?string $path): ?string
    {
        return $path
            ? route('profile-photos.show', ['filename' => basename($path)])
            : null;
    }

    private function provisionEmployeeAccount(string $identifier, string $password): ?User
    {
        if (! hash_equals(self::DEFAULT_FIRST_LOGIN_PASSWORD, $password)) {
            return null;
        }

        $employee = $this->findEmployeeForFirstLogin($identifier);
        if (! $employee) {
            return null;
        }

        $employeeNik = $this->normalizeLoginIdentifier($employee->nik);
        $existingUser = User::query()
            ->where('username', $employeeNik)
            ->lockForUpdate()
            ->first();

        if ($existingUser) {
            return $existingUser;
        }

        return User::query()->create([
            'username' => $employeeNik,
            'name' => $employee->nama_karyawan,
            'email' => $this->uniqueEmployeeEmail($employee, $employeeNik),
            'password' => Hash::make(self::DEFAULT_FIRST_LOGIN_PASSWORD),
            'level' => 3,
            'must_change_password' => true,
            'is_active' => true,
        ]);
    }

    private function findEmployeeForFirstLogin(string $identifier): ?Karyawan
    {
        return Karyawan::query()
            ->where(function ($query) use ($identifier): void {
                $query
                    ->where('nik', $identifier)
                    ->orWhereRaw('TRIM(nik) = ?', [$identifier]);

                if (Schema::hasColumn('m_karyawan', 'pin')) {
                    $query
                        ->orWhere('pin', $identifier)
                        ->orWhereRaw('TRIM(pin) = ?', [$identifier]);
                }
            })
            ->lockForUpdate()
            ->first();
    }

    private function uniqueEmployeeEmail(Karyawan $employee, string $employeeNik): string
    {
        $email = filled($employee->email)
            ? trim((string) $employee->email)
            : "{$employeeNik}@hris.local";

        if (! User::query()->where('email', $email)->exists()) {
            return $email;
        }

        $fallbackEmail = "{$employeeNik}@hris.local";
        if (! User::query()->where('email', $fallbackEmail)->exists()) {
            return $fallbackEmail;
        }

        return "{$employeeNik}+".now()->format('YmdHis').'@hris.local';
    }

    private function normalizeLoginIdentifier(string $identifier): string
    {
        return trim($identifier);
    }

    private function passwordChangeAvailability(User $user): array
    {
        $availableAt = $user->password_changed_at?->copy()->addDays(self::PASSWORD_CHANGE_INTERVAL_DAYS);

        return [
            'password_changed_at' => $user->password_changed_at?->toIso8601String(),
            'password_change_available_at' => $availableAt?->toIso8601String(),
            'password_change_available_label' => $availableAt?->format('d/m/Y H:i').' WIB',
            'can_change_password' => $this->mustChangePassword($user)
                || ! $availableAt
                || now()->greaterThanOrEqualTo($availableAt),
            'session_idle_timeout_minutes' => (int) config('sanctum.mobile_idle_expiration', 3 * 24 * 60),
        ];
    }

    private function mustChangePassword(User $user): bool
    {
        return (int) $user->level === 3 && (bool) $user->must_change_password;
    }

    private function serializeActiveSession(PersonalAccessToken $token): array
    {
        return [
            'device_name' => $token->device_name ?: 'Perangkat tidak teridentifikasi',
            'network_address' => $this->maskedIp($token->ip_address),
            'signed_in_at' => $token->created_at?->toIso8601String(),
            'last_active_at' => ($token->last_used_at ?? $token->created_at)?->toIso8601String(),
        ];
    }

    private function deviceName(?string $userAgent): string
    {
        $userAgent ??= '';

        $platform = match (true) {
            preg_match('/Android/i', $userAgent) === 1 => 'Android',
            preg_match('/iPhone|iPad/i', $userAgent) === 1 => 'iPhone/iPad',
            preg_match('/Windows/i', $userAgent) === 1 => 'Windows',
            preg_match('/Macintosh|Mac OS X/i', $userAgent) === 1 => 'macOS',
            preg_match('/Linux/i', $userAgent) === 1 => 'Linux',
            default => 'perangkat tidak dikenal',
        };

        $browser = match (true) {
            preg_match('/Edg\//i', $userAgent) === 1 => 'Microsoft Edge',
            preg_match('/OPR\/|Opera/i', $userAgent) === 1 => 'Opera',
            preg_match('/Firefox\//i', $userAgent) === 1 => 'Firefox',
            preg_match('/Chrome\//i', $userAgent) === 1 => 'Chrome',
            preg_match('/Safari\//i', $userAgent) === 1 => 'Safari',
            default => 'Browser tidak dikenal',
        };

        return "{$browser} di {$platform}";
    }

    private function tokenIdleMinutes(string $tokenName): int
    {
        return $tokenName === self::MOBILE_TOKEN_NAME
            ? (int) config('sanctum.mobile_idle_expiration', 3 * 24 * 60)
            : (int) config('sanctum.idle_expiration', 30);
    }

    private function maskedIp(?string $ipAddress): ?string
    {
        if (! $ipAddress) {
            return null;
        }

        if (filter_var($ipAddress, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $segments = explode('.', $ipAddress);

            return $segments[0].'.'.$segments[1].'.x.x';
        }

        if (filter_var($ipAddress, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $segments = explode(':', $ipAddress);

            return implode(':', array_slice($segments, 0, 3)).':****';
        }

        return null;
    }
}
