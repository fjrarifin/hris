<?php

namespace App\Console\Commands;

use App\Services\EmployeeCsatValidationService;
use Illuminate\Console\Command;

class ReevaluateEmployeeCsatAttendance extends Command
{
    protected $signature = 'csat:reevaluate-attendance {--days=1 : Jumlah hari ke belakang yang dievaluasi ulang}';

    protected $description = 'Evaluasi ulang validitas respon CSAT karyawan berdasarkan data attendance log terbaru';

    public function handle(EmployeeCsatValidationService $validationService): int
    {
        $days = max(0, min(30, (int) $this->option('days')));
        $end = now();
        $start = now()->subDays($days);

        $stats = $validationService->reEvaluateRange($start, $end);

        $this->info(sprintf(
            'Re-evaluasi CSAT (%s s/d %s): %d diperiksa, %d diperbarui (+%d valid, -%d excluded).',
            $start->toDateString(),
            $end->toDateString(),
            $stats['checked'],
            $stats['updated'],
            $stats['became_valid'],
            $stats['became_excluded']
        ));

        return self::SUCCESS;
    }
}
