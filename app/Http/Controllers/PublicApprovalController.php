<?php

namespace App\Http\Controllers;

use App\Http\Services\ApprovalNotificationService;
use App\Models\EmployeePermission;
use App\Models\EmployeePhBalance;
use App\Models\ExtraOffRequest;
use App\Models\FingerspotAttendanceLog;
use App\Models\LeaveRequest;
use App\Models\OvertimeRequest;
use App\Models\PublicHolidayRequest;
use App\Models\RecruitmentRequest;
use App\Models\SelfieAttendanceRequest;
use App\Services\RecruitmentRequestApprovalService;
use App\Services\SelfieAttendanceApprovalService;
use App\Notifications\LeaveStatusNotification;
use App\Notifications\PublicHolidayStatusNotification;
use App\Notifications\RequestStatusNotification;
use Carbon\Carbon;
use Illuminate\Http\Request;

class PublicApprovalController extends Controller
{
    public function __construct(private ApprovalNotificationService $approvalNotificationService) {}

    /*
    |--------------------------------------------------------------------------
    | SHOW APPROVAL PAGE
    |--------------------------------------------------------------------------
    */
    private const PUBLIC_HOLIDAY_ATTENDANCE_REQUIRED_FROM = '2026-05-27';

    public function show(string $token)
    {
        $request = $this->findRequestByToken($token);

        if (! $request) {
            return view('approval.invalid');
        }

        if ($request->status !== 'pending') {
            return view('approval.already-processed');
        }

        if (
            ! $request->approval_token_expires_at ||
            now()->greaterThan($request->approval_token_expires_at)
        ) {
            return view('approval.expired');
        }

        return view('approval.show', [
            'request' => $request,
            'type' => $this->detectType($request),
        ]);
    }

    public function photo(string $token)
    {
        $request = SelfieAttendanceRequest::query()
            ->where('approval_token', $token)
            ->first();

        abort_unless(
            $request
            && $request->status === 'pending'
            && $request->approval_token_expires_at
            && now()->lessThanOrEqualTo($request->approval_token_expires_at),
            404
        );

        return app(SelfieAttendanceApprovalService::class)->streamRequestPhoto($request);
    }

    /*
    |--------------------------------------------------------------------------
    | APPROVE
    |--------------------------------------------------------------------------
    */
    public function approve(string $token)
    {
        $request = $this->findRequestByToken($token);

        if (! $request) {
            return view('approval.invalid');
        }

        if ($request->status !== 'pending') {
            return view('approval.already-processed');
        }

        if (
            ! $request->approval_token_expires_at ||
            now()->greaterThan($request->approval_token_expires_at)
        ) {
            return view('approval.expired');
        }

        if ($request instanceof RecruitmentRequest) {
            app(RecruitmentRequestApprovalService::class)->approve($request, null, request('notes'));
            return view('approval.approved-success');
        }

        if ($request instanceof SelfieAttendanceRequest) {
            app(SelfieAttendanceApprovalService::class)->approve($request, null, 'public_link');
            return view('approval.approved-success');
        }

        if ($request instanceof ExtraOffRequest) {
            $request->assertReplacementIsValid();
        }

        if ($request instanceof PublicHolidayRequest && ! $this->hasWorkedOnPublicHoliday($request)) {
            return view('approval.ph-attendance-required');
        }

        $request->update([
            'manager_approved_at' => now(),
            'manager_approved_by' => null, // karena via token
            'status' => 'approved',
            'approval_token' => null,
            'approval_token_expires_at' => null,
        ]);

        // 🔔 Notify Staff
        $this->approvalNotificationService->notifyIndirectManagerOfDirectManagerDecision(
            $request,
            $this->notificationType($request),
            'approved'
        );
        $this->approvalNotificationService->notifyHrGroups(
            $request,
            $this->notificationType($request)
        );

        $this->notifyUser($request, 'approved');

        return view('approval.approved-success');
    }

    /*
    |--------------------------------------------------------------------------
    | REJECT
    |--------------------------------------------------------------------------
    */
    public function reject(string $token)
    {
        $request = $this->findRequestByToken($token);

        if (! $request) {
            return view('approval.invalid');
        }

        if ($request->status !== 'pending') {
            return view('approval.already-processed');
        }

        if (
            ! $request->approval_token_expires_at ||
            now()->greaterThan($request->approval_token_expires_at)
        ) {
            return view('approval.expired');
        }

        if ($request instanceof RecruitmentRequest) {
            app(RecruitmentRequestApprovalService::class)->reject($request, null, request('notes') ?: request('reason'));
            return view('approval.rejected-success');
        }

        if ($request instanceof SelfieAttendanceRequest) {
            app(SelfieAttendanceApprovalService::class)->reject($request, null, request('reason') ?: request('notes'), 'public_link');
            return view('approval.rejected-success');
        }

        $request->update([
            'manager_approved_at' => now(),
            'manager_approved_by' => null, // karena via token
            'status' => 'rejected',
            'approval_token' => null,
            'approval_token_expires_at' => null,
        ]);

        // 🔔 Notify Staff
        $this->approvalNotificationService->notifyIndirectManagerOfDirectManagerDecision(
            $request,
            $this->notificationType($request),
            'rejected'
        );

        $this->notifyUser($request, 'rejected');

        return view('approval.rejected-success');
    }

