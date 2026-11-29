<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Services\WhatsAppService;
use App\Models\Karyawan;
use App\Models\Payroll;
use App\Models\StaffPayslipInquiry;
use App\Models\User;
use App\Notifications\StaffPayslipInquiryNotification;
use App\Services\HrdAuditLogService;
use App\Services\PayrollSlipService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

class StaffPayslipController extends Controller
{
    private const UNLOCK_TTL_SECONDS = 600; // 10 minutes

    private const OTP_TTL_SECONDS = 300; // 5 minutes

    private const OTP_MAX_ATTEMPTS = 5;

    public function __construct(
        private readonly PayrollSlipService $payrollSlipService,
        private readonly WhatsAppService $whatsAppService,
    ) {}

    public function verify(Request $request): JsonResponse
    {
        $user = $request->user();
        $employee = $this->employeeFor($user);

        $validated = $request->validate([
            'password' => ['required', 'string'],
        ]);

        if (! Hash::check((string) $validated['password'], (string) $user->password)) {
            return response()->json([
                'message' => 'Password akun yang Anda masukkan tidak sesuai.',
            ], 422);
        }

        $otp = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $challengeToken = Str::random(48);
        $expiresAt = now()->addSeconds(self::OTP_TTL_SECONDS);

        $delivery = $this->dispatchOtp($employee, $user, $otp);

        if (! $delivery['sent']) {
            return response()->json([
                'message' => 'Kode OTP gagal dikirim ke WhatsApp maupun Email. Pastikan nomor WhatsApp atau email Anda terdaftar aktif di profil.',
            ], 422);
        }

        Cache::put(
            $this->otpChallengeCacheKey($user->id, $challengeToken),
            [
                'user_id' => $user->id,
                'otp_hash' => Hash::make($otp),
                'attempts' => 0,
                'channel' => $delivery['channel'],
                'expires_at' => $expiresAt->toIso8601String(),
            ],
            $expiresAt
        );

        $channelLabel = $delivery['channel'] === 'whatsapp' ? 'WhatsApp' : 'Email';

        $this->recordAudit($request, 'otp_requested', 'Permintaan OTP 2FA slip gaji via '.$channelLabel, null, [
            'channel' => $delivery['channel'],
            'destination' => $delivery['masked_destination'],
        ]);

        return response()->json([
            'requires_otp' => true,
            'challenge_token' => $challengeToken,
            'channel' => $delivery['channel'],
            'masked_destination' => $delivery['masked_destination'],
            'expires_in_seconds' => self::OTP_TTL_SECONDS,
            'message' => "Kode OTP 6 digit telah dikirim ke {$channelLabel} ({$delivery['masked_destination']}).",
        ])->header('Cache-Control', 'private, no-store, no-cache, must-revalidate');
    }

