<?php

namespace App\Console\Commands;

use App\Services\EmployeeCsatTargetService;
use Illuminate\Console\Command;

class SendCsatTargetReminders extends Command
{
    protected $signature = 'csat:send-target-reminders {--month= : Periode YYYY-MM (default bulan berjalan)}';

    protected $description = 'Kirim pengingat mingguan (Jumat) ke karyawan yang saldo target review CSAT bulan ini masih kurang';

    public function handle(EmployeeCsatTargetService $targetService): int
    {
        $month = $this->option('month') ? (string) $this->option('month') : null;
        $stats = $targetService->sendUnderTargetReminders($month);

        $this->info(sprintf(
            'Pengingat target CSAT (%s): %d karyawan belum tercapai, %d notifikasi terkirim, %d dilewati tanpa user aktif.',
            $stats['period_month'],
            $stats['checked'],
            $stats['notified'],
            $stats['skipped_no_user']
        ));

        return self::SUCCESS;
    }
}
