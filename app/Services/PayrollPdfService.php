<?php

namespace App\Services;

use App\Models\Payroll;
use Barryvdh\DomPDF\Facade\Pdf;

class PayrollPdfService
{
    public function generate(Payroll $payroll, string $password): string
    {
        $view = $payroll->karyawan?->bpjs ? 'hr.payroll.pdf_bpjs' : 'hr.payroll.pdf';
        $overtimeLabel = $this->overtimeLabel($payroll);
        $pdf = Pdf::loadView($view, compact('payroll', 'overtimeLabel'))
            ->setPaper('a5', 'landscape');

        $pdf->render();

        $dompdf = $pdf->getDomPDF();
        $canvas = $dompdf->getCanvas();

        if (method_exists($canvas, 'setEncryption')) {
            $canvas->setEncryption($password, '', ['print', 'copy']);
        } elseif (method_exists($canvas, 'get_cpdf')) {
            $canvas->get_cpdf()->setEncryption($password, '', ['print', 'copy']);
        } elseif (isset($canvas->cpdf)) {
            $canvas->cpdf->setEncryption($password, '', ['print', 'copy']);
        }

        return $dompdf->output();
    }

    public function overtimeLabel(Payroll $payroll): ?string
    {
        $minutes = $this->resolveOvertimeMinutes($payroll);
        if ($minutes <= 0) {
            return null;
        }

        $hours = intdiv($minutes, 60);
        $remainingMinutes = $minutes % 60;

        if ($hours > 0 && $remainingMinutes > 0) {
            return "{$hours} jam {$remainingMinutes} menit";
        }

        return $hours > 0 ? "{$hours} jam" : "{$remainingMinutes} menit";
    }

    private function resolveOvertimeMinutes(Payroll $payroll): int
    {
        if (! $payroll->karyawan_nik || ! $payroll->periode_start || ! $payroll->periode_end) {
            return 0;
        }

        try {
            $report = app(HrAttendanceReportService::class)->report([
                'start_date' => $payroll->periode_start->toDateString(),
                'end_date' => $payroll->periode_end->toDateString(),
                'employee_niks' => [$payroll->karyawan_nik],
            ]);

            $record = $report['records']->firstWhere('nik', $payroll->karyawan_nik);

            return max(0, (int) ($record['total_overtime_minutes'] ?? 0));
        } catch (\Throwable) {
            return 0;
        }
    }
}