    public function verifyOtp(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->employeeFor($user);

        $validated = $request->validate([
            'challenge_token' => ['required', 'string', 'min:16', 'max:128'],
            'otp' => ['required', 'digits:6'],
        ]);

        $cacheKey = $this->otpChallengeCacheKey($user->id, (string) $validated['challenge_token']);
        $challenge = Cache::get($cacheKey);

        if (! is_array($challenge)) {
            return response()->json([
                'message' => 'Sesi verifikasi OTP sudah kedaluwarsa atau tidak valid. Silakan ulangi dari langkah password.',
            ], 422);
        }

        $attempts = (int) ($challenge['attempts'] ?? 0);
        if ($attempts >= self::OTP_MAX_ATTEMPTS) {
            Cache::forget($cacheKey);

            return response()->json([
                'message' => 'Terlalu banyak percobaan OTP salah. Silakan ulangi verifikasi password.',
            ], 422);
        }

        if (! Hash::check((string) $validated['otp'], (string) ($challenge['otp_hash'] ?? ''))) {
            $attempts++;
            $remaining = max(0, self::OTP_MAX_ATTEMPTS - $attempts);

            if ($remaining === 0) {
                Cache::forget($cacheKey);

                return response()->json([
                    'message' => 'Terlalu banyak percobaan OTP salah. Silakan ulangi verifikasi password.',
                ], 422);
            }

            $challenge['attempts'] = $attempts;
            $expiresAt = isset($challenge['expires_at']) ? now()->parse($challenge['expires_at']) : now()->addMinutes(2);
            Cache::put($cacheKey, $challenge, $expiresAt);

            return response()->json([
                'message' => "Kode OTP tidak sesuai. Sisa percobaan: {$remaining} kali.",
            ], 422);
        }

        // One-time use: immediately invalidate OTP challenge
        Cache::forget($cacheKey);

        $plainToken = Str::random(64);
        $expiresAt = now()->addSeconds(self::UNLOCK_TTL_SECONDS);

        Cache::put(
            $this->unlockCacheKey($user->id, $plainToken),
            [
                'user_id' => $user->id,
                'ip' => $request->ip(),
                'channel' => $challenge['channel'] ?? 'whatsapp',
                'issued_at' => now()->toIso8601String(),
            ],
            $expiresAt
        );

        $this->recordAudit($request, 'verified_2fa', 'Verifikasi 2FA akses slip gaji berhasil', null, [
            'channel' => $challenge['channel'] ?? 'whatsapp',
            'expires_at' => $expiresAt->toIso8601String(),
        ]);

        return response()->json([
            'message' => 'Verifikasi 2FA berhasil. Akses slip gaji terbuka selama 10 menit.',
            'unlock_token' => $plainToken,
            'expires_at' => $expiresAt->toIso8601String(),
            'ttl_seconds' => self::UNLOCK_TTL_SECONDS,
        ])->header('Cache-Control', 'private, no-store, no-cache, must-revalidate');
    }

