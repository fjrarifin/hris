<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EmployeeCsatIndicator;
use App\Models\EmployeeCsatResponse;
use App\Models\Karyawan;
use App\Services\EmployeeCsatReportService;
use App\Services\EmployeeCsatTargetService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class StaffTeamCsatController extends Controller
{
    public function __construct(
        private readonly EmployeeCsatReportService $reportService,
        private readonly EmployeeCsatTargetService $targetService
    ) {}

    public function summary(Request $request): JsonResponse
    {
        $subordinateNiks = $this->subordinateNiks($request);

        return response()->json([
            'data' => $this->reportService->summary($request->all(), $subordinateNiks),
        ]);
    }

    public function responses(Request $request): JsonResponse
    {
        $subordinateNiks = $this->subordinateNiks($request);

        return response()->json([
            'data' => $this->reportService->responses($request->all(), $subordinateNiks),
        ]);
    }

    public function targets(Request $request): JsonResponse
    {
        $subordinateNiks = $this->subordinateNiks($request);

        return response()->json([
            'data' => $this->targetService->listTargets($request->all(), $subordinateNiks),
        ]);
    }

    public function followUpResponse(Request $request, EmployeeCsatResponse $response): JsonResponse
    {
        $subordinateNiks = $this->subordinateNiks($request);
        abort_unless(in_array($response->employee_nik, $subordinateNiks, true), 403, 'Anda hanya dapat menindaklanjuti masukan untuk bawahan Anda.');

        $validated = $request->validate([
            'follow_up_status' => ['required', Rule::in(['open', 'contacted', 'resolved'])],
            'follow_up_notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $response->update([
            'follow_up_status' => $validated['follow_up_status'],
            'follow_up_notes' => isset($validated['follow_up_notes']) && trim((string) $validated['follow_up_notes']) !== ''
                ? trim((string) $validated['follow_up_notes'])
                : null,
            'followed_up_by' => $request->user()->id,
            'followed_up_at' => now(),
        ]);

        $fresh = $response->fresh(['employee', 'auditor', 'follower']);
        $indicatorLabels = EmployeeCsatIndicator::query()->pluck('label', 'code')->all();

        return response()->json([
            'message' => 'Catatan coaching / tindak lanjut berhasil disimpan.',
            'data' => $this->reportService->serializeResponse($fresh, $indicatorLabels),
        ]);
    }

    /**
     * @return array<int, string>
     */
    private function subordinateNiks(Request $request): array
    {
        $supervisorNik = (string) ($request->user()?->username ?? '');
        if ($supervisorNik === '') {
            return [];
        }

        return Karyawan::activeSubordinatesFor($supervisorNik)
            ->pluck('nik')
            ->map(fn ($nik) => (string) $nik)
            ->values()
            ->all();
    }
}
