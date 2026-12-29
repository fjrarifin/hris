<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Karyawan;
use App\Models\MasterDepartment;
use App\Models\MasterPositionTitle;
use App\Models\MasterUnit;
use App\Models\RecruitmentRequest;
use App\Models\RecruitmentVacancy;
use App\Services\HrdAuditLogService;
use App\Services\RecruitmentRequestApprovalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class HrRecruitmentRequestController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return response()->json(
            RecruitmentRequest::query()
                ->with(['requester', 'vacancy', 'replacedEmployee', 'directReport', 'supervisor', 'manager', 'gm', 'hrbp', 'picHiring'])
                ->latest()
                ->get()
        );
    }

    public function options(Request $request): JsonResponse
    {
        $recruiters = Karyawan::query()
            ->where(function ($q) {
                $q->where('departement', 'HRBP')
                    ->orWhere('divisi', 'Business Partner')
                    ->orWhere('posisi_title', 'like', '%HR%');
            })
            ->select('nik', 'nama_karyawan', 'posisi_title', 'jabatan', 'departement')
            ->orderBy('nama_karyawan')
            ->get();

        $allEmployees = Karyawan::query()
            ->select('nik', 'nama_karyawan', 'posisi_title', 'jabatan', 'departement', 'unit', 'divisi')
            ->orderBy('nama_karyawan')
            ->get();

        if ($recruiters->isEmpty()) {
            $recruiters = $allEmployees;
        }

        $positionTitles = Schema::hasTable((new MasterPositionTitle())->getTable())
            ? MasterPositionTitle::query()->where('is_active', true)->orderBy('name')->pluck('name')
            : collect();
        if ($positionTitles->isEmpty()) {
            $positionTitles = $allEmployees->pluck('posisi_title')->filter()->unique()->sort()->values();
        }

        $departments = Schema::hasTable((new MasterDepartment())->getTable())
            ? MasterDepartment::query()->where('is_active', true)->orderBy('name')->pluck('name')
            : collect();
        if ($departments->isEmpty()) {
            $departments = $allEmployees->pluck('departement')->filter()->unique()->sort()->values();
        }

        $units = Schema::hasTable((new MasterUnit())->getTable())
            ? MasterUnit::query()->where('is_active', true)->orderBy('name')->pluck('name')
            : collect();
        if ($units->isEmpty()) {
            $units = $allEmployees->pluck('unit')->filter()->unique()->sort()->values();
        }

        $currentUser = Karyawan::query()
            ->where('nik', $request->user()->username)
            ->select('nik', 'nama_karyawan', 'posisi_title', 'jabatan', 'departement', 'unit', 'divisi')
            ->first();

        return response()->json([
            'recruiters' => $recruiters,
            'all_employees' => $allEmployees,
            'position_titles' => $positionTitles,
            'position_levels' => ['Jr.', 'Md.', 'Sr.'],
            'departments' => $departments,
            'units' => $units,
            'current_user' => $currentUser,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $payload = $request->validate([
            'input_mode' => ['nullable', 'in:manual_record,approval_flow'],
            'requester_nik' => ['required', 'string', 'max:30', 'exists:m_karyawan,nik'],
            'title' => ['required', 'string', 'max:150'],
            'position_level' => ['nullable', 'string', 'max:50'],
            'department' => ['required', 'string', 'max:100'],
            'unit' => ['required', 'string', 'max:100'],
            'quantity' => ['required', 'integer', 'min:1'],
            'description' => ['nullable', 'string'],
            'jobdesc' => ['nullable', 'string'],
            'job_requirement' => ['nullable', 'string'],
            'kpi' => ['nullable', 'string'],
            'hiring_type' => ['required', 'in:new_hiring,replacement'],
            'replaced_employee_nik' => ['nullable', 'string', 'max:30', 'required_if:hiring_type,replacement'],
            'replaced_employee_name' => ['nullable', 'string', 'max:150'],
            'replaced_employee_position' => ['nullable', 'string', 'max:150'],
            'employment_status' => ['required', 'in:pkwt,casual'],
            'direct_report_nik' => ['nullable', 'string', 'max:30'],
            'direct_report_name' => ['nullable', 'string', 'max:150'],
            'subordinates' => ['nullable', 'array'],
            'requires_gm' => ['nullable', 'boolean'],
            'request_date' => ['nullable', 'date'],
            'start_date' => ['nullable', 'date'],
            'finished_date' => ['nullable', 'date'],
            'hiring_status' => ['nullable', 'in:pending,accepted,rejected,ongoing,hired,canceled'],
            'pic_hiring_nik' => ['nullable', 'string', 'max:30'],
            'hrd_notes' => ['nullable', 'string'],
            'vacancy_link_mode' => ['nullable', 'in:none,existing,new'],
            'vacancy_id' => ['nullable', 'exists:recruitment_vacancies,id', 'required_if:vacancy_link_mode,existing'],
        ]);

        $inputMode = $payload['input_mode'] ?? 'manual_record';

        if ($payload['hiring_type'] === 'replacement' && ! empty($payload['replaced_employee_nik'])) {
            $replacedEmp = Karyawan::where('nik', $payload['replaced_employee_nik'])->first();
            if ($replacedEmp) {
                $payload['replaced_employee_name'] = $replacedEmp->nama_karyawan;
                $payload['replaced_employee_position'] = $replacedEmp->posisi_title ?: $replacedEmp->jabatan;
            }
        } else {
            $payload['replaced_employee_nik'] = null;
            $payload['replaced_employee_name'] = null;
            $payload['replaced_employee_position'] = null;
        }

        if (! empty($payload['direct_report_nik'])) {
            $directEmp = Karyawan::where('nik', $payload['direct_report_nik'])->first();
            if ($directEmp) {
                $payload['direct_report_name'] = $directEmp->nama_karyawan;
            }
        } else {
            $payload['direct_report_name'] = null;
        }

        $picHiringNik = null;
        $picHiringName = null;
        if (! empty($payload['pic_hiring_nik'])) {
            $pic = Karyawan::where('nik', $payload['pic_hiring_nik'])->first();
            $picHiringNik = $payload['pic_hiring_nik'];
            $picHiringName = $pic?->nama_karyawan;
        }

        $requiresGm = (bool) ($payload['requires_gm'] ?? false);
        $createData = [
            'requester_nik' => $payload['requester_nik'],
            'title' => $payload['title'],
            'position_level' => $payload['position_level'] ?? null,
            'department' => $payload['department'],
            'unit' => $payload['unit'],
            'quantity' => $payload['quantity'],
            'description' => $payload['description'] ?? null,
            'jobdesc' => $payload['jobdesc'] ?? null,
            'job_requirement' => $payload['job_requirement'] ?? null,
            'kpi' => $payload['kpi'] ?? null,
            'hiring_type' => $payload['hiring_type'],
            'replaced_employee_nik' => $payload['replaced_employee_nik'],
            'replaced_employee_name' => $payload['replaced_employee_name'],
            'replaced_employee_position' => $payload['replaced_employee_position'],
            'employment_status' => $payload['employment_status'],
            'direct_report_nik' => $payload['direct_report_nik'] ?? null,
            'direct_report_name' => $payload['direct_report_name'],
            'subordinates' => $payload['subordinates'] ?? [],
            'requires_gm' => $requiresGm,
            'request_date' => $payload['request_date'] ?? now()->toDateString(),
            'start_date' => $payload['start_date'] ?? null,
            'pic_hiring_nik' => $picHiringNik,
            'pic_hiring_name' => $picHiringName,
            'hrd_notes' => $payload['hrd_notes'] ?? null,
        ];

        if ($inputMode === 'manual_record') {
            $actor = $request->user();
            $actorKaryawan = Karyawan::where('nik', $actor->username)->first();
            $actorName = $actorKaryawan?->nama_karyawan ?: $actor->name;
            $manualLabel = "Input Manual HRD ({$actorName})";
            $manualNote = 'Dicatat manual oleh HRD tanpa alur approval WA.';
            $now = now();

            $hiringStatus = in_array($payload['hiring_status'] ?? null, ['accepted', 'ongoing', 'hired', 'canceled'], true)
                ? $payload['hiring_status']
                : 'ongoing';

            $finishedDate = $payload['finished_date'] ?? null;
            if ($hiringStatus === 'hired' && empty($finishedDate)) {
                $finishedDate = now()->toDateString();
            }

            $vacancyId = null;
            $vacancyMode = $payload['vacancy_link_mode'] ?? 'none';
            if ($vacancyMode === 'new') {
                $vacancy = $this->createVacancyFromData(
                    $createData,
                    in_array($hiringStatus, ['hired', 'canceled'], true) ? 'closed' : 'open'
                );
                $vacancyId = $vacancy->id;
            } elseif ($vacancyMode === 'existing' && ! empty($payload['vacancy_id'])) {
                $vacancyId = (int) $payload['vacancy_id'];
            }

            $createData = array_merge($createData, [
                'status' => 'approved',
                'approval_step' => 'completed',
                'hiring_status' => $hiringStatus,
                'start_date' => $createData['start_date'] ?: now()->toDateString(),
                'finished_date' => $finishedDate,
                'vacancy_id' => $vacancyId,
                'manager_name' => $manualLabel,
                'manager_status' => 'approved',
                'manager_approved_at' => $now,
                'manager_notes' => $manualNote,
                'gm_name' => $requiresGm ? $manualLabel : null,
                'gm_status' => $requiresGm ? 'approved' : null,
                'gm_approved_at' => $requiresGm ? $now : null,
                'gm_notes' => $requiresGm ? $manualNote : null,
                'hrbp_nik' => $actorKaryawan?->nik ?? $actor->username,
                'hrbp_name' => $actorName,
                'hrbp_status' => 'approved',
                'hrbp_approved_at' => $now,
                'hrbp_notes' => $payload['hrd_notes'] ?: $manualNote,
            ]);

            $recruitmentRequest = RecruitmentRequest::query()->create($createData);
        } else {
            $vacancyId = null;
            if (($payload['vacancy_link_mode'] ?? 'none') === 'existing' && ! empty($payload['vacancy_id'])) {
                $vacancyId = (int) $payload['vacancy_id'];
            }

            $createData = array_merge($createData, [
                'status' => 'pending',
                'hiring_status' => 'pending',
                'start_date' => null,
                'finished_date' => null,
                'vacancy_id' => $vacancyId,
            ]);

            $recruitmentRequest = RecruitmentRequest::query()->create($createData);
            app(RecruitmentRequestApprovalService::class)->initiateApproval($recruitmentRequest);
        }

        app(HrdAuditLogService::class)->record(
            $request,
            'RecruitmentRequest',
            'created_manual',
            "Recruitment Request #{$recruitmentRequest->id} ({$recruitmentRequest->title}) created manually by HR ({$inputMode})",
            null,
            $recruitmentRequest->fresh(),
            RecruitmentRequest::class,
            $recruitmentRequest->id,
            ['input_mode' => $inputMode]
        );

        $responseMessage = $inputMode === 'manual_record'
            ? 'Pengajuan manpower manual berhasil dicatat.'
            : 'Pengajuan manpower berhasil dibuat dan notifikasi approval telah dikirim.';

        return response()->json([
            'message' => $responseMessage,
            'data' => $recruitmentRequest->fresh(['requester', 'vacancy', 'replacedEmployee', 'directReport', 'supervisor', 'manager', 'gm', 'hrbp', 'picHiring']),
        ], 201);
    }

    public function decide(Request $request, RecruitmentRequest $recruitmentRequest): JsonResponse
    {
        $payload = $request->validate([
            'status' => ['required', 'in:approved,rejected'],
            'hrd_notes' => ['nullable', 'string'],
            'vacancy_link_mode' => ['nullable', 'in:none,existing,new'],
            'vacancy_id' => ['nullable', 'exists:recruitment_vacancies,id'],
            'pic_hiring_nik' => ['nullable', 'string'],
            'start_date' => ['nullable', 'date'],
            'finished_date' => ['nullable', 'date'],
            'hiring_status' => ['nullable', 'in:pending,accepted,rejected,ongoing,hired,canceled'],
        ]);

        $beforeAudit = app(HrdAuditLogService::class)->snapshot($recruitmentRequest);

        $updateData = [
            'status' => $payload['status'],
            'hrd_notes' => $payload['hrd_notes'] ?? null,
            'hiring_status' => $payload['hiring_status'] ?? ($payload['status'] === 'approved' ? 'accepted' : 'rejected'),
        ];

        if (! empty($payload['pic_hiring_nik'])) {
            $pic = Karyawan::where('nik', $payload['pic_hiring_nik'])->first();
            $updateData['pic_hiring_nik'] = $payload['pic_hiring_nik'];
            $updateData['pic_hiring_name'] = $pic?->nama_karyawan;
        }

        if (isset($payload['start_date'])) {
            $updateData['start_date'] = $payload['start_date'];
        }
        if (isset($payload['finished_date'])) {
            $updateData['finished_date'] = $payload['finished_date'];
        }

        if ($payload['status'] === 'approved') {
            $actor = $request->user();
            $actorKaryawan = Karyawan::where('nik', $actor->username)->first();

            $updateData['hrbp_nik'] = $actorKaryawan?->nik ?? $actor->username;
            $updateData['hrbp_name'] = $actorKaryawan?->nama_karyawan ?: $actor->name;
            $updateData['hrbp_status'] = 'approved';
            $updateData['hrbp_approved_at'] = now();
            $updateData['approval_step'] = 'completed';
            $updateData['start_date'] = ! empty($payload['start_date'])
                ? $payload['start_date']
                : now()->toDateString();

            $mode = $payload['vacancy_link_mode'] ?? 'none';
            if ($mode === 'new') {
                $vacancy = $this->createVacancyFromData($recruitmentRequest->toArray(), 'open');
                $updateData['vacancy_id'] = $vacancy->id;
            } elseif ($mode === 'existing' && ! empty($payload['vacancy_id'])) {
                $updateData['vacancy_id'] = $payload['vacancy_id'];
            }
        } else {
            $updateData['approval_step'] = 'rejected';
        }

        $recruitmentRequest->update($updateData);

        if ($payload['status'] === 'approved') {
            app(RecruitmentRequestApprovalService::class)->notifyFinalApproved(
                $recruitmentRequest->fresh(),
                $request->user()->username
            );
        } else {
            app(RecruitmentRequestApprovalService::class)->reject($recruitmentRequest, $request->user()->username, $payload['hrd_notes'] ?? null);
        }

        app(HrdAuditLogService::class)->record(
            $request,
            'RecruitmentRequest',
            'decided',
            "Recruitment Request #{$recruitmentRequest->id} decided as {$recruitmentRequest->status}",
            $beforeAudit,
            $recruitmentRequest->fresh(),
            RecruitmentRequest::class,
            $recruitmentRequest->id
        );

        return response()->json([
            'message' => 'Keputusan pengajuan rekrutmen berhasil disimpan.',
            'data' => $recruitmentRequest->fresh(['requester', 'vacancy', 'replacedEmployee', 'directReport', 'picHiring']),
        ]);
    }

    public function updateHiring(Request $request, RecruitmentRequest $recruitmentRequest): JsonResponse
    {
        $payload = $request->validate([
            'hiring_status' => ['required', 'in:pending,accepted,rejected,ongoing,hired,canceled'],
            'pic_hiring_nik' => ['nullable', 'string'],
            'start_date' => ['nullable', 'date'],
            'finished_date' => ['nullable', 'date'],
            'hrd_notes' => ['nullable', 'string'],
            'vacancy_link_mode' => ['nullable', 'in:none,existing,new'],
            'vacancy_id' => ['nullable', 'exists:recruitment_vacancies,id'],
        ]);

        $beforeAudit = app(HrdAuditLogService::class)->snapshot($recruitmentRequest);

        $updateData = [
            'hiring_status' => $payload['hiring_status'],
            'start_date' => $payload['start_date'] ?? $recruitmentRequest->start_date,
            'finished_date' => $payload['finished_date'] ?? $recruitmentRequest->finished_date,
            'hrd_notes' => $payload['hrd_notes'] ?? $recruitmentRequest->hrd_notes,
        ];

        if (! empty($payload['vacancy_link_mode'])) {
            if ($payload['vacancy_link_mode'] === 'new') {
                $vacancy = $this->createVacancyFromData($recruitmentRequest->toArray(), 'open');
                $updateData['vacancy_id'] = $vacancy->id;
            } elseif ($payload['vacancy_link_mode'] === 'existing' && ! empty($payload['vacancy_id'])) {
                $updateData['vacancy_id'] = $payload['vacancy_id'];
            }
        }

        if (array_key_exists('pic_hiring_nik', $payload)) {
            if (! empty($payload['pic_hiring_nik'])) {
                $pic = Karyawan::where('nik', $payload['pic_hiring_nik'])->first();
                $updateData['pic_hiring_nik'] = $payload['pic_hiring_nik'];
                $updateData['pic_hiring_name'] = $pic?->nama_karyawan;
            } else {
                $updateData['pic_hiring_nik'] = null;
                $updateData['pic_hiring_name'] = null;
            }
        }

        if ($payload['hiring_status'] === 'hired' && empty($updateData['finished_date'])) {
            $updateData['finished_date'] = now()->toDateString();
        }

        $recruitmentRequest->update($updateData);

        app(HrdAuditLogService::class)->record(
            $request,
            'RecruitmentRequest',
            'updated_hiring',
            "Recruitment Request #{$recruitmentRequest->id} hiring status updated to {$recruitmentRequest->hiring_status}",
            $beforeAudit,
            $recruitmentRequest->fresh(),
            RecruitmentRequest::class,
            $recruitmentRequest->id
        );

        return response()->json([
            'message' => 'Status operasional rekrutmen berhasil diperbarui.',
            'data' => $recruitmentRequest->fresh(['requester', 'vacancy', 'replacedEmployee', 'directReport', 'picHiring']),
        ]);
    }

    private function createVacancyFromData(array $source, string $status = 'open'): RecruitmentVacancy
    {
        $title = trim((string) ($source['title'] ?? ''));
        $level = trim((string) ($source['position_level'] ?? ''));
        $vacancyData = [
            'title' => $title,
            'department' => $source['department'] ?? null,
            'unit' => $source['unit'] ?? null,
            'status' => $status,
        ];

        if (Schema::hasColumn('recruitment_vacancies', 'position')) {
            $vacancyData['position'] = $level !== '' ? "{$level} {$title}" : $title;
        }
        if (Schema::hasColumn('recruitment_vacancies', 'responsibilities') && ! empty($source['jobdesc'])) {
            $vacancyData['responsibilities'] = $source['jobdesc'];
        }
        if (Schema::hasColumn('recruitment_vacancies', 'requirements') && ! empty($source['job_requirement'])) {
            $vacancyData['requirements'] = $source['job_requirement'];
        }
        if (Schema::hasColumn('recruitment_vacancies', 'description') && ! empty($source['description'])) {
            $vacancyData['description'] = $source['description'];
        }
        if (Schema::hasColumn('recruitment_vacancies', 'hire_type') && ! empty($source['hiring_type'])) {
            $vacancyData['hire_type'] = $source['hiring_type'] === 'replacement' ? 'replacement' : 'new_hire';
        }
        if (Schema::hasColumn('recruitment_vacancies', 'replaced_employee_nik') && ! empty($source['replaced_employee_nik'])) {
            $vacancyData['replaced_employee_nik'] = $source['replaced_employee_nik'];
        }
        if (Schema::hasColumn('recruitment_vacancies', 'replaced_employee_name') && ! empty($source['replaced_employee_name'])) {
            $vacancyData['replaced_employee_name'] = $source['replaced_employee_name'];
        }
        if (Schema::hasColumn('recruitment_vacancies', 'supervisor_nik') && ! empty($source['direct_report_nik'])) {
            $vacancyData['supervisor_nik'] = $source['direct_report_nik'];
        }
        if (Schema::hasColumn('recruitment_vacancies', 'supervisor_name') && ! empty($source['direct_report_name'])) {
            $vacancyData['supervisor_name'] = $source['direct_report_name'];
        }

        return RecruitmentVacancy::query()->create($vacancyData);
    }
}
