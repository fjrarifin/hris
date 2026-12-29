<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EmployeeCsatIndicator;
use App\Models\EmployeeCsatProfile;
use App\Models\EmployeeCsatResponse;
use App\Models\Karyawan;
use App\Services\EmployeeCsatTargetService;
use App\Services\EmployeeCsatValidationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PublicEmployeeCsatController extends Controller
{
    public function __construct(
        private readonly EmployeeCsatValidationService $validationService,
        private readonly EmployeeCsatTargetService $targetService
    ) {}

    public function show(string $token): JsonResponse
    {
        $profile = $this->resolveActiveProfile($token);
        if (! $profile) {
            return response()->json([
                'message' => 'Link penilaian karyawan tidak ditemukan atau sudah tidak aktif.',
            ], 404);
        }

        $employee = $profile->employee;
        $employee->loadMissing('user');

        $hasPhoto = filled($employee->user?->photo)
            && Storage::disk('public')->exists((string) $employee->user->photo);

        $indicators = EmployeeCsatIndicator::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get(['code', 'label', 'description']);

        return response()->json([
            'data' => [
                'token' => $profile->public_token,
                'employee' => [
                    'nama_lengkap' => $employee->nama_karyawan,
                    'jabatan' => $employee->jabatan ?: ($employee->posisi_title ?: 'Staff HomPim Play'),
                    'divisi' => $employee->departement ?: ($employee->divisi ?: null),
                    'unit' => $employee->unit ?: null,
                    'has_photo' => $hasPhoto,
                    'photo_url' => $hasPhoto ? url("/api/public/employee-csat/{$profile->public_token}/photo") : null,
                ],
                'indicators' => $indicators,
            ],
        ]);
    }

    public function photo(string $token): StreamedResponse
    {
        $profile = $this->resolveActiveProfile($token);
        abort_unless($profile !== null, 404);

        $profile->employee->loadMissing('user');
        $photoPath = $profile->employee->user?->photo;

        abort_unless(filled($photoPath) && Storage::disk('public')->exists((string) $photoPath), 404);

        return Storage::disk('public')->response((string) $photoPath);
    }

    public function submit(Request $request, string $token): JsonResponse
    {
        $profile = $this->resolveActiveProfile($token);
        if (! $profile) {
            return response()->json([
                'message' => 'Link penilaian karyawan tidak ditemukan atau sudah tidak aktif.',
            ], 404);
        }

        $validated = $request->validate([
            'csat_score' => ['required', 'integer', 'min:1', 'max:5'],
            'nps_score' => ['required', 'integer', 'min:0', 'max:10'],
            'indicator_codes' => ['nullable', 'array', 'max:6'],
            'indicator_codes.*' => ['string', 'max:60'],
            'comment' => ['nullable', 'string', 'max:1000'],
            'customer_name' => ['nullable', 'string', 'max:120'],
            'customer_phone' => ['nullable', 'string', 'max:30'],
            'device_token' => ['nullable', 'string', 'max:100'],
            'submit_duration_ms' => ['nullable', 'integer', 'min:0', 'max:3600000'],
            'has_hris_session' => ['nullable', 'boolean'],
        ], [
            'csat_score.required' => 'Mohon pilih bintang kepuasan (1–5) terlebih dahulu.',
            'nps_score.required' => 'Mohon pilih skor rekomendasi (0–10) terlebih dahulu.',
        ]);

        $activeCodes = EmployeeCsatIndicator::query()
            ->where('is_active', true)
            ->pluck('code')
            ->all();

        $selectedCodes = collect($validated['indicator_codes'] ?? [])
            ->filter(fn (string $code) => in_array($code, $activeCodes, true))
            ->unique()
            ->values()
            ->all();

        $submittedAt = now();
        $ipAddress = $request->ip();
        $deviceSeed = trim((string) ($validated['device_token'] ?? ''));
        $deviceHash = $deviceSeed !== ''
            ? hash('sha256', 'csat-dev:'.$deviceSeed)
            : hash('sha256', 'csat-ip:'.($ipAddress ?: 'unknown').'|'.substr((string) $request->userAgent(), 0, 120));

        $customerPhone = isset($validated['customer_phone']) && trim((string) $validated['customer_phone']) !== ''
            ? trim((string) $validated['customer_phone'])
            : null;

        $evaluation = $this->validationService->evaluateSubmission(
            $profile->employee,
            $submittedAt,
            $customerPhone,
            $deviceHash,
            $validated['submit_duration_ms'] ?? null,
            (bool) ($validated['has_hris_session'] ?? false)
        );

        $csatScore = (int) $validated['csat_score'];
        $npsScore = (int) $validated['nps_score'];
        $isCritical = $csatScore <= 2 || $npsScore <= 6;

        $response = EmployeeCsatResponse::query()->create([
            'profile_id' => $profile->id,
            'employee_nik' => $profile->employee_nik,
            'csat_score' => $csatScore,
            'nps_score' => $npsScore,
            'nps_category' => EmployeeCsatResponse::resolveNpsCategory($npsScore),
            'indicator_codes' => $selectedCodes,
            'comment' => isset($validated['comment']) && trim((string) $validated['comment']) !== ''
                ? trim((string) $validated['comment'])
                : null,
            'customer_name' => isset($validated['customer_name']) && trim((string) $validated['customer_name']) !== ''
                ? trim((string) $validated['customer_name'])
                : null,
            'customer_phone' => $customerPhone,
            'submitted_at' => $submittedAt,
            'attendance_date' => $submittedAt->toDateString(),
            'attendance_scan_in' => $evaluation['attendance_scan_in'],
            'attendance_scan_out' => $evaluation['attendance_scan_out'],
            'attendance_status' => $evaluation['attendance_status'],
            'validity_status' => $evaluation['validity_status'],
            'is_counted' => $evaluation['is_counted'],
            'audit_flags' => $evaluation['audit_flags'],
            'ip_address' => $ipAddress,
            'device_hash' => $deviceHash,
            'submit_duration_ms' => $validated['submit_duration_ms'] ?? null,
            'follow_up_status' => ($evaluation['is_counted'] && $isCritical) ? 'open' : 'none',
        ]);

        if ($evaluation['is_counted']) {
            $this->targetService->checkAndNotifyAchieved($profile->employee_nik, $submittedAt);
        }

        return response()->json([
            'message' => 'Terima kasih atas penilaian Anda!',
            'data' => [
                'id' => $response->id,
            ],
        ], 201);
    }

    private function resolveActiveProfile(string $token): ?EmployeeCsatProfile
    {
        $profile = EmployeeCsatProfile::query()
            ->with('employee')
            ->where('public_token', $token)
            ->where('is_active', true)
            ->first();

        if (! $profile || ! $profile->employee) {
            return null;
        }

        $status = strtoupper(trim((string) ($profile->employee->status_karyawan ?? '')));
        if (in_array($status, ['RESIGN', 'NONAKTIF', 'NON-AKTIF'], true)) {
            return null;
        }

        return $profile;
    }
}
