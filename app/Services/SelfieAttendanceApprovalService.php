<?php

namespace App\Services;

use App\Http\Services\WhatsAppService;
use App\Models\FingerspotAttendanceLog;
use App\Models\Karyawan;
use App\Models\SelfieAttendanceRequest;
use App\Models\User;
use App\Notifications\ApprovalReminderNotification;
use App\Notifications\ApprovalRequestNotification;
use App\Notifications\RequestStatusNotification;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SelfieAttendanceApprovalService
{
    public function __construct(
        private readonly AttendanceLogEvidenceService $evidenceService,
        private readonly WhatsAppService $whatsAppService
    ) {}

    public function createPendingRequest(User $user, Karyawan $employee, array $data): SelfieAttendanceRequest
    {
        $supervisorNik = trim((string) ($employee->atasan_langsung_nik ?? ''));
        $supervisor = $supervisorNik !== ''
            ? Karyawan::query()->where('nik', $supervisorNik)->first()
            : null;

        if (! $supervisor) {
            throw ValidationException::withMessages([
                'supervisor' => ['Atasan langsung belum terdaftar untuk akun Anda. Hubungi HRD untuk melengkapi data atasan langsung.'],
            ]);
        }

        $latitude = (float) $data['latitude'];
        $longitude = (float) $data['longitude'];
        $geocode = $this->evidenceService->reverseGeocodeCoordinates($latitude, $longitude);
        $locationAddress = $geocode['short_address'] ?: $geocode['full_address'];

        $expiresHours = max(1, (int) config('services.public_approval.expires_hours', 72));
        $scanDate = $data['scan_date'] instanceof Carbon ? $data['scan_date'] : Carbon::parse($data['scan_date']);
        $visitNote = isset($data['visit_note']) && is_string($data['visit_note'])
            ? trim($data['visit_note'])
            : null;
        if ($visitNote === '') {
            $visitNote = null;
        }

        $request = DB::transaction(function () use (
            $user,
            $employee,
            $supervisor,
            $scanDate,
            $data,
            $latitude,
            $longitude,
            $locationAddress,
            $visitNote,
            $expiresHours
        ): SelfieAttendanceRequest {
            $record = SelfieAttendanceRequest::query()->create([
                'user_id' => $user->id,
                'karyawan_nik' => $employee->nik,
                'pin' => (string) $employee->pin,
                'supervisor_nik' => $supervisor->nik,
                'scan_date' => $scanDate,
                'attendance_type' => strtolower((string) ($data['attendance_type'] ?? 'masuk')),
                'status_scan' => (string) ($data['status_scan'] ?? '0'),
                'latitude' => $latitude,
                'longitude' => $longitude,
                'distance_meters' => isset($data['distance_meters']) ? round((float) $data['distance_meters'], 2) : null,
                'attendance_radius_required' => (bool) ($data['attendance_radius_required'] ?? false),
                'photo_path' => (string) $data['photo_path'],
                'photo_type' => (string) ($data['photo_type'] ?? 'image/jpeg'),
                'location_address' => $locationAddress,
                'visit_note' => $visitNote,
                'status' => 'pending',
                'approval_token' => Str::random(48),
                'approval_token_expires_at' => now()->addHours($expiresHours),
            ]);

            $record->forceFill([
                'approval_code' => sprintf('SLF-%04d', $record->id),
            ])->save();

            return $record->fresh(['user.karyawan', 'karyawan', 'supervisor']);
        });

        $this->notifyDirectSupervisor($request);

        return $request;
    }

    public function approve(
        SelfieAttendanceRequest $request,
        ?User $approver = null,
        string $via = 'public_link'
    ): FingerspotAttendanceLog {
        [$updatedRequest, $log] = DB::transaction(function () use ($request, $approver, $via): array {
            $locked = SelfieAttendanceRequest::query()
                ->with(['user.karyawan', 'karyawan', 'supervisor'])
                ->lockForUpdate()
                ->findOrFail($request->id);

            if ($locked->status !== 'pending' || $locked->manager_approved_at !== null) {
                throw ValidationException::withMessages([
                    'status' => ['Pengajuan absensi selfie ini sudah diproses sebelumnya.'],
                ]);
            }

            $log = FingerspotAttendanceLog::query()->create([
                'pin' => $locked->pin,
                'scan_date' => $locked->scan_date,
                'verify' => 'selfie',
                'status_scan' => $locked->status_scan,
                'source' => 'mobile',
                'raw_payload' => [
                    'latitude' => (float) $locked->latitude,
                    'longitude' => (float) $locked->longitude,
                    'distance_from_attendance_center_meters' => $locked->distance_meters !== null
                        ? round((float) $locked->distance_meters, 2)
                        : null,
                    'attendance_radius_required' => (bool) $locked->attendance_radius_required,
                    'photo_path' => $locked->photo_path,
                    'photo_type' => $locked->photo_type ?: 'image/jpeg',
                    'attendance_type' => strtolower((string) $locked->attendance_type),
                    'location_address' => $locked->location_address,
                    'visit_note' => $locked->visit_note,
                    'selfie_attendance_request_id' => $locked->id,
                    'approval_code' => $locked->approval_code,
                    'approved_by_nik' => $approver?->username ?? $locked->supervisor_nik,
                    'approved_at' => now()->toIso8601String(),
                    'approved_via' => $via,
                ],
            ]);

            $locked->forceFill([
                'status' => 'approved',
                'manager_approved_at' => now(),
                'manager_approved_by' => $approver?->id,
                'approved_via' => $via,
                'reject_reason' => null,
                'approval_token' => null,
                'approval_token_expires_at' => null,
                'fingerspot_attendance_log_id' => $log->id,
            ])->save();

            return [$locked->fresh(['user.karyawan', 'karyawan', 'supervisor']), $log];
        });

        $this->notifyEmployeeDecision($updatedRequest, 'approved');

        return $log;
    }

    public function reject(
        SelfieAttendanceRequest $request,
        ?User $approver = null,
        ?string $reason = null,
        string $via = 'public_link'
    ): SelfieAttendanceRequest {
        $cleanReason = trim((string) ($reason ?? ''));
        $cleanReason = $cleanReason !== '' ? Str::limit($cleanReason, 500, '') : null;

        $updatedRequest = DB::transaction(function () use ($request, $approver, $cleanReason, $via): SelfieAttendanceRequest {
            $locked = SelfieAttendanceRequest::query()
                ->with(['user.karyawan', 'karyawan', 'supervisor'])
                ->lockForUpdate()
                ->findOrFail($request->id);

            if ($locked->status !== 'pending' || $locked->manager_approved_at !== null) {
                throw ValidationException::withMessages([
                    'status' => ['Pengajuan absensi selfie ini sudah diproses sebelumnya.'],
                ]);
            }

            $locked->forceFill([
                'status' => 'rejected',
                'manager_approved_at' => now(),
                'manager_approved_by' => $approver?->id,
                'approved_via' => $via,
                'reject_reason' => $cleanReason,
                'approval_token' => null,
                'approval_token_expires_at' => null,
            ])->save();

            return $locked->fresh(['user.karyawan', 'karyawan', 'supervisor']);
        });

        $this->notifyEmployeeDecision($updatedRequest, 'rejected');

        return $updatedRequest;
    }

    public function notifyDirectSupervisor(SelfieAttendanceRequest $request): bool
    {
        try {
            $request->loadMissing(['user.karyawan', 'karyawan', 'supervisor']);
            $employee = $request->karyawan ?: $request->user?->karyawan;
            $supervisor = $request->supervisor ?: ($request->supervisor_nik
                ? Karyawan::query()->where('nik', $request->supervisor_nik)->first()
                : null);

            if (! $employee || ! $supervisor) {
                Log::warning('Selfie attendance approval notification skipped: supervisor not found.', [
                    'request_id' => $request->id,
                    'employee_nik' => $request->karyawan_nik,
                    'supervisor_nik' => $request->supervisor_nik,
                ]);

                return false;
            }

            $supervisorUser = User::query()->where('username', $supervisor->nik)->first();
            $message = $this->buildInitialSupervisorMessage($request, $employee, $supervisor);

            if ($supervisorUser) {
                $supervisorUser->notify(new ApprovalRequestNotification($request, 'ABSEN_SELFIE'));

                try {
                    app(HrisWhatsAppAgent::class)->pushNovaProactiveMessage($supervisorUser, $message, 48);
                } catch (\Throwable $e) {
                    Log::warning('Failed pushing Nova proactive message for selfie attendance approval.', [
                        'request_id' => $request->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            if (filled($supervisor->no_hp)) {
                return $this->whatsAppService->sendMessage(
                    $this->normalizePhone((string) $supervisor->no_hp),
                    $message
                );
            }

            return $supervisorUser !== null;
        } catch (\Throwable $e) {
            Log::error('Selfie attendance approval notification failed.', [
                'request_id' => $request->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    public function sendReminder(SelfieAttendanceRequest $request, int $slot = 1): bool
    {
        if ($request->status !== 'pending' || $request->manager_approved_at !== null) {
            return false;
        }

        $cacheKey = 'selfie-approval-reminder:'.$request->id.':'.$slot.':'.now()->toDateString();
        if (! Cache::add($cacheKey, true, now()->addDays(2))) {
            return false;
        }

        try {
            $request->loadMissing(['user.karyawan', 'karyawan', 'supervisor']);
            $employee = $request->karyawan ?: $request->user?->karyawan;
            $supervisor = $request->supervisor ?: ($request->supervisor_nik
                ? Karyawan::query()->where('nik', $request->supervisor_nik)->first()
                : null);

            if (! $employee || ! $supervisor) {
                return false;
            }

            $supervisorUser = User::query()->where('username', $supervisor->nik)->first();
            $message = $this->buildNovaReminderMessage($request, $employee, $supervisor, $slot);

            if ($supervisorUser) {
                $supervisorUser->notify(new ApprovalReminderNotification($request, 'ABSEN_SELFIE', $slot));

                try {
                    app(HrisWhatsAppAgent::class)->pushNovaProactiveMessage($supervisorUser, $message, 48);
                } catch (\Throwable $e) {
                    Log::warning('Failed pushing Nova proactive reminder for selfie attendance.', [
                        'request_id' => $request->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            $sent = false;
            if (filled($supervisor->no_hp)) {
                $sent = $this->whatsAppService->sendMessage(
                    $this->normalizePhone((string) $supervisor->no_hp),
                    $message
                );
            }

            if ($sent || $supervisorUser !== null) {
                $request->forceFill([
                    'reminder_count' => (int) $request->reminder_count + 1,
                    'last_reminded_at' => now(),
                ])->save();

                return true;
            }

            return false;
        } catch (\Throwable $e) {
            Log::error('Selfie attendance reminder failed.', [
                'request_id' => $request->id,
                'slot' => $slot,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    public function publicApprovalUrl(SelfieAttendanceRequest $request): string
    {
        if (! $request->approval_token) {
            return '';
        }

        $baseUrl = trim((string) config('services.public_approval.base_url'));
        if ($baseUrl === '') {
            $baseUrl = (! app()->runningInConsole() && request()?->getSchemeAndHttpHost())
                ? request()->getSchemeAndHttpHost()
                : (config('app.url') ?: 'http://localhost:8000');
        }

        $longUrl = rtrim($baseUrl, '/').'/api/approval/'.$request->approval_token;

        try {
            $expiry = $request->approval_token_expires_at
                ? Carbon::parse($request->approval_token_expires_at)
                : null;

            return app(RecruitmentShortUrlService::class)->shorten($longUrl, $expiry, $baseUrl);
        } catch (\Throwable) {
            return $longUrl;
        }
    }

    public function streamRequestPhoto(SelfieAttendanceRequest $request): StreamedResponse
    {
        $photoPath = ltrim(str_replace('\\', '/', trim((string) $request->photo_path)), '/');

        abort_if(
            $photoPath === ''
            || str_contains($photoPath, '..')
            || ! preg_match('#^selfie-attendance/[A-Za-z0-9_.-]+$#', $photoPath),
            404,
            'Foto selfie tidak ditemukan.'
        );

        foreach (['public', 'local'] as $disk) {
            if (Storage::disk($disk)->exists($photoPath)) {
                return Storage::disk($disk)->response($photoPath, basename($photoPath), [
                    'Cache-Control' => 'private, max-age=3600',
                ]);
            }
        }

        abort(404, 'Foto selfie tidak ditemukan.');
    }

    public function formatDistance(?float $meters): string
    {
        if ($meters === null) {
            return '-';
        }
        if ($meters >= 1000) {
            return number_format($meters / 1000, 2, ',', '.').' km';
        }

        return number_format($meters, 0, ',', '.').' m';
    }

    private function buildInitialSupervisorMessage(
        SelfieAttendanceRequest $request,
        Karyawan $employee,
        Karyawan $supervisor
    ): string {
        $persona = NeoPromptContract::personaName();
        $link = $this->publicApprovalUrl($request);
        $typeLabel = strtolower((string) $request->attendance_type) === 'pulang' ? 'Absen Pulang' : 'Absen Masuk';
        $scanTime = $request->scan_date
            ? $request->scan_date->copy()->locale('id')->translatedFormat('d M Y, H:i').' WIB'
            : '-';
        $locationText = $request->location_address ?: sprintf('%.6f, %.6f', $request->latitude, $request->longitude);
        $distanceText = $this->formatDistance($request->distance_meters);
        $visitNote = $request->visit_note ?: '-';
        $supervisorName = $supervisor->nama_karyawan ?: 'Bapak/Ibu';
        $positionLabel = trim((string) ($employee->jabatan ?: ($employee->posisi_title ?: ($employee->posisi ?: 'Karyawan'))));
        $code = $request->approval_code ?: ('SLF-'.$request->id);
        $mapsUrl = $request->googleMapsUrl() ?: '-';

        return "━━━━━━━━━━━━━━━━━━━━━━━\n"
            ."🏢 *HomPim Play — {$persona}*\n"
            ."━━━━━━━━━━━━━━━━━━━━━━━\n\n"
            ."Halo Bapak/Ibu *{$supervisorName}*,\n\n"
            ."Terdapat *{$typeLabel} Selfie ({$positionLabel})* yang memerlukan persetujuan Anda sebelum masuk ke rekap absensi.\n\n"
            ."🆔 *Kode*      : {$code}\n"
            ."👤 *Karyawan*  : {$employee->nama_karyawan} ({$employee->nik})\n"
            ."📌 *Tipe*      : {$typeLabel}\n"
            ."⏰ *Waktu*     : {$scanTime}\n"
            ."📝 *Catatan Kunjungan*:\n{$visitNote}\n\n"
            ."📍 *Lokasi*    : {$locationText}\n"
            ."📏 *Jarak*     : {$distanceText} dari kantor\n"
            ."🗺️ *Maps*      : {$mapsUrl}\n\n"
            ."Mohon tinjau foto selfie & lokasi, lalu berikan keputusan melalui tautan berikut:\n"
            ."👇\n{$link}\n\n"
            ."_Atau balas chat ini ke {$persona}: *SETUJU {$code}* / *TOLAK {$code} <alasan>*_\n"
            .'━━━━━━━━━━━━━━━━━━━━━━━';
    }

    private function buildNovaReminderMessage(
        SelfieAttendanceRequest $request,
        Karyawan $employee,
        Karyawan $supervisor,
        int $slot
    ): string {
        $persona = NeoPromptContract::personaName();
        $link = $this->publicApprovalUrl($request);
        $typeLabel = strtolower((string) $request->attendance_type) === 'pulang' ? 'Absen Pulang' : 'Absen Masuk';
        $scanTime = $request->scan_date
            ? $request->scan_date->copy()->locale('id')->translatedFormat('d M Y, H:i').' WIB'
            : '-';
        $expiresAt = $request->approval_token_expires_at
            ? Carbon::parse($request->approval_token_expires_at)->format('d M Y H:i').' WIB'
            : '-';
        $visitNote = $request->visit_note ?: '-';
        $locationText = $request->location_address ?: sprintf('%.6f, %.6f', $request->latitude, $request->longitude);
        $code = $request->approval_code ?: ('SLF-'.$request->id);
        $supervisorName = $supervisor->nama_karyawan ?: 'Bapak/Ibu';

        return "🔔 *REMINDER {$persona} — APPROVAL ABSENSI SELFIE #{$slot}*\n"
            ."━━━━━━━━━━━━━━━━━━━━━━━\n\n"
            ."Halo Bapak/Ibu *{$supervisorName}*,\n"
            ."{$persona} mengingatkan ada *{$typeLabel} Selfie* bawahan Anda yang belum di-approve (belum masuk rekap absensi).\n\n"
            ."🆔 *Kode*      : {$code}\n"
            ."👤 *Karyawan*  : {$employee->nama_karyawan} ({$employee->nik})\n"
            ."⏰ *Waktu*     : {$scanTime}\n"
            ."📝 *Catatan*   : {$visitNote}\n"
            ."📍 *Lokasi*    : {$locationText}\n"
            ."⏳ *Expired*   : {$expiresAt}\n\n"
            ."Silakan buka tautan berikut untuk melihat foto selfie & memberikan keputusan:\n"
            ."👇\n{$link}\n\n"
            ."_Atau balas langsung ke {$persona}: *SETUJU {$code}* / *TOLAK {$code} <alasan>*_";
    }

    private function notifyEmployeeDecision(SelfieAttendanceRequest $request, string $decision): void
    {
        try {
            $request->loadMissing(['user.karyawan', 'karyawan', 'supervisor']);
            $employee = $request->karyawan ?: $request->user?->karyawan;
            $typeLabel = strtolower((string) $request->attendance_type) === 'pulang' ? 'Absen Pulang' : 'Absen Masuk';
            $scanTime = $request->scan_date
                ? $request->scan_date->copy()->locale('id')->translatedFormat('d M Y, H:i').' WIB'
                : '-';
            $code = $request->approval_code ?: ('SLF-'.$request->id);

            if ($request->user) {
                $request->user->notify(new RequestStatusNotification($request, 'ABSEN SELFIE', $decision));
            }

            if ($employee && filled($employee->no_hp)) {
                $persona = NeoPromptContract::personaName();
                if ($decision === 'approved') {
                    $msg = "✅ *{$typeLabel} Selfie Disetujui*\n\n"
                        ."Halo {$employee->nama_karyawan},\n"
                        ."{$typeLabel} selfie Anda ({$code}) pada *{$scanTime}* telah *disetujui* oleh atasan langsung dan sekarang sudah tercatat di rekap absensi.\n\n"
                        ."_Pesan otomatis {$persona} — HRIS HomPim Play._";
                } else {
                    $reasonText = $request->reject_reason ? "\nAlasan: {$request->reject_reason}" : '';
                    $msg = "❌ *{$typeLabel} Selfie Ditolak*\n\n"
                        ."Halo {$employee->nama_karyawan},\n"
                        ."{$typeLabel} selfie Anda ({$code}) pada *{$scanTime}* *ditolak* oleh atasan langsung sehingga tidak masuk ke rekap absensi.{$reasonText}\n\n"
                        ."Silakan koordinasikan dengan atasan langsung atau HRD jika diperlukan.\n"
                        ."_Pesan otomatis {$persona} — HRIS HomPim Play._";
                }

                $this->whatsAppService->sendMessage(
                    $this->normalizePhone((string) $employee->no_hp),
                    $msg
                );
            }
        } catch (\Throwable $e) {
            Log::warning('Failed notifying employee of selfie attendance decision.', [
                'request_id' => $request->id,
                'decision' => $decision,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function normalizePhone(string $phone): string
    {
        $phone = preg_replace('/[^0-9]/', '', $phone);
        if (str_starts_with($phone, '0')) {
            return '62'.substr($phone, 1);
        }

        return $phone;
    }
}
