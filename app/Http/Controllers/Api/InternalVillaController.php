<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Karyawan;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Internal server-to-server endpoints for 3 Detik Villa Portal.
 * Protected by X-Villa-Service-Secret header (no user session created in HRIS).
 */
class InternalVillaController extends Controller
{
    private const INACTIVE_EMPLOYEE_STATUSES = [
        'resign',
        'resigned',
        'nonaktif',
        'non-aktif',
        'tidak aktif',
        'inactive',
        'phk',
        'keluar',
        'terminated',
    ];

    public function verifyCredentials(Request $request): JsonResponse
    {
        if ($error = $this->authorizeServiceRequest($request)) {
            return $error;
        }

        $validated = $request->validate([
            'nik' => ['required', 'string', 'max:100'],
            'password' => ['required', 'string', 'max:1024'],
        ]);

        $normalizedNik = strtoupper(trim($validated['nik']));

        $user = User::query()
            ->whereRaw('UPPER(TRIM(username)) = ?', [$normalizedNik])
            ->first();

        if (! $user || ! Hash::check($validated['password'], $user->password)) {
            return response()->json([
                'message' => 'NIK atau password salah.',
            ], 401);
        }

        if (! $user->is_active) {
            return response()->json([
                'message' => 'Akun karyawan dinonaktifkan di HRIS.',
            ], 403);
        }

        $employee = Karyawan::query()
            ->whereRaw('UPPER(TRIM(nik)) = ?', [$normalizedNik])
            ->first();

        if ($employee && $this->isEmployeeInactive($employee->status_karyawan)) {
            return response()->json([
                'message' => 'Status karyawan sudah tidak aktif di HRIS.',
            ], 403);
        }

        return response()->json([
            'data' => [
                'hris_user_id' => (int) $user->id,
                'nik' => strtoupper(trim((string) ($employee?->nik ?: $user->username))),
                'name' => trim((string) ($employee?->nama_karyawan ?: $user->name)),
                'email' => $this->resolveEmail($employee?->email, $user->email),
                'phone' => $employee?->no_hp ? trim((string) $employee->no_hp) : null,
                'division' => $employee?->divisi ? trim((string) $employee->divisi) : null,
                'department' => $employee?->departement ? trim((string) $employee->departement) : null,
                'unit' => $employee?->unit ? trim((string) $employee->unit) : null,
                'bisnis_unit' => $employee?->bisnis_unit ? trim((string) $employee->bisnis_unit) : null,
                'position' => $this->resolvePosition($employee),
                'status_karyawan' => $employee?->status_karyawan,
                'is_active' => true,
            ],
        ]);
    }

    public function employees(Request $request): JsonResponse
    {
        if ($error = $this->authorizeServiceRequest($request)) {
            return $error;
        }

        $search = trim((string) $request->query('search', ''));
        $division = trim((string) $request->query('division', ''));
        $limit = max(1, min((int) $request->query('limit', 100), 200));

        $query = DB::table('m_karyawan as k')
            ->leftJoin('users as u', DB::raw('UPPER(TRIM(u.username))'), '=', DB::raw('UPPER(TRIM(k.nik))'))
            ->where(function ($q): void {
                $q->whereNull('k.status_karyawan')
                    ->orWhereNotIn(DB::raw('LOWER(TRIM(k.status_karyawan))'), self::INACTIVE_EMPLOYEE_STATUSES);
            })
            ->where(function ($q): void {
                $q->whereNull('u.id')
                    ->orWhere('u.is_active', true);
            })
            ->select([
                'u.id as hris_user_id',
                'k.nik',
                'k.nama_karyawan',
                'k.email as karyawan_email',
                'u.email as user_email',
                'k.no_hp',
                'k.divisi',
                'k.departement',
                'k.unit',
                'k.bisnis_unit',
                'k.jabatan',
                'k.posisi',
                'k.posisi_title',
                'k.status_karyawan',
            ])
            ->orderBy('k.nama_karyawan');

        if ($division !== '' && strtolower($division) !== 'all') {
            $divLike = '%'.strtolower($division).'%';
            $query->where(function ($q) use ($divLike): void {
                $q->whereRaw('LOWER(COALESCE(k.divisi, "")) LIKE ?', [$divLike])
                    ->orWhereRaw('LOWER(COALESCE(k.departement, "")) LIKE ?', [$divLike])
                    ->orWhereRaw('LOWER(COALESCE(k.unit, "")) LIKE ?', [$divLike])
                    ->orWhereRaw('LOWER(COALESCE(k.bisnis_unit, "")) LIKE ?', [$divLike]);
            });
        }

        if ($search !== '') {
            $like = '%'.strtolower($search).'%';
            $query->where(function ($q) use ($like): void {
                $q->whereRaw('LOWER(COALESCE(k.nik, "")) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(k.nama_karyawan, "")) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(k.jabatan, "")) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(k.divisi, "")) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(k.departement, "")) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(k.unit, "")) LIKE ?', [$like]);
            });
        }

        $rows = $query->limit($limit)->get()->map(function ($row): array {
            $nik = strtoupper(trim((string) $row->nik));

            return [
                'hris_user_id' => $row->hris_user_id ? (int) $row->hris_user_id : null,
                'nik' => $nik,
                'name' => trim((string) $row->nama_karyawan),
                'email' => $this->resolveEmail($row->karyawan_email, $row->user_email),
                'phone' => $row->no_hp ? trim((string) $row->no_hp) : null,
                'division' => $row->divisi ? trim((string) $row->divisi) : null,
                'department' => $row->departement ? trim((string) $row->departement) : null,
                'unit' => $row->unit ? trim((string) $row->unit) : null,
                'bisnis_unit' => $row->bisnis_unit ? trim((string) $row->bisnis_unit) : null,
                'position' => trim((string) ($row->jabatan ?: $row->posisi ?: $row->posisi_title ?: '')) ?: null,
                'status_karyawan' => $row->status_karyawan,
                'has_hris_account' => $row->hris_user_id !== null,
            ];
        })->values();

        return response()->json([
            'data' => $rows,
        ]);
    }

    private function authorizeServiceRequest(Request $request): ?JsonResponse
    {
        $expected = trim((string) config('services.villa_portal.secret', ''));
        if ($expected === '') {
            return response()->json([
                'message' => 'Integrasi Villa Portal belum dikonfigurasi di HRIS.',
            ], 503);
        }

        $provided = (string) $request->header('X-Villa-Service-Secret', '');
        if ($provided === '' || ! hash_equals($expected, $provided)) {
            return response()->json([
                'message' => 'Unauthorized internal service request.',
            ], 401);
        }

        return null;
    }

    private function isEmployeeInactive(?string $status): bool
    {
        if (! $status) {
            return false;
        }

        return in_array(strtolower(trim($status)), self::INACTIVE_EMPLOYEE_STATUSES, true);
    }

    private function resolveEmail(?string $employeeEmail, ?string $userEmail): ?string
    {
        $email = trim((string) ($employeeEmail ?: $userEmail ?: ''));

        return $email !== '' ? strtolower($email) : null;
    }

    private function resolvePosition(?Karyawan $employee): ?string
    {
        if (! $employee) {
            return null;
        }

        $pos = trim((string) ($employee->jabatan ?: $employee->posisi ?: $employee->posisi_title ?: ''));

        return $pos !== '' ? $pos : null;
    }
}