    public function lock(Request $request): JsonResponse
    {
        $user = $request->user();
        $token = $this->extractUnlockToken($request);

        if ($token !== '') {
            Cache::forget($this->unlockCacheKey($user->id, $token));
        }

        return response()->json([
            'message' => 'Sesi tampilan slip gaji berhasil dikunci kembali.',
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $employee = $this->employeeFor($user);
        $unlocked = $this->hasValidUnlockToken($request, $user);

        $allReleased = $this->releasedPayrollQuery($employee->nik)
            ->orderByDesc('periode_start')
            ->orderByDesc('id')
            ->get();

        $availableYears = $allReleased
            ->map(fn (Payroll $payroll) => $payroll->periode_start?->year)
            ->filter()
            ->unique()
            ->sortDesc()
            ->values();

        $selectedYear = $request->filled('year') ? $request->integer('year') : null;

        $filtered = $selectedYear
            ? $allReleased->filter(fn (Payroll $payroll) => $payroll->periode_start?->year === $selectedYear)->values()
            : $allReleased;

        if ($unlocked && $filtered->isNotEmpty()) {
            $filtered->load('items.component');
        }

        $inquiryCounts = Schema::hasTable('staff_payslip_inquiries')
            ? StaffPayslipInquiry::query()
                ->where('karyawan_nik', $employee->nik)
                ->whereIn('payroll_id', $filtered->pluck('id'))
                ->selectRaw('payroll_id, COUNT(*) as total')
                ->groupBy('payroll_id')
                ->pluck('total', 'payroll_id')
            : collect();

        $items = $filtered->map(function (Payroll $payroll) use ($unlocked, $inquiryCounts): array {
            return [
                'id' => $payroll->id,
                'periode_start' => $payroll->periode_start?->toDateString(),
                'periode_end' => $payroll->periode_end?->toDateString(),
                'period_label' => $payroll->periode_start
                    ? $payroll->periode_start->translatedFormat('F Y')
                    : '-',
                'hari_kerja' => (int) ($payroll->hari_kerja ?? 0),
                'hadir' => (int) ($payroll->hadir ?? 0),
                'released_at' => $payroll->locked_at?->toIso8601String() ?? $payroll->updated_at?->toIso8601String(),
                'total_pendapatan' => $unlocked ? (float) $payroll->total_pendapatan : null,
                'total_potongan' => $unlocked ? (float) $payroll->total_potongan : null,
                'total_dibayarkan' => $unlocked ? (float) $payroll->total_dibayarkan : null,
                'inquiries_count' => (int) ($inquiryCounts[$payroll->id] ?? 0),
            ];
        })->values();

        $trend = [];
        if ($unlocked) {
            $trend = $allReleased
                ->take(12)
                ->reverse()
                ->values()
                ->map(fn (Payroll $payroll): array => [
                    'id' => $payroll->id,
                    'period_label' => $payroll->periode_start?->translatedFormat('M Y') ?? '-',
                    'total_dibayarkan' => (float) $payroll->total_dibayarkan,
                    'total_pendapatan' => (float) $payroll->total_pendapatan,
                    'total_potongan' => (float) $payroll->total_potongan,
                ])
                ->all();
        }

        return response()->json([
            'is_unlocked' => $unlocked,
            'employee' => [
                'nik' => $employee->nik,
                'name' => $employee->nama_karyawan,
                'position' => $employee->jabatan ?: $employee->posisi,
                'department' => $employee->departement ?: $employee->divisi,
                'pdf_password_hint' => $employee->tanggal_lahir
                    ? 'Password file PDF adalah tanggal lahir Anda dengan format DDMMYY.'
                    : 'Password file PDF adalah NIK Anda.',
            ],
            'available_years' => $availableYears,
            'selected_year' => $selectedYear,
            'payslips' => $items,
            'trend' => $trend,
        ])->header('Cache-Control', 'private, no-store, no-cache, must-revalidate');
    }

    public function show(Request $request, int $payrollId): JsonResponse
    {
        $user = $request->user();
        $employee = $this->employeeFor($user);

        if (! $this->hasValidUnlockToken($request, $user)) {
            return response()->json([
                'message' => 'Silakan verifikasi password akun terlebih dahulu untuk melihat detail slip gaji.',
                'requires_verification' => true,
            ], 403);
        }

        $payroll = $this->findOwnedReleasedPayroll($employee->nik, $payrollId);
        $payroll->load(['items.component']);

        $formatted = $payroll->formatted_items;
        $earnings = $formatted
            ->where('type', 'earning')
            ->map(fn ($item): array => [
                'name' => $item->component?->nama ?? $item->nama_item ?? 'Pendapatan',
                'amount' => (float) $item->amount,
            ])
            ->values();

        $deductions = $formatted
            ->where('type', 'deduction')
            ->map(fn ($item): array => [
                'name' => $item->component?->nama ?? $item->nama_item ?? 'Potongan',
                'amount' => (float) $item->amount,
            ])
            ->values();

        $inquiries = Schema::hasTable('staff_payslip_inquiries')
            ? StaffPayslipInquiry::query()
                ->where('payroll_id', $payroll->id)
                ->where('karyawan_nik', $employee->nik)
                ->latest('id')
                ->get()
                ->map(fn (StaffPayslipInquiry $inquiry): array => [
                    'id' => $inquiry->id,
                    'category' => $inquiry->category,
                    'message' => $inquiry->message,
                    'status' => $inquiry->status,
                    'hr_response' => $inquiry->hr_response,
                    'responded_at' => $inquiry->responded_at?->toIso8601String(),
                    'created_at' => $inquiry->created_at?->toIso8601String(),
                ])
                ->values()
            : collect();

        $this->recordAudit($request, 'viewed', 'Lihat detail slip gaji '.$payroll->periode_start?->format('Y-m'), $payroll->id);

        return response()->json([
            'id' => $payroll->id,
            'periode_start' => $payroll->periode_start?->toDateString(),
            'periode_end' => $payroll->periode_end?->toDateString(),
            'period_label' => $payroll->periode_start?->translatedFormat('F Y') ?? '-',
            'attendance' => [
                'hari_kerja' => (int) ($payroll->hari_kerja ?? 0),
                'hadir' => (int) ($payroll->hadir ?? 0),
                'libur' => (int) ($payroll->libur ?? 0),
                'izin' => (int) ($payroll->izin ?? 0),
                'sakit_surat' => (int) ($payroll->sakit_surat ?? 0),
                'sakit_tanpa_surat' => (int) ($payroll->sakit_tanpa_surat ?? 0),
                'tanpa_keterangan' => (int) ($payroll->tanpa_keterangan ?? 0),
                'cuti_tahunan' => (int) ($payroll->cuti_tahunan ?? 0),
                'ph' => (int) ($payroll->ph ?? 0),
                'extra_off_days' => (int) ($payroll->extra_off_days ?? 0),
            ],
            'totals' => [
                'total_pendapatan' => (float) $payroll->total_pendapatan,
                'total_potongan' => (float) $payroll->total_potongan,
                'total_dibayarkan' => (float) $payroll->total_dibayarkan,
            ],
            'earnings' => $earnings,
            'deductions' => $deductions,
            'inquiries' => $inquiries,
            'pdf_password_hint' => $employee->tanggal_lahir
                ? 'Password file PDF adalah tanggal lahir Anda dengan format DDMMYY.'
                : 'Password file PDF adalah NIK Anda.',
        ])->header('Cache-Control', 'private, no-store, no-cache, must-revalidate');
    }

    public function downloadPdf(Request $request, int $payrollId): JsonResponse
    {
        $user = $request->user();
        $employee = $this->employeeFor($user);

        if (! $this->hasValidUnlockToken($request, $user)) {
            return response()->json([
                'message' => 'Silakan verifikasi password akun terlebih dahulu untuk mengunduh slip gaji.',
                'requires_verification' => true,
            ], 403);
        }

        $payroll = $this->findOwnedReleasedPayroll($employee->nik, $payrollId);
        $pdf = $this->payrollSlipService->pdf($payroll);

        $this->recordAudit($request, 'downloaded', 'Unduh PDF slip gaji '.$payroll->periode_start?->format('Y-m'), $payroll->id, [
            'file_name' => $pdf['file_name'],
        ]);

        return response()->json([
            'filename' => $pdf['file_name'],
            'mime_type' => 'application/pdf',
            'content_base64' => base64_encode($pdf['content']),
            'pdf_password_hint' => $employee->tanggal_lahir
                ? 'Password file PDF adalah tanggal lahir Anda dengan format DDMMYY.'
                : 'Password file PDF adalah NIK Anda.',
        ])
            ->header('Cache-Control', 'private, no-store, no-cache, must-revalidate')
            ->header('Pragma', 'no-cache');
    }

    public function storeInquiry(Request $request, int $payrollId): JsonResponse
    {
        $user = $request->user();
        $employee = $this->employeeFor($user);
        $payroll = $this->findOwnedReleasedPayroll($employee->nik, $payrollId);

        $validated = $request->validate([
            'category' => ['required', 'string', Rule::in(['overtime', 'deduction', 'attendance', 'allowance', 'general'])],
            'message' => ['required', 'string', 'min:10', 'max:1000'],
        ]);

        $inquiry = StaffPayslipInquiry::query()->create([
            'payroll_id' => $payroll->id,
            'user_id' => $user->id,
            'karyawan_nik' => $employee->nik,
            'category' => $validated['category'],
            'message' => trim((string) $validated['message']),
            'status' => 'open',
        ]);

        $periodLabel = $payroll->periode_start?->translatedFormat('F Y') ?? (string) $payroll->id;

        $this->notifyHr($inquiry, $employee->nama_karyawan ?: $user->name, $periodLabel);

        $this->recordAudit($request, 'created', 'Pertanyaan slip gaji '.$periodLabel, $inquiry->id, [
            'payroll_id' => $payroll->id,
            'category' => $inquiry->category,
        ]);

        return response()->json([
            'message' => 'Pertanyaan / permohonan pengecekan slip gaji berhasil dikirim ke HR.',
            'data' => [
                'id' => $inquiry->id,
                'category' => $inquiry->category,
                'message' => $inquiry->message,
                'status' => $inquiry->status,
                'created_at' => $inquiry->created_at?->toIso8601String(),
            ],
        ], 201);
    }

    private function releasedPayrollQuery(string $nik)
    {
        return Payroll::query()
            ->where('karyawan_nik', $nik)
            ->where('is_locked', true)
            ->where('approval_status', 'sent');
    }

    private function findOwnedReleasedPayroll(string $nik, int $payrollId): Payroll
    {
        $payroll = $this->releasedPayrollQuery($nik)
            ->where('id', $payrollId)
            ->first();

        abort_unless($payroll !== null, 404, 'Slip gaji tidak ditemukan.');

        return $payroll;
    }

    private function employeeFor(User $user): Karyawan
    {
        $employee = Karyawan::query()->where('nik', $user->username)->first();
        abort_unless($employee !== null, 404, 'Data karyawan tidak ditemukan.');

        return $employee;
    }

    private function extractUnlockToken(Request $request): string
    {
        return trim((string) $request->header('X-Payslip-Unlock-Token', ''));
    }

    private function unlockCacheKey(int $userId, string $plainToken): string
    {
        return 'staff_payslip_unlock:'.$userId.':'.hash('sha256', $plainToken);
    }

    private function otpChallengeCacheKey(int $userId, string $challengeToken): string
    {
        return 'staff_payslip_otp:'.$userId.':'.hash('sha256', $challengeToken);
    }

    private function dispatchOtp(Karyawan $employee, User $user, string $otp): array
    {
        $name = $employee->nama_karyawan ?: $user->name;
        $phone = trim((string) ($employee->no_hp ?? ''));
        $email = trim((string) ($employee->email ?: $user->email));

        $waMessage = "Halo {$name},\n\n"
            ."Kode OTP verifikasi Slip Gaji HRIS Anda adalah: *{$otp}*\n"
            ."Berlaku selama 5 menit dan bersifat RAHASIA.\n\n"
            .'Jangan bagikan kode ini kepada siapa pun, termasuk pihak yang mengaku HR/IT.';

        if ($phone !== '') {
            try {
                if ($this->whatsAppService->sendMessage($phone, $waMessage)) {
                    return [
                        'sent' => true,
                        'channel' => 'whatsapp',
                        'masked_destination' => $this->maskPhone($phone),
                    ];
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        if ($email !== '') {
            try {
                $emailBody = "Halo {$name},\n\n"
                    ."Kode OTP verifikasi akses Slip Gaji HRIS Anda adalah: {$otp}\n"
                    ."Kode ini berlaku selama 5 menit dan bersifat rahasia.\n\n"
                    .'Jika Anda tidak merasa meminta akses ini, segera ubah password akun HRIS Anda.';

                Mail::raw($emailBody, function ($message) use ($email): void {
                    $message->to($email)->subject('Kode OTP Verifikasi Slip Gaji HRIS');
                });

                return [
                    'sent' => true,
                    'channel' => 'email',
                    'masked_destination' => $this->maskEmail($email),
                ];
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return [
            'sent' => false,
            'channel' => null,
            'masked_destination' => null,
        ];
    }

    private function maskPhone(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? $phone;
        $len = strlen($digits);
        if ($len <= 4) {
            return str_repeat('•', $len);
        }

        return substr($digits, 0, 4).str_repeat('•', max(2, $len - 6)).substr($digits, -2);
    }

    private function maskEmail(string $email): string
    {
        $parts = explode('@', $email, 2);
        if (count($parts) !== 2) {
            return '••••';
        }

        [$local, $domain] = $parts;
        $visible = substr($local, 0, min(2, strlen($local)));

        return $visible.'••••@'.$domain;
    }

    private function hasValidUnlockToken(Request $request, User $user): bool
    {
        $token = $this->extractUnlockToken($request);

        if ($token === '') {
            return false;
        }

        return Cache::has($this->unlockCacheKey($user->id, $token));
    }

    private function notifyHr(StaffPayslipInquiry $inquiry, string $employeeName, string $periodLabel): void
    {
        try {
            if (! Schema::hasTable('notifications')) {
                return;
            }

            User::query()
                ->where('level', 2)
                ->when(Schema::hasColumn('users', 'is_active'), fn ($query) => $query->where('is_active', true))
                ->get()
                ->each(fn (User $hrUser) => $hrUser->notify(new StaffPayslipInquiryNotification($inquiry, $employeeName, $periodLabel)));
        } catch (\Throwable) {
            // Keep inquiry creation resilient even if notification dispatch fails.
        }
    }

    private function recordAudit(Request $request, string $action, string $label, string|int|null $subjectId = null, array $metadata = []): void
    {
        try {
            if (! Schema::hasTable('hrd_audit_logs')) {
                return;
            }

            app(HrdAuditLogService::class)->record(
                $request,
                'Slip Gaji Karyawan',
                $action,
                $label,
                null,
                null,
                Payroll::class,
                $subjectId,
                $metadata
            );
        } catch (\Throwable) {
            // Do not block payslip response if audit logging table is unavailable.
        }
    }
}
