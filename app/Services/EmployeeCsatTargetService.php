<?php

namespace App\Services;

use App\Models\EmployeeCsatProfile;
use App\Models\EmployeeCsatResponse;
use App\Models\EmployeeCsatTarget;
use App\Models\Karyawan;
use App\Models\User;
use App\Notifications\EmployeeCsatTargetNotification;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Throwable;

class EmployeeCsatTargetService
{
    public function normalizePeriodMonth(?string $periodMonth = null): string
    {
        if (filled($periodMonth) && preg_match('/^\d{4}-\d{2}$/', trim((string) $periodMonth))) {
            return trim((string) $periodMonth);
        }

        return now()->format('Y-m');
    }

    public function periodLabel(string $periodMonth): string
    {
        $months = [
            1 => 'Januari',
            2 => 'Februari',
            3 => 'Maret',
            4 => 'April',
            5 => 'Mei',
            6 => 'Juni',
            7 => 'Juli',
            8 => 'Agustus',
            9 => 'September',
            10 => 'Oktober',
            11 => 'November',
            12 => 'Desember',
        ];

        try {
            $date = Carbon::createFromFormat('Y-m-d', $periodMonth.'-01');

            return ($months[(int) $date->month] ?? $date->format('F')).' '.$date->year;
        } catch (Throwable) {
            return $periodMonth;
        }
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    public function periodBounds(string $periodMonth): array
    {
        $start = Carbon::createFromFormat('Y-m-d', $periodMonth.'-01')->startOfDay();
        $end = $start->copy()->endOfMonth()->endOfDay();

        return [$start, $end];
    }

    public function effectiveTarget(string $nik, string $periodMonth): int
    {
        $profile = EmployeeCsatProfile::query()
            ->where('employee_nik', $nik)
            ->where('is_active', true)
            ->first();

        if (! $profile) {
            return 0;
        }

        $monthlyRow = EmployeeCsatTarget::query()
            ->where('employee_nik', $nik)
            ->where('period_month', $periodMonth)
            ->first();

        if ($monthlyRow && $monthlyRow->target_count !== null) {
            return (int) $monthlyRow->target_count;
        }

        return (int) ($profile->monthly_target ?? 0);
    }

    public function monthlyProgressForEmployee(string $nik, ?string $periodMonth = null): ?array
    {
        if (
            ! Schema::hasTable('employee_csat_profiles')
            || ! Schema::hasTable('employee_csat_targets')
            || ! Schema::hasTable('employee_csat_responses')
        ) {
            return null;
        }

        $profile = EmployeeCsatProfile::query()
            ->where('employee_nik', $nik)
            ->where('is_active', true)
            ->first();

        // Card hanya muncul jika HRD sudah men-generate QR (dan status QR aktif)
        if (! $profile) {
            return null;
        }

        $month = $this->normalizePeriodMonth($periodMonth);
        $target = $this->effectiveTarget($nik, $month);
        $hasTarget = $target > 0;

        [$start, $end] = $this->periodBounds($month);

        $counted = EmployeeCsatResponse::query()
            ->where('employee_nik', $nik)
            ->where('is_counted', true)
            ->whereBetween('submitted_at', [$start, $end])
            ->get(['csat_score', 'nps_score', 'nps_category']);

        $achieved = $counted->count();
        $balance = $hasTarget ? ($achieved - $target) : 0;
        $remaining = $hasTarget ? max(0, $target - $achieved) : 0;
        $surplus = $hasTarget ? max(0, $achieved - $target) : 0;
        $progressPct = $hasTarget ? round(min(100, ($achieved / $target) * 100), 1) : 0.0;

        $csatSatisfied = $counted->filter(fn ($r) => (int) $r->csat_score >= 4)->count();
        $csatPct = $achieved > 0 ? round(($csatSatisfied / $achieved) * 100, 1) : 0.0;
        $csatAvg = $achieved > 0 ? round((float) $counted->avg('csat_score'), 2) : 0.0;

        $monthlyRow = EmployeeCsatTarget::query()
            ->where('employee_nik', $nik)
            ->where('period_month', $month)
            ->first();

        $status = ! $hasTarget
            ? 'no_target'
            : ($achieved >= $target ? 'achieved' : 'under');

        return [
            'has_qr' => true,
            'has_target' => $hasTarget,
            'period_month' => $month,
            'period_label' => $this->periodLabel($month),
            'target' => $target,
            'achieved' => $achieved,
            'remaining' => $remaining,
            'surplus' => $surplus,
            'balance' => $balance,
            'progress_pct' => $progressPct,
            'status' => $status,
            'csat_pct' => $csatPct,
            'csat_avg' => $csatAvg,
            'achieved_notified_at' => $monthlyRow?->achieved_notified_at?->format('d M Y H:i'),
            'last_reminded_at' => $monthlyRow?->last_reminded_at?->format('d M Y H:i'),
            'reminder_count' => (int) ($monthlyRow?->reminder_count ?? 0),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  array<int, string>|null  $allowedNiks
     */
    public function listTargets(array $filters, ?array $allowedNiks = null): array
    {
        $month = $this->normalizePeriodMonth($filters['period_month'] ?? null);
        [$start, $end] = $this->periodBounds($month);

        $department = trim((string) ($filters['department'] ?? 'all'));
        $statusFilter = trim((string) ($filters['status'] ?? 'all'));
        $search = trim((string) ($filters['search'] ?? ''));

        $employees = Karyawan::query()
            ->where(function ($q): void {
                $q->whereNull('status_karyawan')
                    ->orWhereRaw("UPPER(TRIM(status_karyawan)) NOT IN ('RESIGN', 'NONAKTIF', 'NON-AKTIF')");
            })
            ->when($allowedNiks !== null, fn ($q) => $q->whereIn('nik', $allowedNiks))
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
            ->get(['nik', 'nama_karyawan', 'jabatan', 'posisi_title', 'departement', 'divisi', 'unit']);

        $niks = $employees->pluck('nik');

        $profiles = EmployeeCsatProfile::query()
            ->whereIn('employee_nik', $niks)
            ->get()
            ->keyBy('employee_nik');

        $monthlyRows = EmployeeCsatTarget::query()
            ->whereIn('employee_nik', $niks)
            ->where('period_month', $month)
            ->get()
            ->keyBy('employee_nik');

        $countedByNik = EmployeeCsatResponse::query()
            ->selectRaw('employee_nik, COUNT(*) as total')
            ->whereIn('employee_nik', $niks)
            ->where('is_counted', true)
            ->whereBetween('submitted_at', [$start, $end])
            ->groupBy('employee_nik')
            ->pluck('total', 'employee_nik');

        $allItems = $employees->map(function (Karyawan $emp) use ($profiles, $monthlyRows, $countedByNik): array {
            $profile = $profiles->get($emp->nik);
            $monthly = $monthlyRows->get($emp->nik);
            $hasActiveQr = $profile !== null && (bool) $profile->is_active;

            $defaultTarget = $hasActiveQr ? (int) ($profile?->monthly_target ?? 0) : 0;
            $monthOverride = $hasActiveQr ? $monthly?->target_count : null;
            $effectiveTarget = $hasActiveQr
                ? ($monthOverride !== null ? (int) $monthOverride : $defaultTarget)
                : 0;
            $achieved = (int) ($countedByNik->get($emp->nik, 0));

            $remaining = $effectiveTarget > 0 ? max(0, $effectiveTarget - $achieved) : 0;
            $surplus = $effectiveTarget > 0 ? max(0, $achieved - $effectiveTarget) : 0;
            $balance = $effectiveTarget > 0 ? ($achieved - $effectiveTarget) : 0;
            $progressPct = $effectiveTarget > 0
                ? round(min(100, ($achieved / $effectiveTarget) * 100), 1)
                : 0.0;

            $status = ! $hasActiveQr || $effectiveTarget <= 0
                ? 'unassigned'
                : ($achieved >= $effectiveTarget ? 'achieved' : 'under');

            return [
                'nik' => $emp->nik,
                'nama_karyawan' => $emp->nama_karyawan,
                'jabatan' => $emp->jabatan ?: ($emp->posisi_title ?: '-'),
                'departement' => $emp->departement ?: ($emp->divisi ?: '-'),
                'unit' => $emp->unit ?: '-',
                'has_active_qr' => $hasActiveQr,
                'default_target' => $defaultTarget,
                'month_override' => $monthOverride,
                'target' => $effectiveTarget,
                'achieved' => $achieved,
                'remaining' => $remaining,
                'surplus' => $surplus,
                'balance' => $balance,
                'progress_pct' => $progressPct,
                'status' => $status,
                'achieved_notified_at' => $monthly?->achieved_notified_at?->format('d M Y H:i'),
                'last_reminded_at' => $monthly?->last_reminded_at?->format('d M Y H:i'),
                'reminder_count' => (int) ($monthly?->reminder_count ?? 0),
            ];
        });

        $assignedOnly = $allItems->filter(fn (array $row) => $row['target'] > 0);
        $summary = [
            'assigned_employees' => $assignedOnly->count(),
            'achieved_count' => $assignedOnly->where('status', 'achieved')->count(),
            'under_count' => $assignedOnly->where('status', 'under')->count(),
            'total_target' => (int) $assignedOnly->sum('target'),
            'total_achieved' => (int) $assignedOnly->sum('achieved'),
        ];

        $filtered = $allItems->filter(function (array $row) use ($statusFilter): bool {
            return match ($statusFilter) {
                'assigned' => $row['target'] > 0,
                'achieved' => $row['status'] === 'achieved',
                'under' => $row['status'] === 'under',
                'unassigned' => $row['status'] === 'unassigned',
                default => true,
            };
        })->sortBy(function (array $row): array {
            $order = match ($row['status']) {
                'under' => 0,
                'achieved' => 1,
                default => 2,
            };

            return [$order, $row['progress_pct'], $row['nama_karyawan']];
        })->values();

        return [
            'period_month' => $month,
            'period_label' => $this->periodLabel($month),
            'summary' => $summary,
            'items' => $filtered,
        ];
    }

    /**
     * @param  array<int, string>  $niks
     * @return array{updated: int, skipped_no_qr: int, notified_achieved: int}
     */
    public function assignTargets(
        array $niks,
        int $targetCount,
        string $scope,
        string $periodMonth,
        ?int $actorId = null
    ): array {
        $month = $this->normalizePeriodMonth($periodMonth);
        $uniqueNiks = collect($niks)->map(fn ($n) => trim((string) $n))->filter()->unique()->values();
        $updated = 0;
        $skippedNoQr = 0;
        $notifiedAchieved = 0;

        foreach ($uniqueNiks as $nik) {
            if (! Karyawan::query()->where('nik', $nik)->exists()) {
                continue;
            }

            $profile = EmployeeCsatProfile::query()
                ->where('employee_nik', $nik)
                ->where('is_active', true)
                ->first();

            if (! $profile) {
                $skippedNoQr++;
                continue;
            }

            if ($scope === 'default') {
                $profile->update(['monthly_target' => max(0, $targetCount)]);

                $existingMonthly = EmployeeCsatTarget::query()
                    ->where('employee_nik', $nik)
                    ->where('period_month', $month)
                    ->first();

                if ($existingMonthly) {
                    $existingMonthly->update([
                        'target_count' => null,
                        'updated_by' => $actorId,
                    ]);
                }
            } else {
                EmployeeCsatTarget::query()->updateOrCreate(
                    ['employee_nik' => $nik, 'period_month' => $month],
                    [
                        'target_count' => max(0, $targetCount),
                        'updated_by' => $actorId,
                    ]
                );
            }

            $updated++;

            if ($targetCount > 0 && $this->checkAndNotifyAchieved($nik, Carbon::createFromFormat('Y-m-d', $month.'-01'))) {
                $notifiedAchieved++;
            }
        }

        return [
            'updated' => $updated,
            'skipped_no_qr' => $skippedNoQr,
            'notified_achieved' => $notifiedAchieved,
        ];
    }

    public function checkAndNotifyAchieved(string $nik, ?Carbon $date = null): bool
    {
        if (
            ! Schema::hasTable('employee_csat_profiles')
            || ! Schema::hasTable('employee_csat_targets')
        ) {
            return false;
        }

        $month = ($date ?? now())->format('Y-m');
        $target = $this->effectiveTarget($nik, $month);

        if ($target <= 0) {
            return false;
        }

        $row = EmployeeCsatTarget::query()->firstOrCreate(
            ['employee_nik' => $nik, 'period_month' => $month],
            ['target_count' => null, 'reminder_count' => 0]
        );

        if ($row->achieved_notified_at !== null) {
            return false;
        }

        [$start, $end] = $this->periodBounds($month);
        $achieved = EmployeeCsatResponse::query()
            ->where('employee_nik', $nik)
            ->where('is_counted', true)
            ->whereBetween('submitted_at', [$start, $end])
            ->count();

        if ($achieved < $target) {
            return false;
        }

        $user = User::query()
            ->where('username', $nik)
            ->where('is_active', true)
            ->first();

        if (! $user) {
            return false;
        }

        $user->notify(new EmployeeCsatTargetNotification(
            'achieved',
            $month,
            $this->periodLabel($month),
            $achieved,
            $target
        ));

        $row->update(['achieved_notified_at' => now()]);

        return true;
    }

    /**
     * @param  array<int, string>|null  $onlyNiks
     * @return array{period_month: string, checked: int, notified: int, skipped_no_user: int}
     */
    public function sendUnderTargetReminders(?string $periodMonth = null, ?array $onlyNiks = null): array
    {
        $month = $this->normalizePeriodMonth($periodMonth);
        $list = $this->listTargets([
            'period_month' => $month,
            'status' => 'under',
        ], $onlyNiks);

        /** @var Collection<int, array<string, mixed>> $underItems */
        $underItems = collect($list['items']);
        $periodLabel = $list['period_label'];

        $checked = $underItems->count();
        $notified = 0;
        $skippedNoUser = 0;

        foreach ($underItems as $item) {
            $nik = (string) $item['nik'];
            $user = User::query()
                ->where('username', $nik)
                ->where('is_active', true)
                ->first();

            if (! $user) {
                $skippedNoUser++;
                continue;
            }

            $user->notify(new EmployeeCsatTargetNotification(
                'under',
                $month,
                $periodLabel,
                (int) $item['achieved'],
                (int) $item['target']
            ));

            $row = EmployeeCsatTarget::query()->firstOrCreate(
                ['employee_nik' => $nik, 'period_month' => $month],
                ['target_count' => null, 'reminder_count' => 0]
            );
            $row->update([
                'last_reminded_at' => now(),
                'reminder_count' => (int) $row->reminder_count + 1,
            ]);

            $notified++;
        }

        return [
            'period_month' => $month,
            'checked' => $checked,
            'notified' => $notified,
            'skipped_no_user' => $skippedNoUser,
        ];
    }
}
