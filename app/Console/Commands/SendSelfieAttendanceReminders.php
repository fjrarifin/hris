<?php

namespace App\Console\Commands;

use App\Models\SelfieAttendanceRequest;
use App\Services\SelfieAttendanceApprovalService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class SendSelfieAttendanceReminders extends Command
{
    protected $signature = 'selfie-attendance:send-reminders {--slot=1 : Reminder slot number (1=siang, 2=sore, 3=malam)}';

    protected $description = 'Send Nova reminder notifications to direct supervisors for pending staff selfie attendances.';

    public function handle(SelfieAttendanceApprovalService $service): int
    {
        if (! Schema::hasTable('selfie_attendance_requests')) {
            return self::SUCCESS;
        }

        $slot = max(1, min(5, (int) $this->option('slot')));
        $sent = 0;

        SelfieAttendanceRequest::query()
            ->with(['user.karyawan', 'karyawan', 'supervisor'])
            ->pending()
            ->whereNotNull('approval_token')
            ->where('approval_token_expires_at', '>', now())
            ->orderBy('scan_date')
            ->get()
            ->each(function (SelfieAttendanceRequest $request) use ($service, $slot, &$sent): void {
                if ($service->sendReminder($request, $slot)) {
                    $sent++;
                }
            });

        $this->info("Selfie attendance Nova reminder slot {$slot} sent to {$sent} supervisor(s).");

        return self::SUCCESS;
    }
}
