<?php

namespace App\Notifications;

use App\Models\StaffPayslipInquiry;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class StaffPayslipInquiryNotification extends Notification
{
    use Queueable;

    public function __construct(
        private readonly StaffPayslipInquiry $inquiry,
        private readonly string $employeeName,
        private readonly string $periodLabel,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'title' => 'Pertanyaan Slip Gaji',
            'message' => "{$this->employeeName} ({$this->inquiry->karyawan_nik}) mengirim pertanyaan slip gaji periode {$this->periodLabel}.",
            'inquiry_id' => $this->inquiry->id,
            'payroll_id' => $this->inquiry->payroll_id,
            'nik' => $this->inquiry->karyawan_nik,
            'category' => $this->inquiry->category,
            'path' => '/payroll/process',
            'mobile_path' => '/notifications',
        ];
    }
}
