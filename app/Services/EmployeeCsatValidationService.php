<?php

namespace App\Services;

use App\Models\AttendanceCorrection;
use App\Models\EmployeeCsatResponse;
use App\Models\FingerspotAttendanceLog;
use App\Models\Karyawan;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class EmployeeCsatValidationService
{
    public const ATTENDANCE_FLAGS = [
        'ON_ABSENCE',
        'NO_CHECKIN',
        'BEFORE_CHECKIN',
        'AFTER_CHECKOUT',
    ];

    public const BLOCKING_SUSPECT_FLAGS = [
        'SELF_PHONE',
        'INTERNAL_PHONE',
        'DUPLICATE_DEVICE_SAME_DAY',
        'HRIS_SESSION_DETECTED',
    ];

    public const FLAG_LABELS = [
        'ON_ABSENCE' => 'Karyawan tercatat Cuti/Off/Izin hari ini',
        'NO_CHECKIN' => 'Belum ada scan masuk pada tanggal ini',
        'BEFORE_CHECKIN' => 'Dikirim sebelum jam scan masuk karyawan',
        'AFTER_CHECKOUT' => 'Dikirim setelah jam scan pulang karyawan',
        'SELF_PHONE' => 'No. HP pengisi cocok dengan No. HP karyawan sendiri',
        'INTERNAL_PHONE' => 'No. HP pengisi cocok dengan No. HP karyawan internal',
        'DUPLICATE_DEVICE_SAME_DAY' => 'Perangkat yang sama sudah menilai karyawan ini hari ini',
        'HRIS_SESSION_DETECTED' => 'Browser memiliki sesi login HRIS aktif',
        'TOO_FAST_SUBMIT' => 'Waktu pengisian sangat cepat (< 2,5 detik)',
        'BURST_SUBMISSION' => 'Lonjakan pengisian (≥ 5 respon dalam 10 menit)',
    ];

    /**
     * @return array{scan_in: ?string, scan_out: ?string, force_absence: bool}
     */
    public function resolveDailyAttendanceWindow(Karyawan $employee, Carbon $date): array
    {
        $dayStart = $date->copy()->startOfDay();
        $dayEnd = $date->copy()->endOfDay();

        $scanIn = null;
        $scanOut = null;
        $forceAbsence = false;

        if (filled($employee->pin)) {
            $logs = FingerspotAttendanceLog::query()
                ->where('pin', $employee->pin)
                ->whereBetween('scan_date', [$dayStart, $dayEnd])
                ->orderBy('scan_date')
                ->get();

            if ($logs->isNotEmpty()) {
                $summary = $this->summarizeLogs($logs);
                $scanIn = $summary['scan_in'];
                $scanOut = $summary['scan_out'];
            }
        }

        $correction = AttendanceCorrection::query()
            ->where('nik', $employee->nik)
            ->whereDate('attendance_date', $date->toDateString())
            ->first();

        if ($correction) {
            if (in_array($correction->correction_type, ['leave', 'public_holiday', 'extra_off', 'day_off'], true)) {
                $scanIn = null;
                $scanOut = null;
                $forceAbsence = true;
            } else {
                if (filled($correction->corrected_scan_in)) {
                    $scanIn = $this->normalizeTimeString((string) $correction->corrected_scan_in);
                }
                if (filled($correction->corrected_scan_out)) {
                    $scanOut = $this->normalizeTimeString((string) $correction->corrected_scan_out);
                }
            }
        }

        return [
            'scan_in' => $scanIn,
            'scan_out' => $scanOut,
            'force_absence' => $forceAbsence,
        ];
    }

    /**
     * @param  array{scan_in: ?string, scan_out: ?string, force_absence: bool}  $window
     * @return array{attendance_status: string, attendance_flag: ?string}
     */
    public function evaluateAttendanceWindow(array $window, Carbon $submittedAt): array
    {
        if ($window['force_absence']) {
            return [
                'attendance_status' => EmployeeCsatResponse::ATTENDANCE_ON_ABSENCE,
                'attendance_flag' => 'ON_ABSENCE',
            ];
        }

        $scanIn = $window['scan_in'];
        $scanOut = $window['scan_out'];

        if (! $scanIn) {
            return [
                'attendance_status' => EmployeeCsatResponse::ATTENDANCE_NO_CHECKIN,
                'attendance_flag' => 'NO_CHECKIN',
            ];
        }

        $submittedTime = $submittedAt->format('H:i:s');

        if ($submittedTime < $scanIn) {
            return [
                'attendance_status' => EmployeeCsatResponse::ATTENDANCE_BEFORE_CHECKIN,
                'attendance_flag' => 'BEFORE_CHECKIN',
            ];
        }

        if ($scanOut && $submittedTime > $scanOut) {
            return [
                'attendance_status' => EmployeeCsatResponse::ATTENDANCE_AFTER_CHECKOUT,
                'attendance_flag' => 'AFTER_CHECKOUT',
            ];
        }

        return [
            'attendance_status' => EmployeeCsatResponse::ATTENDANCE_WITHIN_SHIFT,
            'attendance_flag' => null,
        ];
    }

    /**
     * @return array{
     *   attendance_scan_in: ?string,
     *   attendance_scan_out: ?string,
     *   attendance_status: string,
     *   validity_status: string,
     *   is_counted: bool,
     *   audit_flags: array<int, string>
     * }
     */
    public function evaluateSubmission(
        Karyawan $employee,
        Carbon $submittedAt,
        ?string $customerPhone,
        ?string $deviceHash,
        ?int $submitDurationMs,
        bool $hasHrisSession = false,
        ?int $excludeResponseId = null
    ): array {
        $window = $this->resolveDailyAttendanceWindow($employee, $submittedAt);
        $attendanceEval = $this->evaluateAttendanceWindow($window, $submittedAt);

        $flags = [];
        if ($attendanceEval['attendance_flag']) {
            $flags[] = $attendanceEval['attendance_flag'];
        }

        $phoneFlag = $this->detectInternalPhoneFlag($employee, $customerPhone);
        if ($phoneFlag) {
            $flags[] = $phoneFlag;
        }

        if (filled($deviceHash)) {
            $duplicateExists = EmployeeCsatResponse::query()
                ->where('employee_nik', $employee->nik)
                ->whereDate('attendance_date', $submittedAt->toDateString())
                ->where('device_hash', $deviceHash)
                ->when($excludeResponseId, fn ($q, $id) => $q->where('id', '!=', $id))
                ->exists();

            if ($duplicateExists) {
                $flags[] = 'DUPLICATE_DEVICE_SAME_DAY';
            }
        }

        if ($hasHrisSession) {
            $flags[] = 'HRIS_SESSION_DETECTED';
        }

        if ($submitDurationMs !== null && $submitDurationMs > 0 && $submitDurationMs < 2500) {
            $flags[] = 'TOO_FAST_SUBMIT';
        }

        $recentBurstCount = EmployeeCsatResponse::query()
            ->where('employee_nik', $employee->nik)
            ->where('submitted_at', '>=', $submittedAt->copy()->subMinutes(10))
            ->where('submitted_at', '<=', $submittedAt)
            ->when($excludeResponseId, fn ($q, $id) => $q->where('id', '!=', $id))
            ->count();

        if ($recentBurstCount >= 4) {
            $flags[] = 'BURST_SUBMISSION';
        }

        $flags = array_values(array_unique($flags));
        [$validityStatus, $isCounted] = $this->resolveValidity($attendanceEval['attendance_status'], $flags);

        return [
            'attendance_scan_in' => $window['scan_in'],
            'attendance_scan_out' => $window['scan_out'],
            'attendance_status' => $attendanceEval['attendance_status'],
            'validity_status' => $validityStatus,
            'is_counted' => $isCounted,
            'audit_flags' => $flags,
        ];
    }

    /**
     * @return array{checked: int, updated: int, became_valid: int, became_excluded: int}
     */
    public function reEvaluateRange(Carbon $startDate, Carbon $endDate, ?string $employeeNik = null): array
    {
        $responses = EmployeeCsatResponse::query()
            ->with('employee')
            ->whereDate('attendance_date', '>=', $startDate->toDateString())
            ->whereDate('attendance_date', '<=', $endDate->toDateString())
            ->when(filled($employeeNik), fn ($q) => $q->where('employee_nik', $employeeNik))
            ->orderBy('id')
            ->get();

        $checked = 0;
        $updated = 0;
        $becameValid = 0;
        $becameExcluded = 0;
        $windowCache = [];

        foreach ($responses as $response) {
            if ($response->isManualOverride() || ! $response->employee) {
                continue;
            }

            $checked++;
            $dateStr = $response->attendance_date->toDateString();
            $cacheKey = $response->employee_nik.'|'.$dateStr;

            if (! array_key_exists($cacheKey, $windowCache)) {
                $windowCache[$cacheKey] = $this->resolveDailyAttendanceWindow(
                    $response->employee,
                    $response->attendance_date->copy()
                );
            }

            $window = $windowCache[$cacheKey];
            $attendanceEval = $this->evaluateAttendanceWindow($window, $response->submitted_at->copy());

            $existingFlags = is_array($response->audit_flags) ? $response->audit_flags : [];
            $nonAttendanceFlags = array_values(array_diff($existingFlags, self::ATTENDANCE_FLAGS));
            $newFlags = $nonAttendanceFlags;
            if ($attendanceEval['attendance_flag']) {
                array_unshift($newFlags, $attendanceEval['attendance_flag']);
            }
            $newFlags = array_values(array_unique($newFlags));

            [$newValidity, $newIsCounted] = $this->resolveValidity($attendanceEval['attendance_status'], $newFlags);

            $wasCounted = (bool) $response->is_counted;
            $hasChanges = $response->attendance_scan_in !== $window['scan_in']
                || $response->attendance_scan_out !== $window['scan_out']
                || $response->attendance_status !== $attendanceEval['attendance_status']
                || $response->validity_status !== $newValidity
                || $wasCounted !== $newIsCounted
                || $existingFlags !== $newFlags;

            if (! $hasChanges) {
                continue;
            }

            $updates = [
                'attendance_scan_in' => $window['scan_in'],
                'attendance_scan_out' => $window['scan_out'],
                'attendance_status' => $attendanceEval['attendance_status'],
                'validity_status' => $newValidity,
                'is_counted' => $newIsCounted,
                'audit_flags' => $newFlags,
            ];

            $isCritical = $response->csat_score <= 2 || ($response->nps_score !== null && $response->nps_score <= 6);
            if ($newIsCounted && $isCritical && $response->follow_up_status === 'none') {
                $updates['follow_up_status'] = 'open';
            }

            $response->update($updates);
            $updated++;

            if (! $wasCounted && $newIsCounted) {
                $becameValid++;
                app(EmployeeCsatTargetService::class)->checkAndNotifyAchieved(
                    $response->employee_nik,
                    $response->submitted_at->copy()
                );
            } elseif ($wasCounted && ! $newIsCounted) {
                $becameExcluded++;
            }
        }

        return [
            'checked' => $checked,
            'updated' => $updated,
            'became_valid' => $becameValid,
            'became_excluded' => $becameExcluded,
        ];
    }

    public static function normalizePhone(?string $phone): string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);
        if (! is_string($digits) || $digits === '') {
            return '';
        }
        if (str_starts_with($digits, '0')) {
            return '62'.substr($digits, 1);
        }
        if (str_starts_with($digits, '8')) {
            return '62'.$digits;
        }

        return $digits;
    }

    public static function flagLabel(string $flag): string
    {
        return self::FLAG_LABELS[$flag] ?? $flag;
    }

    /**
     * @param  array<int, string>  $flags
     * @return array{0: string, 1: bool}
     */
    private function resolveValidity(string $attendanceStatus, array $flags): array
    {
        if ($attendanceStatus !== EmployeeCsatResponse::ATTENDANCE_WITHIN_SHIFT) {
            return [EmployeeCsatResponse::VALIDITY_EXCLUDED_ATTENDANCE, false];
        }

        foreach (self::BLOCKING_SUSPECT_FLAGS as $blockingFlag) {
            if (in_array($blockingFlag, $flags, true)) {
                return [EmployeeCsatResponse::VALIDITY_EXCLUDED_SUSPECT, false];
            }
        }

        return [EmployeeCsatResponse::VALIDITY_VALID, true];
    }

    private function detectInternalPhoneFlag(Karyawan $employee, ?string $customerPhone): ?string
    {
        $normalized = self::normalizePhone($customerPhone);
        if (strlen($normalized) < 9) {
            return null;
        }

        $employee->loadMissing('user');
        $ownPhones = array_filter([
            self::normalizePhone($employee->no_hp),
            self::normalizePhone($employee->kontak_darurat_no_hp),
            self::normalizePhone($employee->user?->phone),
        ]);

        if (in_array($normalized, $ownPhones, true)) {
            return 'SELF_PHONE';
        }

        $activeInternalPhones = Karyawan::query()
            ->where(function ($q): void {
                $q->whereNull('status_karyawan')
                    ->orWhereRaw("UPPER(TRIM(status_karyawan)) NOT IN ('RESIGN', 'NONAKTIF', 'NON-AKTIF')");
            })
            ->get(['no_hp', 'kontak_darurat_no_hp'])
            ->flatMap(fn (Karyawan $k) => [
                self::normalizePhone($k->no_hp),
                self::normalizePhone($k->kontak_darurat_no_hp),
            ])
            ->merge(
                User::query()
                    ->where('is_active', true)
                    ->whereNotNull('phone')
                    ->pluck('phone')
                    ->map(fn ($p) => self::normalizePhone((string) $p))
            )
            ->filter(fn (string $p) => strlen($p) >= 9)
            ->unique()
            ->all();

        if (in_array($normalized, $activeInternalPhones, true)) {
            return 'INTERNAL_PHONE';
        }

        return null;
    }

    /**
     * @return array{scan_in: ?string, scan_out: ?string}
     */
    private function summarizeLogs(Collection $logs): array
    {
        $hasStatus = $logs->contains(
            fn (FingerspotAttendanceLog $log) => in_array((string) $log->status_scan, ['0', '1'], true)
        );

        $scanIn = $hasStatus
            ? $logs->first(fn (FingerspotAttendanceLog $log) => (string) $log->status_scan === '0')
            : $logs->first();

        $scanOut = $hasStatus
            ? $logs->reverse()->first(fn (FingerspotAttendanceLog $log) => (string) $log->status_scan === '1')
            : ($logs->count() > 1 ? $logs->last() : null);

        if (! $scanOut && $logs->count() > 1) {
            $lastScan = $logs->last();
            if (! $scanIn || $lastScan->scan_date->gt($scanIn->scan_date)) {
                $scanOut = $lastScan;
            }
        }

        return [
            'scan_in' => $scanIn?->scan_date?->format('H:i:s'),
            'scan_out' => $scanOut?->scan_date?->format('H:i:s'),
        ];
    }

    private function normalizeTimeString(string $time): ?string
    {
        $trimmed = trim($time);
        if ($trimmed === '') {
            return null;
        }

        if (preg_match('/^\d{2}:\d{2}$/', $trimmed)) {
            return $trimmed.':00';
        }

        if (preg_match('/^\d{2}:\d{2}:\d{2}$/', $trimmed)) {
            return $trimmed;
        }

        try {
            return Carbon::parse($trimmed)->format('H:i:s');
        } catch (\Throwable) {
            return null;
        }
    }
}
