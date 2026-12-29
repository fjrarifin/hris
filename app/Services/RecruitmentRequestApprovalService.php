<?php

namespace App\Services;

use App\Http\Services\WhatsAppService;
use App\Models\Karyawan;
use App\Models\RecruitmentRequest;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class RecruitmentRequestApprovalService
{
    public function __construct(private readonly WhatsAppService $whatsAppService) {}

    public function initiateApproval(RecruitmentRequest $request): void
    {
        $requester = Karyawan::where('nik', $request->requester_nik)->first();

        // 1. Resolve Direct Supervisor (Atasan Langsung)
        $supervisor = $requester?->atasan_langsung_nik
            ? Karyawan::where('nik', $requester->atasan_langsung_nik)->first()
            : null;

        // 2. Resolve Department Manager
        $manager = Karyawan::where('departement', $request->department)
            ->where(function ($q) {
                $q->where('posisi_title', 'like', '%Manager%')
                    ->where('posisi_title', 'not like', '%Asst%')
                    ->where('posisi_title', 'not like', '%GM%');
            })
            ->first();

        if (! $manager && $requester?->atasan_tidak_langsung_nik) {
            $manager = Karyawan::where('nik', $requester->atasan_tidak_langsung_nik)->first();
        }

        if (! $manager && $supervisor) {
            $manager = $supervisor;
        }

        // 3. Resolve GM
        $gm = Karyawan::where(function ($q) {
            $q->where('posisi_title', 'like', '%GM%')
                ->orWhere('posisi_title', 'like', '%General Manager%');
        })->first();

        // 4. Resolve HRBP Manager
        $hrbp = Karyawan::where('departement', 'HRBP')
            ->where(function ($q) {
                $q->where('posisi_title', 'like', '%Manager%')
                    ->where('posisi_title', 'not like', '%Asst%');
            })
            ->first();

        $token = (string) Str::uuid();
        $expiresAt = now()->addHours((int) config('services.public_approval.expires_hours', 72));

        $isRequesterManager = $manager && $requester && $requester->nik === $manager->nik;
        $needsSupervisorStep = $supervisor
            && (! $requester || $supervisor->nik !== $requester->nik)
            && (! $manager || $supervisor->nik !== $manager->nik)
            && (! $hrbp || $supervisor->nik !== $hrbp->nik)
            && ! $isRequesterManager;

        $updateData = [
            'supervisor_nik' => $needsSupervisorStep ? $supervisor->nik : null,
            'supervisor_name' => $needsSupervisorStep ? $supervisor->nama_karyawan : null,
            'supervisor_status' => $needsSupervisorStep ? 'pending' : null,
            'manager_nik' => $manager?->nik,
            'manager_name' => $manager?->nama_karyawan,
            'gm_nik' => $gm?->nik,
            'gm_name' => $gm?->nama_karyawan,
            'hrbp_nik' => $hrbp?->nik,
            'hrbp_name' => $hrbp?->nama_karyawan,
            'approval_token' => $token,
            'approval_token_expires_at' => $expiresAt,
            'hiring_status' => 'pending',
        ];

        if ($needsSupervisorStep) {
            $updateData['approval_step'] = 'supervisor';
            $updateData['manager_status'] = 'pending';
            if ($request->requires_gm) {
                $updateData['gm_status'] = 'pending';
            }
        } elseif ($isRequesterManager) {
            $updateData['manager_status'] = 'approved';
            $updateData['manager_approved_at'] = now();
            $updateData['manager_notes'] = 'Disetujui otomatis oleh pengaju (Manager Departemen)';

            if ($request->requires_gm && $gm) {
                $updateData['approval_step'] = 'gm';
                $updateData['gm_status'] = 'pending';
            } else {
                $updateData['approval_step'] = 'hrbp';
                $updateData['hrbp_status'] = 'pending';
            }
        } else {
            $updateData['approval_step'] = 'manager';
            $updateData['manager_status'] = 'pending';
            if ($request->requires_gm) {
                $updateData['gm_status'] = 'pending';
            }
        }

        $request->update($updateData);

        // Notify active step approver
        $this->notifyCurrentApprover($request->fresh());
    }

    public function approve(RecruitmentRequest $request, ?string $approverNik = null, ?string $notes = null): bool
    {
        $step = $request->approval_step;

        if ($step === 'supervisor') {
            $request->supervisor_status = 'approved';
            $request->supervisor_approved_at = now();
            $request->supervisor_notes = $notes ?: $request->supervisor_notes;
            if ($approverNik) {
                $request->supervisor_nik = $approverNik;
                $approverKaryawan = Karyawan::where('nik', $approverNik)->first();
                if ($approverKaryawan) {
                    $request->supervisor_name = $approverKaryawan->nama_karyawan;
                }
            }

            if ($request->manager_nik) {
                $request->approval_step = 'manager';
            } elseif ($request->requires_gm && $request->gm_nik) {
                $request->approval_step = 'gm';
            } else {
                $request->approval_step = 'hrbp';
            }

            $request->approval_token = (string) Str::uuid();
            $request->approval_token_expires_at = now()->addHours((int) config('services.public_approval.expires_hours', 72));
            $request->save();

            $this->notifyCurrentApprover($request);

            return true;
        }

        if ($step === 'manager') {
            $request->manager_status = 'approved';
            $request->manager_approved_at = now();
            $request->manager_notes = $notes ?: $request->manager_notes;
            if ($approverNik) {
                $request->manager_nik = $approverNik;
                $approverKaryawan = Karyawan::where('nik', $approverNik)->first();
                if ($approverKaryawan) {
                    $request->manager_name = $approverKaryawan->nama_karyawan;
                }
            }

            if ($request->requires_gm && $request->gm_nik) {
                $request->approval_step = 'gm';
                $request->approval_token = (string) Str::uuid();
                $request->approval_token_expires_at = now()->addHours((int) config('services.public_approval.expires_hours', 72));
                $request->save();

                $this->notifyCurrentApprover($request);

                return true;
            }

            // Move to HRBP
            $request->approval_step = 'hrbp';
            $request->approval_token = (string) Str::uuid();
            $request->approval_token_expires_at = now()->addHours((int) config('services.public_approval.expires_hours', 72));
            $request->save();

            $this->notifyCurrentApprover($request);

            return true;
        }

        if ($step === 'gm') {
            $request->gm_status = 'approved';
            $request->gm_approved_at = now();
            $request->gm_notes = $notes ?: $request->gm_notes;
            if ($approverNik) {
                $request->gm_nik = $approverNik;
                $approverKaryawan = Karyawan::where('nik', $approverNik)->first();
                if ($approverKaryawan) {
                    $request->gm_name = $approverKaryawan->nama_karyawan;
                }
            }

            // Move to HRBP
            $request->approval_step = 'hrbp';
            $request->approval_token = (string) Str::uuid();
            $request->approval_token_expires_at = now()->addHours((int) config('services.public_approval.expires_hours', 72));
            $request->save();

            $this->notifyCurrentApprover($request);

            return true;
        }

        if ($step === 'hrbp') {
            $request->hrbp_status = 'approved';
            $request->hrbp_approved_at = now();
            $request->hrbp_notes = $notes ?: $request->hrbp_notes;
            if ($approverNik) {
                $request->hrbp_nik = $approverNik;
                $approverKaryawan = Karyawan::where('nik', $approverNik)->first();
                if ($approverKaryawan) {
                    $request->hrbp_name = $approverKaryawan->nama_karyawan;
                }
            }

            // Final approval complete! Hiring start date begins on approval completion date.
            $request->approval_step = 'completed';
            $request->status = 'approved';
            $request->hiring_status = 'accepted';
            $request->start_date = now()->toDateString();
            $request->approval_token = null;
            $request->approval_token_expires_at = null;
            $request->save();

            $this->notifyFinalApproved($request);

            return true;
        }

        return false;
    }

    public function reject(RecruitmentRequest $request, ?string $approverNik = null, ?string $notes = null): bool
    {
        $step = $request->approval_step;

        if ($step === 'supervisor') {
            $request->supervisor_status = 'rejected';
            $request->supervisor_notes = $notes;
        } elseif ($step === 'manager') {
            $request->manager_status = 'rejected';
            $request->manager_notes = $notes;
        } elseif ($step === 'gm') {
            $request->gm_status = 'rejected';
            $request->gm_notes = $notes;
        } elseif ($step === 'hrbp') {
            $request->hrbp_status = 'rejected';
            $request->hrbp_notes = $notes;
        }

        $request->approval_step = 'rejected';
        $request->status = 'rejected';
        $request->hiring_status = 'rejected';
        $request->hrd_notes = $notes ?: $request->hrd_notes;
        $request->approval_token = null;
        $request->approval_token_expires_at = null;
        $request->save();

        $this->notifyRequesterFinalDecision($request, 'rejected', $notes);

        return true;
    }

    public function notifyFinalApproved(RecruitmentRequest $request, ?string $excludeRecruiterNik = null): void
    {
        $this->notifyRequesterFinalDecision($request, 'approved');
        $this->notifyRecruitmentTeam($request, $excludeRecruiterNik);
    }

    public function notifyCurrentApprover(RecruitmentRequest $request): void
    {
        $step = $request->approval_step;
        $targetKaryawan = null;
        $roleTitle = '';

        if ($step === 'supervisor') {
            $targetKaryawan = Karyawan::where('nik', $request->supervisor_nik)->first();
            $roleTitle = 'Atasan Langsung';
        } elseif ($step === 'manager') {
            $targetKaryawan = Karyawan::where('nik', $request->manager_nik)->first();
            $roleTitle = 'Manager Departemen '.$request->department;
        } elseif ($step === 'gm') {
            $targetKaryawan = Karyawan::where('nik', $request->gm_nik)->first();
            $roleTitle = 'General Manager';
        } elseif ($step === 'hrbp') {
            $targetKaryawan = Karyawan::where('nik', $request->hrbp_nik)->first();
            $roleTitle = 'Manager HRBP';
        }

        if (! $targetKaryawan || ! $targetKaryawan->no_hp) {
            Log::warning("Recruitment Request WA skipped: approver phone missing for step {$step}", [
                'request_id' => $request->id,
                'target_nik' => $targetKaryawan?->nik,
            ]);

            return;
        }

        $link = config('services.frontend.base_url').'/approval/'.$request->approval_token;

        $message = $this->buildApprovalMessage($request, $targetKaryawan, $roleTitle, $link);
        $this->whatsAppService->sendMessage($targetKaryawan->no_hp, $message);
    }

    public function notifyRecruitmentTeam(RecruitmentRequest $request, ?string $excludeNik = null): void
    {
        $recipients = $this->resolveRecruitmentRecipients($request, $excludeNik);

        if ($recipients === []) {
            Log::warning('Recruitment Request final WA notification skipped: no recruitment recipient phone found', [
                'request_id' => $request->id,
            ]);

            return;
        }

        foreach ($recipients as $recipient) {
            $message = $this->buildRecruitmentReadyMessage($request, $recipient['name']);
            $this->whatsAppService->sendMessage($recipient['phone'], $message);
        }
    }

    /**
     * @return array<int, array{name: string, phone: string}>
     */
    private function resolveRecruitmentRecipients(RecruitmentRequest $request, ?string $excludeNik = null): array
    {
        $seenPhones = [];
        $recipients = [];

        $addRecipient = function (string $name, ?string $phone) use (&$seenPhones, &$recipients): void {
            $rawPhone = trim((string) $phone);
            $normalized = preg_replace('/\D+/', '', $rawPhone);
            if ($normalized === '' || isset($seenPhones[$normalized])) {
                return;
            }
            $seenPhones[$normalized] = true;
            $recipients[] = [
                'name' => $name !== '' ? $name : 'Tim Recruitment',
                'phone' => $rawPhone,
            ];
        };

        $configuredNiks = array_values(array_filter(array_map(
            fn ($value) => trim((string) $value),
            explode(',', (string) config('services.whatsapp.recruitment_notify_niks', ''))
        )));

        if ($configuredNiks !== []) {
            Karyawan::query()
                ->whereIn('nik', $configuredNiks)
                ->whereNotNull('no_hp')
                ->get()
                ->each(function (Karyawan $emp) use ($excludeNik, $addRecipient): void {
                    if ($excludeNik && $emp->nik === $excludeNik) {
                        return;
                    }
                    $addRecipient($emp->nama_karyawan, $emp->no_hp);
                });
        }

        $configuredPhones = array_values(array_filter(array_map(
            fn ($value) => trim((string) $value),
            explode(',', (string) config('services.whatsapp.recruitment_notify_phones', ''))
        )));

        foreach ($configuredPhones as $phone) {
            $addRecipient('Tim Recruitment', $phone);
        }

        if (! empty($request->pic_hiring_nik) && $request->pic_hiring_nik !== $excludeNik) {
            $pic = Karyawan::where('nik', $request->pic_hiring_nik)->first();
            if ($pic && $pic->no_hp) {
                $addRecipient($pic->nama_karyawan, $pic->no_hp);
            }
        }

        // Dynamic lookup when no explicit .env override is configured
        if ($configuredNiks === [] && $configuredPhones === []) {
            $recruitmentStaff = Karyawan::query()
                ->whereNotNull('no_hp')
                ->where('no_hp', '<>', '')
                ->where(function ($q): void {
                    $q->where('nama_karyawan', 'like', '%Amalia%')
                        ->orWhere('nama_karyawan', 'like', '%Nury%')
                        ->orWhere('nama_karyawan', 'like', '%Irgi%')
                        ->orWhere('posisi_title', 'like', '%Recruit%')
                        ->orWhere('jabatan', 'like', '%Recruit%')
                        ->orWhere('posisi_title', 'like', '%Talent%')
                        ->orWhere('jabatan', 'like', '%Talent%');
                })
                ->get();

            if ($recruitmentStaff->isEmpty()) {
                $recruitmentStaff = Karyawan::query()
                    ->where('departement', 'HRBP')
                    ->whereNotNull('no_hp')
                    ->where('no_hp', '<>', '')
                    ->when($request->hrbp_nik, fn ($q) => $q->where('nik', '<>', $request->hrbp_nik))
                    ->get();
            }

            foreach ($recruitmentStaff as $staff) {
                if ($excludeNik && $staff->nik === $excludeNik) {
                    continue;
                }
                if ($staff->nik === $request->requester_nik) {
                    continue;
                }
                $addRecipient($staff->nama_karyawan, $staff->no_hp);
            }
        }

        return $recipients;
    }

    private function formatRequesterPosition(?Karyawan $requester): ?string
    {
        if (! $requester) {
            return null;
        }

        $titleParts = array_filter([
            trim((string) ($requester->posisi_level ?? '')),
            trim((string) ($requester->posisi_title ?: $requester->jabatan ?: '')),
        ]);
        $title = implode(' ', $titleParts);

        $orgParts = array_filter([
            trim((string) ($requester->departement ?? '')),
            trim((string) ($requester->unit ?? '')),
        ]);
        $org = implode(' / ', $orgParts);

        if ($title !== '' && $org !== '') {
            return "{$title} - {$org}";
        }

        return $title !== '' ? $title : ($org !== '' ? $org : null);
    }

    private function notifyRequesterFinalDecision(RecruitmentRequest $request, string $decision, ?string $notes = null): void
    {
        $requester = Karyawan::where('nik', $request->requester_nik)->first();
        if (! $requester || ! $requester->no_hp) {
            return;
        }

        $isApproved = $decision === 'approved';
        $statusText = $isApproved ? '✅ *DISETUJUI (ACCEPTED)*' : '❌ *DITOLAK (REJECTED)*';

        $msg = "━━━━━━━━━━━━━━━━━━━━━━━\n";
        $msg .= "🏢 *HomPim Play - Status Manpower Request*\n";
        $msg .= "━━━━━━━━━━━━━━━━━━━━━━━\n";
        $msg .= "Yth. {$requester->nama_karyawan},\n\n";
        $msg .= "Pengajuan Rekrutmen (Manpower Request) Anda telah selesai ditinjau dengan hasil: {$statusText}\n\n";
        $positionLabel = $request->position_level
            ? "{$request->title} ({$request->position_level})"
            : $request->title;
        $msg .= "📋 *Posisi*        : {$positionLabel}\n";
        $msg .= "🏢 *Departemen*    : {$request->department} / {$request->unit}\n";
        $msg .= "👥 *Jumlah*        : {$request->quantity} Orang\n";
        $msg .= "📄 *Status Kerja*  : ".strtoupper((string) $request->employment_status)."\n";
        $msg .= '🔄 *Jenis Hiring*  : '.($request->hiring_type === 'replacement' ? 'Replacement' : 'New Hiring')."\n";

        if (! $isApproved && $notes) {
            $msg .= "📝 *Catatan*       : {$notes}\n";
        } elseif ($isApproved) {
            $startDateText = $request->start_date
                ? Carbon::parse($request->start_date)->isoFormat('D MMM YYYY')
                : now()->isoFormat('D MMM YYYY');
            $msg .= "📅 *Mulai Hiring*  : {$startDateText}\n";
            $msg .= "\nPermohonan Anda akan segera diproses oleh Tim Rekrutmen HR. Anda dapat memantau progresnya di menu Pengajuan Rekrutmen.\n";
        }

        $msg .= "━━━━━━━━━━━━━━━━━━━━━━━\n";
        $msg .= '_Pesan otomatis sistem HRIS HomPim Play._';

        $this->whatsAppService->sendMessage($requester->no_hp, $msg);
    }

    private function buildApprovalMessage(RecruitmentRequest $request, Karyawan $approver, string $roleTitle, string $link): string
    {
        $requester = Karyawan::where('nik', $request->requester_nik)->first();
        $requesterName = $requester ? $requester->nama_karyawan : $request->requester_nik;
        $requesterPosition = $this->formatRequesterPosition($requester);

        $hiringTypeText = $request->hiring_type === 'replacement' ? 'Replacement (Penggantian)' : 'New Hiring (Penambahan)';
        $contractText = strtoupper((string) ($request->employment_status ?: 'PKWT'));
        $requestDate = $request->request_date
            ? Carbon::parse($request->request_date)->isoFormat('D MMM YYYY')
            : ($request->created_at ? Carbon::parse($request->created_at)->isoFormat('D MMM YYYY') : now()->isoFormat('D MMM YYYY'));

        $subordinatesCount = is_array($request->subordinates) ? count($request->subordinates) : 0;
        $subordinateText = '-';
        if ($subordinatesCount > 0) {
            $names = array_map(function ($sub) {
                return is_array($sub) ? ($sub['nama_karyawan'] ?? $sub['nama'] ?? '') : (string) $sub;
            }, $request->subordinates);
            $subordinateText = implode(', ', array_filter($names));
        }

        $msg = "━━━━━━━━━━━━━━━━━━━━━━━\n";
        $msg .= "🏢 *HomPim Play - Manpower Request Approval*\n";
        $msg .= "━━━━━━━━━━━━━━━━━━━━━━━\n";
        $msg .= "Yth. Bapak/Ibu *{$approver->nama_karyawan}* ({$roleTitle}),\n\n";
        $msg .= "Terdapat *Pengajuan Rekrutmen (Manpower Request)* baru yang memerlukan persetujuan Anda:\n\n";
        $msg .= "👤 *Diajukan Oleh*    : {$requesterName}\n";
        if ($requesterPosition) {
            $msg .= "💼 *Posisi Pengaju*   : {$requesterPosition}\n";
        }
        $msg .= "📋 *Posisi (Title)*   : *{$request->title}*\n";
        if ($request->position_level) {
            $msg .= "🎖️ *Level*            : {$request->position_level}\n";
        }
        $msg .= "🏢 *Departemen / Unit* : {$request->department} - {$request->unit}\n";
        $msg .= "👥 *Jumlah Dibutuhkan*: {$request->quantity} Orang\n";
        $msg .= "📄 *Status Kontrak*   : {$contractText}\n";
        $msg .= "🔄 *Jenis Hiring*     : {$hiringTypeText}\n";

        if ($request->hiring_type === 'replacement') {
            $msg .= "👤 *Menggantikan*     : {$request->replaced_employee_name} ({$request->replaced_employee_position})\n";
        }

        if ($request->direct_report_name) {
            $msg .= "🎯 *Direct Report*    : {$request->direct_report_name}\n";
        }

        if ($subordinateText !== '-') {
            $msg .= "👥 *Subordinate*      : {$subordinateText}\n";
        }

        $msg .= "📅 *Tanggal Pengajuan*: {$requestDate}\n";

        if ($request->description) {
            $msg .= "\n📝 *Alasan Kebutuhan* :\n{$request->description}\n";
        }

        if ($request->jobdesc) {
            $msg .= "\n📌 *Jobdesc* :\n{$request->jobdesc}\n";
        }

        if ($request->job_requirement) {
            $msg .= "\n✅ *Job Requirement* :\n{$request->job_requirement}\n";
        }

        $msg .= "\nMohon segera ditinjau dan berikan keputusan melalui tautan berikut:\n";
        $msg .= "👇\n";
        $msg .= "{$link}\n\n";
        $msg .= "━━━━━━━━━━━━━━━━━━━━━━━\n";
        $msg .= '_Link ini berlaku selama '.config('services.public_approval.expires_hours', 72)." jam._\n";
        $msg .= '_Pesan otomatis sistem HRIS HomPim Play._';

        return $msg;
    }

    private function buildRecruitmentReadyMessage(RecruitmentRequest $request, string $recipientName): string
    {
        $requester = Karyawan::where('nik', $request->requester_nik)->first();
        $requesterName = $requester ? $requester->nama_karyawan : $request->requester_nik;
        $requesterPosition = $this->formatRequesterPosition($requester);

        $hiringTypeText = $request->hiring_type === 'replacement' ? 'Replacement (Penggantian)' : 'New Hiring (Penambahan)';
        $contractText = strtoupper((string) ($request->employment_status ?: 'PKWT'));
        $startDate = $request->start_date
            ? Carbon::parse($request->start_date)->isoFormat('D MMM YYYY')
            : now()->isoFormat('D MMM YYYY');
        $portalUrl = rtrim((string) config('services.frontend.base_url'), '/').'/hr/recruitment/requests';

        $approvalTrail = [];
        if ($request->supervisor_name && $request->supervisor_status === 'approved') {
            $approvalTrail[] = "• Atasan Langsung: {$request->supervisor_name}";
        }
        if ($request->manager_name && $request->manager_status === 'approved') {
            $approvalTrail[] = "• Manager Dept: {$request->manager_name}";
        }
        if ($request->requires_gm && $request->gm_name && $request->gm_status === 'approved') {
            $approvalTrail[] = "• General Manager: {$request->gm_name}";
        }
        if ($request->hrbp_name && $request->hrbp_status === 'approved') {
            $approvalTrail[] = "• Manager HRBP / HRD: {$request->hrbp_name}";
        }

        $msg = "━━━━━━━━━━━━━━━━━━━━━━━\n";
        $msg .= "✅ *HomPim Play - Manpower Request Siap Diproses*\n";
        $msg .= "━━━━━━━━━━━━━━━━━━━━━━━\n";
        $msg .= "Halo *{$recipientName}*,\n\n";
        $msg .= "Pengajuan Rekrutmen berikut telah *DISETUJUI PENUH* dan siap ditindaklanjuti:\n\n";
        $msg .= "👤 *Diajukan Oleh*    : {$requesterName}\n";
        if ($requesterPosition) {
            $msg .= "💼 *Posisi Pengaju*   : {$requesterPosition}\n";
        }
        $msg .= "📋 *Posisi (Title)*   : *{$request->title}*\n";
        if ($request->position_level) {
            $msg .= "🎖️ *Level*            : {$request->position_level}\n";
        }
        $msg .= "🏢 *Departemen / Unit* : {$request->department} - {$request->unit}\n";
        $msg .= "👥 *Jumlah Dibutuhkan*: {$request->quantity} Orang\n";
        $msg .= "📄 *Status Kontrak*   : {$contractText}\n";
        $msg .= "🔄 *Jenis Hiring*     : {$hiringTypeText}\n";
        if ($request->hiring_type === 'replacement') {
            $msg .= "👤 *Menggantikan*     : {$request->replaced_employee_name} ({$request->replaced_employee_position})\n";
        }
        if ($request->direct_report_name) {
            $msg .= "🎯 *Direct Report*    : {$request->direct_report_name}\n";
        }
        $msg .= "📅 *Tanggal Mulai Hiring*: {$startDate}\n";

        if ($approvalTrail !== []) {
            $msg .= "\n✔️ *Disetujui Oleh* :\n".implode("\n", $approvalTrail)."\n";
        }

        if ($request->description) {
            $msg .= "\n📝 *Alasan Kebutuhan* :\n{$request->description}\n";
        }

        if ($request->jobdesc) {
            $msg .= "\n📌 *Jobdesc* :\n{$request->jobdesc}\n";
        }

        if ($request->job_requirement) {
            $msg .= "\n✅ *Job Requirement* :\n{$request->job_requirement}\n";
        }

        $msg .= "\nSilakan buka menu *Persetujuan Lowongan* untuk proses hiring & link lowongan:\n";
        $msg .= "{$portalUrl}\n\n";
        $msg .= "━━━━━━━━━━━━━━━━━━━━━━━\n";
        $msg .= '_Pesan otomatis sistem HRIS HomPim Play._';

        return $msg;
    }
}
