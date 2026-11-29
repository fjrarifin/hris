<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\HrdAuditLog;
use App\Models\Karyawan;
use App\Models\PerformanceReview;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class StaffCareerController extends Controller
{
    private const CAREER_AUDIT_FIELDS = [
        'jabatan' => 'Jabatan',
        'posisi' => 'Posisi',
        'posisi_title' => 'Level Posisi',
        'posisi_level' => 'Grade / Level',
        'departement' => 'Departemen',
        'divisi' => 'Divisi',
        'unit' => 'Unit',
        'bisnis_unit' => 'Bisnis Unit',
        'status_karyawan' => 'Status Karyawan',
    ];

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $employee = $this->employeeFor($user);
        $today = now()->startOfDay();

        $events = collect();

        // 1. Join date milestone
        if ($employee->join_date) {
            $events->push([
                'id' => 'join-'.$employee->nik,
                'type' => 'join',
                'date' => $employee->join_date->toDateString(),
                'title' => 'Bergabung di Perusahaan',
                'subtitle' => trim(implode(' · ', array_filter([
                    $employee->jabatan ?: $employee->posisi,
                    $employee->departement ?: $employee->divisi,
                ]))),
                'description' => 'Awal perjalanan karir Anda di perusahaan dengan status '.($employee->status_karyawan ?: 'Aktif').'.',
                'badge' => 'Onboarding',
                'color' => 'primary',
            ]);
        }

        // 2. Contract history (t_kontrak_karyawan)
        $contractsCount = 0;
        if (Schema::hasTable('t_kontrak_karyawan')) {
            $contracts = DB::table('t_kontrak_karyawan')
                ->where('nik', $employee->nik)
                ->orderByDesc('start_date')
                ->orderByDesc('id')
                ->get();

            $contractsCount = $contracts->count();

            foreach ($contracts as $contract) {
                $startDate = $contract->start_date ? Carbon::parse($contract->start_date)->toDateString() : null;
                $endDate = $contract->end_date ? Carbon::parse($contract->end_date)->toDateString() : null;
                $status = strtoupper(trim((string) ($contract->status_kontrak ?? '')));
                $ke = $contract->kontrak_ke ?? '-';

                $events->push([
                    'id' => 'contract-'.$contract->id,
                    'type' => 'contract',
                    'date' => $startDate ?? $today->toDateString(),
                    'title' => "Kontrak Kerja Ke-{$ke}",
                    'subtitle' => ($startDate ? Carbon::parse($startDate)->translatedFormat('d M Y') : '-')
                        .' s/d '.($endDate ? Carbon::parse($endDate)->translatedFormat('d M Y') : 'Tetap'),
                    'description' => 'Status kontrak: '.($status ?: 'Tercatat').'.',
                    'badge' => $status === 'AKTIF' ? 'Kontrak Aktif' : 'Kontrak',
                    'color' => $status === 'AKTIF' ? 'success' : 'neutral',
                ]);
            }
        }

        // 3. Position / department / status mutations from HRD Audit Logs
        $mutationsCount = 0;
        if (Schema::hasTable('hrd_audit_logs')) {
            $auditLogs = HrdAuditLog::query()
                ->where('subject_type', Karyawan::class)
                ->where('subject_id', (string) $employee->nik)
                ->where('action', 'updated')
                ->orderByDesc('occurred_at')
                ->limit(50)
                ->get();

            foreach ($auditLogs as $log) {
                $careerChanges = collect($log->changes ?? [])
                    ->filter(fn (array $change): bool => array_key_exists((string) ($change['field'] ?? ''), self::CAREER_AUDIT_FIELDS))
                    ->values();

                if ($careerChanges->isEmpty()) {
                    continue;
                }

                $mutationsCount++;
                $summaryParts = $careerChanges->map(function (array $change): string {
                    $label = self::CAREER_AUDIT_FIELDS[$change['field']] ?? $change['label'] ?? $change['field'];
                    $old = filled($change['old'] ?? null) ? $change['old'] : '-';
                    $new = filled($change['new'] ?? null) ? $change['new'] : '-';

                    return "{$label}: {$old} → {$new}";
                })->all();

                $events->push([
                    'id' => 'mutation-'.$log->id,
                    'type' => 'mutation',
                    'date' => ($log->occurred_at ?? $log->created_at)?->toDateString() ?? $today->toDateString(),
                    'title' => 'Perubahan Jabatan / Penempatan',
                    'subtitle' => implode(' · ', array_slice($summaryParts, 0, 2)),
                    'description' => implode('; ', $summaryParts),
                    'badge' => 'Karir',
                    'color' => 'info',
                ]);
            }
        }

        // 4. Performance / KPI Reviews
        $reviewsCount = 0;
        $averageKpiScore = null;
        if (Schema::hasTable('performance_reviews')) {
            $reviews = PerformanceReview::query()
                ->with('period')
                ->where('employee_nik', $employee->nik)
                ->whereIn('status', ['submitted', 'approved', 'completed', 'final'])
                ->orderByDesc('updated_at')
                ->get();

            $reviewsCount = $reviews->count();
            $scored = $reviews->filter(fn (PerformanceReview $review) => $review->total_score !== null);
            if ($scored->isNotEmpty()) {
                $averageKpiScore = round((float) $scored->avg('total_score'), 2);
            }

            foreach ($reviews as $review) {
                $periodName = $review->period?->name ?? 'Periode Evaluasi';
                $scoreText = $review->total_score !== null ? number_format((float) $review->total_score, 2) : '-';

                $events->push([
                    'id' => 'review-'.$review->id,
                    'type' => 'performance',
                    'date' => ($review->period?->end_date ?? $review->updated_at ?? $review->created_at)?->toDateString() ?? $today->toDateString(),
                    'title' => "Evaluasi Kinerja · {$periodName}",
                    'subtitle' => trim(implode(' · ', array_filter([
                        $review->jabatan_snapshot ?: $employee->jabatan,
                        "Skor KPI: {$scoreText}",
                    ]))),
                    'description' => $review->notes ?: "Penilaian kinerja periode {$periodName} telah selesai dengan skor {$scoreText}.",
                    'badge' => 'KPI '.$scoreText,
                    'color' => 'warning',
                ]);
            }
        }

        $sortedTimeline = $events
            ->sortByDesc('date')
            ->values();

        return response()->json([
            'employee' => [
                'nik' => $employee->nik,
                'name' => $employee->nama_karyawan,
                'position' => $employee->jabatan ?: $employee->posisi,
                'position_level' => $employee->posisi_title ?: $employee->posisi_level,
                'department' => $employee->departement ?: $employee->divisi,
                'unit' => $employee->unit,
                'business_unit' => $employee->bisnis_unit,
                'status' => $employee->status_karyawan ?: 'Aktif',
                'join_date' => $employee->join_date?->toDateString(),
            ],
            'summary' => [
                'tenure_label' => $this->formatTenure($employee->join_date, $today),
                'tenure_days' => $employee->join_date ? max(0, (int) $employee->join_date->diffInDays($today)) : 0,
                'contracts_count' => $contractsCount,
                'mutations_count' => $mutationsCount,
                'reviews_count' => $reviewsCount,
                'average_kpi_score' => $averageKpiScore,
            ],
            'timeline' => $sortedTimeline,
        ]);
    }

    private function formatTenure(?Carbon $joinDate, Carbon $today): string
    {
        if (! $joinDate || $joinDate->greaterThan($today)) {
            return '-';
        }

        $diff = $joinDate->diff($today);
        $parts = [];

        if ($diff->y > 0) {
            $parts[] = "{$diff->y} tahun";
        }
        if ($diff->m > 0) {
            $parts[] = "{$diff->m} bulan";
        }
        if ($parts === []) {
            $parts[] = max(1, $diff->d).' hari';
        }

        return implode(' ', $parts);
    }

    private function employeeFor(User $user): Karyawan
    {
        $employee = Karyawan::query()->where('nik', $user->username)->first();
        abort_unless($employee !== null, 404, 'Data karyawan tidak ditemukan.');

        return $employee;
    }
}
