<?php

namespace App\Services;

use App\Models\EmployeeCsatIndicator;
use App\Models\EmployeeCsatResponse;
use App\Models\Karyawan;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class EmployeeCsatReportService
{
    /**
     * @param  array<string, mixed>  $filters
     * @param  array<int, string>|null  $allowedNiks
     */
    public function summary(array $filters, ?array $allowedNiks = null): array
    {
        [$start, $end] = $this->resolveDateRange($filters);

        $department = trim((string) ($filters['department'] ?? 'all'));
        $employeeNik = trim((string) ($filters['employee_nik'] ?? 'all'));

        $baseQuery = $this->baseQuery($start, $end, $department, $employeeNik, $allowedNiks);
        $allResponses = (clone $baseQuery)
            ->with('employee')
            ->orderBy('submitted_at')
            ->get();

        $counted = $allResponses->where('is_counted', true)->values();
        $kpi = $this->computeKpi($allResponses, $counted);

        $indicatorsMaster = EmployeeCsatIndicator::query()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->keyBy('code');

        $employeeRows = $allResponses
            ->groupBy('employee_nik')
            ->map(function (Collection $group, string $nik): array {
                $emp = $group->first()?->employee;
                $validGroup = $group->where('is_counted', true)->values();
                $metrics = $this->computeScoreMetrics($validGroup);

                return [
                    'nik' => $nik,
                    'nama_karyawan' => $emp?->nama_karyawan ?? $nik,
                    'jabatan' => $emp?->jabatan ?? $emp?->posisi_title ?? '-',
                    'departement' => $emp?->departement ?: ($emp?->divisi ?: 'Tanpa Departemen'),
                    'divisi' => $emp?->divisi ?? '-',
                    'unit' => $emp?->unit ?? '-',
                    'counted_responses' => $validGroup->count(),
                    'excluded_responses' => $group->count() - $validGroup->count(),
                    'total_responses' => $group->count(),
                    'csat_pct' => $metrics['csat_pct'],
                    'csat_avg' => $metrics['csat_avg'],
                    'nps_score' => $metrics['nps_score'],
                    'promoters' => $metrics['promoters'],
                    'passives' => $metrics['passives'],
                    'detractors' => $metrics['detractors'],
                    'open_cases' => $validGroup->where('follow_up_status', 'open')->count(),
                ];
            })
            ->sortByDesc(fn (array $row) => [$row['counted_responses'] > 0 ? 1 : 0, $row['csat_avg'], $row['nps_score'], $row['counted_responses']])
            ->values();

        $departmentRows = $allResponses
            ->groupBy(function (EmployeeCsatResponse $r): string {
                $emp = $r->employee;

                return $emp?->departement ?: ($emp?->divisi ?: 'Tanpa Departemen');
            })
            ->map(function (Collection $group, string $deptName): array {
                $validGroup = $group->where('is_counted', true)->values();
                $metrics = $this->computeScoreMetrics($validGroup);

                return [
                    'department' => $deptName,
                    'counted_responses' => $validGroup->count(),
                    'excluded_responses' => $group->count() - $validGroup->count(),
                    'csat_pct' => $metrics['csat_pct'],
                    'csat_avg' => $metrics['csat_avg'],
                    'nps_score' => $metrics['nps_score'],
                ];
            })
            ->sortByDesc('counted_responses')
            ->values();

        $indicatorStats = $this->computeIndicatorStats($counted, $indicatorsMaster);

        $trend = $allResponses
            ->groupBy(fn (EmployeeCsatResponse $r) => $r->attendance_date->toDateString())
            ->sortKeys()
            ->map(function (Collection $group, string $period): array {
                $validGroup = $group->where('is_counted', true)->values();
                $metrics = $this->computeScoreMetrics($validGroup);

                return [
                    'period' => $period,
                    'responses' => $validGroup->count(),
                    'excluded' => $group->count() - $validGroup->count(),
                    'csat_pct' => $metrics['csat_pct'],
                    'nps_score' => $metrics['nps_score'],
                ];
            })
            ->values();

        $activeEmployees = Karyawan::query()
            ->when($allowedNiks !== null, fn ($q) => $q->whereIn('nik', $allowedNiks))
            ->where(function ($q): void {
                $q->whereNull('status_karyawan')
                    ->orWhereRaw("UPPER(TRIM(status_karyawan)) NOT IN ('RESIGN', 'NONAKTIF', 'NON-AKTIF')");
            })
            ->orderBy('nama_karyawan')
            ->get(['nik', 'nama_karyawan', 'jabatan', 'posisi_title', 'departement', 'divisi']);

        $availableDepartments = $activeEmployees
            ->map(fn (Karyawan $k) => trim((string) ($k->departement ?: $k->divisi)))
            ->filter()
            ->unique()
            ->sort()
            ->values();

        $availableEmployees = $activeEmployees
            ->map(fn (Karyawan $k) => [
                'nik' => $k->nik,
                'nama_karyawan' => $k->nama_karyawan,
                'jabatan' => $k->jabatan ?: ($k->posisi_title ?: '-'),
                'departement' => $k->departement ?: ($k->divisi ?: '-'),
            ])
            ->values();

        return [
            'period' => [
                'start_date' => $start->toDateString(),
                'end_date' => $end->toDateString(),
            ],
            'kpi' => $kpi,
            'employees' => $employeeRows,
            'departments' => $departmentRows,
            'indicators' => $indicatorStats,
            'trend' => $trend,
            'filter_options' => [
                'departments' => $availableDepartments,
                'employees' => $availableEmployees,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  array<int, string>|null  $allowedNiks
     */
    public function responses(array $filters, ?array $allowedNiks = null): array
    {
        [$start, $end] = $this->resolveDateRange($filters);

        $department = trim((string) ($filters['department'] ?? 'all'));
        $employeeNik = trim((string) ($filters['employee_nik'] ?? 'all'));
        $validity = trim((string) ($filters['validity_status'] ?? 'all'));
        $npsCategory = trim((string) ($filters['nps_category'] ?? 'all'));
        $followUpStatus = trim((string) ($filters['follow_up_status'] ?? 'all'));
        $criticalOnly = filter_var($filters['critical_only'] ?? false, FILTER_VALIDATE_BOOL);
        $search = trim((string) ($filters['search'] ?? ''));
        $perPage = max(5, min(200, (int) ($filters['per_page'] ?? 50)));
        $page = max(1, (int) ($filters['page'] ?? 1));

        $query = $this->baseQuery($start, $end, $department, $employeeNik, $allowedNiks)
            ->with(['employee', 'auditor', 'follower']);

        if ($validity === 'counted') {
            $query->where('is_counted', true);
        } elseif ($validity === 'excluded_all') {
            $query->where('is_counted', false);
        } elseif ($validity !== '' && $validity !== 'all') {
            $query->where('validity_status', $validity);
        }

        if (in_array($npsCategory, ['promoter', 'passive', 'detractor'], true)) {
            $query->where('nps_category', $npsCategory);
        }

        if (in_array($followUpStatus, ['none', 'open', 'contacted', 'resolved'], true)) {
            $query->where('follow_up_status', $followUpStatus);
        }

        if ($criticalOnly) {
            $query->where(function (Builder $q): void {
                $q->where('csat_score', '<=', 2)
                    ->orWhere('nps_score', '<=', 6);
            });
        }

        if ($search !== '') {
            $like = '%'.$search.'%';
            $query->where(function (Builder $q) use ($like): void {
                $q->where('employee_nik', 'like', $like)
                    ->orWhere('customer_name', 'like', $like)
                    ->orWhere('customer_phone', 'like', $like)
                    ->orWhere('comment', 'like', $like)
                    ->orWhereHas('employee', function (Builder $emp) use ($like): void {
                        $emp->where('nama_karyawan', 'like', $like)
                            ->orWhere('jabatan', 'like', $like);
                    });
            });
        }

        $total = (clone $query)->count();
        $items = $query
            ->orderByDesc('submitted_at')
            ->orderByDesc('id')
            ->forPage($page, $perPage)
            ->get();

        $indicatorLabels = EmployeeCsatIndicator::query()
            ->pluck('label', 'code')
            ->all();

        return [
            'items' => $items->map(fn (EmployeeCsatResponse $r) => $this->serializeResponse($r, $indicatorLabels))->values(),
            'meta' => [
                'total' => $total,
                'page' => $page,
                'per_page' => $perPage,
                'total_pages' => max(1, (int) ceil($total / $perPage)),
            ],
        ];
    }

    public function employeeReference(string $employeeNik, ?Carbon $startDate = null, ?Carbon $endDate = null): array
    {
        $end = ($endDate ?? now())->copy()->endOfDay();
        $start = ($startDate ?? now()->subDays(89))->copy()->startOfDay();

        $all = EmployeeCsatResponse::query()
            ->where('employee_nik', $employeeNik)
            ->whereBetween('submitted_at', [$start, $end])
            ->orderByDesc('submitted_at')
            ->get();

        $counted = $all->where('is_counted', true)->values();
        $metrics = $this->computeScoreMetrics($counted);

        $indicatorsMaster = EmployeeCsatIndicator::query()
            ->orderBy('sort_order')
            ->get()
            ->keyBy('code');

        $indicatorStats = $this->computeIndicatorStats($counted, $indicatorsMaster);

        $topStrengths = collect($indicatorStats)
            ->filter(fn (array $row) => $row['positive'] > 0)
            ->sortByDesc('positive')
            ->take(3)
            ->values();

        $topImprovements = collect($indicatorStats)
            ->filter(fn (array $row) => $row['negative'] > 0)
            ->sortByDesc('negative')
            ->take(3)
            ->values();

        $recentComments = $counted
            ->filter(fn (EmployeeCsatResponse $r) => filled($r->comment))
            ->take(5)
            ->map(fn (EmployeeCsatResponse $r) => [
                'id' => $r->id,
                'submitted_at' => $r->submitted_at?->format('d M Y H:i'),
                'csat_score' => $r->csat_score,
                'nps_score' => $r->nps_score,
                'nps_category' => $r->nps_category,
                'customer_name' => $r->customer_name ?: 'Pengunjung',
                'comment' => $r->comment,
            ])
            ->values();

        return [
            'employee_nik' => $employeeNik,
            'period' => [
                'start_date' => $start->toDateString(),
                'end_date' => $end->toDateString(),
            ],
            'kpi' => [
                'counted_responses' => $counted->count(),
                'excluded_responses' => $all->count() - $counted->count(),
                'total_responses' => $all->count(),
                'csat_pct' => $metrics['csat_pct'],
                'csat_avg' => $metrics['csat_avg'],
                'nps_score' => $metrics['nps_score'],
                'promoters' => $metrics['promoters'],
                'passives' => $metrics['passives'],
                'detractors' => $metrics['detractors'],
                'open_cases' => $counted->where('follow_up_status', 'open')->count(),
            ],
            'top_strengths' => $topStrengths,
            'top_improvements' => $topImprovements,
            'recent_comments' => $recentComments,
        ];
    }

    /**
     * @param  array<string, string>  $indicatorLabels
     */
    public function serializeResponse(EmployeeCsatResponse $response, array $indicatorLabels): array
    {
        $codes = is_array($response->indicator_codes) ? $response->indicator_codes : [];
        $flags = is_array($response->audit_flags) ? $response->audit_flags : [];

        return [
            'id' => $response->id,
            'employee_nik' => $response->employee_nik,
            'employee_name' => $response->employee?->nama_karyawan ?? $response->employee_nik,
            'employee_jabatan' => $response->employee?->jabatan ?? $response->employee?->posisi_title ?? '-',
            'employee_department' => $response->employee?->departement ?: ($response->employee?->divisi ?: '-'),
            'csat_score' => $response->csat_score,
            'nps_score' => $response->nps_score,
            'nps_category' => $response->nps_category,
            'indicator_codes' => $codes,
            'indicators' => collect($codes)->map(fn (string $code) => [
                'code' => $code,
                'label' => $indicatorLabels[$code] ?? $code,
            ])->values(),
            'comment' => $response->comment,
            'customer_name' => $response->customer_name ?: 'Pengunjung Anonim',
            'customer_phone' => $response->customer_phone,
            'can_contact_wa' => filled($response->customer_phone),
            'submitted_at' => $response->submitted_at?->toIso8601String(),
            'submitted_at_formatted' => $response->submitted_at?->format('d M Y H:i'),
            'attendance_date' => $response->attendance_date?->toDateString(),
            'attendance_scan_in' => $response->attendance_scan_in,
            'attendance_scan_out' => $response->attendance_scan_out,
            'attendance_status' => $response->attendance_status,
            'validity_status' => $response->validity_status,
            'is_counted' => (bool) $response->is_counted,
            'audit_flags' => collect($flags)->map(fn (string $flag) => [
                'code' => $flag,
                'label' => EmployeeCsatValidationService::flagLabel($flag),
            ])->values(),
            'audit_note' => $response->audit_note,
            'audited_by' => $response->auditor?->name,
            'audited_at' => $response->audited_at?->format('d M Y H:i'),
            'submit_duration_ms' => $response->submit_duration_ms,
            'follow_up_status' => $response->follow_up_status,
            'follow_up_notes' => $response->follow_up_notes,
            'followed_up_by' => $response->follower?->name,
            'followed_up_at' => $response->followed_up_at?->format('d M Y H:i'),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{0: Carbon, 1: Carbon}
     */
    private function resolveDateRange(array $filters): array
    {
        $end = filled($filters['end_date'] ?? null)
            ? Carbon::parse((string) $filters['end_date'])->endOfDay()
            : now()->endOfDay();

        $start = filled($filters['start_date'] ?? null)
            ? Carbon::parse((string) $filters['start_date'])->startOfDay()
            : $end->copy()->subDays(29)->startOfDay();

        if ($start->gt($end)) {
            [$start, $end] = [$end->copy()->startOfDay(), $start->copy()->endOfDay()];
        }

        return [$start, $end];
    }

    /**
     * @param  array<int, string>|null  $allowedNiks
     */
    private function baseQuery(
        Carbon $start,
        Carbon $end,
        string $department,
        string $employeeNik,
        ?array $allowedNiks
    ): Builder {
        return EmployeeCsatResponse::query()
            ->whereBetween('submitted_at', [$start, $end])
            ->when($allowedNiks !== null, fn (Builder $q) => $q->whereIn('employee_nik', $allowedNiks))
            ->when($employeeNik !== '' && $employeeNik !== 'all', fn (Builder $q) => $q->where('employee_nik', $employeeNik))
            ->when($department !== '' && $department !== 'all', function (Builder $q) use ($department): void {
                $q->whereHas('employee', function (Builder $emp) use ($department): void {
                    $emp->where('departement', $department)
                        ->orWhere(function (Builder $fallback) use ($department): void {
                            $fallback->where(fn (Builder $e) => $e->whereNull('departement')->orWhere('departement', ''))
                                ->where('divisi', $department);
                        });
                });
            });
    }

    private function computeKpi(Collection $allResponses, Collection $counted): array
    {
        $metrics = $this->computeScoreMetrics($counted);

        return [
            ...$metrics,
            'total_counted' => $counted->count(),
            'total_submitted' => $allResponses->count(),
            'excluded_total' => $allResponses->count() - $counted->count(),
            'excluded_attendance_count' => $allResponses->where('validity_status', EmployeeCsatResponse::VALIDITY_EXCLUDED_ATTENDANCE)->count(),
            'excluded_suspect_count' => $allResponses->where('validity_status', EmployeeCsatResponse::VALIDITY_EXCLUDED_SUSPECT)->count(),
            'excluded_manual_count' => $allResponses->where('validity_status', EmployeeCsatResponse::VALIDITY_EXCLUDED_MANUAL)->count(),
            'approved_manual_count' => $allResponses->where('validity_status', EmployeeCsatResponse::VALIDITY_APPROVED_MANUAL)->count(),
            'open_cases' => $counted->where('follow_up_status', 'open')->count(),
            'contacted_cases' => $counted->where('follow_up_status', 'contacted')->count(),
            'resolved_cases' => $counted->where('follow_up_status', 'resolved')->count(),
        ];
    }

    private function computeScoreMetrics(Collection $counted): array
    {
        $csatCount = $counted->count();
        $csatSatisfied = $counted->filter(fn (EmployeeCsatResponse $r) => $r->csat_score >= 4)->count();
        $csatPct = $csatCount > 0 ? round(($csatSatisfied / $csatCount) * 100, 1) : 0.0;
        $csatAvg = $csatCount > 0 ? round((float) $counted->avg('csat_score'), 2) : 0.0;

        $npsResponses = $counted->filter(fn (EmployeeCsatResponse $r) => $r->nps_score !== null);
        $npsCount = $npsResponses->count();
        $promoters = $npsResponses->where('nps_category', 'promoter')->count();
        $passives = $npsResponses->where('nps_category', 'passive')->count();
        $detractors = $npsResponses->where('nps_category', 'detractor')->count();

        $promoterPct = $npsCount > 0 ? round(($promoters / $npsCount) * 100, 1) : 0.0;
        $passivePct = $npsCount > 0 ? round(($passives / $npsCount) * 100, 1) : 0.0;
        $detractorPct = $npsCount > 0 ? round(($detractors / $npsCount) * 100, 1) : 0.0;
        $npsScore = $npsCount > 0 ? (int) round((($promoters - $detractors) / $npsCount) * 100) : 0;

        return [
            'csat_count' => $csatCount,
            'csat_pct' => $csatPct,
            'csat_avg' => $csatAvg,
            'nps_count' => $npsCount,
            'nps_score' => $npsScore,
            'promoters' => $promoters,
            'passives' => $passives,
            'detractors' => $detractors,
            'promoter_pct' => $promoterPct,
            'passive_pct' => $passivePct,
            'detractor_pct' => $detractorPct,
        ];
    }

    private function computeIndicatorStats(Collection $counted, Collection $indicatorsMaster): array
    {
        $buckets = [];

        foreach ($counted as $response) {
            $codes = is_array($response->indicator_codes) ? $response->indicator_codes : [];
            $isPositive = $response->csat_score >= 4;

            foreach ($codes as $code) {
                if (! isset($buckets[$code])) {
                    $master = $indicatorsMaster->get($code);
                    $buckets[$code] = [
                        'code' => $code,
                        'label' => $master?->label ?? $code,
                        'positive' => 0,
                        'negative' => 0,
                        'total' => 0,
                    ];
                }

                if ($isPositive) {
                    $buckets[$code]['positive']++;
                } else {
                    $buckets[$code]['negative']++;
                }
                $buckets[$code]['total']++;
            }
        }

        return collect($buckets)
            ->sortByDesc('total')
            ->values()
            ->all();
    }
}
