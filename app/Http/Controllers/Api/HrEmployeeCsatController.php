<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EmployeeCsatIndicator;
use App\Models\EmployeeCsatProfile;
use App\Models\EmployeeCsatResponse;
use App\Models\Karyawan;
use App\Services\EmployeeCsatReportService;
use App\Services\EmployeeCsatTargetService;
use App\Services\EmployeeCsatValidationService;
use App\Services\HrdAuditLogService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class HrEmployeeCsatController extends Controller
{
    public function __construct(
        private readonly EmployeeCsatReportService $reportService,
        private readonly EmployeeCsatValidationService $validationService,
        private readonly EmployeeCsatTargetService $targetService
    ) {}

    public function summary(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $this->reportService->summary($request->all()),
        ]);
    }

    public function responses(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $this->reportService->responses($request->all()),
        ]);
    }

    public function employeeReference(Request $request, string $nik): JsonResponse
    {
        $start = $request->filled('start_date') ? Carbon::parse((string) $request->input('start_date')) : null;
        $end = $request->filled('end_date') ? Carbon::parse((string) $request->input('end_date')) : null;

        return response()->json([
            'data' => $this->reportService->employeeReference($nik, $start, $end),
        ]);
    }

    public function auditResponse(Request $request, EmployeeCsatResponse $response): JsonResponse
    {
        $validated = $request->validate([
            'decision' => ['required', Rule::in(['approve', 'exclude'])],
            'audit_note' => ['nullable', 'string', 'max:500'],
        ]);

        $before = app(HrdAuditLogService::class)->snapshot($response);

        $isApprove = $validated['decision'] === 'approve';
        $isCritical = $response->csat_score <= 2 || ($response->nps_score !== null && $response->nps_score <= 6);

        $updates = [
            'validity_status' => $isApprove
                ? EmployeeCsatResponse::VALIDITY_APPROVED_MANUAL
                : EmployeeCsatResponse::VALIDITY_EXCLUDED_MANUAL,
            'is_counted' => $isApprove,
            'audit_note' => isset($validated['audit_note']) && trim((string) $validated['audit_note']) !== ''
                ? trim((string) $validated['audit_note'])
                : null,
            'audited_by' => $request->user()->id,
            'audited_at' => now(),
        ];

        if ($isApprove && $isCritical && $response->follow_up_status === 'none') {
            $updates['follow_up_status'] = 'open';
        }

        $response->update($updates);
        $fresh = $response->fresh(['employee', 'auditor', 'follower']);

        if ($isApprove) {
            $this->targetService->checkAndNotifyAchieved(
                $response->employee_nik,
                $response->submitted_at?->copy()
            );
        }

        app(HrdAuditLogService::class)->record(
            $request,
            'Employee CSAT Audit',
            'updated',
            "Respon #{$response->id} ({$response->employee_nik}) -> {$validated['decision']}",
            $before,
            $fresh,
            EmployeeCsatResponse::class,
            $response->id
        );

        $indicatorLabels = EmployeeCsatIndicator::query()->pluck('label', 'code')->all();

        return response()->json([
            'message' => $isApprove
                ? 'Respon disetujui dan dimasukkan ke rekap penilaian.'
                : 'Respon dikeluarkan dari rekap penilaian (tetap tercatat untuk audit).',
            'data' => $this->reportService->serializeResponse($fresh, $indicatorLabels),
        ]);
    }

    public function followUpResponse(Request $request, EmployeeCsatResponse $response): JsonResponse
    {
        $validated = $request->validate([
            'follow_up_status' => ['required', Rule::in(['open', 'contacted', 'resolved'])],
            'follow_up_notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $response->update([
            'follow_up_status' => $validated['follow_up_status'],
            'follow_up_notes' => isset($validated['follow_up_notes']) && trim((string) $validated['follow_up_notes']) !== ''
                ? trim((string) $validated['follow_up_notes'])
                : null,
            'followed_up_by' => $request->user()->id,
            'followed_up_at' => now(),
        ]);

        $fresh = $response->fresh(['employee', 'auditor', 'follower']);
        $indicatorLabels = EmployeeCsatIndicator::query()->pluck('label', 'code')->all();

        return response()->json([
            'message' => 'Status tindak lanjut berhasil diperbarui.',
            'data' => $this->reportService->serializeResponse($fresh, $indicatorLabels),
        ]);
    }

    public function reevaluate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date'],
            'employee_nik' => ['nullable', 'string', 'max:50'],
        ]);

        $end = isset($validated['end_date']) ? Carbon::parse($validated['end_date']) : now();
        $start = isset($validated['start_date']) ? Carbon::parse($validated['start_date']) : $end->copy()->subDays(7);

        $stats = $this->validationService->reEvaluateRange(
            $start,
            $end,
            $validated['employee_nik'] ?? null
        );

        return response()->json([
            'message' => "Evaluasi ulang selesai: {$stats['checked']} respon diperiksa, {$stats['updated']} diperbarui.",
            'data' => $stats,
        ]);
    }

    public function qrCards(Request $request): JsonResponse
    {
        $search = trim((string) $request->input('search', ''));
        $department = trim((string) $request->input('department', 'all'));

        $employees = Karyawan::query()
            ->with('user')
            ->where(function ($q): void {
                $q->whereNull('status_karyawan')
                    ->orWhereRaw("UPPER(TRIM(status_karyawan)) NOT IN ('RESIGN', 'NONAKTIF', 'NON-AKTIF')");
            })
            ->when($department !== '' && $department !== 'all', function ($q) use ($department): void {
                $q->where(function ($inner) use ($department): void {
                    $inner->where('departement', $department)
                        ->orWhere(function ($fallback) use ($department): void {
                            $fallback->where(fn ($e) => $e->whereNull('departement')->orWhere('departement', ''))
                                ->where('divisi', $department);
                        });
                });
            })
            ->when($search !== '', function ($q) use ($search): void {
                $like = '%'.$search.'%';
                $q->where(function ($inner) use ($like): void {
                    $inner->where('nik', 'like', $like)
                        ->orWhere('nama_karyawan', 'like', $like)
                        ->orWhere('jabatan', 'like', $like)
                        ->orWhere('departement', 'like', $like)
                        ->orWhere('divisi', 'like', $like);
                });
            })
            ->orderBy('nama_karyawan')
            ->get();

        $employeeNiks = $employees->pluck('nik');

        $profiles = EmployeeCsatProfile::query()
            ->whereIn('employee_nik', $employeeNiks)
            ->get()
            ->keyBy('employee_nik');

        $allCounts = EmployeeCsatResponse::query()
            ->selectRaw('employee_nik, COUNT(*) as total')
            ->whereIn('employee_nik', $employeeNiks)
            ->groupBy('employee_nik')
            ->pluck('total', 'employee_nik');

        $countedCounts = EmployeeCsatResponse::query()
            ->selectRaw('employee_nik, COUNT(*) as total')
            ->whereIn('employee_nik', $employeeNiks)
            ->where('is_counted', true)
            ->groupBy('employee_nik')
            ->pluck('total', 'employee_nik');

        $items = $employees->map(function (Karyawan $emp) use ($profiles, $allCounts, $countedCounts): array {
            $profile = $profiles->get($emp->nik);
            $hasPhoto = filled($emp->user?->photo)
                && Storage::disk('public')->exists((string) $emp->user->photo);

            return [
                'nik' => $emp->nik,
                'nama_karyawan' => $emp->nama_karyawan,
                'jabatan' => $emp->jabatan ?: ($emp->posisi_title ?: '-'),
                'departement' => $emp->departement ?: ($emp->divisi ?: '-'),
                'unit' => $emp->unit ?: '-',
                'has_photo' => $hasPhoto,
                'photo_url' => ($hasPhoto && $profile) ? url("/api/public/employee-csat/{$profile->public_token}/photo") : null,
                'has_qr' => $profile !== null,
                'public_token' => $profile?->public_token,
                'public_url' => $profile?->publicSurveyUrl(),
                'is_active' => $profile ? (bool) $profile->is_active : false,
                'token_rotated_at' => $profile?->token_rotated_at?->format('d M Y H:i'),
                'counted_responses' => (int) ($countedCounts->get($emp->nik, 0)),
                'total_responses' => (int) ($allCounts->get($emp->nik, 0)),
            ];
        })->values();

        return response()->json([
            'data' => [
                'items' => $items,
                'missing_count' => $items->where('has_qr', false)->count(),
            ],
        ]);
    }

    public function generateMissingQrCards(Request $request): JsonResponse
    {
        $activeNiks = Karyawan::query()
            ->where(function ($q): void {
                $q->whereNull('status_karyawan')
                    ->orWhereRaw("UPPER(TRIM(status_karyawan)) NOT IN ('RESIGN', 'NONAKTIF', 'NON-AKTIF')");
            })
            ->pluck('nik');

        $existingNiks = EmployeeCsatProfile::query()
            ->whereIn('employee_nik', $activeNiks)
            ->pluck('employee_nik')
            ->all();

        $missingNiks = $activeNiks->diff($existingNiks)->values();
        $created = 0;

        foreach ($missingNiks as $nik) {
            EmployeeCsatProfile::ensureForNik((string) $nik);
            $created++;
        }

        return response()->json([
            'message' => $created > 0
                ? "Berhasil membuat QR statis untuk {$created} karyawan."
                : 'Semua karyawan aktif sudah memiliki QR statis.',
            'data' => ['created' => $created],
        ]);
    }

    public function ensureOrRotateQrCard(Request $request, string $nik): JsonResponse
    {
        $employee = Karyawan::query()->where('nik', $nik)->firstOrFail();
        $existing = EmployeeCsatProfile::query()->where('employee_nik', $employee->nik)->first();

        if (! $existing) {
            $profile = EmployeeCsatProfile::ensureForNik($employee->nik);
            $message = "QR statis untuk {$employee->nama_karyawan} berhasil dibuat.";
        } else {
            $profile = $existing->rotateToken();
            $message = "Token QR {$employee->nama_karyawan} berhasil di-reset. QR lama otomatis tidak berlaku.";
        }

        app(HrdAuditLogService::class)->record(
            $request,
            'Employee CSAT QR',
            $existing ? 'updated' : 'created',
            "{$employee->nik} - {$employee->nama_karyawan}",
            null,
            $profile,
            EmployeeCsatProfile::class,
            $profile->id
        );

        return response()->json([
            'message' => $message,
            'data' => [
                'nik' => $employee->nik,
                'public_token' => $profile->public_token,
                'public_url' => $profile->publicSurveyUrl(),
                'is_active' => (bool) $profile->is_active,
                'token_rotated_at' => $profile->token_rotated_at?->format('d M Y H:i'),
            ],
        ]);
    }

    public function toggleQrCard(Request $request, string $nik): JsonResponse
    {
        $employee = Karyawan::query()->where('nik', $nik)->firstOrFail();
        $profile = EmployeeCsatProfile::ensureForNik($employee->nik);

        $profile->update(['is_active' => ! $profile->is_active]);

        return response()->json([
            'message' => $profile->is_active
                ? "QR penilaian {$employee->nama_karyawan} diaktifkan."
                : "QR penilaian {$employee->nama_karyawan} dinonaktifkan.",
            'data' => [
                'nik' => $employee->nik,
                'is_active' => (bool) $profile->is_active,
            ],
        ]);
    }

    public function indicators(): JsonResponse
    {
        return response()->json([
            'data' => EmployeeCsatIndicator::query()
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get(),
        ]);
    }

    public function storeIndicator(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'label' => ['required', 'string', 'max:120'],
            'code' => ['nullable', 'string', 'max:60', 'regex:/^[a-z0-9_-]+$/', 'unique:employee_csat_indicators,code'],
            'description' => ['nullable', 'string', 'max:255'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:999'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $code = filled($validated['code'] ?? null)
            ? strtolower(trim((string) $validated['code']))
            : Str::slug($validated['label'], '_');

        if ($code === '' || EmployeeCsatIndicator::query()->where('code', $code)->exists()) {
            $code = ($code ?: 'indikator').'_'.Str::lower(Str::random(4));
        }

        $nextOrder = (int) EmployeeCsatIndicator::query()->max('sort_order') + 1;

        $indicator = EmployeeCsatIndicator::query()->create([
            'code' => $code,
            'label' => trim($validated['label']),
            'description' => isset($validated['description']) && trim((string) $validated['description']) !== ''
                ? trim((string) $validated['description'])
                : null,
            'sort_order' => $validated['sort_order'] ?? $nextOrder,
            'is_active' => $validated['is_active'] ?? true,
        ]);

        return response()->json([
            'message' => 'Indikator penilaian berhasil ditambahkan.',
            'data' => $indicator,
        ], 201);
    }

    public function updateIndicator(Request $request, EmployeeCsatIndicator $indicator): JsonResponse
    {
        $validated = $request->validate([
            'label' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:255'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:999'],
            'is_active' => ['required', 'boolean'],
        ]);

        $indicator->update([
            'label' => trim($validated['label']),
            'description' => isset($validated['description']) && trim((string) $validated['description']) !== ''
                ? trim((string) $validated['description'])
                : null,
            'sort_order' => $validated['sort_order'] ?? $indicator->sort_order,
            'is_active' => (bool) $validated['is_active'],
        ]);

        return response()->json([
            'message' => 'Indikator penilaian berhasil diperbarui.',
            'data' => $indicator->fresh(),
        ]);
    }

    public function destroyIndicator(EmployeeCsatIndicator $indicator): JsonResponse
    {
        $indicator->delete();

        return response()->json([
            'message' => 'Indikator penilaian berhasil dihapus.',
        ]);
    }

    public function targets(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $this->targetService->listTargets($request->all()),
        ]);
    }

    public function assignTargets(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'employee_niks' => ['nullable', 'array'],
            'employee_niks.*' => ['string', 'max:50'],
            'department' => ['nullable', 'string', 'max:120'],
            'target_count' => ['required', 'integer', 'min:0', 'max:10000'],
            'scope' => ['required', Rule::in(['default', 'month'])],
            'period_month' => ['nullable', 'regex:/^\d{4}-\d{2}$/'],
        ]);

        $niks = collect($validated['employee_niks'] ?? [])
            ->map(fn ($n) => trim((string) $n))
            ->filter()
            ->values();

        if ($niks->isEmpty() && filled($validated['department'] ?? null) && $validated['department'] !== 'all') {
            $dept = trim((string) $validated['department']);
            $niks = Karyawan::query()
                ->where(function ($q): void {
                    $q->whereNull('status_karyawan')
                        ->orWhereRaw("UPPER(TRIM(status_karyawan)) NOT IN ('RESIGN', 'NONAKTIF', 'NON-AKTIF')");
                })
                ->where(function ($q) use ($dept): void {
                    $q->where('departement', $dept)
                        ->orWhere(function ($fallback) use ($dept): void {
                            $fallback->where(fn ($e) => $e->whereNull('departement')->orWhere('departement', ''))
                                ->where('divisi', $dept);
                        });
                })
                ->pluck('nik');
        }

        if ($niks->isEmpty()) {
            return response()->json([
                'message' => 'Pilih minimal satu karyawan atau departemen.',
            ], 422);
        }

        $periodMonth = $this->targetService->normalizePeriodMonth($validated['period_month'] ?? null);
        $result = $this->targetService->assignTargets(
            $niks->all(),
            (int) $validated['target_count'],
            (string) $validated['scope'],
            $periodMonth,
            $request->user()->id
        );

        app(HrdAuditLogService::class)->record(
            $request,
            'Employee CSAT Target',
            'updated',
            "Target {$validated['target_count']} ({$validated['scope']}) untuk {$result['updated']} karyawan",
            null,
            [
                'target_count' => (int) $validated['target_count'],
                'scope' => $validated['scope'],
                'period_month' => $periodMonth,
                'updated' => $result['updated'],
            ],
            null,
            null
        );

        $msg = $result['updated'] > 0
            ? "Target CSAT berhasil diperbarui untuk {$result['updated']} karyawan."
            : 'Tidak ada karyawan yang diperbarui karena belum memiliki QR aktif. Generate QR terlebih dahulu di tab QR ID Card.';

        if ($result['updated'] > 0 && $result['skipped_no_qr'] > 0) {
            $msg .= " ({$result['skipped_no_qr']} karyawan dilewati karena belum memiliki QR aktif.)";
        }

        return response()->json([
            'message' => $msg,
            'data' => $result,
        ]);
    }

    public function notifyUnderTargets(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'period_month' => ['nullable', 'regex:/^\d{4}-\d{2}$/'],
            'employee_nik' => ['nullable', 'string', 'max:50'],
            'employee_niks' => ['nullable', 'array'],
            'employee_niks.*' => ['string', 'max:50'],
        ]);

        $onlyNiks = null;
        if (filled($validated['employee_nik'] ?? null)) {
            $onlyNiks = [trim((string) $validated['employee_nik'])];
        } elseif (! empty($validated['employee_niks'])) {
            $onlyNiks = array_values(array_filter(array_map('trim', $validated['employee_niks'])));
        }

        $stats = $this->targetService->sendUnderTargetReminders(
            $validated['period_month'] ?? null,
            $onlyNiks
        );

        return response()->json([
            'message' => $stats['notified'] > 0
                ? "Notifikasi pengingat terkirim ke {$stats['notified']} karyawan."
                : 'Tidak ada karyawan dengan target kurang yang memiliki akun aktif.',
            'data' => $stats,
        ]);
    }
}
