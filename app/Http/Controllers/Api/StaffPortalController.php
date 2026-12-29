<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\LeaveAccrualService;
use App\Http\Services\ApprovalNotificationService;
use App\Http\Services\ApprovalRoutingService;
use App\Http\Services\WhatsAppService;
use App\Models\EmployeeChangeLog;
use App\Models\EmployeeDailySchedule;
use App\Models\EmployeeExtraOff;
use App\Models\EmployeePermission;
use App\Models\EmployeePhAdjustment;
use App\Models\EmployeePhBalance;
use App\Models\ExtraOffRequest;
use App\Models\FingerspotAttendanceLog;
use App\Models\GateQrUsageLog;
use App\Models\Karyawan;
use App\Models\LeaveAccrual;
use App\Models\LeaveRequest;
use App\Models\OvertimeRequest;
use App\Models\Payroll;
use App\Models\PublicHoliday;
use App\Models\PublicHolidayRequest;
use App\Models\SelfieAttendanceRequest;
use App\Models\User;
use App\Services\EmployeeCsatTargetService;
use App\Services\SelfieAttendanceApprovalService;
use App\Notifications\GateQrUsageNotification;
use App\Notifications\LeaveStatusNotification;
use App\Notifications\PublicHolidayStatusNotification;
use App\Notifications\RequestStatusNotification;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class StaffPortalController extends Controller
{
    private const PROFILE_PHOTO_CHANGE_INTERVAL_DAYS = 30;

    private const PUBLIC_HOLIDAY_ATTENDANCE_REQUIRED_FROM = '2026-05-27';

    public function __construct(
        private readonly ApprovalNotificationService $approvalNotification,
        private readonly ApprovalRoutingService $approvalRouting,
        private readonly WhatsAppService $whatsAppService
    ) {}

    public function dashboard(Request $request): JsonResponse
    {
        $user = $request->user();
        $employee = $this->employeeFor($user);
        $today = now()->startOfDay();
        [$periodStart, $periodEnd] = $this->attendancePeriod($today);
        $hasSubordinates = $this->hasDirectSubordinates($user);
        $hasScheduleSubordinates = $this->hasScheduleSubordinates($user);

        $attendanceDays = $employee->pin
            ? FingerspotAttendanceLog::query()
                ->where('pin', $employee->pin)
                ->whereBetween('scan_date', [$periodStart, $periodEnd])
                ->get('scan_date')
                ->pluck('scan_date')
                ->map(fn (Carbon $date) => $date->toDateString())
                ->unique()
                ->count()
            : 0;

        return response()->json([
            'as_of_date' => $today->toDateString(),
            'employee' => $this->employeeSummary($employee, $user),
            'summary' => [
                'working_days' => $this->workingDaysSinceJoining($employee, $today),
                'attendance_days' => $attendanceDays,
                'leave_balance' => $this->leaveBalance($user),
                'public_holiday_balance' => $this->publicHolidayBalance($user),
                'extra_off_balance' => $this->extraOffBalance($user),
            ],
            'attendance_period' => [
                'start' => $periodStart->toDateString(),
                'end' => $periodEnd->toDateString(),
            ],
            'has_subordinates' => $hasScheduleSubordinates,
            'supervisor_tools' => [
                'team_schedules' => $hasScheduleSubordinates,
                'overtime' => $hasSubordinates,
            ],
            'subordinates_today' => $this->subordinatesToday($user, $today),
            'weekly_attendance' => $this->weeklyAttendance($employee, $today),
            'monthly_insights' => $this->monthlyInsights($user, $employee, $periodStart, $periodEnd, $attendanceDays),
            'csat_target' => app(EmployeeCsatTargetService::class)->monthlyProgressForEmployee($employee->nik),
            'pending_subordinate_approvals' => $hasSubordinates ? $this->pendingApprovalsFor($user) : collect(),
        ]);
    }

    private function monthlyInsights(User $user, Karyawan $employee, Carbon $periodStart, Carbon $periodEnd, int $attendanceDays): array
    {
        $approvedOvertimeMinutes = 0;
        $approvedOvertimeCount = 0;
        $pendingOvertimeCount = 0;

        if (Schema::hasTable('overtime_requests')) {
            $overtimes = OvertimeRequest::query()
                ->where('user_id', $user->id)
                ->whereBetween('date', [$periodStart->toDateString(), $periodEnd->toDateString()])
                ->get(['start_time', 'end_time', 'status']);

            foreach ($overtimes as $overtime) {
                $status = strtolower((string) $overtime->status);
                if (in_array($status, ['approved', 'approved_hr'], true)) {
                    $approvedOvertimeCount++;
                    if ($overtime->start_time && $overtime->end_time) {
                        try {
                            $start = Carbon::parse($overtime->start_time);
                            $end = Carbon::parse($overtime->end_time);
                            if ($end->lessThan($start)) {
                                $end->addDay();
                            }
                            $approvedOvertimeMinutes += max(0, (int) $start->diffInMinutes($end));
                        } catch (Throwable) {
                            // Ignore malformed time values.
                        }
                    }
                } elseif (str_contains($status, 'pending')) {
                    $pendingOvertimeCount++;
                }
            }
        }

        $approvedLeaveCount = 0;
        $pendingLeaveCount = 0;
        if (Schema::hasTable('leave_requests')) {
            $approvedLeaveCount = LeaveRequest::query()
                ->where('user_id', $user->id)
                ->whereIn('status', ['approved', 'approved_hr'])
                ->whereDate('start_date', '<=', $periodEnd)
                ->whereDate('end_date', '>=', $periodStart)
                ->count();

            $pendingLeaveCount = LeaveRequest::query()
                ->where('user_id', $user->id)
                ->where('status', 'like', 'pending%')
                ->count();
        }

        $approvedPermissionCount = 0;
        $pendingPermissionCount = 0;
        if (Schema::hasTable('employee_permissions')) {
            $approvedPermissionCount = EmployeePermission::query()
                ->where('user_id', $user->id)
                ->whereIn('status', ['approved', 'approved_hr'])
                ->whereDate('date', '>=', $periodStart)
                ->whereDate('date', '<=', $periodEnd)
                ->count();

            $pendingPermissionCount = EmployeePermission::query()
                ->where('user_id', $user->id)
                ->where('status', 'like', 'pending%')
                ->count();
        }

        $latestPayslip = null;
        if (Schema::hasTable('payrolls')) {
            $payroll = Payroll::query()
                ->where('karyawan_nik', $employee->nik)
                ->where('is_locked', true)
                ->where('approval_status', 'sent')
                ->orderByDesc('periode_start')
                ->orderByDesc('id')
                ->first(['id', 'periode_start', 'periode_end']);

            if ($payroll) {
                $latestPayslip = [
                    'id' => $payroll->id,
                    'period_label' => $payroll->periode_start?->translatedFormat('F Y') ?? '-',
                    'periode_start' => $payroll->periode_start?->toDateString(),
                    'periode_end' => $payroll->periode_end?->toDateString(),
                ];
            }
        }

        return [
            'period_start' => $periodStart->toDateString(),
            'period_end' => $periodEnd->toDateString(),
            'attendance_days' => $attendanceDays,
            'approved_overtime_hours' => round($approvedOvertimeMinutes / 60, 1),
            'approved_overtime_count' => $approvedOvertimeCount,
            'approved_leave_count' => $approvedLeaveCount,
            'approved_permission_count' => $approvedPermissionCount,
            'pending_requests_count' => $pendingOvertimeCount + $pendingLeaveCount + $pendingPermissionCount,
            'latest_payslip' => $latestPayslip,
        ];
    }

    public function profile(Request $request): JsonResponse
    {
        $user = $request->user();
        $employee = $this->employeeFor($user);

        return response()->json($this->profilePayload($employee, $user, true));
    }

    public function contracts(Request $request): JsonResponse
    {
        $employee = $this->employeeFor($request->user());
        $today = now()->startOfDay();
        $subordinates = Karyawan::query()
            ->whereIn('nik', $this->subordinateNiks($request->user(), true))
            ->orderBy('nama_karyawan')
            ->get(['nik', 'nama_karyawan', 'jabatan', 'posisi', 'departement', 'divisi', 'unit']);

        $ownContracts = DB::table('t_kontrak_karyawan')
            ->where('nik', $employee->nik)
            ->orderByDesc('start_date')
            ->orderByDesc('id')
            ->get()
            ->map(fn (object $contract): array => $this->staffContractPayload($contract, $today))
            ->values();

        $activeContractsByNik = DB::table('t_kontrak_karyawan')
            ->whereIn('nik', $subordinates->pluck('nik'))
            ->whereRaw("UPPER(TRIM(COALESCE(status_kontrak, ''))) = ?", ['AKTIF'])
            ->whereDate('start_date', '<=', $today)
            ->whereDate('end_date', '>=', $today)
            ->orderByDesc('start_date')
            ->orderByDesc('id')
            ->get()
            ->groupBy('nik');

        $teamContracts = $subordinates
            ->map(function (Karyawan $subordinate) use ($activeContractsByNik, $today): ?array {
                $contract = $activeContractsByNik->get($subordinate->nik)?->first();

                if (! $contract) {
                    return null;
                }

                return [
                    'employee' => [
                        'nik' => $subordinate->nik,
                        'name' => $subordinate->nama_karyawan,
                        'position' => $subordinate->jabatan ?: $subordinate->posisi,
                        'department' => $subordinate->departement ?: $subordinate->divisi,
                        'unit' => $subordinate->unit,
                    ],
                    'contract' => $this->staffContractPayload($contract, $today),
                ];
            })
            ->filter()
            ->values();

        return response()->json([
            'as_of_date' => $today->toDateString(),
            'employee' => [
                'nik' => $employee->nik,
                'name' => $employee->nama_karyawan,
            ],
            'own_contracts' => $ownContracts,
            'team_contracts' => $teamContracts,
        ]);
    }

    public function previewContractPdf(Request $request, int $contractId): JsonResponse
    {
        $contract = DB::table('t_kontrak_karyawan')->where('id', $contractId)->first();
        abort_unless($contract && filled($contract->document), 404);

        $isOwnContract = (string) $contract->nik === (string) $request->user()->username;
        $isActiveSubordinateContract = $this->subordinateNiks($request->user(), true)
            ->contains((string) $contract->nik)
            && $this->isStaffContractActive($contract, now()->startOfDay());

        abort_unless($isOwnContract || $isActiveSubordinateContract, 404);

        $disk = Storage::disk('local')->exists($contract->document) ? 'local' : 'public';
        abort_unless(Storage::disk($disk)->exists($contract->document), 404);

        return response()->json([
            'filename' => 'Kontrak-'.$contract->nik.'-'.$contract->kontrak_ke.'.pdf',
            'mime_type' => 'application/pdf',
            'content_base64' => base64_encode(Storage::disk($disk)->get($contract->document)),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function gateQrUsages(Request $request): JsonResponse
    {
        $user = $request->user();
        $employee = $this->employeeFor($user);

        $logs = GateQrUsageLog::query()
            ->where(function ($q) use ($user, $employee): void {
                $q->where('user_id', $user->id);
                if ($employee && $employee->nik) {
                    $q->orWhere('nik', $employee->nik);
                }
            })
            ->latest('used_at')
            ->latest('id')
            ->paginate($request->integer('per_page', 10));

        return response()->json($logs);
    }

    public function storeGateQrUsage(Request $request): JsonResponse
    {
        $user = $request->user();
        $employee = $this->employeeFor($user);
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $log = GateQrUsageLog::query()->create([
            'user_id' => $user->id,
            'nik' => $employee->nik,
            'employee_name' => $employee->nama_karyawan ?: $user->name,
            'reason' => trim((string) $validated['reason']),
            'used_at' => now(),
        ]);

        User::query()
            ->where('level', 2)
            ->where('is_active', true)
            ->get()
            ->each(fn (User $hrd): mixed => $hrd->notify(new GateQrUsageNotification($log)));

        return response()->json([
            'message' => 'Alasan penggunaan QR gate berhasil disimpan.',
            'log_id' => $log->id,
        ], 201);
    }

    public function searchEmployees(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['required', 'string', 'min:3', 'max:80'],
        ]);

        $query = trim((string) $validated['q']);

        $employees = Karyawan::query()
            ->where(function ($builder) use ($query): void {
                $builder
                    ->where('nama_karyawan', 'like', '%'.$query.'%')
                    ->orWhere('nik', 'like', '%'.$query.'%')
                    ->orWhere('jabatan', 'like', '%'.$query.'%')
                    ->orWhere('departement', 'like', '%'.$query.'%')
                    ->orWhere('unit', 'like', '%'.$query.'%');
            })
            ->orderByRaw('CASE WHEN nama_karyawan LIKE ? THEN 0 ELSE 1 END', [$query.'%'])
            ->orderBy('nama_karyawan')
            ->limit(20)
            ->get(['nik', 'nama_karyawan', 'jabatan', 'posisi', 'departement', 'divisi', 'unit', 'status_karyawan']);

        return response()->json([
            'records' => $employees->map(fn (Karyawan $employee): array => [
                'nik' => $employee->nik,
                'name' => $employee->nama_karyawan,
                'position' => $employee->jabatan ?: $employee->posisi,
                'department' => $employee->departement ?: $employee->divisi,
                'unit' => $employee->unit,
                'status' => $employee->status_karyawan,
            ])->values(),
        ]);
    }

    public function employeeProfile(Request $request, string $nik): JsonResponse
    {
        $employee = Karyawan::query()
            ->with('user')
            ->where('nik', $nik)
            ->firstOrFail();

        return response()->json($this->profilePayload($employee, $employee->user, $nik === $request->user()->username));
    }

    public function subordinateCandidates(Request $request): JsonResponse
    {
        $user = $request->user();
        $employee = $this->employeeFor($user);
        if (! $employee) {
            return response()->json(['records' => []]);
        }

        $vacancyIds = \App\Models\RecruitmentVacancy::query()
            ->where('supervisor_nik', $employee->nik)
            ->pluck('id');

        $candidates = \App\Models\RecruitmentCandidate::query()
            ->whereIn('vacancy_id', $vacancyIds)
            ->whereNotIn('status', ['hired', 'rejected'])
            ->with(['vacancy', 'stageHistories' => function ($q) {
                $q->orderBy('entered_at', 'asc');
            }])
            ->latest()
            ->get();

        return response()->json([
            'records' => $candidates->map(fn (\App\Models\RecruitmentCandidate $c) => [
                'id' => $c->id,
                'name' => $c->name,
                'email' => $c->email,
                'phone' => $c->phone,
                'status' => $c->status,
                'notes' => $c->notes,
                'created_at' => $c->created_at?->toIso8601String(),
                'updated_at' => $c->updated_at?->toIso8601String(),
                'vacancy' => $c->vacancy ? [
                    'id' => $c->vacancy->id,
                    'title' => $c->vacancy->title,
                    'division' => $c->vacancy->division,
                    'department' => $c->vacancy->department,
                ] : null,
                'stage_histories' => $c->stageHistories->map(fn ($h) => [
                    'id' => $h->id,
                    'stage' => $h->stage,
                    'entered_at' => $h->entered_at?->toIso8601String(),
                    'exited_at' => $h->exited_at?->toIso8601String(),
                    'reason' => $h->reason,
                ])->values(),
            ])->values(),
        ]);
    }

    public function updateProfileContact(Request $request): JsonResponse
    {
        $user = $request->user();
        $employee = $this->employeeFor($user);
        $validated = $request->validate([
            'email' => ['sometimes', 'required', 'email', 'max:150', Rule::unique('users', 'email')->ignore($user->id)],
            'no_hp' => ['sometimes', 'required', 'string', 'max:30'],
            'phone_otp' => ['sometimes', 'required', 'digits:6'],
        ]);

        $email = array_key_exists('email', $validated)
            ? strtolower(trim((string) $validated['email']))
            : null;
        $phone = array_key_exists('no_hp', $validated)
            ? trim((string) $validated['no_hp'])
            : null;

        $changes = [];

        if (array_key_exists('email', $validated) && $email !== (string) $user->email) {
            if ($user->email_updated_at) {
                throw ValidationException::withMessages([
                    'email' => ['Email hanya dapat diubah 1 kali. Untuk perubahan berikutnya, silakan hubungi HRD.'],
                ]);
            }

            $changes['email'] = [
                'old' => $user->email,
                'new' => $email,
            ];
        }

        if (array_key_exists('no_hp', $validated) && $phone !== (string) $employee->no_hp) {
            if ($employee->phone_updated_at) {
                throw ValidationException::withMessages([
                    'no_hp' => ['Nomor telepon hanya dapat diubah 1 kali. Untuk perubahan berikutnya, silakan hubungi HRD.'],
                ]);
            }

            $this->ensureValidPhoneOtp($user, $phone, $validated['phone_otp'] ?? null);

            $changes['no_hp'] = [
                'old' => $employee->no_hp,
                'new' => $phone,
            ];
        }

        if ($changes === []) {
            return response()->json([
                'message' => 'Tidak ada perubahan kontak yang perlu disimpan.',
                'user' => [
                    ...$this->contactChangeAvailability($user, $employee),
                ],
                'employee' => [
                    'email' => $employee->email,
                    'no_hp' => $employee->no_hp,
                ],
            ]);
        }

        [$user, $employee] = DB::transaction(function () use ($request, $changes): array {
            $user = User::query()->lockForUpdate()->findOrFail($request->user()->id);
            $employee = $this->employeeFor($user);
            $now = now();
            $employeePayload = [];
            $userPayload = [];

            if (isset($changes['email'])) {
                if ($user->email_updated_at) {
                    throw ValidationException::withMessages([
                        'email' => ['Email hanya dapat diubah 1 kali. Untuk perubahan berikutnya, silakan hubungi HRD.'],
                    ]);
                }

                $userPayload['email'] = $changes['email']['new'];
                $userPayload['email_updated_at'] = $now;
                $employeePayload['email'] = $changes['email']['new'];
            }

            if (isset($changes['no_hp'])) {
                if ($employee->phone_updated_at) {
                    throw ValidationException::withMessages([
                        'no_hp' => ['Nomor telepon hanya dapat diubah 1 kali. Untuk perubahan berikutnya, silakan hubungi HRD.'],
                    ]);
                }

                $employeePayload['no_hp'] = $changes['no_hp']['new'];
                $employeePayload['phone_updated_at'] = $now;
            }

            if ($userPayload) {
                $user->update($userPayload);
            }

            if ($employeePayload) {
                $employee->update($employeePayload);
            }

            $this->recordContactChanges($employee, $changes, $user);

            return [$user->fresh(), $employee->fresh()];
        });

        if (isset($changes['no_hp'])) {
            Cache::forget($this->phoneOtpCacheKey($request->user(), $changes['no_hp']['new']));
        }

        return response()->json([
            'message' => 'Kontak berhasil diperbarui. Perubahan berikutnya dapat dibantu oleh HRD.',
            'user' => [
                'email' => $user->email,
                ...$this->contactChangeAvailability($user, $employee),
            ],
            'employee' => [
                'email' => $employee->email,
                'no_hp' => $employee->no_hp,
            ],
        ]);
    }

    public function requestProfilePhoneOtp(Request $request): JsonResponse
    {
        $user = $request->user();
        $employee = $this->employeeFor($user);
        $validated = $request->validate([
            'no_hp' => ['required', 'string', 'max:30'],
        ]);
        $phone = trim((string) $validated['no_hp']);
        $normalizedPhone = $this->normalizedPhone($phone);

        if (strlen($normalizedPhone) < 10 || strlen($normalizedPhone) > 16) {
            throw ValidationException::withMessages([
                'no_hp' => ['Format nomor WhatsApp baru tidak valid.'],
            ]);
        }

        if ($employee->phone_updated_at) {
            throw ValidationException::withMessages([
                'no_hp' => ['Nomor telepon hanya dapat diubah 1 kali. Untuk perubahan berikutnya, silakan hubungi HRD.'],
            ]);
        }

        if ($phone === trim((string) $employee->no_hp)) {
            throw ValidationException::withMessages([
                'no_hp' => ['Nomor telepon baru harus berbeda dari nomor saat ini.'],
            ]);
        }

        $otp = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        Cache::put($this->phoneOtpCacheKey($user, $phone), $otp, now()->addMinutes(2));

        try {
            $sent = $this->whatsAppService->sendMessage($phone, $this->phoneOtpMessage($user->name, $otp));
        } catch (Throwable $exception) {
            report($exception);
            $sent = false;
        }

        if (! $sent) {
            Cache::forget($this->phoneOtpCacheKey($user, $phone));

            throw ValidationException::withMessages([
                'no_hp' => ['Kode OTP gagal dikirim ke nomor WhatsApp baru. Silakan periksa nomor dan coba kembali.'],
            ]);
        }

        return response()->json([
            'message' => 'Kode OTP telah dikirim ke nomor WhatsApp baru.',
            'expires_in' => 120,
        ]);
    }

    public function profilePhoto(string $filename): StreamedResponse
    {
        $path = 'profile-photos/'.$filename;

        abort_unless(Storage::disk('public')->exists($path), 404);

        return Storage::disk('public')->response($path, $filename, [
            'Cache-Control' => 'public, max-age=86400',
        ]);
    }

    public function updateProfilePhoto(Request $request): JsonResponse
    {
        $this->ensurePhotoCanBeChanged($request->user());

        $request->validate([
            'photo' => ['required', 'image', 'mimes:jpg,jpeg,png', 'max:5120'],
        ], [
            'photo.max' => 'Ukuran foto profil maksimal 5 MB.',
            'photo.mimes' => 'Foto profil harus berformat PNG, JPG, atau JPEG.',
        ]);

        [$user, $oldPhoto, $path] = DB::transaction(function () use ($request): array {
            $user = User::query()->lockForUpdate()->findOrFail($request->user()->id);
            $this->ensurePhotoCanBeChanged($user);

            $oldPhoto = $user->photo;
            $path = $this->storeCompressedProfilePhoto($request->file('photo'));

            $user->update([
                'photo' => $path,
                'photo_changed_at' => now(),
            ]);

            return [$user, $oldPhoto, $path];
        });

        if ($oldPhoto && $oldPhoto !== $path) {
            Storage::disk('public')->delete($oldPhoto);
        }

        return response()->json([
            'message' => 'Foto profil berhasil diperbarui.',
            'photo_url' => $this->publicFileUrl($path),
            ...$this->photoChangeAvailability($user),
        ]);
    }

    private function storeCompressedProfilePhoto(\Illuminate\Http\UploadedFile $photo): string
    {
        $source = @imagecreatefromstring(file_get_contents($photo->getRealPath()));

        if (! $source) {
            throw ValidationException::withMessages([
                'photo' => ['Foto profil tidak dapat diproses.'],
            ]);
        }

        $sourceWidth = imagesx($source);
        $sourceHeight = imagesy($source);
        $maxDimension = 1200;
        $scale = min(1, $maxDimension / max($sourceWidth, $sourceHeight));
        $targetWidth = max(1, (int) round($sourceWidth * $scale));
        $targetHeight = max(1, (int) round($sourceHeight * $scale));
        $target = imagecreatetruecolor($targetWidth, $targetHeight);

        imagefill($target, 0, 0, imagecolorallocate($target, 255, 255, 255));
        imagecopyresampled(
            $target,
            $source,
            0,
            0,
            0,
            0,
            $targetWidth,
            $targetHeight,
            $sourceWidth,
            $sourceHeight
        );
        imageinterlace($target, true);

        ob_start();
        imagejpeg($target, null, 82);
        $contents = ob_get_clean();
        imagedestroy($source);
        imagedestroy($target);

        $path = 'profile-photos/'.(string) Str::uuid().'.jpg';
        Storage::disk('public')->put($path, $contents);

        return $path;
    }

    private function photoChangeAvailability(User $user): array
    {
        $availableAt = $user->photo_changed_at?->copy()->addDays(self::PROFILE_PHOTO_CHANGE_INTERVAL_DAYS);

        return [
            'photo_changed_at' => $user->photo_changed_at?->toIso8601String(),
            'photo_change_available_at' => $availableAt?->toIso8601String(),
            'photo_change_available_label' => $availableAt?->format('d/m/Y H:i').' WIB',
            'can_change_photo' => ! $availableAt || now()->greaterThanOrEqualTo($availableAt),
        ];
    }

    private function ensurePhotoCanBeChanged(User $user): void
    {
        $availability = $this->photoChangeAvailability($user);

        if ($availability['can_change_photo']) {
            return;
        }

        throw ValidationException::withMessages([
            'photo' => [
                'Foto profil hanya dapat diganti 1 kali dalam 30 hari. Anda dapat mengganti kembali pada '.$availability['photo_change_available_label'].'.',
            ],
        ]);
    }

    private function contactChangeAvailability(User $user, Karyawan $employee): array
    {
        return [
            'email_updated_at' => $user->email_updated_at?->toIso8601String(),
            'phone_updated_at' => $employee->phone_updated_at?->toIso8601String(),
            'can_change_email' => ! $user->email_updated_at,
            'can_change_phone' => ! $employee->phone_updated_at,
        ];
    }

    private function ensureValidPhoneOtp(User $user, string $phone, ?string $otp): void
    {
        $storedOtp = Cache::get($this->phoneOtpCacheKey($user, $phone));

        if (! $otp || ! is_string($storedOtp) || ! hash_equals($storedOtp, $otp)) {
            throw ValidationException::withMessages([
                'phone_otp' => ['Kode OTP nomor telepon salah atau sudah kedaluwarsa.'],
            ]);
        }
    }

    private function phoneOtpCacheKey(User $user, string $phone): string
    {
        return 'profile-phone-otp:'.$user->id.':'.hash('sha256', $this->normalizedPhone($phone));
    }

    private function normalizedPhone(string $phone): string
    {
        $phone = preg_replace('/[^0-9]/', '', $phone) ?? '';

        if (str_starts_with($phone, '6208')) {
            return '62'.substr($phone, 3);
        }

        if (str_starts_with($phone, '08')) {
            return '62'.substr($phone, 1);
        }

        return str_starts_with($phone, '8') ? '62'.$phone : $phone;
    }

    private function phoneOtpMessage(string $name, string $otp): string
    {
        return "*Verifikasi Nomor Telepon HRIS*\n\n"
            ."Halo *{$name}*,\n\n"
            ."Kode OTP untuk mengganti nomor telepon HRIS Anda adalah:\n"
            ."*{$otp}*\n\n"
            ."Kode ini berlaku selama 2 menit.\n"
            ."Jangan bagikan kode ini kepada siapa pun.\n\n"
            .'IT Hompim Play';
    }

    private function recordContactChanges(Karyawan $employee, array $changes, User $actor): void
    {
        $labels = [
            'email' => 'Email',
            'no_hp' => 'Nomor HP',
        ];

        EmployeeChangeLog::create([
            'employee_nik' => $employee->nik,
            'changed_by_user_id' => $actor->id,
            'changed_by_name' => $actor->name,
            'source' => 'self_service',
            'changes' => collect($changes)
                ->map(fn (array $change, string $field): array => [
                    'field' => $field,
                    'label' => $labels[$field] ?? $field,
                    'old' => $change['old'] === null ? null : trim((string) $change['old']),
                    'new' => trim((string) $change['new']),
                ])
                ->values()
                ->all(),
        ]);
    }

    public function attendance(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'range' => ['nullable', Rule::in(['7d', '30d', 'month', 'custom'])],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
        ]);

        $employee = $this->employeeFor($request->user());
        [$periodStart, $periodEnd] = $this->attendancePeriod(now()->startOfDay());
        $range = $validated['range'] ?? null;
        $today = now()->startOfDay();

        [$startDate, $endDate, $range] = match ($range) {
            '7d' => [$today->copy()->subDays(6)->toDateString(), $today->toDateString(), '7d'],
            '30d' => [$today->copy()->subDays(29)->toDateString(), $today->toDateString(), '30d'],
            'month' => [$today->copy()->startOfMonth()->toDateString(), $today->copy()->endOfMonth()->toDateString(), 'month'],
            default => [
                $validated['start_date'] ?? $validated['end_date'] ?? $periodStart->toDateString(),
                $validated['end_date'] ?? $validated['start_date'] ?? $periodEnd->toDateString(),
                $range ?: 'custom',
            ],
        };

        $start = Carbon::parse($startDate)->startOfDay();
        $end = Carbon::parse($endDate)->endOfDay();
        $schedules = EmployeeDailySchedule::query()
            ->with('category')
            ->where('karyawan_nik', $employee->nik)
            ->whereBetween('schedule_date', [$start->toDateString(), $end->toDateString()])
            ->get()
            ->keyBy(fn (EmployeeDailySchedule $schedule) => $schedule->schedule_date->toDateString());

        $records = $employee->pin
            ? FingerspotAttendanceLog::query()
                ->where('pin', $employee->pin)
                ->whereBetween('scan_date', [$start, $end])
                ->orderBy('scan_date')
                ->get(['scan_date'])
                ->groupBy(fn (FingerspotAttendanceLog $log) => $log->scan_date->toDateString())
                ->map(function ($logs, string $date): array {
                    $firstScan = $logs->first()->scan_date;
                    $lastScan = $logs->last()->scan_date;

                    return [
                        'date' => $date,
                        'scan_in' => $firstScan->format('H:i:s'),
                        'scan_out' => $logs->count() > 1 ? $lastScan->format('H:i:s') : null,
                        'total_scans' => $logs->count(),
                        'is_complete' => $logs->count() > 1,
                    ];
                })
                ->sortByDesc('date')
                ->values()
            : collect();

        $records = $records->map(function (array $record) use ($schedules): array {
            $schedule = $schedules->get($record['date']);

            return [
                ...$record,
                'status' => 'present',
                'status_label' => 'Masuk',
                'attendance_source' => 'scan',
                'has_scan' => true,
                'schedule_code' => $schedule?->schedule_code,
                'schedule_label' => $schedule?->category?->name,
                'schedule_start_time' => $schedule?->category?->start_time,
                'schedule_end_time' => $schedule?->category?->end_time,
            ];
        })->keyBy('date');

        $this->approvedAbsenceRecords($request->user(), $start, $end)
            ->each(function (array $absence, string $date) use ($records, $schedules): void {
                $schedule = $schedules->get($date);
                $record = $records->get($date, [
                    'date' => $date,
                    'scan_in' => null,
                    'scan_out' => null,
                    'total_scans' => 0,
                    'is_complete' => false,
                    'has_scan' => false,
                    'schedule_code' => $schedule?->schedule_code,
                    'schedule_label' => $schedule?->category?->name,
                    'schedule_start_time' => $schedule?->category?->start_time,
                    'schedule_end_time' => $schedule?->category?->end_time,
                ]);

                $records->put($date, [
                    ...$record,
                    ...$absence,
                    'attendance_source' => 'approved_absence',
                    'has_scan' => ($record['total_scans'] ?? 0) > 0,
                ]);
            });

        $records = $records->sortByDesc('date')->values();
        $scheduleRecords = $schedules
            ->map(fn (EmployeeDailySchedule $schedule): array => [
                'date' => $schedule->schedule_date->toDateString(),
                'schedule_code' => $schedule->schedule_code,
                'schedule_label' => $schedule->category?->name,
                'schedule_start_time' => $schedule->category?->start_time,
                'schedule_end_time' => $schedule->category?->end_time,
                'is_workday' => $schedule->category?->is_workday,
            ])
            ->sortBy('date')
            ->values();

        return response()->json([
            'employee' => [
                'nik' => $employee->nik,
                'name' => $employee->nama_karyawan,
                'pin' => $employee->pin,
            ],
            'filters' => [
                'range' => $range,
                'start_date' => $start->toDateString(),
                'end_date' => $end->toDateString(),
            ],
            'summary' => [
                'attendance_days' => $records->where('has_scan', true)->count(),
                'complete_days' => $records->where('has_scan', true)->where('is_complete', true)->count(),
                'incomplete_days' => $records->where('has_scan', true)->where('is_complete', false)->count(),
            ],
            'records' => $records->values(),
            'schedules' => $scheduleRecords,
        ]);
    }

    private function approvedAbsenceRecords(User $user, Carbon $start, Carbon $end): Collection
    {
        $records = collect();

        LeaveRequest::query()
            ->where('user_id', $user->id)
            ->where('status', 'approved')
            ->whereNotNull('manager_approved_at')
            ->whereDate('start_date', '<=', $end)
            ->whereDate('end_date', '>=', $start)
            ->get(['id', 'leave_type', 'start_date', 'end_date'])
            ->each(function (LeaveRequest $request) use ($records, $start, $end): void {
                $periodStart = Carbon::parse($request->start_date)->max($start->copy()->startOfDay());
                $periodEnd = Carbon::parse($request->end_date)->min($end->copy()->startOfDay());

                foreach (CarbonPeriod::create($periodStart, $periodEnd) as $date) {
                    $records->put($date->toDateString(), [
                        'status' => 'leave',
                        'status_label' => LeaveRequest::LEAVE_TYPES[$request->leave_type] ?? 'Cuti',
                        'approval_type' => 'leave',
                        'approval_id' => $request->id,
                    ]);
                }
            });

        PublicHolidayRequest::query()
            ->where('user_id', $user->id)
            ->where('status', 'approved')
            ->whereNotNull('manager_approved_at')
            ->whereBetween('claim_date', [$start->toDateString(), $end->toDateString()])
            ->get(['id', 'claim_date'])
            ->each(function (PublicHolidayRequest $request) use ($records): void {
                $records->put($request->claim_date->toDateString(), [
                    'status' => 'public_holiday',
                    'status_label' => 'PH',
                    'approval_type' => 'ph',
                    'approval_id' => $request->id,
                ]);
            });

        ExtraOffRequest::query()
            ->where('user_id', $user->id)
            ->where('status', 'approved')
            ->whereNotNull('manager_approved_at')
            ->whereBetween('claim_date', [$start->toDateString(), $end->toDateString()])
            ->get(['id', 'claim_date'])
            ->each(function (ExtraOffRequest $request) use ($records): void {
                $records->put($request->claim_date->toDateString(), [
                    'status' => 'extra_off',
                    'status_label' => 'Extra Off',
                    'approval_type' => 'extra_off',
                    'approval_id' => $request->id,
                ]);
            });

        return $records;
    }

    public function storeSelfAttendance(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'photo' => ['required', 'string'],
            'latitude' => ['required', 'numeric'],
            'longitude' => ['required', 'numeric'],
            'visit_note' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $user = $request->user();
        abort_unless($user->allow_mobile_attendance, 403, 'Fitur absensi mandiri/mobile dinonaktifkan untuk akun Anda.');

        $employee = $this->employeeFor($user);
        abort_unless($employee->pin, 422, 'Akun pegawai belum terdaftar PIN absensi.');

        $visitNote = trim((string) ($validated['visit_note'] ?? $validated['notes'] ?? ''));
        $visitNote = $visitNote !== '' ? $visitNote : null;

        $distanceMeters = $this->distanceFromAttendanceCenter(
            (float) $validated['latitude'],
            (float) $validated['longitude']
        );
        $attendanceRadiusRequired = false;

        $photoPayload = $validated['photo'];
        $photoType = 'image/jpeg';
        $photoData = null;

        if (preg_match('/^data:(image\/[^;]+);base64,(.+)$/', $photoPayload, $matches)) {
            $photoType = $matches[1];
            $photoData = base64_decode($matches[2]);
        } else {
            $photoData = base64_decode($photoPayload);
        }

        if ($photoData === false || strlen($photoData) === 0) {
            abort(422, 'Format foto tidak valid.');
        }

        $extension = match ($photoType) {
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/jpeg',
            'image/jpg' => 'jpg',
            default => 'jpg',
        };

        $fileName = sprintf('selfie-%s-%s.%s', $employee->nik, now()->format('YmdHis'), $extension);
        $filePath = 'selfie-attendance/'.$fileName;
        Storage::disk('public')->put($filePath, $photoData);

        $now = now();
        $todayStart = $now->copy()->startOfDay();
        $todayEnd = $now->copy()->endOfDay();
        $hasScanIn = FingerspotAttendanceLog::query()
            ->where('pin', $employee->pin)
            ->whereBetween('scan_date', [$todayStart, $todayEnd])
            ->where('status_scan', '0')
            ->exists();

        if (! $hasScanIn && Schema::hasTable('selfie_attendance_requests')) {
            $hasScanIn = SelfieAttendanceRequest::query()
                ->where('karyawan_nik', $employee->nik)
                ->whereBetween('scan_date', [$todayStart, $todayEnd])
                ->where('status_scan', '0')
                ->whereIn('status', ['pending', 'approved'])
                ->exists();
        }

        $attendanceType = $hasScanIn ? 'Pulang' : 'Masuk';
        $statusScan = $hasScanIn ? '1' : '0';

        if ($employee->requiresSelfieAttendanceApproval() && Schema::hasTable('selfie_attendance_requests')) {
            $pendingRequest = app(SelfieAttendanceApprovalService::class)->createPendingRequest($user, $employee, [
                'scan_date' => $now,
                'attendance_type' => strtolower($attendanceType),
                'status_scan' => $statusScan,
                'latitude' => (float) $validated['latitude'],
                'longitude' => (float) $validated['longitude'],
                'distance_meters' => round($distanceMeters, 2),
                'attendance_radius_required' => $attendanceRadiusRequired,
                'photo_path' => $filePath,
                'photo_type' => $photoType,
                'visit_note' => $visitNote,
            ]);

            $supervisorName = $pendingRequest->supervisor?->nama_karyawan ?: 'Atasan Langsung';

            return response()->json([
                'message' => "Absen {$attendanceType} berhasil dikirim dan menunggu persetujuan atasan langsung ({$supervisorName}).",
                'attendance_type' => $attendanceType,
                'scan_time' => $now->toTimeString(),
                'requires_approval' => true,
                'approval_status' => 'pending',
                'approval_code' => $pendingRequest->approval_code,
                'supervisor_name' => $supervisorName,
                'visit_note' => $visitNote,
            ], 201);
        }

        FingerspotAttendanceLog::create([
            'pin' => $employee->pin,
            'scan_date' => $now,
            'verify' => 'selfie',
            'status_scan' => $statusScan,
            'source' => 'mobile',
            'raw_payload' => [
                'latitude' => (float) $validated['latitude'],
                'longitude' => (float) $validated['longitude'],
                'distance_from_attendance_center_meters' => round($distanceMeters, 2),
                'attendance_radius_required' => $attendanceRadiusRequired,
                'photo_path' => $filePath,
                'photo_type' => $photoType,
                'attendance_type' => strtolower($attendanceType),
                'visit_note' => $visitNote,
            ],
        ]);

        return response()->json([
            'message' => "Absen {$attendanceType} berhasil.",
            'attendance_type' => $attendanceType,
            'scan_time' => $now->toTimeString(),
            'requires_approval' => false,
            'approval_status' => 'approved',
            'visit_note' => $visitNote,
        ], 201);
    }

    private function distanceFromAttendanceCenter(float $latitude, float $longitude): float
    {
        $centerLatitude = -6.8698601;
        $centerLongitude = 107.6282757;
        $earthRadiusMeters = 6371000;
        $lat1 = deg2rad($latitude);
        $lat2 = deg2rad($centerLatitude);
        $deltaLat = deg2rad($centerLatitude - $latitude);
        $deltaLon = deg2rad($centerLongitude - $longitude);
        $haversine = sin($deltaLat / 2) ** 2
            + cos($lat1) * cos($lat2) * sin($deltaLon / 2) ** 2;

        return $earthRadiusMeters * 2 * atan2(sqrt($haversine), sqrt(1 - $haversine));
    }

    public function leaves(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user) {
            app(LeaveAccrualService::class)->generateMonthly($user);
        }
        $accruals = $user->accruals()->orderByDesc('year')->orderByDesc('month')->get();
        $accruedDays = (int) $accruals->sum(fn (LeaveAccrual $accrual): int => (int) ($accrual->days ?: 1));
        $availableAccruedDays = (int) $accruals
            ->where('is_used', false)
            ->filter(fn (LeaveAccrual $accrual): bool => Carbon::parse($accrual->expired_at)->gte(now()->startOfDay()))
            ->sum(fn (LeaveAccrual $accrual): int => (int) ($accrual->days ?: 1));
        $annualLeaveDays = $this->activeAnnualLeaveDays($user);

        return response()->json([
            'balance' => [
                'total' => $accruedDays,
                'used' => $annualLeaveDays,
                'available' => $availableAccruedDays - $annualLeaveDays,
            ],
            'leave_types' => LeaveRequest::LEAVE_TYPES,
            'requests' => LeaveRequest::query()
                ->with('user.karyawan')
                ->where('user_id', $user->id)
                ->latest()
                ->get()
                ->map(fn ($r) => array_merge($r->toArray(), $this->enrichRequestStatusInfo($r, $user))),
        ]);
    }

    public function storeLeave(Request $request): JsonResponse
    {
        $data = $request->validate([
            'leave_type' => ['required', Rule::in(array_keys(LeaveRequest::LEAVE_TYPES))],
            'start_date' => ['required', 'date', 'after_or_equal:today'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $user = $request->user();
        $directToHr = $this->approvalRouting->requiresDirectHrApproval($user);
        $start = Carbon::parse($data['start_date']);
        $end = Carbon::parse($data['end_date']);

        if ($start->diffInDays($end) + 1 > 5) {
            throw ValidationException::withMessages([
                'end_date' => 'Maksimal pengajuan cuti adalah 5 hari.',
            ]);
        }

        if (LeaveRequest::query()
            ->where('user_id', $user->id)
            ->whereNotIn('status', ['rejected', 'cancelled'])
            ->whereDate('start_date', '<=', $end)
            ->whereDate('end_date', '>=', $start)
            ->exists()) {
            throw ValidationException::withMessages([
                'start_date' => 'Tanggal cuti bertabrakan dengan pengajuan sebelumnya.',
            ]);
        }

        if (PublicHolidayRequest::query()
            ->where('user_id', $user->id)
            ->whereNotIn('status', ['rejected', 'cancelled'])
            ->whereDate('claim_date', '>=', $start)
            ->whereDate('claim_date', '<=', $end)
            ->exists()) {
            throw ValidationException::withMessages([
                'start_date' => 'Tanggal cuti bentrok dengan Hari Libur yang sudah diajukan.',
            ]);
        }

        $leave = LeaveRequest::create([
            'user_id' => $user->id,
            'leave_type' => $data['leave_type'],
            'start_date' => $start,
            'end_date' => $end,
            'reason' => $data['reason'] ?? null,
            'status' => 'pending',
            ...$this->approvalRouting->initialApprovalFields($directToHr),
        ])->load('user');

        $this->approvalRouting->notifyInitialApprover($leave, 'CUTI', $directToHr);
        $this->notifyShortNoticeIfNeeded($leave, 'CUTI', $start);

        return response()->json([
            'message' => 'Pengajuan cuti berhasil dikirim.',
            'data' => $leave,
        ], 201);
    }

    public function destroyLeave(Request $request, LeaveRequest $leaveRequest): JsonResponse
    {
        abort_unless($leaveRequest->user_id === $request->user()->id && $leaveRequest->status === 'pending', 404);
        $leaveRequest->delete();

        return response()->json(['message' => 'Pengajuan cuti berhasil dihapus.']);
    }

    public function publicHolidays(Request $request): JsonResponse
    {
        $user = $request->user();
        $balance = $this->publicHolidayBalance($user);
        $eligibleHolidays = $this->eligiblePublicHolidays($user);
        $usedHolidayIds = PublicHolidayRequest::query()
            ->where('user_id', $user->id)
            ->whereNotIn('status', ['rejected', 'cancelled'])
            ->pluck('public_holiday_id');

        return response()->json([
            'balance' => $balance,
            'holidays' => $eligibleHolidays->whereNotIn('id', $usedHolidayIds)->values(),
            'expired_holidays' => $this->expiredPublicHolidays($user, $usedHolidayIds)->values(),
            'requests' => PublicHolidayRequest::query()
                ->with(['holiday', 'user.karyawan'])
                ->where('user_id', $user->id)
                ->latest()
                ->get()
                ->map(fn ($r) => array_merge($r->toArray(), $this->enrichRequestStatusInfo($r, $user))),
        ]);
    }

    public function storePublicHoliday(Request $request): JsonResponse
    {
        $data = $request->validate([
            'public_holiday_id' => ['required', 'exists:public_holidays,id'],
            'claim_date' => ['required', 'date'],
        ]);

        $user = $request->user();
        $directToHr = $this->approvalRouting->requiresDirectHrApproval($user);
        $holiday = PublicHoliday::findOrFail($data['public_holiday_id']);
        $claimDate = Carbon::parse($data['claim_date'])->startOfDay();
        $expiredAt = \App\Support\PublicHolidayValidity::expiresAt($holiday->holiday_date);

        if (! $this->eligiblePublicHolidays($user)->contains('id', $holiday->id)) {
            throw ValidationException::withMessages([
                'public_holiday_id' => 'PH tidak tersedia atau kehadiran pada hari libur nasional tersebut belum tercatat.',
            ]);
        }

        if ($claimDate->lt(now()->startOfDay())) {
            throw ValidationException::withMessages(['claim_date' => 'Tanggal pengambilan tidak boleh sebelum hari ini.']);
        }

        if ($claimDate->lt($holiday->holiday_date)) {
            throw ValidationException::withMessages(['claim_date' => 'Tanggal pengambilan tidak boleh sebelum tanggal PH.']);
        }

        if (now()->gt($expiredAt)) {
            throw ValidationException::withMessages(['public_holiday_id' => 'Masa berlaku PH ini telah berakhir pada '.$expiredAt->format('d M Y').'.']);
        }

        if ($claimDate->gt($expiredAt)) {
            throw ValidationException::withMessages(['claim_date' => 'PH wajib digunakan paling lambat pada '.$expiredAt->format('d M Y').'.']);
        }

        if (LeaveRequest::query()
            ->where('user_id', $user->id)
            ->whereNotIn('status', ['rejected', 'cancelled'])
            ->whereDate('start_date', '<=', $claimDate)
            ->whereDate('end_date', '>=', $claimDate)
            ->exists()) {
            throw ValidationException::withMessages(['claim_date' => 'Tanggal claim PH bentrok dengan pengajuan cuti.']);
        }

        if (PublicHolidayRequest::query()
            ->where('user_id', $user->id)
            ->where('public_holiday_id', $holiday->id)
            ->whereNotIn('status', ['rejected', 'cancelled'])
            ->exists()) {
            throw ValidationException::withMessages(['public_holiday_id' => 'Anda sudah pernah mengajukan PH ini.']);
        }

        if (PublicHolidayRequest::query()
            ->where('user_id', $user->id)
            ->whereDate('claim_date', $claimDate)
            ->whereNotIn('status', ['rejected', 'cancelled'])
            ->exists()) {
            throw ValidationException::withMessages(['claim_date' => 'Anda sudah memiliki claim PH di tanggal tersebut.']);
        }

        $ph = PublicHolidayRequest::create([
            'user_id' => $user->id,
            'public_holiday_id' => $holiday->id,
            'claim_date' => $claimDate,
            'expired_at' => $expiredAt,
            'status' => 'pending',
            ...$this->approvalRouting->initialApprovalFields($directToHr),
        ])->load(['user', 'holiday']);

        $this->approvalRouting->notifyInitialApprover($ph, 'PH', $directToHr);
        $this->notifyShortNoticeIfNeeded($ph, 'PH', $claimDate);

        return response()->json([
            'message' => 'Pengajuan PH berhasil dikirim.',
            'data' => $ph,
        ], 201);
    }

    public function destroyPublicHoliday(Request $request, PublicHolidayRequest $publicHolidayRequest): JsonResponse
    {
        abort_unless(
            $publicHolidayRequest->user_id === $request->user()->id && $publicHolidayRequest->status === 'pending',
            404
        );
        $publicHolidayRequest->delete();

        return response()->json(['message' => 'Pengajuan PH berhasil dibatalkan.']);
    }

    public function extraOffs(Request $request): JsonResponse
    {
        $user = $request->user();
        $allSources = $this->allExtraOffSources($user);
        $availableSources = $allSources
            ->filter(fn (array $source): bool => $source['remaining_days'] > 0 && ! $source['is_expired'])
            ->values();
        $expiredSources = $allSources
            ->filter(fn (array $source): bool => $source['is_expired'] && $source['expired_days'] > 0)
            ->sortByDesc('expired_at')
            ->values();

        return response()->json([
            'balance' => $availableSources->sum('remaining_days'),
            'sources' => $availableSources,
            'expired_sources' => $expiredSources,
            'requests' => ExtraOffRequest::query()
                ->with('user.karyawan')
                ->where('user_id', $user->id)
                ->latest()
                ->get()
                ->map(fn ($r) => array_merge($r->toArray(), $this->enrichRequestStatusInfo($r, $user))),
        ]);
    }

    public function storeExtraOff(Request $request): JsonResponse
    {
        $data = $request->validate([
            'source_id' => ['nullable', 'integer'],
            'source_period_start' => ['required', 'date'],
            'source_period_end' => ['required', 'date', 'after_or_equal:source_period_start'],
            'claim_date' => ['required', 'date'],
        ]);

        $user = $request->user();
        $directToHr = $this->approvalRouting->requiresDirectHrApproval($user);
        $employee = $user->karyawan;
        $claimDate = Carbon::parse($data['claim_date'])->startOfDay();

        if (! $employee) {
            throw ValidationException::withMessages(['extra_off' => 'Data karyawan tidak ditemukan.']);
        }

        if ($claimDate->lt(now()->startOfDay())) {
            throw ValidationException::withMessages(['claim_date' => 'Tanggal pengambilan tidak boleh sebelum hari ini.']);
        }

        $source = EmployeeExtraOff::query()
            ->where('karyawan_nik', $employee->nik)
            ->whereDate('periode_start', $data['source_period_start'])
            ->whereDate('periode_end', $data['source_period_end'])
            ->when(! empty($data['source_id']), fn ($q) => $q->whereKey($data['source_id']), fn ($q) => $q->whereNull('public_holiday_request_id'))
            ->first();

        if (! $source) {
            throw ValidationException::withMessages(['source_period_start' => 'Saldo Extra Off periode ini tidak ditemukan.']);
        }

        $expiredAt = $source->expirationDate();
        if (now()->gt($expiredAt)) {
            throw ValidationException::withMessages([
                'source_period_start' => sprintf(
                    'Masa berlaku pengajuan Extra Off periode ini telah kadaluwarsa pada tanggal %s (sesuai masa berlaku sumber saldo).',
                    $source->expirationDate()->format('d M Y')
                ),
            ]);
        }

        // Masa berlaku EO berlaku untuk tanggal PENGAJUAN; tanggal claim boleh melewati tanggal expired.

        $maxClaimDate = now()->startOfDay()->addDays(90);
        if ($claimDate->gt($maxClaimDate)) {
            throw ValidationException::withMessages(['claim_date' => 'Tanggal pengambilan maksimal 90 hari ke depan.']);
        }

        if ($this->remainingExtraOffDays($user, $source) <= 0) {
            throw ValidationException::withMessages(['source_period_start' => 'Saldo Extra Off periode ini tidak tersedia.']);
        }

        if ($this->hasDateConflict($user, $claimDate)) {
            throw ValidationException::withMessages(['claim_date' => 'Tanggal Extra Off bentrok dengan pengajuan lain.']);
        }

        $extraOff = ExtraOffRequest::create([
            'user_id' => $user->id,
            'employee_extra_off_id' => $source->id,
            'source_period_start' => $source->periode_start,
            'source_period_end' => $source->periode_end,
            'claim_date' => $claimDate,
            'status' => 'pending',
            ...$this->approvalRouting->initialApprovalFields($directToHr),
        ])->load('user');

        $this->approvalRouting->notifyInitialApprover($extraOff, 'EO', $directToHr);
        $this->notifyShortNoticeIfNeeded($extraOff, 'EO', $claimDate);

        return response()->json([
            'message' => 'Pengajuan Extra Off berhasil dikirim.',
            'data' => $extraOff,
        ], 201);
    }

    public function destroyExtraOff(Request $request, ExtraOffRequest $extraOffRequest): JsonResponse
    {
        abort_unless(
            $extraOffRequest->user_id === $request->user()->id && $extraOffRequest->status === 'pending',
            404
        );
        $extraOffRequest->delete();

        return response()->json(['message' => 'Pengajuan Extra Off berhasil dibatalkan.']);
    }

    public function permissions(Request $request): JsonResponse
    {
        return response()->json([
            'requests' => EmployeePermission::query()
                ->where('user_id', $request->user()->id)
                ->latest()
                ->get()
                ->map(fn (EmployeePermission $permission) => $this->serializePermission($permission)),
        ]);
    }

    public function storePermission(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(['izin', 'sakit'])],
            'start_date' => ['nullable', 'date', 'required_without:date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'date' => ['nullable', 'date', 'required_without:start_date'],
            'reason' => ['required_if:type,izin', 'nullable', 'string', 'max:255'],
            'document' => ['required_if:type,sakit', 'nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:2048'],
        ]);

        $user = $request->user();
        $directToHr = $this->approvalRouting->requiresDirectHrApproval($user);
        $startDate = Carbon::parse($data['start_date'] ?? $data['date'])->startOfDay();
        $endDate = Carbon::parse($data['end_date'] ?? $data['start_date'] ?? $data['date'])->startOfDay();

        if ($data['type'] === 'izin' && $startDate->lt(now()->startOfDay())) {
            throw ValidationException::withMessages(['start_date' => 'Tanggal izin tidak boleh backdate.']);
        }

        if (EmployeePermission::query()
            ->where('user_id', $user->id)
            ->whereNotIn('status', ['rejected', 'cancelled'])
            ->whereDate('date', '<=', $endDate)
            ->where(function ($query) use ($startDate): void {
                $query->whereDate('end_date', '>=', $startDate)
                    ->orWhere(function ($fallback) use ($startDate): void {
                        $fallback->whereNull('end_date')->whereDate('date', '>=', $startDate);
                    });
            })
            ->exists()) {
            throw ValidationException::withMessages(['start_date' => 'Periode izin/sakit sudah pernah diajukan.']);
        }

        if (LeaveRequest::query()
            ->where('user_id', $user->id)
            ->whereNotIn('status', ['rejected', 'cancelled'])
            ->whereDate('start_date', '<=', $endDate)
            ->whereDate('end_date', '>=', $startDate)
            ->exists()) {
            throw ValidationException::withMessages(['start_date' => 'Periode izin/sakit bentrok dengan pengajuan cuti.']);
        }

        if (PublicHolidayRequest::query()
            ->where('user_id', $user->id)
            ->whereNotIn('status', ['rejected', 'cancelled'])
            ->whereDate('claim_date', '>=', $startDate)
            ->whereDate('claim_date', '<=', $endDate)
            ->exists()) {
            throw ValidationException::withMessages(['start_date' => 'Periode izin/sakit bentrok dengan pengajuan Hari Libur.']);
        }

        if (ExtraOffRequest::query()
            ->where('user_id', $user->id)
            ->whereNotIn('status', ['rejected', 'cancelled'])
            ->whereDate('claim_date', '>=', $startDate)
            ->whereDate('claim_date', '<=', $endDate)
            ->exists()) {
            throw ValidationException::withMessages(['start_date' => 'Periode izin/sakit bentrok dengan pengajuan Extra Off.']);
        }

        $permission = EmployeePermission::create([
            'user_id' => $user->id,
            'type' => $data['type'],
            'date' => $startDate,
            'end_date' => $endDate,
            'reason' => $data['reason'] ?? null,
            'document' => $request->file('document')?->store('permission-documents', 'public'),
            'status' => 'pending',
            ...$this->approvalRouting->initialApprovalFields($directToHr),
        ])->load('user');

        $this->approvalRouting->notifyInitialApprover($permission, strtoupper($permission->type), $directToHr);
        $this->notifyShortNoticeIfNeeded($permission, strtoupper($permission->type), $startDate);

        return response()->json([
            'message' => 'Pengajuan izin/sakit berhasil dikirim.',
            'data' => $this->serializePermission($permission),
        ], 201);
    }

    public function destroyPermission(Request $request, EmployeePermission $employeePermission): JsonResponse
    {
        abort_unless($employeePermission->user_id === $request->user()->id && $employeePermission->status === 'pending', 404);

        if ($employeePermission->document) {
            Storage::disk('public')->delete($employeePermission->document);
        }

        $employeePermission->delete();

        return response()->json(['message' => 'Pengajuan izin/sakit berhasil dihapus.']);
    }

    public function approvals(Request $request): JsonResponse
    {
        $requests = $this->subordinateApprovalsFor($request->user());

        return response()->json([
            'requests' => $requests,
            'pending_count' => $requests->where('can_decide', true)->count(),
        ]);
    }

    public function notifyHrAbsenceCancellation(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'type' => ['required', Rule::in(['leave', 'ph', 'extra_off', 'permission'])],
            'id' => ['required', 'integer'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $model = match ($validated['type']) {
            'ph' => PublicHolidayRequest::with(['user.karyawan', 'holiday'])->findOrFail($validated['id']),
            'extra_off' => ExtraOffRequest::with('user.karyawan')->findOrFail($validated['id']),
            'permission' => EmployeePermission::with('user.karyawan')->findOrFail($validated['id']),
            default => LeaveRequest::with('user.karyawan')->findOrFail($validated['id']),
        };

        abort_unless($this->isDirectSubordinateRequest($request->user(), $model), 403);
        abort_unless(
            $model->status === 'approved' && $model->manager_approved_at !== null,
            422,
            'Pengajuan ini belum berstatus approved atasan.'
        );

        $employee = $model->user?->karyawan;
        abort_unless($employee, 404);

        $reason = $validated['reason'] ?: 'Karyawan tetap masuk kerja pada tanggal pengajuan.';
        $this->approvalNotification->notifyHrCancellationRequest(
            $model,
            match ($validated['type']) {
                'ph' => 'PH',
                'extra_off' => 'EO',
                'permission' => 'IZIN',
                default => 'CUTI',
            },
            $employee,
            $request->user(),
            $reason
        );

        return response()->json([
            'message' => 'Notifikasi permintaan pembatalan sudah dikirim ke HRD.',
        ]);
    }

    public function decideApproval(Request $request, string $type, int $id): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(['approved', 'rejected'])],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        if ($type === 'selfie_attendance') {
            abort_unless(Schema::hasTable('selfie_attendance_requests'), 404);
            $selfieRequest = SelfieAttendanceRequest::with(['user.karyawan', 'karyawan', 'supervisor'])->findOrFail($id);
            $isDirectSupervisor = $selfieRequest->supervisor_nik === $request->user()->username
                || $this->isDirectSubordinateRequest($request->user(), $selfieRequest);
            abort_unless($isDirectSupervisor, 403, 'Hanya atasan langsung yang dapat menyetujui absensi selfie ini.');
            abort_unless($selfieRequest->status === 'pending' && ! $selfieRequest->manager_approved_at, 422, 'Pengajuan sudah diproses.');

            $service = app(SelfieAttendanceApprovalService::class);
            if ($data['decision'] === 'approved') {
                $service->approve($selfieRequest, $request->user(), 'portal');

                return response()->json(['message' => 'Absensi selfie berhasil disetujui dan masuk ke rekap absensi.']);
            }

            $service->reject($selfieRequest, $request->user(), $data['reason'] ?? null, 'portal');

            return response()->json(['message' => 'Absensi selfie berhasil ditolak.']);
        }

        $model = match ($type) {
            'leave' => LeaveRequest::with('user')->findOrFail($id),
            'ph' => PublicHolidayRequest::with(['user', 'holiday'])->findOrFail($id),
            'extra_off' => ExtraOffRequest::with('user')->findOrFail($id),
            'permission' => EmployeePermission::with('user')->findOrFail($id),
            default => abort(404),
        };

        abort_unless($this->isDirectSubordinateRequest($request->user(), $model), 403);
        abort_unless($model->status === 'pending' && ! $model->manager_approved_at, 422, 'Pengajuan sudah diproses.');

        $approved = $data['decision'] === 'approved';
        if ($approved && $model instanceof ExtraOffRequest) {
            $model->assertReplacementIsValid();
        }
        if ($type === 'ph' && $approved && ! $this->hasWorkedOnPublicHoliday($model->user, $model->holiday)) {
            throw ValidationException::withMessages([
                'decision' => 'PH tidak dapat disetujui karena karyawan tidak memiliki scan pada hari libur nasional tersebut.',
            ]);
        }

        $model->update([
            'status' => $approved ? 'approved' : 'rejected',
            'manager_approved_at' => now(),
            'manager_approved_by' => $request->user()->id,
            'reject_reason' => $approved ? null : ($data['reason'] ?? null),
        ]);

        $notificationType = match ($type) {
            'leave' => 'CUTI',
            'ph' => 'PH',
            'extra_off' => 'EO',
            default => 'IZIN',
        };
        $this->approvalNotification->notifyIndirectManagerOfDirectManagerDecision($model, $notificationType, $data['decision']);

        if ($approved) {
            $this->approvalNotification->notifyHrGroups($model, $notificationType);
        }

        match ($type) {
            'leave' => $model->user->notify(new LeaveStatusNotification($model, $data['decision'], $data['reason'] ?? null)),
            'ph' => $model->user->notify(new PublicHolidayStatusNotification($model, $data['decision'])),
            'extra_off' => $model->user->notify(new RequestStatusNotification($model, 'EO', $data['decision'])),
            default => $model->user->notify(new RequestStatusNotification($model, 'IZIN', $data['decision'])),
        };

        return response()->json(['message' => 'Keputusan pengajuan berhasil disimpan.']);
    }

    public function selfieApprovalPhoto(Request $request, SelfieAttendanceRequest $selfieAttendanceRequest): StreamedResponse
    {
        $isDirectSupervisor = $selfieAttendanceRequest->supervisor_nik === $request->user()->username
            || $this->subordinateNiks($request->user())->contains($selfieAttendanceRequest->karyawan_nik);
        abort_unless($isDirectSupervisor, 403, 'Anda tidak memiliki akses ke foto absensi selfie ini.');

        return app(SelfieAttendanceApprovalService::class)->streamRequestPhoto($selfieAttendanceRequest);
    }

    public function overtime(Request $request): JsonResponse
    {
        $user = $request->user();
        $subordinates = Karyawan::query()
            ->whereIn('nik', $this->subordinateNiks($user))
            ->where('status_karyawan', 'AKTIF')
            ->orderBy('nama_karyawan')
            ->get(['nik', 'nama_karyawan', 'jabatan', 'departement']);

        return response()->json([
            'subordinates' => $subordinates,
            'requests' => OvertimeRequest::query()
                ->with('user.karyawan')
                ->where('requested_by_user_id', $user->id)
                ->latest()
                ->get(),
        ]);
    }

    public function storeOvertime(Request $request): JsonResponse
    {
        $data = $request->validate([
            'employee_niks' => ['required', 'array', 'min:1'],
            'employee_niks.*' => ['string', 'exists:m_karyawan,nik'],
            'date' => ['required', 'date'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i', 'after:start_time'],
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $duration = Carbon::createFromFormat('H:i', $data['start_time'])
            ->diffInMinutes(Carbon::createFromFormat('H:i', $data['end_time']));

        if ($duration < 60 || $duration > 240) {
            throw ValidationException::withMessages([
                'end_time' => 'Durasi lembur harus antara 1 sampai 4 jam.',
            ]);
        }

        $manager = $request->user();
        $employeeNiks = collect($data['employee_niks'])->unique()->values();

        if ($employeeNiks->diff($this->subordinateNiks($manager))->isNotEmpty()) {
            throw ValidationException::withMessages([
                'employee_niks' => 'Karyawan yang dipilih harus bawahan langsung Anda.',
            ]);
        }

        $employeeUserIds = $employeeNiks->map(fn (string $nik) => $this->ensureUserForEmployee($nik)->id);

        if (OvertimeRequest::query()
            ->whereIn('user_id', $employeeUserIds)
            ->whereNotIn('status', ['rejected', 'cancelled'])
            ->whereDate('date', $data['date'])
            ->where('start_time', '<', $data['end_time'])
            ->where('end_time', '>', $data['start_time'])
            ->exists()) {
            throw ValidationException::withMessages([
                'start_time' => 'Salah satu karyawan sudah punya pengajuan lembur pada rentang jam tersebut.',
            ]);
        }

        $created = $employeeUserIds->map(fn (int $userId) => OvertimeRequest::create([
            'user_id' => $userId,
            'requested_by_user_id' => $manager->id,
            'date' => $data['date'],
            'start_time' => $data['start_time'],
            'end_time' => $data['end_time'],
            'reason' => $data['reason'],
            'status' => 'pending',
        ])->load('user'));

        $created->each(fn (OvertimeRequest $overtime) => $this->approvalNotification->notifyOvertimeAssigned($overtime));

        return response()->json([
            'message' => 'Pengajuan lembur berhasil dikirim ke HR.',
            'data' => $created,
        ], 201);
    }

    public function destroyOvertime(Request $request, OvertimeRequest $overtimeRequest): JsonResponse
    {
        abort_unless(
            $overtimeRequest->requested_by_user_id === $request->user()->id && $overtimeRequest->status === 'pending',
            404
        );
        $overtimeRequest->delete();

        return response()->json(['message' => 'Pengajuan lembur berhasil dihapus.']);
    }

    private function employeeFor(User $user): Karyawan
    {
        return Karyawan::query()->where('nik', $user->username)->firstOrFail();
    }

    private function staffContractPayload(object $contract, Carbon $today): array
    {
        $startDate = $contract->start_date ? Carbon::parse($contract->start_date)->startOfDay() : null;
        $endDate = $contract->end_date ? Carbon::parse($contract->end_date)->startOfDay() : null;
        $isActive = $this->isStaffContractActive($contract, $today);

        return [
            'id' => (int) $contract->id,
            'contract_number' => (int) $contract->kontrak_ke,
            'contract_type' => $contract->jenis_kontrak ?: 'PKWT',
            'start_date' => $startDate?->toDateString(),
            'end_date' => $endDate?->toDateString(),
            'status' => $contract->status_kontrak,
            'state' => $isActive ? 'active' : ($startDate?->gt($today) ? 'upcoming' : 'history'),
            'remaining_days' => $isActive && $endDate ? (int) $today->diffInDays($endDate) : null,
            'description' => $contract->keterangan ?? null,
            'has_document' => filled($contract->document ?? null),
        ];
    }

    private function isStaffContractActive(object $contract, Carbon $today): bool
    {
        return strtoupper(trim((string) $contract->status_kontrak)) === 'AKTIF'
            && (! $contract->start_date || Carbon::parse($contract->start_date)->startOfDay()->lte($today))
            && (! $contract->end_date || Carbon::parse($contract->end_date)->startOfDay()->gte($today));
    }

    private function employeeSummary(Karyawan $employee, User $user): array
    {
        return [
            'nik' => $employee->nik,
            'name' => $employee->nama_karyawan,
            'position' => $employee->jabatan ?: $employee->posisi,
            'department' => $employee->departement ?: $employee->divisi,
            'join_date' => $employee->join_date?->toDateString(),
            'photo_url' => $this->publicFileUrl($user->photo),
            'is_birthday_today' => $employee->tanggal_lahir
                && $employee->tanggal_lahir->format('m-d') === now()->format('m-d'),
        ];
    }

    private function profilePayload(Karyawan $employee, ?User $user, bool $editable): array
    {
        return [
            'user' => [
                'id' => $user?->id,
                'name' => $user?->name ?: $employee->nama_karyawan,
                'username' => $user?->username ?: $employee->nik,
                'email' => $editable ? ($user?->email ?: $employee->email) : null,
                'photo_url' => $this->publicFileUrl($user?->photo),
                'can_change_photo' => $editable && $user ? $this->photoChangeAvailability($user)['can_change_photo'] : false,
                'can_change_email' => $editable && $user ? $this->contactChangeAvailability($user, $employee)['can_change_email'] : false,
                'can_change_phone' => $editable && $user ? $this->contactChangeAvailability($user, $employee)['can_change_phone'] : false,
                ...($editable && $user ? $this->photoChangeAvailability($user) : []),
                ...($editable && $user ? $this->contactChangeAvailability($user, $employee) : []),
            ],
            'employee' => $editable ? $employee : [
                'nik' => $employee->nik,
                'nama_karyawan' => $employee->nama_karyawan,
                'jabatan' => $employee->jabatan,
                'posisi' => $employee->posisi,
                'departement' => $employee->departement,
                'divisi' => $employee->divisi,
                'unit' => $employee->unit,
                'nama_atasan_langsung' => $employee->nama_atasan_langsung,
                'atasan_tidak_langsung' => $employee->atasan_tidak_langsung,
                'atasan_langsung_nik' => $employee->atasan_langsung_nik,
                'atasan_tidak_langsung_nik' => $employee->atasan_tidak_langsung_nik,
                'join_date' => $employee->join_date?->toDateString(),
            ],
            'editable' => $editable,
        ];
    }

    private function publicFileUrl(?string $path): ?string
    {
        return $path
            ? route('profile-photos.show', ['filename' => basename($path)])
            : null;
    }

    private function workingDaysSinceJoining(Karyawan $employee, Carbon $today): int
    {
        if (! $employee->join_date || $employee->join_date->gt($today)) {
            return 0;
        }

        $days = 0;
        for ($date = $employee->join_date->copy()->startOfDay(); $date->lte($today); $date->addDay()) {
            if (! $date->isWeekend()) {
                $days++;
            }
        }

        return $days;
    }

    private function attendancePeriod(Carbon $today): array
    {
        $start = $today->day >= 25
            ? $today->copy()->day(25)
            : $today->copy()->subMonthNoOverflow()->day(25);

        return [$start->startOfDay(), $start->copy()->addMonthNoOverflow()->day(24)->endOfDay()];
    }

    private function leaveBalance(User $user): int
    {
        $availableAccruedDays = (int) LeaveAccrual::query()
            ->where('user_id', $user->id)
            ->where('is_used', false)
            ->where('expired_at', '>=', now())
            ->get()
            ->sum(fn (LeaveAccrual $accrual): int => (int) ($accrual->days ?: 1));

        return $availableAccruedDays - $this->activeAnnualLeaveDays($user);
    }

    private function activeAnnualLeaveDays(User $user): int
    {
        // Dapatkan tanggal mulai kontrak aktif
        // Hanya hitung cuti yang diambil sejak kontrak aktif dimulai
        // agar cuti dari kontrak lama tidak memotong saldo kontrak baru
        $contractStart = app(LeaveAccrualService::class)->getContractStart($user);

        $query = LeaveRequest::query()
            ->where('user_id', $user->id)
            ->where('leave_type', 'cuti_tahunan')
            ->whereNotIn('status', ['rejected', 'cancelled'])
            ->get(['start_date', 'end_date']);

        if ($contractStart) {
            $query = $query->filter(
                fn (LeaveRequest $leave) => $leave->start_date && Carbon::parse($leave->start_date)->gte($contractStart)
            );
        }

        return (int) $query->sum(
            fn (LeaveRequest $leave): int => Carbon::parse($leave->start_date)->diffInDays(Carbon::parse($leave->end_date)) + 1
        );
    }

    private function publicHolidayBalance(User $user): int
    {
        $employee = $this->employeeFor($user);

        // Auto-cancel request PH dan EO yang sudah approved jika karyawan ternyata scan masuk pada hari tersebut
        $this->autoCancelPhAndEoIfWorked($user, $employee);

        // Auto-sync jika ada PH eligible dalam 90 hari yang belum tercatat di employee_ph_balances
        app(\App\Services\PublicHolidayBalanceService::class)->syncMissingEligibleForEmployee($employee, $user);

        // Ambil ID hari libur aktif dalam jendela 90 hari yang tercatat di employee_ph_balances
        $activeHolidayIds = EmployeePhBalance::query()
            ->where('karyawan_nik', $employee->nik)
            ->whereDate('holiday_date', '>=', \App\Support\PublicHolidayValidity::earliestValidDate())
            ->whereDate('holiday_date', '<', now())
            ->pluck('public_holiday_id')
            ->filter()
            ->unique();

        // Koreksi manual umum HR (tanpa public_holiday_id spesifik)
        $generalAdjustmentDays = (int) EmployeePhAdjustment::query()
            ->where('karyawan_nik', $employee->nik)
            ->whereNull('public_holiday_id')
            ->sum('days');

        // Klaim yang menggunakan hari libur aktif saat ini
        $usedCount = (int) PublicHolidayRequest::query()
            ->where('user_id', $user->id)
            ->whereIn('public_holiday_id', $activeHolidayIds)
            ->whereNotIn('status', ['rejected', 'cancelled'])
            ->count();

        return max(0, ($activeHolidayIds->count() + $generalAdjustmentDays) - $usedCount);
    }

    private function extraOffBalance(User $user): int
    {
        return $this->availableExtraOffSources($user)->sum('remaining_days');
    }

    private function availableExtraOffSources(User $user): Collection
    {
        return $this->allExtraOffSources($user)
            ->filter(fn (array $source): bool => $source['remaining_days'] > 0 && ! $source['is_expired'])
            ->values();
    }

    private function allExtraOffSources(User $user): Collection
    {
        $employee = $this->employeeFor($user);

        // Auto-cancel request PH dan EO yang sudah approved jika karyawan ternyata scan masuk pada hari tersebut
        $this->autoCancelPhAndEoIfWorked($user, $employee);

        return EmployeeExtraOff::query()
            ->where('karyawan_nik', $employee->nik)
            ->where('days', '>', 0)
            ->orderBy('periode_start')
            ->get()
            ->map(function (EmployeeExtraOff $source) use ($user): array {
                $used = $this->usedExtraOffDays($user, $source);
                $unused = max((int) $source->days - $used, 0);
                $expiredAt = $source->expirationDate();
                $isExpired = now()->startOfDay()->gt($expiredAt->copy()->endOfDay());

                return [
                    'source_id' => $source->id,
                    'source_period_start' => $source->periode_start->toDateString(),
                    'source_period_end' => $source->periode_end->toDateString(),
                    'label' => ($source->public_holiday_request_id ? 'Pengganti PH #'.$source->public_holiday_request_id.' • ' : '').$source->periode_start->format('d M Y').' - '.$source->periode_end->format('d M Y'),
                    'days' => (int) $source->days,
                    'used_days' => $used,
                    'remaining_days' => $isExpired ? 0 : $unused,
                    'expired_days' => $isExpired ? $unused : 0,
                    'expired_at' => $expiredAt->toDateString(),
                    'is_expired' => $isExpired,
                ];
            })
            ->values();
    }

    private function remainingExtraOffDays(User $user, EmployeeExtraOff $source): int
    {
        $expiredAt = $source->expirationDate();
        if (now()->gt($expiredAt)) {
            return 0;
        }

        return max((int) $source->days - $this->usedExtraOffDays($user, $source), 0);
    }

    private function usedExtraOffDays(User $user, EmployeeExtraOff $source): int
    {
        return ExtraOffRequest::query()
            ->where('user_id', $user->id)
            ->forSource($source)
            ->whereNotIn('status', ['rejected', 'cancelled'])
            ->count();
    }

    private function autoCancelPhAndEoIfWorked(User $user, ?Karyawan $employee): void
    {
        if (! $employee || ! $employee->pin) {
            return;
        }

        app(\App\Services\AttendedDayOffCancellationService::class)->reconcile($user->id);
    }

    private function hasDateConflict(User $user, Carbon $date): bool
    {
        return LeaveRequest::query()
            ->where('user_id', $user->id)
            ->whereNotIn('status', ['rejected', 'cancelled'])
            ->whereDate('start_date', '<=', $date)
            ->whereDate('end_date', '>=', $date)
            ->exists()
            || PublicHolidayRequest::query()
                ->where('user_id', $user->id)
                ->whereNotIn('status', ['rejected', 'cancelled'])
                ->whereDate('claim_date', $date)
                ->exists()
            || ExtraOffRequest::query()
                ->where('user_id', $user->id)
                ->whereNotIn('status', ['rejected', 'cancelled'])
                ->whereDate('claim_date', $date)
                ->exists()
            || EmployeePermission::query()
                ->where('user_id', $user->id)
                ->whereNotIn('status', ['rejected', 'cancelled'])
                ->whereDate('date', '<=', $date)
                ->where(function ($query) use ($date): void {
                    $query->whereDate('end_date', '>=', $date)
                        ->orWhere(function ($fallback) use ($date): void {
                            $fallback->whereNull('end_date')->whereDate('date', '>=', $date);
                        });
                })
                ->exists();
    }

    private function eligiblePublicHolidays(User $user): Collection
    {
        $employee = $this->employeeFor($user);
        $attendedDates = $employee->pin
            ? FingerspotAttendanceLog::query()
                ->where('pin', $employee->pin)
                ->whereBetween('scan_date', [\App\Support\PublicHolidayValidity::earliestValidDate()->startOfDay(), now()->startOfDay()])
                ->get(['scan_date'])
                ->pluck('scan_date')
                ->map(fn (Carbon $date) => $date->toDateString())
                ->unique()
            : collect();

        $joinDate = $employee->join_date ? Carbon::parse($employee->join_date)->startOfDay() : null;

        $deductedHolidayIds = EmployeePhAdjustment::query()
            ->where('karyawan_nik', $employee->nik)
            ->whereNotNull('public_holiday_id')
            ->where('days', '<', 0)
            ->pluck('public_holiday_id');

        $addedHolidayIds = EmployeePhAdjustment::query()
            ->where('karyawan_nik', $employee->nik)
            ->whereNotNull('public_holiday_id')
            ->where('days', '>', 0)
            ->pluck('public_holiday_id');

        $generalAdjustmentDays = (int) EmployeePhAdjustment::query()
            ->where('karyawan_nik', $employee->nik)
            ->whereNull('public_holiday_id')
            ->sum('days');

        $recordedIds = app(\App\Services\PublicHolidayBalanceService::class)->recordedHolidayIds($employee);
        $allHolidays = PublicHoliday::query()
            ->where('is_active', true)
            ->whereDate('holiday_date', '<', now())
            ->whereDate('holiday_date', '>=', \App\Support\PublicHolidayValidity::earliestValidDate())
            ->when($joinDate, fn ($q) => $q->where(fn ($eligible) => $eligible
                ->whereDate('holiday_date', '>=', $joinDate)->orWhereIn('id', $recordedIds)))
            ->whereNotIn('id', $deductedHolidayIds)
            ->orderByDesc('holiday_date')
            ->get();

        $directlyEligible = $allHolidays->filter(fn (PublicHoliday $holiday) => $recordedIds->contains($holiday->id)
            || $addedHolidayIds->contains($holiday->id)
            || ! $this->requiresAttendanceForPublicHoliday($holiday)
            || $attendedDates->contains($holiday->holiday_date->toDateString())
        );

        // Jika ada general adjustment tanpa holiday_id tertentu, sertakan libur tambahan yang tersedia
        if ($generalAdjustmentDays > 0) {
            $alreadyIncludedIds = $directlyEligible->pluck('id');
            $bonusHolidays = $allHolidays
                ->whereNotIn('id', $alreadyIncludedIds)
                ->take($generalAdjustmentDays);

            return $directlyEligible->concat($bonusHolidays)->values();
        }

        return $directlyEligible->values();
    }

    private function expiredPublicHolidays(User $user, Collection $usedHolidayIds): Collection
    {
        $employee = $this->employeeFor($user);
        $joinDate = $employee->join_date ? Carbon::parse($employee->join_date)->startOfDay() : null;

        $deductedHolidayIds = EmployeePhAdjustment::query()
            ->where('karyawan_nik', $employee->nik)
            ->whereNotNull('public_holiday_id')
            ->where('days', '<', 0)
            ->pluck('public_holiday_id');

        $addedHolidayIds = EmployeePhAdjustment::query()
            ->where('karyawan_nik', $employee->nik)
            ->whereNotNull('public_holiday_id')
            ->where('days', '>', 0)
            ->pluck('public_holiday_id');

        $recordedIds = app(\App\Services\PublicHolidayBalanceService::class)->recordedHolidayIds($employee);

        $candidates = PublicHoliday::query()
            ->where('is_active', true)
            ->whereDate('holiday_date', '<', \App\Support\PublicHolidayValidity::earliestValidDate())
            ->when($joinDate, fn ($q) => $q->where(fn ($eligible) => $eligible
                ->whereDate('holiday_date', '>=', $joinDate)
                ->orWhereIn('id', $recordedIds)
                ->orWhereIn('id', $addedHolidayIds)))
            ->whereNotIn('id', $deductedHolidayIds)
            ->whereNotIn('id', $usedHolidayIds)
            ->orderByDesc('holiday_date')
            ->get();

        if ($candidates->isEmpty()) {
            return collect();
        }

        $attendedDates = collect();
        if ($employee->pin) {
            $minDate = $candidates->last()->holiday_date->copy()->startOfDay();
            $maxDate = $candidates->first()->holiday_date->copy()->endOfDay();

            $attendedDates = FingerspotAttendanceLog::query()
                ->where('pin', $employee->pin)
                ->whereBetween('scan_date', [$minDate, $maxDate])
                ->get(['scan_date'])
                ->pluck('scan_date')
                ->map(fn (Carbon $date) => $date->toDateString())
                ->unique();
        }

        return $candidates
            ->filter(fn (PublicHoliday $holiday) => $recordedIds->contains($holiday->id)
                || $addedHolidayIds->contains($holiday->id)
                || ! $this->requiresAttendanceForPublicHoliday($holiday)
                || $attendedDates->contains($holiday->holiday_date->toDateString())
            )
            ->values();
    }

    private function requiresAttendanceForPublicHoliday(PublicHoliday $holiday): bool
    {
        return $holiday->holiday_date->gte(Carbon::parse(self::PUBLIC_HOLIDAY_ATTENDANCE_REQUIRED_FROM));
    }

    private function hasWorkedOnPublicHoliday(User $user, PublicHoliday $holiday): bool
    {
        $employee = $this->employeeFor($user);
        $joinDate = $employee->join_date ? Carbon::parse($employee->join_date)->startOfDay() : null;
        if ($holiday->is_active && app(\App\Services\PublicHolidayBalanceService::class)
            ->recordedHolidayIds($employee)->contains($holiday->id)) {
            return true;
        }
        if ($joinDate && $holiday->holiday_date->lt($joinDate)) {
            return false;
        }

        return $holiday->is_active
            && (! $this->requiresAttendanceForPublicHoliday($holiday)
                || ($employee->pin
                    && FingerspotAttendanceLog::query()
                        ->where('pin', $employee->pin)
                        ->whereDate('scan_date', $holiday->holiday_date)
                        ->exists())
                || ($employee->nik
                    && EmployeePhBalance::query()
                        ->where('karyawan_nik', $employee->nik)
                        ->where('public_holiday_id', $holiday->id)
                        ->exists()));
    }

    private function subordinateNiks(User $user, bool $includeIndirect = false)
    {
        $employee = Karyawan::query()->where('nik', $user->username)->first();

        return $employee
            ? Karyawan::query()
                ->where('nik', '!=', $employee->nik)
                ->where(function ($query) use ($employee, $includeIndirect): void {
                    $query->where('atasan_langsung_nik', $employee->nik);
                    if ($includeIndirect) {
                        $query->orWhere('atasan_tidak_langsung_nik', $employee->nik);
                    }
                })
                ->whereRaw("UPPER(TRIM(COALESCE(status_karyawan, ''))) = ?", ['AKTIF'])
                ->pluck('nik')
            : collect();
    }

    private function subordinatesToday(User $user, Carbon $date): Collection
    {
        $subordinateNiks = $this->subordinateNiks($user, true);
        $subordinates = Karyawan::query()
            ->whereIn('nik', $subordinateNiks)
            ->whereRaw("UPPER(TRIM(COALESCE(status_karyawan, ''))) = ?", ['AKTIF'])
            ->orderBy('nama_karyawan')
            ->get(['nik', 'pin', 'nama_karyawan', 'jabatan', 'posisi', 'departement', 'divisi', 'unit', 'atasan_langsung_nik']);
        $logsByPin = FingerspotAttendanceLog::query()
            ->whereIn('pin', $subordinates->pluck('pin')->filter())
            ->whereDate('scan_date', $date)
            ->orderBy('scan_date')
            ->get()
            ->groupBy(fn (FingerspotAttendanceLog $log) => (string) $log->pin);
        $schedules = EmployeeDailySchedule::query()
            ->with('category')
            ->whereIn('karyawan_nik', $subordinateNiks)
            ->whereDate('schedule_date', $date)
            ->get()
            ->keyBy('karyawan_nik');
        $approvedAbsences = $this->subordinateApprovedAbsencesToday($subordinateNiks, $date);

        return $subordinates->map(function (Karyawan $employee) use ($user, $logsByPin, $schedules, $approvedAbsences): array {
            $scans = $this->dailyScanSummaryWithMeta($logsByPin->get((string) $employee->pin, collect()));
            $schedule = $schedules->get($employee->nik);
            $approvedAbsence = $approvedAbsences->get($employee->nik);
            $hasScan = filled($scans['scan_in']) || filled($scans['scan_out']);
            $attendanceStatus = match (true) {
                $scans['scan_in'] && $scans['scan_out'] => 'checked_out',
                $approvedAbsence !== null => $approvedAbsence['status'],
                $this->isOffSchedule($schedule) => 'off',
                $scans['scan_in'] => 'working',
                $scans['scan_out'] => 'missing_in',
                $this->isWorkdaySchedule($schedule) => 'alpha',
                $this->hasEmptySchedule($schedule) => 'not_present',
                default => 'absent',
            };

            return [
                'nik' => $employee->nik,
                'name' => $employee->nama_karyawan,
                'position' => $employee->jabatan ?: ($employee->posisi ?: '-'),
                'department' => $employee->departement ?: ($employee->divisi ?: '-'),
                'unit' => $employee->unit ?: '-',
                'scan_in' => $scans['scan_in'],
                'scan_out' => $scans['scan_out'],
                'scan_in_meta' => $scans['scan_in_meta'],
                'scan_out_meta' => $scans['scan_out_meta'],
                'has_selfie_scan' => $scans['has_selfie_scan'],
                'attendance_status' => $attendanceStatus,
                'attendance_status_label' => $approvedAbsence['label'] ?? null,
                'schedule_code' => $schedule?->schedule_code,
                'schedule_label' => $schedule?->category?->name,
                'relationship' => $employee->atasan_langsung_nik === $user->username ? 'Bawahan langsung' : 'Bawahan tidak langsung',
                'can_manage' => $employee->atasan_langsung_nik === $user->username,
                'status_actions' => $employee->atasan_langsung_nik === $user->username
                    ? $this->subordinateStatusActions($employee, $approvedAbsence, $schedule, $hasScan)
                    : [],
            ];
        })->values();
    }

    private function subordinateStatusActions(
        Karyawan $employee,
        ?array $approvedAbsence,
        ?EmployeeDailySchedule $schedule,
        bool $hasScan
    ): array {
        if (! $hasScan) {
            return [];
        }

        $actions = [];
        if ($approvedAbsence && in_array($approvedAbsence['status'], ['leave', 'ph'], true)) {
            $actions[] = [
                'key' => 'notify_hr_'.$approvedAbsence['approval_type'].'_'.$approvedAbsence['approval_id'],
                'type' => 'notify_hr_cancellation',
                'label' => 'Notif HRD Batalkan '.($approvedAbsence['status'] === 'ph' ? 'PH' : 'Cuti'),
                'employee_nik' => $employee->nik,
                'employee_name' => $employee->nama_karyawan,
                'approval_type' => $approvedAbsence['approval_type'],
                'approval_id' => $approvedAbsence['approval_id'],
                'approval_label' => $approvedAbsence['label'],
                'message' => "{$approvedAbsence['label']} sudah disetujui atasan. Karena karyawan tercatat scan hari ini, pembatalan pengajuan dilakukan oleh HRD agar jatah kembali dan data tidak bentrok.",
            ];
        }

        if ($this->isNonWorkdaySchedule($schedule)) {
            $actions[] = [
                'key' => 'edit_schedule_'.$employee->nik.'_'.($schedule?->schedule_date?->toDateString() ?? 'today'),
                'type' => 'edit_schedule',
                'label' => 'Ubah Jadwal Hari Ini',
                'employee_nik' => $employee->nik,
                'employee_name' => $employee->nama_karyawan,
                'date' => $schedule->schedule_date?->toDateString(),
                'schedule_code' => $schedule->schedule_code,
                'schedule_label' => $schedule->category?->name,
                'message' => 'Karyawan tercatat scan pada jadwal non-kerja. Ubah jadwal hari ini ke kode kerja yang sesuai, misalnya P0, P1, M0, atau jadwal lainnya.',
            ];
        }

        return $actions;
    }

    private function subordinateApprovedAbsencesToday(Collection $subordinateNiks, Carbon $date): Collection
    {
        if ($subordinateNiks->isEmpty()) {
            return collect();
        }

        $users = User::query()
            ->whereIn('username', $subordinateNiks)
            ->get(['id', 'username'])
            ->keyBy('id');
        $userIds = $users->keys();
        $absences = collect();

        LeaveRequest::query()
            ->whereIn('user_id', $userIds)
            ->where('status', 'approved')
            ->whereNotNull('manager_approved_at')
            ->whereDate('start_date', '<=', $date)
            ->whereDate('end_date', '>=', $date)
            ->get(['id', 'user_id', 'leave_type'])
            ->each(function (LeaveRequest $request) use ($users, $absences): void {
                $nik = $users->get($request->user_id)?->username;
                if ($nik) {
                    $absences->put($nik, [
                        'status' => 'leave',
                        'approval_type' => 'leave',
                        'approval_id' => $request->id,
                        'label' => LeaveRequest::LEAVE_TYPES[$request->leave_type] ?? 'Cuti',
                    ]);
                }
            });

        PublicHolidayRequest::query()
            ->whereIn('user_id', $userIds)
            ->where('status', 'approved')
            ->whereNotNull('manager_approved_at')
            ->whereDate('claim_date', $date)
            ->get(['id', 'user_id'])
            ->each(function (PublicHolidayRequest $request) use ($users, $absences): void {
                $nik = $users->get($request->user_id)?->username;
                if ($nik) {
                    $absences->put($nik, [
                        'status' => 'ph',
                        'approval_type' => 'ph',
                        'approval_id' => $request->id,
                        'label' => 'PH',
                    ]);
                }
            });

        ExtraOffRequest::query()
            ->whereIn('user_id', $userIds)
            ->where('status', 'approved')
            ->whereNotNull('manager_approved_at')
            ->whereDate('claim_date', $date)
            ->get(['id', 'user_id'])
            ->each(function (ExtraOffRequest $request) use ($users, $absences): void {
                $nik = $users->get($request->user_id)?->username;
                if ($nik) {
                    $absences->put($nik, [
                        'status' => 'extra_off',
                        'approval_type' => 'extra_off',
                        'approval_id' => $request->id,
                        'label' => 'EO',
                    ]);
                }
            });

        EmployeePermission::query()
            ->whereIn('user_id', $userIds)
            ->where('status', 'approved')
            ->whereNotNull('manager_approved_at')
            ->whereDate('date', '<=', $date)
            ->where(function ($query) use ($date): void {
                $query->whereDate('end_date', '>=', $date)
                    ->orWhere(function ($fallback) use ($date): void {
                        $fallback->whereNull('end_date')->whereDate('date', '>=', $date);
                    });
            })
            ->get(['id', 'user_id', 'type', 'date', 'end_date'])
            ->each(function (EmployeePermission $request) use ($users, $absences): void {
                $nik = $users->get($request->user_id)?->username;
                if ($nik) {
                    $isSick = $request->type === 'sakit';
                    $absences->put($nik, [
                        'status' => $isSick ? 'sick' : 'permission',
                        'approval_type' => 'permission',
                        'approval_id' => $request->id,
                        'label' => $isSick ? 'Sakit' : 'Izin',
                    ]);
                }
            });

        return $absences;
    }

    private function isOffSchedule(?EmployeeDailySchedule $schedule): bool
    {
        if (! $schedule) {
            return false;
        }

        $code = strtoupper((string) ($schedule->schedule_code ?: $schedule->category?->code));

        return $code === 'O' || $schedule->category?->type === 'off';
    }

    private function isWorkdaySchedule(?EmployeeDailySchedule $schedule): bool
    {
        if (! $schedule) {
            return false;
        }

        $code = strtoupper(trim((string) ($schedule->schedule_code ?: $schedule->category?->code)));

        return $code !== ''
            && $schedule->category !== null
            && $schedule->category->is_workday
            && filled($schedule->category->start_time)
            && filled($schedule->category->end_time);
    }

    private function hasEmptySchedule(?EmployeeDailySchedule $schedule): bool
    {
        if (! $schedule) {
            return true;
        }

        return trim((string) ($schedule->schedule_code ?: $schedule->category?->code)) === '';
    }

    private function isNonWorkdaySchedule(?EmployeeDailySchedule $schedule): bool
    {
        return $schedule !== null && $schedule->category !== null && ! $schedule->category->is_workday;
    }

    private function dailyScanSummary(Collection $logs): array
    {
        $hasStatusCodes = $logs->contains(
            fn (FingerspotAttendanceLog $log) => in_array((string) $log->status_scan, ['0', '1'], true)
        );

        if ($hasStatusCodes) {
            $scanIn = $logs->first(
                fn (FingerspotAttendanceLog $log) => (string) $log->status_scan === '0'
            );
            $scanOut = $logs->reverse()->first(
                fn (FingerspotAttendanceLog $log) => (string) $log->status_scan === '1'
            );
        } else {
            $scanIn = $logs->first();
            $scanOut = $logs->count() > 1 ? $logs->last() : null;
        }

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

    private function dailyScanSummaryWithMeta(Collection $logs): array
    {
        $hasStatusCodes = $logs->contains(
            fn (FingerspotAttendanceLog $log) => in_array((string) $log->status_scan, ['0', '1'], true)
        );

        if ($hasStatusCodes) {
            $scanIn = $logs->first(
                fn (FingerspotAttendanceLog $log) => (string) $log->status_scan === '0'
            );
            $scanOut = $logs->reverse()->first(
                fn (FingerspotAttendanceLog $log) => (string) $log->status_scan === '1'
            );
        } else {
            $scanIn = $logs->first();
            $scanOut = $logs->count() > 1 ? $logs->last() : null;
        }

        if (! $scanOut && $logs->count() > 1) {
            $lastScan = $logs->last();
            if (! $scanIn || $lastScan->scan_date->gt($scanIn->scan_date)) {
                $scanOut = $lastScan;
            }
        }

        $reportService = app(\App\Services\HrAttendanceReportService::class);
        $scanInMeta = $reportService->scanMeta($scanIn);
        $scanOutMeta = $reportService->scanMeta($scanOut);

        return [
            'scan_in' => $scanIn?->scan_date?->format('H:i:s'),
            'scan_out' => $scanOut?->scan_date?->format('H:i:s'),
            'scan_in_meta' => $scanInMeta,
            'scan_out_meta' => $scanOutMeta,
            'has_selfie_scan' => (bool) (($scanInMeta['is_selfie'] ?? false) || ($scanOutMeta['is_selfie'] ?? false)),
        ];
    }

    private function weeklyAttendance(Karyawan $employee, Carbon $today): array
    {
        $start = $today->copy()->startOfWeek(Carbon::MONDAY);
        $end = $today->copy()->endOfWeek(Carbon::SUNDAY);
        $logsByDate = $employee->pin
            ? FingerspotAttendanceLog::query()
                ->where('pin', $employee->pin)
                ->whereBetween('scan_date', [$start, $today->copy()->endOfDay()])
                ->orderBy('scan_date')
                ->get(['scan_date', 'status_scan'])
                ->groupBy(fn (FingerspotAttendanceLog $log) => $log->scan_date->toDateString())
            : collect();

        $days = collect(CarbonPeriod::create($start, $end))->map(function (Carbon $date) use ($today, $logsByDate): array {
            $scans = $this->dailyScanSummary($logsByDate->get($date->toDateString(), collect()));
            $durationMinutes = $scans['scan_in'] && $scans['scan_out']
                ? (int) max(0, Carbon::createFromFormat('H:i:s', $scans['scan_in'])->diffInMinutes(
                    Carbon::createFromFormat('H:i:s', $scans['scan_out']),
                    false
                ))
                : 0;
            $status = $date->gt($today)
                ? 'future'
                : match (true) {
                    $scans['scan_in'] && $scans['scan_out'] => 'checked_out',
                    $scans['scan_in'] && $date->isSameDay($today) => 'working',
                    $scans['scan_in'] => 'missing_out',
                    $scans['scan_out'] => 'missing_in',
                    default => 'absent',
                };

            return [
                'date' => $date->toDateString(),
                'scan_in' => $scans['scan_in'],
                'scan_out' => $scans['scan_out'],
                'status' => $status,
                'duration_minutes' => $durationMinutes,
                'duration' => $this->durationLabel($durationMinutes),
            ];
        });

        $totalMinutes = $days->sum('duration_minutes');

        return [
            'start_date' => $start->toDateString(),
            'end_date' => $end->toDateString(),
            'total_duration_minutes' => $totalMinutes,
            'total_duration' => $this->durationLabel($totalMinutes),
            'days' => $days->values(),
        ];
    }

    private function durationLabel(int $minutes): string
    {
        return intdiv($minutes, 60).' jam '.($minutes % 60).' menit';
    }

    private function subordinateUserIds(User $user)
    {
        return User::query()->whereIn('username', $this->subordinateNiks($user))->pluck('id');
    }

    private function hasDirectSubordinates(User $user): bool
    {
        return $this->subordinateNiks($user)->isNotEmpty();
    }

    private function hasScheduleSubordinates(User $user): bool
    {
        $employee = Karyawan::query()->where('nik', $user->username)->first();

        return $employee
            ? Karyawan::query()
                ->where(function ($query) use ($employee): void {
                    $query
                        ->where('atasan_langsung_nik', $employee->nik)
                        ->orWhere('atasan_tidak_langsung_nik', $employee->nik);
                })
                ->whereRaw("UPPER(TRIM(COALESCE(status_karyawan, ''))) = ?", ['AKTIF'])
                ->exists()
            : false;
    }

    private function pendingApprovalsFor(User $user): Collection
    {
        $subordinateUserIds = $this->subordinateUserIds($user);

        return LeaveRequest::query()
            ->with('user.karyawan')
            ->whereIn('user_id', $subordinateUserIds)
            ->whereNull('manager_approved_at')
            ->where('status', 'pending')
            ->latest()
            ->get()
            ->map(fn (LeaveRequest $item) => $this->serializeApproval('leave', $item))
            ->concat(
                PublicHolidayRequest::query()
                    ->with(['user.karyawan', 'holiday'])
                    ->whereIn('user_id', $subordinateUserIds)
                    ->whereNull('manager_approved_at')
                    ->where('status', 'pending')
                    ->latest()
                    ->get()
                    ->map(fn (PublicHolidayRequest $item) => $this->serializeApproval('ph', $item))
            )
            ->concat(
                ExtraOffRequest::query()
                    ->with('user.karyawan')
                    ->whereIn('user_id', $subordinateUserIds)
                    ->whereNull('manager_approved_at')
                    ->where('status', 'pending')
                    ->latest()
                    ->get()
                    ->map(fn (ExtraOffRequest $item) => $this->serializeApproval('extra_off', $item))
            )
            ->concat(
                EmployeePermission::query()
                    ->with('user.karyawan')
                    ->whereIn('user_id', $subordinateUserIds)
                    ->whereNull('manager_approved_at')
                    ->where('status', 'pending')
                    ->latest()
                    ->get()
                    ->map(fn (EmployeePermission $item) => $this->serializeApproval('permission', $item))
            )
            ->concat(
                Schema::hasTable('selfie_attendance_requests')
                    ? SelfieAttendanceRequest::query()
                        ->with(['user.karyawan', 'karyawan', 'supervisor'])
                        ->forSupervisor((string) $user->username)
                        ->pending()
                        ->latest('scan_date')
                        ->get()
                        ->map(fn (SelfieAttendanceRequest $item) => $this->serializeApproval('selfie_attendance', $item))
                    : collect()
            )
            ->sortByDesc('created_at')
            ->values();
    }

    private function subordinateApprovalsFor(User $user): Collection
    {
        $subordinateUserIds = User::query()->whereIn('username', $this->subordinateNiks($user, true))->pluck('id');
        $directNiks = $this->subordinateNiks($user);

        if ($subordinateUserIds->isEmpty()) {
            return collect();
        }

        return LeaveRequest::query()
            ->with('user.karyawan')
            ->whereIn('user_id', $subordinateUserIds)
            ->latest()
            ->get()
            ->map(fn (LeaveRequest $item) => $this->serializeApproval('leave', $item))
            ->concat(
                PublicHolidayRequest::query()
                    ->with(['user.karyawan', 'holiday'])
                    ->whereIn('user_id', $subordinateUserIds)
                    ->latest()
                    ->get()
                    ->map(fn (PublicHolidayRequest $item) => $this->serializeApproval('ph', $item))
            )
            ->concat(
                ExtraOffRequest::query()
                    ->with('user.karyawan')
                    ->whereIn('user_id', $subordinateUserIds)
                    ->latest()
                    ->get()
                    ->map(fn (ExtraOffRequest $item) => $this->serializeApproval('extra_off', $item))
            )
            ->concat(
                EmployeePermission::query()
                    ->with('user.karyawan')
                    ->whereIn('user_id', $subordinateUserIds)
                    ->latest()
                    ->get()
                    ->map(fn (EmployeePermission $item) => $this->serializeApproval('permission', $item))
            )
            ->concat(
                Schema::hasTable('selfie_attendance_requests')
                    ? SelfieAttendanceRequest::query()
                        ->with(['user.karyawan', 'karyawan', 'supervisor'])
                        ->forSupervisor((string) $user->username)
                        ->latest('scan_date')
                        ->limit(50)
                        ->get()
                        ->map(fn (SelfieAttendanceRequest $item) => $this->serializeApproval('selfie_attendance', $item))
                    : collect()
            )
            ->map(function (array $item) use ($directNiks, $user): array {
                $canManage = $item['type'] === 'selfie_attendance'
                    ? (($item['supervisor_nik'] ?? null) === $user->username || $directNiks->contains($item['employee_nik']))
                    : $directNiks->contains($item['employee_nik']);
                $item['can_decide'] = $item['can_decide'] && $canManage;
                $item['can_manage'] = $canManage;
                $item['relationship'] = $canManage ? 'Bawahan langsung' : 'Bawahan tidak langsung';

                return $item;
            })
            ->sortByDesc('created_at')
            ->values();
    }

    private function isDirectSubordinateRequest(User $manager, object $approvalRequest): bool
    {
        return $approvalRequest->user
            && $this->subordinateNiks($manager)->contains($approvalRequest->user->username);
    }

    private function enrichRequestStatusInfo(object $item, ?User $user = null): array
    {
        $managerUser = ! empty($item->manager_approved_by) ? User::find($item->manager_approved_by) : null;
        $hrUser = ! empty($item->hr_approved_by) ? User::find($item->hr_approved_by) : null;
        $employeeUser = $user ?? $item->user ?? null;
        $employeeKaryawan = $employeeUser?->karyawan;
        $managerName = $managerUser?->name ?? $employeeKaryawan?->nama_atasan_langsung ?? 'Atasan Langsung';

        $pendingWith = match (true) {
            $item->status === 'pending' && ! $item->manager_approved_at => 'Atasan ('.$managerName.')',
            $item->status === 'pending' && $item->manager_approved_at !== null => 'HRD',
            default => null,
        };

        $rejectedByName = match (true) {
            $item->status === 'rejected' && $item->hr_approved_by !== null => $hrUser?->name ?? 'HRD',
            $item->status === 'rejected' && $item->manager_approved_at !== null => $managerName,
            $item->status === 'rejected' => 'Atasan / HRD',
            default => null,
        };

        return [
            'pending_with' => $pendingWith,
            'rejected_by_name' => $rejectedByName,
            'reject_reason' => $item->reject_reason ?? null,
        ];
    }

    private function serializePermission(EmployeePermission $permission): array
    {
        return [
            ...$permission->toArray(),
            ...$this->enrichRequestStatusInfo($permission, $permission->user),
            'start_date' => $permission->date?->toDateString(),
            'end_date' => ($permission->end_date ?? $permission->date)?->toDateString(),
            'document_url' => $permission->document
                ? (request()->schemeAndHttpHost().'/storage/'.ltrim($permission->document, '/'))
                : null,
        ];
    }

    private function serializeApproval(string $type, object $item): array
    {
        if ($type === 'selfie_attendance' && $item instanceof SelfieAttendanceRequest) {
            $canDecide = $item->status === 'pending' && $item->manager_approved_at === null;
            $statusInfo = $this->enrichRequestStatusInfo($item, $item->user);
            $isPulang = strtolower((string) $item->attendance_type) === 'pulang';
            $scanTime = $item->scan_date?->format('H:i:s');

            return [
                'id' => $item->id,
                'type' => 'selfie_attendance',
                'approval_code' => $item->approval_code,
                'supervisor_nik' => $item->supervisor_nik,
                'employee_nik' => $item->karyawan_nik,
                'employee_name' => $item->karyawan?->nama_karyawan ?? $item->user?->name ?? $item->karyawan_nik,
                'label' => ($isPulang ? 'Absen Pulang Selfie' : 'Absen Masuk Selfie')
                    .($scanTime ? ' ('.substr($scanTime, 0, 5).' WIB)' : ''),
                'attendance_type' => $item->attendance_type,
                'scan_time' => $scanTime,
                'start_date' => $item->scan_date?->toDateString(),
                'end_date' => null,
                'reason' => $item->visit_note,
                'visit_note' => $item->visit_note,
                'location_address' => $item->location_address,
                'latitude' => $item->latitude,
                'longitude' => $item->longitude,
                'distance_meters' => $item->distance_meters,
                'google_maps_url' => $item->googleMapsUrl(),
                'public_approval_url' => $canDecide
                    ? app(SelfieAttendanceApprovalService::class)->publicApprovalUrl($item)
                    : null,
                'has_photo' => filled($item->photo_path),
                'status' => $item->status,
                'can_decide' => $canDecide,
                'manager_approved_at' => $item->manager_approved_at,
                'hr_approved_at' => null,
                'reject_reason' => $item->reject_reason,
                'pending_with' => $statusInfo['pending_with'],
                'rejected_by_name' => $statusInfo['rejected_by_name'],
                'created_at' => $item->created_at?->toIso8601String(),
            ];
        }

        $canDecide = $item->status === 'pending' && $item->manager_approved_at === null;
        $statusInfo = $this->enrichRequestStatusInfo($item, $item->user);

        return [
            'id' => $item->id,
            'type' => $type,
            'employee_nik' => $item->user->username,
            'employee_name' => $item->user->karyawan->nama_karyawan ?? $item->user->name,
            'label' => match ($type) {
                'leave' => LeaveRequest::LEAVE_TYPES[$item->leave_type] ?? $item->leave_type,
                'ph' => $item->holiday->name ?? 'Public Holiday',
                'extra_off' => 'Extra Off',
                default => $item->type === 'sakit' ? 'Sakit' : 'Izin',
            },
            'start_date' => match ($type) {
                'leave' => $item->start_date,
                'ph' => $item->claim_date?->toDateString(),
                'extra_off' => $item->claim_date?->toDateString(),
                default => $item->date?->toDateString(),
            },
            'end_date' => match ($type) {
                'leave' => $item->end_date,
                'permission' => ($item->end_date ?? $item->date)?->toDateString(),
                default => null,
            },
            'reason' => $item->reason ?? null,
            'status' => $item->status,
            'can_decide' => $canDecide,
            'manager_approved_at' => $item->manager_approved_at,
            'hr_approved_at' => $item->hr_approved_at ?? null,
            'reject_reason' => $item->reject_reason ?? null,
            'pending_with' => $statusInfo['pending_with'],
            'rejected_by_name' => $statusInfo['rejected_by_name'],
            'created_at' => $item->created_at,
        ];
    }

    private function ensureUserForEmployee(string $nik): User
    {
        $existing = User::query()->where('username', $nik)->first();

        if ($existing) {
            return $existing;
        }

        $employee = Karyawan::query()->where('nik', $nik)->firstOrFail();
        $email = $employee->email ?: $employee->nik.'@hris.local';

        if (User::query()->where('email', $email)->exists()) {
            $email = $employee->nik.'@hris.local';
        }

        return User::create([
            'username' => $employee->nik,
            'name' => $employee->nama_karyawan,
            'email' => $email,
            'password' => Hash::make('12345678'),
            'level' => 3,
            'must_change_password' => true,
        ]);
    }

    private function notifyShortNoticeIfNeeded(object $approvalRequest, string $type, Carbon $targetDate): void
    {
        if (now()->greaterThanOrEqualTo($targetDate->copy()->startOfDay()->subHours(12))) {
            $this->approvalNotification->notifyShortNoticeToHr($approvalRequest, $type);
        }
    }
}
