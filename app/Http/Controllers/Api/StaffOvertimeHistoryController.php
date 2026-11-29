<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Karyawan;
use App\Models\OvertimeRequest;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

class StaffOvertimeHistoryController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $employee = $this->employeeFor($user);
        $today = now()->startOfDay();

        $all = OvertimeRequest::query()
            ->with('requestedBy:id,name,username')
            ->where('user_id', $user->id)
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->get();

        $availablePeriods = $this->buildAvailablePeriods($all, $today);

        $periodStart = $request->filled('period_start')
            ? Carbon::parse((string) $request->query('period_start'))->startOfDay()
            : null;
        $periodEnd = $request->filled('period_end')
            ? Carbon::parse((string) $request->query('period_end'))->endOfDay()
            : null;
        $statusFilter = strtolower(trim((string) $request->query('status', '')));
        $search = strtolower(trim((string) $request->query('search', '')));

        $periodFiltered = $all->filter(function (OvertimeRequest $item) use ($periodStart, $periodEnd): bool {
            if (! $item->date) {
                return ! $periodStart && ! $periodEnd;
            }
            if ($periodStart && $item->date->lt($periodStart->copy()->startOfDay())) {
                return false;
            }
            if ($periodEnd && $item->date->gt($periodEnd->copy()->endOfDay())) {
                return false;
            }

            return true;
        })->values();

        $approvedMinutes = 0;
        $approvedCount = 0;
        $pendingCount = 0;
        $rejectedCount = 0;

        foreach ($periodFiltered as $item) {
            $group = $this->statusGroup((string) $item->status);
            if ($group === 'approved') {
                $approvedCount++;
                $approvedMinutes += $this->durationMinutes($item);
            } elseif ($group === 'pending') {
                $pendingCount++;
            } elseif ($group === 'rejected') {
                $rejectedCount++;
            }
        }

        $items = $periodFiltered
            ->filter(function (OvertimeRequest $item) use ($statusFilter, $search): bool {
                if ($statusFilter !== '' && $this->statusGroup((string) $item->status) !== $statusFilter) {
                    return false;
                }

                if ($search !== '') {
                    $haystack = strtolower(trim(implode(' ', [
                        (string) ($item->reason ?? ''),
                        (string) ($item->reject_reason ?? ''),
                        (string) ($item->requestedBy?->name ?? ''),
                    ])));

                    if (! str_contains($haystack, $search)) {
                        return false;
                    }
                }

                return true;
            })
            ->map(function (OvertimeRequest $item): array {
                $minutes = $this->durationMinutes($item);
                [$pStart, $pEnd] = $item->date ? $this->cutoffPeriodFor($item->date) : [null, null];

                return [
                    'id' => $item->id,
                    'date' => $item->date?->toDateString(),
                    'period_label' => $pStart && $pEnd
                        ? $pStart->format('d/m/Y').' – '.$pEnd->format('d/m/Y')
                        : '-',
                    'start_time' => $this->formatClock($item->start_time),
                    'end_time' => $this->formatClock($item->end_time),
                    'duration_minutes' => $minutes,
                    'duration_label' => $this->formatDuration($minutes),
                    'reason' => $item->reason ?: '-',
                    'status' => $item->status,
                    'status_group' => $this->statusGroup((string) $item->status),
                    'reject_reason' => $item->reject_reason,
                    'requested_by' => $item->requestedBy?->name ?: '-',
                    'manager_approved_at' => $item->manager_approved_at?->toIso8601String(),
                    'hr_approved_at' => $item->hr_approved_at?->toIso8601String(),
                    'created_at' => $item->created_at?->toIso8601String(),
                ];
            })
            ->values();

        return response()->json([
            'employee' => [
                'nik' => $employee->nik,
                'name' => $employee->nama_karyawan,
                'position' => $employee->jabatan ?: $employee->posisi,
                'department' => $employee->departement ?: $employee->divisi,
            ],
            'available_periods' => $availablePeriods,
            'summary' => [
                'total_requests' => $periodFiltered->count(),
                'approved_count' => $approvedCount,
                'approved_hours' => round($approvedMinutes / 60, 1),
                'approved_duration_label' => $this->formatDuration($approvedMinutes),
                'pending_count' => $pendingCount,
                'rejected_count' => $rejectedCount,
            ],
            'items' => $items,
        ]);
    }

    private function cutoffPeriodFor(Carbon $date): array
    {
        $start = $date->day >= 25
            ? $date->copy()->day(25)
            : $date->copy()->subMonthNoOverflow()->day(25);

        $end = $start->copy()->addMonthNoOverflow()->day(24);

        return [$start->startOfDay(), $end->endOfDay()];
    }

    private function buildAvailablePeriods($records, Carbon $today): array
    {
        $periodsByKey = [];

        // Always include the current cutoff period + 11 previous periods
        [$currentStart] = $this->cutoffPeriodFor($today);
        for ($i = 0; $i < 12; $i++) {
            $start = $currentStart->copy()->subMonthsNoOverflow($i)->day(25)->startOfDay();
            $end = $start->copy()->addMonthNoOverflow()->day(24)->endOfDay();
            $key = $start->toDateString().'|'.$end->toDateString();
            $periodsByKey[$key] = [
                'key' => $key,
                'start_date' => $start->toDateString(),
                'end_date' => $end->toDateString(),
                'label' => $start->format('d-m-Y').' s/d '.$end->format('d-m-Y').($i === 0 ? ' (Periode Berjalan)' : ''),
            ];
        }

        // Also include any older periods present in employee's overtime history
        foreach ($records as $record) {
            if (! $record->date) {
                continue;
            }
            [$start, $end] = $this->cutoffPeriodFor($record->date);
            $key = $start->toDateString().'|'.$end->toDateString();
            if (! isset($periodsByKey[$key])) {
                $periodsByKey[$key] = [
                    'key' => $key,
                    'start_date' => $start->toDateString(),
                    'end_date' => $end->toDateString(),
                    'label' => $start->format('d-m-Y').' s/d '.$end->format('d-m-Y'),
                ];
            }
        }

        krsort($periodsByKey);

        return array_values($periodsByKey);
    }

    private function statusGroup(string $status): string
    {
        $normalized = strtolower(trim($status));

        if (in_array($normalized, ['approved', 'approved_hr'], true)) {
            return 'approved';
        }

        if (str_contains($normalized, 'reject') || str_contains($normalized, 'cancel')) {
            return 'rejected';
        }

        return 'pending';
    }

    private function durationMinutes(OvertimeRequest $item): int
    {
        if (! $item->start_time || ! $item->end_time) {
            return 0;
        }

        try {
            $start = Carbon::parse($item->start_time);
            $end = Carbon::parse($item->end_time);
            if ($end->lessThan($start)) {
                $end->addDay();
            }

            return max(0, (int) $start->diffInMinutes($end));
        } catch (Throwable) {
            return 0;
        }
    }

    private function formatDuration(int $minutes): string
    {
        if ($minutes <= 0) {
            return '0 jam';
        }

        $hours = intdiv($minutes, 60);
        $rem = $minutes % 60;

        if ($hours > 0 && $rem > 0) {
            return "{$hours} jam {$rem} menit";
        }

        return $hours > 0 ? "{$hours} jam" : "{$rem} menit";
    }

    private function formatClock(?string $time): string
    {
        if (! $time) {
            return '-';
        }

        return substr(trim($time), 0, 5);
    }

    private function employeeFor(User $user): Karyawan
    {
        $employee = Karyawan::query()->where('nik', $user->username)->first();
        abort_unless($employee !== null, 404, 'Data karyawan tidak ditemukan.');

        return $employee;
    }
}
