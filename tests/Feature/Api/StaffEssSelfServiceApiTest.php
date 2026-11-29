<?php

namespace Tests\Feature\Api;

use App\Http\Services\WhatsAppService;
use App\Models\FrontendMenu;
use App\Models\Karyawan;
use App\Models\OvertimeRequest;
use App\Models\Payroll;
use App\Models\PayrollItem;
use App\Models\StaffLetterRequest;
use App\Models\User;
use App\Services\PayrollSlipService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Mockery\MockInterface;
use Tests\TestCase;

class StaffEssSelfServiceApiTest extends TestCase
{
    private User $employeeA;

    private User $employeeB;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'staff_letter_requests',
            'staff_payslip_inquiries',
            'payroll_items',
            'payroll_components',
            'payrolls',
            't_kontrak_karyawan',
            'performance_reviews',
            'performance_periods',
            'overtime_requests',
            'leave_requests',
            'leave_accruals',
            'employee_permissions',
            'public_holiday_requests',
            'extra_off_requests',
            'fingerspot_attendance_logs',
            'hrd_audit_logs',
            'frontend_menu_user_access',
            'frontend_menus',
            'm_karyawan',
            'users',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('username')->unique();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->unsignedTinyInteger('level')->default(3);
            $table->boolean('is_active')->default(true);
            $table->boolean('must_change_password')->default(false);
            $table->timestamps();
        });

        Schema::create('m_karyawan', function (Blueprint $table): void {
            $table->id();
            $table->string('pin')->nullable();
            $table->string('nik')->unique();
            $table->string('nama_karyawan');
            $table->string('jabatan')->nullable();
            $table->string('posisi')->nullable();
            $table->string('posisi_title')->nullable();
            $table->string('posisi_level')->nullable();
            $table->string('departement')->nullable();
            $table->string('divisi')->nullable();
            $table->string('unit')->nullable();
            $table->string('bisnis_unit')->nullable();
            $table->string('status_karyawan')->nullable();
            $table->date('join_date')->nullable();
            $table->date('tanggal_lahir')->nullable();
            $table->string('no_hp')->nullable();
            $table->string('email')->nullable();
            $table->boolean('bpjs')->default(false);
            $table->string('atasan_langsung_nik', 30)->nullable();
            $table->string('atasan_tidak_langsung_nik', 30)->nullable();
            $table->timestamps();
        });

        Schema::create('frontend_menus', function (Blueprint $table): void {
            $table->id();
            $table->string('key')->unique();
            $table->string('label');
            $table->string('path');
            $table->string('icon')->nullable();
            $table->string('allowed_levels')->default('3');
            $table->unsignedInteger('sort_order')->default(1);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('frontend_menu_user_access', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('frontend_menu_id');
            $table->unsignedBigInteger('user_id');
            $table->boolean('is_allowed')->default(true);
            $table->timestamps();
        });

        Schema::create('payroll_components', function (Blueprint $table): void {
            $table->id();
            $table->string('nama');
            $table->string('type')->default('earning');
            $table->timestamps();
        });

        Schema::create('payrolls', function (Blueprint $table): void {
            $table->id();
            $table->string('karyawan_nik');
            $table->date('periode_start');
            $table->date('periode_end');
            $table->integer('hari_kerja')->default(22);
            $table->integer('hadir')->default(22);
            $table->integer('libur')->default(0);
            $table->decimal('total_pendapatan', 15, 2)->default(0);
            $table->decimal('total_potongan', 15, 2)->default(0);
            $table->decimal('total_dibayarkan', 15, 2)->default(0);
            $table->integer('izin')->default(0);
            $table->integer('sakit_surat')->default(0);
            $table->integer('sakit_tanpa_surat')->default(0);
            $table->integer('tanpa_keterangan')->default(0);
            $table->integer('cuti_tahunan')->default(0);
            $table->integer('ph')->default(0);
            $table->integer('extra_off_days')->default(0);
            $table->string('approval_status')->default('draft');
            $table->boolean('is_locked')->default(false);
            $table->timestamp('locked_at')->nullable();
            $table->timestamps();
        });

        Schema::create('payroll_items', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('payroll_id');
            $table->unsignedBigInteger('payroll_component_id')->nullable();
            $table->string('nama_item')->nullable();
            $table->string('type')->default('earning');
            $table->decimal('amount', 15, 2)->default(0);
            $table->timestamps();
        });

        Schema::create('staff_payslip_inquiries', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('payroll_id');
            $table->unsignedBigInteger('user_id');
            $table->string('karyawan_nik', 50);
            $table->string('category', 50)->default('general');
            $table->text('message');
            $table->string('status', 30)->default('open');
            $table->text('hr_response')->nullable();
            $table->unsignedBigInteger('responded_by')->nullable();
            $table->timestamp('responded_at')->nullable();
            $table->timestamps();
        });

        Schema::create('staff_letter_requests', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('karyawan_nik', 50);
            $table->string('letter_number', 80)->unique();
            $table->string('letter_type', 40)->default('active_employment');
            $table->string('purpose', 255);
            $table->string('recipient_name', 150)->nullable();
            $table->string('status', 30)->default('issued');
            $table->string('verification_code', 64)->unique();
            $table->timestamp('issued_at');
            $table->unsignedInteger('download_count')->default(0);
            $table->timestamp('last_downloaded_at')->nullable();
            $table->timestamps();
        });

        Schema::create('t_kontrak_karyawan', function (Blueprint $table): void {
            $table->id();
            $table->string('nik');
            $table->integer('kontrak_ke')->default(1);
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->string('status_kontrak')->nullable();
            $table->timestamps();
        });

        Schema::create('overtime_requests', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('requested_by_user_id')->nullable();
            $table->date('date');
            $table->string('start_time')->nullable();
            $table->string('end_time')->nullable();
            $table->text('reason')->nullable();
            $table->string('status')->default('pending');
            $table->text('reject_reason')->nullable();
            $table->timestamp('manager_approved_at')->nullable();
            $table->timestamp('hr_approved_at')->nullable();
            $table->timestamps();
        });

        foreach ([
            ['key' => 'staff-payslips', 'label' => 'Slip Gaji', 'path' => '/staff/payslips'],
            ['key' => 'staff-career', 'label' => 'Riwayat Karir', 'path' => '/staff/career'],
            ['key' => 'staff-letters', 'label' => 'Surat Keterangan', 'path' => '/staff/letters'],
            ['key' => 'staff-overtime-history', 'label' => 'Rekap Lembur Saya', 'path' => '/staff/overtime-history'],
        ] as $menu) {
            FrontendMenu::query()->create([
                'key' => $menu['key'],
                'label' => $menu['label'],
                'path' => $menu['path'],
                'allowed_levels' => '3',
                'is_active' => true,
            ]);
        }

        $this->employeeA = User::query()->create([
            'username' => 'EMP001',
            'name' => 'Budi Santoso',
            'email' => 'budi@example.test',
            'password' => Hash::make('SecretPass123!'),
            'level' => 3,
        ]);

        Karyawan::query()->create([
            'nik' => 'EMP001',
            'nama_karyawan' => 'Budi Santoso',
            'jabatan' => 'Software Engineer',
            'departement' => 'IT',
            'status_karyawan' => 'PKWTT',
            'join_date' => '2024-01-15',
            'tanggal_lahir' => '1995-08-17',
            'no_hp' => '081234567890',
            'email' => 'budi@example.test',
        ]);

        $this->employeeB = User::query()->create([
            'username' => 'EMP002',
            'name' => 'Siti Rahma',
            'email' => 'siti@example.test',
            'password' => Hash::make('OtherPass123!'),
            'level' => 3,
        ]);

        Karyawan::query()->create([
            'nik' => 'EMP002',
            'nama_karyawan' => 'Siti Rahma',
            'jabatan' => 'Finance Staff',
            'departement' => 'Finance',
            'status_karyawan' => 'PKWT',
            'join_date' => '2025-03-01',
            'tanggal_lahir' => '1997-04-21',
            'email' => 'siti@example.test',
        ]);
    }

    public function test_payslip_enforces_release_status_step_up_verification_and_anti_idor(): void
    {
        $releasedA = Payroll::query()->create([
            'karyawan_nik' => 'EMP001',
            'periode_start' => '2026-10-01',
            'periode_end' => '2026-10-31',
            'total_pendapatan' => 8500000,
            'total_potongan' => 500000,
            'total_dibayarkan' => 8000000,
            'approval_status' => 'sent',
            'is_locked' => true,
            'locked_at' => now(),
        ]);

        PayrollItem::query()->create([
            'payroll_id' => $releasedA->id,
            'nama_item' => 'Gaji Pokok',
            'type' => 'earning',
            'amount' => 8500000,
        ]);

        // Draft payroll must NEVER be visible to staff
        $draftA = Payroll::query()->create([
            'karyawan_nik' => 'EMP001',
            'periode_start' => '2026-11-01',
            'periode_end' => '2026-11-30',
            'total_dibayarkan' => 9000000,
            'approval_status' => 'draft',
            'is_locked' => false,
        ]);

        // Employee B's released payroll must NEVER be accessible by Employee A
        $releasedB = Payroll::query()->create([
            'karyawan_nik' => 'EMP002',
            'periode_start' => '2026-10-01',
            'periode_end' => '2026-10-31',
            'total_dibayarkan' => 7500000,
            'approval_status' => 'sent',
            'is_locked' => true,
            'locked_at' => now(),
        ]);

        Sanctum::actingAs($this->employeeA);

        $capturedOtp = null;
        $this->mock(WhatsAppService::class, function (MockInterface $mock) use (&$capturedOtp): void {
            $mock->shouldReceive('sendMessage')
                ->once()
                ->withArgs(function (string $phone, string $message) use (&$capturedOtp): bool {
                    if (preg_match('/\*(\d{6})\*/', $message, $matches)) {
                        $capturedOtp = $matches[1];
                    }

                    return $phone === '081234567890' && $capturedOtp !== null;
                })
                ->andReturn(true);
        });

        // 1. Before verification: only released payslip metadata shown, amounts strictly null
        $this->getJson('/api/staff/payslips')
            ->assertOk()
            ->assertJsonPath('is_unlocked', false)
            ->assertJsonCount(1, 'payslips')
            ->assertJsonPath('payslips.0.id', $releasedA->id)
            ->assertJsonPath('payslips.0.total_dibayarkan', null);

        // 2. Detail blocked without unlock token
        $this->getJson("/api/staff/payslips/{$releasedA->id}")
            ->assertStatus(403);

        // 3. Wrong password rejected
        $this->postJson('/api/staff/payslips/verify', ['password' => 'WrongPassword'])
            ->assertStatus(422);

        // 4. Correct password triggers 6-digit OTP via WhatsApp (Step 1 of 2FA)
        $step1Response = $this->postJson('/api/staff/payslips/verify', ['password' => 'SecretPass123!'])
            ->assertOk()
            ->assertJsonPath('requires_otp', true)
            ->assertJsonPath('channel', 'whatsapp');

        $challengeToken = $step1Response->json('challenge_token');
        $this->assertNotEmpty($challengeToken);
        $this->assertNotNull($capturedOtp);

        // 4b. Wrong OTP rejected
        $wrongOtp = $capturedOtp === '000000' ? '111111' : '000000';
        $this->postJson('/api/staff/payslips/verify-otp', [
            'challenge_token' => $challengeToken,
            'otp' => $wrongOtp,
        ])->assertStatus(422);

        // 4c. Correct OTP issues unlock token (Step 2 of 2FA)
        $verifyResponse = $this->postJson('/api/staff/payslips/verify-otp', [
            'challenge_token' => $challengeToken,
            'otp' => $capturedOtp,
        ])->assertOk();
        $token = $verifyResponse->json('unlock_token');
        $this->assertNotEmpty($token);

        // 4d. OTP challenge is strictly one-time use (replay rejected)
        $this->postJson('/api/staff/payslips/verify-otp', [
            'challenge_token' => $challengeToken,
            'otp' => $capturedOtp,
        ])->assertStatus(422);

        // 5. With unlock token: amounts and detail visible
        $this->withHeader('X-Payslip-Unlock-Token', $token)
            ->getJson('/api/staff/payslips')
            ->assertOk()
            ->assertJsonPath('is_unlocked', true)
            ->assertJsonPath('payslips.0.total_dibayarkan', 8000000);

        $this->withHeader('X-Payslip-Unlock-Token', $token)
            ->getJson("/api/staff/payslips/{$releasedA->id}")
            ->assertOk()
            ->assertJsonPath('totals.total_dibayarkan', 8000000)
            ->assertJsonCount(1, 'earnings');

        // 6. Draft payroll and another employee's payroll return 404 (Anti-IDOR)
        $this->withHeader('X-Payslip-Unlock-Token', $token)
            ->getJson("/api/staff/payslips/{$draftA->id}")
            ->assertNotFound();

        $this->withHeader('X-Payslip-Unlock-Token', $token)
            ->getJson("/api/staff/payslips/{$releasedB->id}")
            ->assertNotFound();

        // 7. PDF download uses PayrollSlipService and sets no-store cache headers
        $this->mock(PayrollSlipService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('pdf')->once()->andReturn([
                'content' => '%PDF-1.4-mock',
                'file_name' => 'Slip_Gaji_Budi_Oct_2026.pdf',
            ]);
        });

        $pdfResponse = $this->withHeader('X-Payslip-Unlock-Token', $token)
            ->getJson("/api/staff/payslips/{$releasedA->id}/pdf")
            ->assertOk()
            ->assertJsonPath('filename', 'Slip_Gaji_Budi_Oct_2026.pdf');

        $this->assertStringContainsString('no-store', (string) $pdfResponse->headers->get('Cache-Control'));

        // 8. Inquiry submission works for own payslip, blocked for other employee
        $this->postJson("/api/staff/payslips/{$releasedA->id}/inquiries", [
            'category' => 'overtime',
            'message' => 'Mohon cek perhitungan lembur tanggal 15 Oktober.',
        ])->assertCreated();

        $this->postJson("/api/staff/payslips/{$releasedB->id}/inquiries", [
            'category' => 'general',
            'message' => 'Mencoba akses slip gaji orang lain.',
        ])->assertNotFound();

        // 9. Lock revokes token immediately
        $this->withHeader('X-Payslip-Unlock-Token', $token)
            ->postJson('/api/staff/payslips/lock')
            ->assertOk();

        $this->withHeader('X-Payslip-Unlock-Token', $token)
            ->getJson("/api/staff/payslips/{$releasedA->id}")
            ->assertStatus(403);
    }

    public function test_career_timeline_returns_employee_milestones(): void
    {
        DB::table('t_kontrak_karyawan')->insert([
            'nik' => 'EMP001',
            'kontrak_ke' => 1,
            'start_date' => '2024-01-15',
            'end_date' => '2025-01-14',
            'status_kontrak' => 'AKTIF',
        ]);

        Sanctum::actingAs($this->employeeA);

        $this->getJson('/api/staff/career')
            ->assertOk()
            ->assertJsonPath('employee.nik', 'EMP001')
            ->assertJsonPath('summary.contracts_count', 1)
            ->assertJsonCount(2, 'timeline');
    }

    public function test_self_service_letters_issue_download_anti_idor_and_public_verify(): void
    {
        Sanctum::actingAs($this->employeeA);

        $createRes = $this->postJson('/api/staff/letters', [
            'letter_type' => 'active_employment',
            'purpose' => 'Pengajuan KPR Bank Mandiri',
            'recipient_name' => 'Pimpinan Cabang Bank Mandiri',
        ])->assertCreated();

        $letterId = $createRes->json('data.id');
        $verificationCode = $createRes->json('data.verification_code');

        // Own PDF download succeeds and increments count
        $this->getJson("/api/staff/letters/{$letterId}/pdf")
            ->assertOk()
            ->assertJsonPath('mime_type', 'application/pdf');

        $this->assertSame(1, StaffLetterRequest::query()->find($letterId)?->download_count);

        // Public verification confirms authenticity
        $this->getJson("/api/public/verify-letter/{$verificationCode}")
            ->assertOk()
            ->assertJsonPath('valid', true)
            ->assertJsonPath('employee_name', 'Budi Santoso');

        // Employee B cannot download Employee A's letter (Anti-IDOR)
        Sanctum::actingAs($this->employeeB);
        $this->getJson("/api/staff/letters/{$letterId}/pdf")
            ->assertNotFound();
    }

    public function test_overtime_history_returns_only_own_records_with_reasons_and_summary(): void
    {
        OvertimeRequest::query()->create([
            'user_id' => $this->employeeA->id,
            'requested_by_user_id' => $this->employeeB->id,
            'date' => '2026-11-10',
            'start_time' => '18:00',
            'end_time' => '20:30',
            'reason' => 'Deploy rilis modul payroll akhir bulan',
            'status' => 'approved',
        ]);

        OvertimeRequest::query()->create([
            'user_id' => $this->employeeA->id,
            'requested_by_user_id' => $this->employeeB->id,
            'date' => '2026-11-12',
            'start_time' => '18:00',
            'end_time' => '19:00',
            'reason' => 'Perbaikan bug laporan absensi',
            'status' => 'pending_hr',
        ]);

        // Another employee's overtime must NEVER appear
        OvertimeRequest::query()->create([
            'user_id' => $this->employeeB->id,
            'requested_by_user_id' => $this->employeeA->id,
            'date' => '2026-11-11',
            'start_time' => '18:00',
            'end_time' => '21:00',
            'reason' => 'Closing laporan keuangan',
            'status' => 'approved',
        ]);

        Sanctum::actingAs($this->employeeA);

        $this->getJson('/api/staff/overtime-history')
            ->assertOk()
            ->assertJsonCount(2, 'items')
            ->assertJsonPath('summary.total_requests', 2)
            ->assertJsonPath('summary.approved_count', 1)
            ->assertJsonPath('summary.approved_hours', 2.5)
            ->assertJsonPath('summary.pending_count', 1)
            ->assertJsonPath('items.1.reason', 'Deploy rilis modul payroll akhir bulan')
            ->assertJsonPath('items.1.duration_label', '2 jam 30 menit')
            ->assertJsonPath('items.1.requested_by', 'Siti Rahma');

        $this->getJson('/api/staff/overtime-history?status=approved')
            ->assertOk()
            ->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.reason', 'Deploy rilis modul payroll akhir bulan');

        // Filter by cutoff period (25 Oct - 24 Nov includes 10 Nov & 12 Nov; 25 Nov - 24 Dec excludes them)
        $this->getJson('/api/staff/overtime-history?period_start=2026-10-25&period_end=2026-11-24')
            ->assertOk()
            ->assertJsonCount(2, 'items');

        $this->getJson('/api/staff/overtime-history?period_start=2026-11-25&period_end=2026-12-24')
            ->assertOk()
            ->assertJsonCount(0, 'items');
    }
}
