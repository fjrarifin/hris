<?php

namespace App\Notifications;

use App\Notifications\Channels\MobilePushChannel;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class EmployeeCsatTargetNotification extends Notification
{
    use Queueable;

    public function __construct(
        private readonly string $status, // 'achieved' | 'under'
        private readonly string $periodMonth,
        private readonly string $periodLabel,
        private readonly int $achieved,
        private readonly int $target
    ) {}

    public function via(object $notifiable): array
    {
        return ['database', MobilePushChannel::class];
    }

    public function toArray(object $notifiable): array
    {
        $remaining = max(0, $this->target - $this->achieved);

        if ($this->status === 'achieved') {
            return [
                'title' => 'Target Review CSAT Tercapai',
                'message' => "Selamat! Pencapaian review valid Anda periode {$this->periodLabel} telah memenuhi target ({$this->achieved}/{$this->target} review).",
                'type' => 'csat_target_achieved',
                'status' => 'achieved',
                'period' => $this->periodMonth,
                'period_label' => $this->periodLabel,
                'achieved' => $this->achieved,
                'target' => $this->target,
                'remaining' => 0,
                'path' => '/staff/dashboard',
                'mobile_path' => '/tabs/home',
            ];
        }

        return [
            'title' => 'Pengingat Target Review CSAT',
            'message' => "Periode {$this->periodLabel}: pencapaian review valid Anda {$this->achieved}/{$this->target} (kurang {$remaining} review lagi). Maksimalkan pelayanan di akhir pekan ini!",
            'type' => 'csat_target_under',
            'status' => 'under',
            'period' => $this->periodMonth,
            'period_label' => $this->periodLabel,
            'achieved' => $this->achieved,
            'target' => $this->target,
            'remaining' => $remaining,
            'path' => '/staff/dashboard',
            'mobile_path' => '/tabs/home',
        ];
    }
}