    /*
    |--------------------------------------------------------------------------
    | HELPER: FIND REQUEST
    |--------------------------------------------------------------------------
    */
    private function findRequestByToken($token)
    {
        return LeaveRequest::with('user')
            ->where('approval_token', $token)
            ->first()
            ?? PublicHolidayRequest::with('user', 'holiday')
                ->where('approval_token', $token)
                ->first()
            ?? ExtraOffRequest::with('user')
                ->where('approval_token', $token)
                ->first()
            ?? EmployeePermission::with('user')
                ->where('approval_token', $token)
                ->first()
            ?? OvertimeRequest::with('user')
                ->where('approval_token', $token)
                ->first()
            ?? RecruitmentRequest::with(['requester', 'vacancy', 'replacedEmployee', 'directReport'])
                ->where('approval_token', $token)
                ->first()
            ?? (\Illuminate\Support\Facades\Schema::hasTable('selfie_attendance_requests')
                ? SelfieAttendanceRequest::with(['user.karyawan', 'karyawan', 'supervisor'])
                    ->where('approval_token', $token)
                    ->first()
                : null);
    }

    /*
    |--------------------------------------------------------------------------
    | HELPER: DETECT TYPE
    |--------------------------------------------------------------------------
    */
    private function detectType($request)
    {
        if ($request instanceof LeaveRequest) {
            return 'leave';
        }

        if ($request instanceof PublicHolidayRequest) {
            return 'ph';
        }

        if ($request instanceof EmployeePermission) {
            return 'permission';
        }

        if ($request instanceof ExtraOffRequest) {
            return 'extra_off';
        }

        if ($request instanceof OvertimeRequest) {
            return 'overtime';
        }

        if ($request instanceof RecruitmentRequest) {
            return 'recruitment';
        }

        if ($request instanceof SelfieAttendanceRequest) {
            return 'selfie_attendance';
        }

        return 'unknown';
    }

    private function notificationType($request): string
    {
        return match (true) {
            $request instanceof LeaveRequest => 'CUTI',
            $request instanceof PublicHolidayRequest => 'PH',
            $request instanceof ExtraOffRequest => 'EO',
            $request instanceof EmployeePermission => 'IZIN',
            $request instanceof OvertimeRequest => 'LEMBUR',
            default => 'UNKNOWN',
        };
    }

    /*
    |--------------------------------------------------------------------------
    | HELPER: NOTIFY USER
    |--------------------------------------------------------------------------
    */
    private function notifyUser($request, $status)
    {
        if ($request instanceof LeaveRequest) {
            $request->user->notify(
                new LeaveStatusNotification($request, $status)
            );
        }

        if ($request instanceof PublicHolidayRequest) {
            $request->user->notify(
                new PublicHolidayStatusNotification($request, $status)
            );
        }

        if ($request instanceof EmployeePermission) {
            $request->user->notify(
                new RequestStatusNotification($request, 'IZIN', $status)
            );
        }

        if ($request instanceof ExtraOffRequest) {
            $request->user->notify(
                new RequestStatusNotification($request, 'EO', $status)
            );
        }

        if ($request instanceof OvertimeRequest) {
            $request->user->notify(
                new RequestStatusNotification($request, 'LEMBUR', $status)
            );
        }
    }

    private function hasWorkedOnPublicHoliday(PublicHolidayRequest $request): bool
    {
        $holiday = $request->holiday;
        $employee = $request->user?->karyawan;

        if (! $holiday || ! $holiday->is_active) {
            return false;
        }

        if ($employee && app(\App\Services\PublicHolidayBalanceService::class)
            ->recordedHolidayIds($employee)->contains($holiday->id)) {
            return true;
        }

        $joinDate = $employee?->join_date ? Carbon::parse($employee->join_date)->startOfDay() : null;
        if ($joinDate && $holiday->holiday_date->lt($joinDate)) {
            return false;
        }

        return $holiday->holiday_date->lt(Carbon::parse(self::PUBLIC_HOLIDAY_ATTENDANCE_REQUIRED_FROM))
            || ($employee?->pin
                && FingerspotAttendanceLog::query()
                    ->where('pin', $employee->pin)
                    ->whereDate('scan_date', $holiday->holiday_date)
                    ->exists())
            || ($employee?->nik
                && EmployeePhBalance::query()
                    ->where('karyawan_nik', $employee->nik)
                    ->where('public_holiday_id', $holiday->id)
                    ->exists());
    }
}
