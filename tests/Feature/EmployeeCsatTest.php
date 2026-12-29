<?php

namespace Tests\Feature;

use App\Models\AttendanceCorrection;
use App\Models\EmployeeCsatIndicator;
use App\Models\EmployeeCsatProfile;
use App\Models\EmployeeCsatResponse;
use App\Models\FingerspotAttendanceLog;
use App\Models\Karyawan;
use App\Models\PerformancePeriod;
use App\Models\PerformanceReview;
use App\Models\User;
use App\Notifications\Channels\MobilePushChannel;
use App\Notifications\EmployeeCsatTargetNotification;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EmployeeCsatTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');

        $tables = [
            'employee_csat_targets',
            'employee_csat_responses',
            'employee_csat_indicators',
            'employee_csat_profiles',
            'performance_review_items',
            'performance_reviews',
            'performance_periods',
            'attendance_corrections',
            'fingerspot_attendance_logs',
            'hrd_audit_logs',
            'frontend_menu_role_access',
            'frontend_menu_user_access',
            'frontend_menus',
            'roles',
            'm_karyawan',
            'users',
        ];

        foreach ($tables as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('username')->unique();
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->string('photo')->nullable();
            $table->string('password');
            $table->unsignedTinyInteger('level')->default(3);
            $table->unsignedBigInteger('role_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('must_change_password')->default(false);
            $table->timestamp('password_changed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('roles', function (Blueprint $table): void {
            $table->id();
            $table->string('slug')->unique();
            $table->string('name');
            $table->string('description')->nullable();
            $table->unsignedTinyInteger('level')->default(3);
            $table->boolean('is_active')->default(true);
            $table->boolean('is_system')->default(false);
            $table->timestamps();
        });

        Schema::create('frontend_menus', function (Blueprint $table): void {
            $table->id();
            $table->string('key')->unique();
            $table->string('label');
            $table->string('path');
            $table->string('icon')->nullable();
            $table->string('allowed_levels')->default('0');
            $table->unsignedInteger('sort_order')->default(0);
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

        Schema::create('frontend_menu_role_access', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('role_id');
            $table->unsignedBigInteger('frontend_menu_id');
            $table->timestamps();
        });

        Schema::create('hrd_audit_logs', function (Blueprint $table): void {
            $table->id();
            $table->string('module')->nullable();
            $table->string('action')->nullable();
            $table->string('subject_type')->nullable();
            $table->string('subject_id')->nullable();
            $table->string('subject_label')->nullable();
            $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->string('actor_name')->nullable();
            $table->string('actor_username')->nullable();
            $table->json('changes')->nullable();
            $table->json('before_snapshot')->nullable();
            $table->json('after_snapshot')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('occurred_at')->nullable();
            $table->timestamps();
        });

        Schema::create('m_karyawan', function (Blueprint $table): void {
            $table->string('nik', 50)->primary();
            $table->string('pin', 50)->nullable();
            $table->string('nama_karyawan');
            $table->string('jabatan')->nullable();
            $table->string('posisi')->nullable();
            $table->string('posisi_title')->nullable();
            $table->string('divisi')->nullable();
            $table->string('departement')->nullable();
            $table->string('unit')->nullable();
            $table->string('atasan_langsung_nik', 50)->nullable();
            $table->string('atasan_tidak_langsung_nik', 50)->nullable();
            $table->string('status_karyawan')->default('AKTIF');
            $table->string('no_hp')->nullable();
            $table->string('kontak_darurat_no_hp')->nullable();
            $table->timestamps();
        });

        Schema::create('fingerspot_attendance_logs', function (Blueprint $table): void {
            $table->id();
            $table->string('pin', 50);
            $table->dateTime('scan_date');
            $table->string('verify')->nullable();
            $table->string('status_scan')->nullable();
            $table->string('trans_id')->nullable();
            $table->string('cloud_id')->nullable();
            $table->string('source')->nullable();
            $table->json('raw_payload')->nullable();
            $table->timestamps();
        });

        Schema::create('attendance_corrections', function (Blueprint $table): void {
            $table->id();
            $table->string('nik', 50);
            $table->date('attendance_date');
            $table->string('correction_type')->default('time');
            $table->string('corrected_scan_in')->nullable();
            $table->string('corrected_scan_out')->nullable();
            $table->boolean('has_missing_attendance_form')->default(false);
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('corrected_by')->nullable();
            $table->timestamps();
        });

        Schema::create('performance_periods', function (Blueprint $table): void {
            $table->id();
            $table->string('nama_periode');
            $table->date('start_date');
            $table->date('end_date');
            $table->string('status')->default('active');
            $table->timestamps();
        });

        Schema::create('performance_reviews', function (Blueprint $table): void {
            $table->id();
            $table->string('employee_nik', 50);
            $table->unsignedBigInteger('performance_period_id');
            $table->string('jabatan_snapshot')->nullable();
            $table->string('departemen_snapshot')->nullable();
            $table->unsignedBigInteger('reviewer_id')->nullable();
            $table->decimal('total_score', 8, 2)->default(0);
            $table->string('status')->default('draft');
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('performance_review_items', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('performance_review_id');
            $table->string('nama_kpi_snapshot');
            $table->string('target_snapshot')->nullable();
            $table->string('satuan_snapshot')->nullable();
            $table->decimal('bobot_snapshot', 8, 2)->default(0);
            $table->decimal('realisasi', 10, 2)->nullable();
            $table->decimal('score', 8, 2)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        DB::table('roles')->insert([
            ['id' => 1, 'slug' => 'hrd', 'name' => 'HRD', 'level' => 2, 'is_active' => true, 'is_system' => true],
            ['id' => 2, 'slug' => 'karyawan', 'name' => 'Karyawan', 'level' => 3, 'is_active' => true, 'is_system' => true],
        ]);

        // Run actual CSAT migrations under test
        $tableMigration = require database_path('migrations/2026_12_29_130000_create_employee_csat_tables.php');
        $tableMigration->up();

        $menuMigration = require database_path('migrations/2026_12_29_130100_add_csat_menus.php');
        $menuMigration->up();

        $targetMigration = require database_path('migrations/2026_12_29_140000_create_employee_csat_targets_table.php');
        $targetMigration->up();

        DB::table('frontend_menus')->insert([
            [
                'key' => 'staff-performance-reviews',
                'label' => 'Performance Review Tim',
                'path' => '/staff/performance-reviews',
                'allowed_levels' => '3',
                'sort_order' => 84,
                'is_active' => true,
            ],
        ]);
        $revMenuId = DB::table('frontend_menus')->where('key', 'staff-performance-reviews')->value('id');
        DB::table('frontend_menu_role_access')->insert([
            'role_id' => 2,
            'frontend_menu_id' => $revMenuId,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_public_profile_and_photo_work_for_active_employee_and_block_resigned(): void
    {
        Storage::disk('public')->put('profile-photos/emp1.jpg', 'fake-image-bytes');

        User::query()->create([
            'name' => 'Budi Santoso',
            'username' => 'EMP001',
            'password' => bcrypt('secret123'),
            'level' => 3,
            'role_id' => 2,
            'photo' => 'profile-photos/emp1.jpg',
            'is_active' => true,
        ]);

        Karyawan::query()->create([
            'nik' => 'EMP001',
            'pin' => '1001',
            'nama_karyawan' => 'Budi Santoso',
            'jabatan' => 'Staff Wahana',
            'departement' => 'Operasional',
            'status_karyawan' => 'AKTIF',
        ]);

        $profile = EmployeeCsatProfile::ensureForNik('EMP001');

        $this->getJson("/api/public/employee-csat/{$profile->public_token}")
            ->assertOk()
            ->assertJsonPath('data.employee.nama_lengkap', 'Budi Santoso')
            ->assertJsonPath('data.employee.jabatan', 'Staff Wahana')
            ->assertJsonPath('data.employee.has_photo', true)
            ->assertJsonCount(6, 'data.indicators');

        $this->get("/api/public/employee-csat/{$profile->public_token}/photo")
            ->assertOk();

        Karyawan::query()->where('nik', 'EMP001')->update(['status_karyawan' => 'RESIGN']);

        $this->getJson("/api/public/employee-csat/{$profile->public_token}")
            ->assertStatus(404);
    }

    public function test_attendance_log_window_filters_before_checkin_within_shift_after_checkout_and_no_checkin(): void
    {
        Karyawan::query()->create([
            'nik' => 'EMP001',
            'pin' => '1001',
            'nama_karyawan' => 'Budi Santoso',
            'jabatan' => 'Staff Wahana',
            'departement' => 'Operasional',
            'status_karyawan' => 'AKTIF',
        ]);
        Karyawan::query()->create([
            'nik' => 'EMP002',
            'pin' => '1002',
            'nama_karyawan' => 'Siti Aminah',
            'jabatan' => 'Kasir',
            'departement' => 'Operasional',
            'status_karyawan' => 'AKTIF',
        ]);

        $profile1 = EmployeeCsatProfile::ensureForNik('EMP001');
        $profile2 = EmployeeCsatProfile::ensureForNik('EMP002');

        FingerspotAttendanceLog::query()->create([
            'pin' => '1001',
            'scan_date' => '2026-12-29 08:00:00',
            'status_scan' => '0',
        ]);
        FingerspotAttendanceLog::query()->create([
            'pin' => '1001',
            'scan_date' => '2026-12-29 17:00:00',
            'status_scan' => '1',
        ]);

        // 1. Before check-in (07:30) -> excluded_attendance (BEFORE_CHECKIN)
        Carbon::setTestNow(Carbon::parse('2026-12-29 07:30:00'));
        $this->postJson("/api/public/employee-csat/{$profile1->public_token}/submit", [
            'csat_score' => 5,
            'nps_score' => 10,
            'indicator_codes' => ['keramahan'],
            'device_token' => 'dev-before',
            'submit_duration_ms' => 5000,
        ])->assertStatus(201);

        $beforeResp = EmployeeCsatResponse::query()->latest('id')->first();
        $this->assertSame(EmployeeCsatResponse::ATTENDANCE_BEFORE_CHECKIN, $beforeResp->attendance_status);
        $this->assertSame(EmployeeCsatResponse::VALIDITY_EXCLUDED_ATTENDANCE, $beforeResp->validity_status);
        $this->assertFalse($beforeResp->is_counted);
        $this->assertContains('BEFORE_CHECKIN', $beforeResp->audit_flags);

        // 2. Within shift (11:30) -> valid & counted
        Carbon::setTestNow(Carbon::parse('2026-12-29 11:30:00'));
        $this->postJson("/api/public/employee-csat/{$profile1->public_token}/submit", [
            'csat_score' => 5,
            'nps_score' => 9,
            'indicator_codes' => ['keramahan', 'kecepatan'],
            'comment' => 'Sangat ramah dan cepat membantu!',
            'device_token' => 'dev-valid',
            'submit_duration_ms' => 8000,
        ])->assertStatus(201);

        $validResp = EmployeeCsatResponse::query()->latest('id')->first();
        $this->assertSame(EmployeeCsatResponse::ATTENDANCE_WITHIN_SHIFT, $validResp->attendance_status);
        $this->assertSame(EmployeeCsatResponse::VALIDITY_VALID, $validResp->validity_status);
        $this->assertTrue($validResp->is_counted);
        $this->assertSame('promoter', $validResp->nps_category);

        // 3. After checkout (17:15) -> excluded_attendance (AFTER_CHECKOUT)
        Carbon::setTestNow(Carbon::parse('2026-12-29 17:15:00'));
        $this->postJson("/api/public/employee-csat/{$profile1->public_token}/submit", [
            'csat_score' => 5,
            'nps_score' => 10,
            'device_token' => 'dev-after',
            'submit_duration_ms' => 6000,
        ])->assertStatus(201);

        $afterResp = EmployeeCsatResponse::query()->latest('id')->first();
        $this->assertSame(EmployeeCsatResponse::ATTENDANCE_AFTER_CHECKOUT, $afterResp->attendance_status);
        $this->assertSame(EmployeeCsatResponse::VALIDITY_EXCLUDED_ATTENDANCE, $afterResp->validity_status);
        $this->assertFalse($afterResp->is_counted);
        $this->assertContains('AFTER_CHECKOUT', $afterResp->audit_flags);

        // 4. Employee without check-in today -> excluded_attendance (NO_CHECKIN)
        Carbon::setTestNow(Carbon::parse('2026-12-29 11:30:00'));
        $this->postJson("/api/public/employee-csat/{$profile2->public_token}/submit", [
            'csat_score' => 5,
            'nps_score' => 10,
            'device_token' => 'dev-no-checkin',
            'submit_duration_ms' => 7000,
        ])->assertStatus(201);

        $noCheckinResp = EmployeeCsatResponse::query()->latest('id')->first();
        $this->assertSame(EmployeeCsatResponse::ATTENDANCE_NO_CHECKIN, $noCheckinResp->attendance_status);
        $this->assertFalse($noCheckinResp->is_counted);
        $this->assertContains('NO_CHECKIN', $noCheckinResp->audit_flags);
    }

    public function test_reevaluation_catches_delayed_checkout_and_respects_manual_override(): void
    {
        $hrUser = User::query()->create([
            'name' => 'HR Manager',
            'username' => 'HR001',
            'password' => bcrypt('secret123'),
            'level' => 2,
            'role_id' => 1,
            'is_active' => true,
        ]);

        Karyawan::query()->create([
            'nik' => 'EMP001',
            'pin' => '1001',
            'nama_karyawan' => 'Budi Santoso',
            'jabatan' => 'Staff Wahana',
            'status_karyawan' => 'AKTIF',
        ]);

        $profile = EmployeeCsatProfile::ensureForNik('EMP001');

        // Only check-in synced so far
        FingerspotAttendanceLog::query()->create([
            'pin' => '1001',
            'scan_date' => '2026-12-29 08:00:00',
            'status_scan' => '0',
        ]);

        Carbon::setTestNow(Carbon::parse('2026-12-29 17:10:00'));
        $this->postJson("/api/public/employee-csat/{$profile->public_token}/submit", [
            'csat_score' => 5,
            'nps_score' => 10,
            'device_token' => 'dev-delayed-1',
            'submit_duration_ms' => 5000,
        ])->assertStatus(201);
        $autoResp = EmployeeCsatResponse::query()->latest('id')->first();
        $this->assertTrue($autoResp->is_counted);

        Carbon::setTestNow(Carbon::parse('2026-12-29 17:12:00'));
        $this->postJson("/api/public/employee-csat/{$profile->public_token}/submit", [
            'csat_score' => 4,
            'nps_score' => 9,
            'device_token' => 'dev-delayed-2',
            'submit_duration_ms' => 5000,
        ])->assertStatus(201);
        $manualResp = EmployeeCsatResponse::query()->latest('id')->first();

        Sanctum::actingAs($hrUser);
        $this->patchJson("/api/hr/csat/responses/{$manualResp->id}/audit", [
            'decision' => 'approve',
            'audit_note' => 'Tetap valid karena lembur melayani tamu rombongan.',
        ])->assertOk();

        // Now checkout at 17:00 arrives late from Fingerspot
        FingerspotAttendanceLog::query()->create([
            'pin' => '1001',
            'scan_date' => '2026-12-29 17:00:00',
            'status_scan' => '1',
        ]);

        Artisan::call('csat:reevaluate-attendance', ['--days' => 1]);

        $autoResp->refresh();
        $manualResp->refresh();

        $this->assertFalse($autoResp->is_counted);
        $this->assertSame(EmployeeCsatResponse::VALIDITY_EXCLUDED_ATTENDANCE, $autoResp->validity_status);
        $this->assertContains('AFTER_CHECKOUT', $autoResp->audit_flags);

        $this->assertTrue($manualResp->is_counted);
        $this->assertSame(EmployeeCsatResponse::VALIDITY_APPROVED_MANUAL, $manualResp->validity_status);
    }

    public function test_anti_abuse_flags_internal_phone_duplicate_device_and_hris_session(): void
    {
        Karyawan::query()->create([
            'nik' => 'EMP001',
            'pin' => '1001',
            'nama_karyawan' => 'Budi Santoso',
            'no_hp' => '081234567890',
            'status_karyawan' => 'AKTIF',
        ]);
        Karyawan::query()->create([
            'nik' => 'EMP002',
            'pin' => '1002',
            'nama_karyawan' => 'Rekan Kerja',
            'no_hp' => '089876543210',
            'status_karyawan' => 'AKTIF',
        ]);

        $profile = EmployeeCsatProfile::ensureForNik('EMP001');
        FingerspotAttendanceLog::query()->create([
            'pin' => '1001',
            'scan_date' => '2026-12-29 08:00:00',
            'status_scan' => '0',
        ]);

        Carbon::setTestNow(Carbon::parse('2026-12-29 10:00:00'));

        // Self phone
        $this->postJson("/api/public/employee-csat/{$profile->public_token}/submit", [
            'csat_score' => 5,
            'nps_score' => 10,
            'customer_phone' => '+62 812-3456-7890',
            'device_token' => 'dev-self',
            'submit_duration_ms' => 5000,
        ])->assertStatus(201);
        $selfResp = EmployeeCsatResponse::query()->latest('id')->first();
        $this->assertFalse($selfResp->is_counted);
        $this->assertContains('SELF_PHONE', $selfResp->audit_flags);

        // Colleague phone
        $this->postJson("/api/public/employee-csat/{$profile->public_token}/submit", [
            'csat_score' => 5,
            'nps_score' => 10,
            'customer_phone' => '089876543210',
            'device_token' => 'dev-colleague',
            'submit_duration_ms' => 5000,
        ])->assertStatus(201);
        $colleagueResp = EmployeeCsatResponse::query()->latest('id')->first();
        $this->assertFalse($colleagueResp->is_counted);
        $this->assertContains('INTERNAL_PHONE', $colleagueResp->audit_flags);

        // Duplicate device same day
        $this->postJson("/api/public/employee-csat/{$profile->public_token}/submit", [
            'csat_score' => 5,
            'nps_score' => 9,
            'device_token' => 'dev-repeat',
            'submit_duration_ms' => 6000,
        ])->assertStatus(201);
        $first = EmployeeCsatResponse::query()->latest('id')->first();
        $this->assertTrue($first->is_counted);

        $this->postJson("/api/public/employee-csat/{$profile->public_token}/submit", [
            'csat_score' => 5,
            'nps_score' => 10,
            'device_token' => 'dev-repeat',
            'submit_duration_ms' => 6000,
        ])->assertStatus(201);
        $second = EmployeeCsatResponse::query()->latest('id')->first();
        $this->assertFalse($second->is_counted);
        $this->assertContains('DUPLICATE_DEVICE_SAME_DAY', $second->audit_flags);

        // Active HRIS session
        $this->postJson("/api/public/employee-csat/{$profile->public_token}/submit", [
            'csat_score' => 5,
            'nps_score' => 10,
            'device_token' => 'dev-hris-session',
            'submit_duration_ms' => 6000,
            'has_hris_session' => true,
        ])->assertStatus(201);
        $sessionResp = EmployeeCsatResponse::query()->latest('id')->first();
        $this->assertFalse($sessionResp->is_counted);
        $this->assertContains('HRIS_SESSION_DETECTED', $sessionResp->audit_flags);
    }

    public function test_hrd_qr_management_indicators_supervisor_scope_and_performance_review_reference(): void
    {
        $hrUser = User::query()->create([
            'name' => 'HRD Admin',
            'username' => 'HR001',
            'password' => bcrypt('secret123'),
            'level' => 2,
            'role_id' => 1,
            'is_active' => true,
        ]);

        $spv1 = User::query()->create([
            'name' => 'Supervisor Satu',
            'username' => 'SPV001',
            'password' => bcrypt('secret123'),
            'level' => 3,
            'role_id' => 2,
            'is_active' => true,
        ]);

        Karyawan::query()->create([
            'nik' => 'SPV001',
            'nama_karyawan' => 'Supervisor Satu',
            'jabatan' => 'Supervisor',
            'status_karyawan' => 'AKTIF',
        ]);
        Karyawan::query()->create([
            'nik' => 'EMP001',
            'pin' => '1001',
            'nama_karyawan' => 'Bawahan SPV1',
            'jabatan' => 'Staff Wahana',
            'departement' => 'Operasional',
            'atasan_langsung_nik' => 'SPV001',
            'status_karyawan' => 'AKTIF',
        ]);
        Karyawan::query()->create([
            'nik' => 'EMP002',
            'pin' => '1002',
            'nama_karyawan' => 'Bawahan SPV2',
            'jabatan' => 'Kasir',
            'departement' => 'Kasir',
            'atasan_langsung_nik' => 'SPV002',
            'status_karyawan' => 'AKTIF',
        ]);

        FingerspotAttendanceLog::query()->create(['pin' => '1001', 'scan_date' => '2026-12-29 08:00:00', 'status_scan' => '0']);
        FingerspotAttendanceLog::query()->create(['pin' => '1002', 'scan_date' => '2026-12-29 08:00:00', 'status_scan' => '0']);

        // HRD bulk generate QR cards & indicator CRUD
        Sanctum::actingAs($hrUser);
        $this->postJson('/api/hr/csat/qr-cards/generate-missing')
            ->assertOk()
            ->assertJsonPath('data.created', 3);

        $p1 = EmployeeCsatProfile::query()->where('employee_nik', 'EMP001')->firstOrFail();
        $p2 = EmployeeCsatProfile::query()->where('employee_nik', 'EMP002')->firstOrFail();

        $oldToken = $p1->public_token;
        $this->postJson('/api/hr/csat/qr-cards/EMP001/rotate')->assertOk();
        $p1->refresh();
        $this->assertNotSame($oldToken, $p1->public_token);

        $indRes = $this->postJson('/api/hr/csat/indicators', [
            'label' => 'Keamanan Wahana',
            'description' => 'Memastikan sabuk pengaman dan instruksi keselamatan.',
        ])->assertStatus(201);
        $indId = $indRes->json('data.id');
        $this->putJson("/api/hr/csat/indicators/{$indId}", [
            'label' => 'Keselamatan Wahana',
            'is_active' => true,
        ])->assertOk();
        $this->deleteJson("/api/hr/csat/indicators/{$indId}")->assertOk();

        // Submit 1 valid review each for EMP001 and EMP002
        Carbon::setTestNow(Carbon::parse('2026-12-29 10:30:00'));
        $this->postJson("/api/public/employee-csat/{$p1->public_token}/submit", [
            'csat_score' => 5,
            'nps_score' => 10,
            'indicator_codes' => ['keramahan'],
            'comment' => 'Bawahan SPV1 luar biasa!',
            'device_token' => 'dev-p1',
        ])->assertStatus(201);

        $this->postJson("/api/public/employee-csat/{$p2->public_token}/submit", [
            'csat_score' => 2,
            'nps_score' => 4,
            'indicator_codes' => ['kecepatan'],
            'comment' => 'Antrean terlalu lama',
            'device_token' => 'dev-p2',
        ])->assertStatus(201);

        $respEmp2 = EmployeeCsatResponse::query()->where('employee_nik', 'EMP002')->firstOrFail();

        // Supervisor SPV001 only sees EMP001
        Sanctum::actingAs($spv1);
        $this->getJson('/api/staff/team-csat/summary?start_date=2026-12-01&end_date=2026-12-31')
            ->assertOk()
            ->assertJsonPath('data.kpi.total_counted', 1)
            ->assertJsonPath('data.kpi.csat_pct', 100)
            ->assertJsonCount(1, 'data.employees')
            ->assertJsonPath('data.employees.0.nik', 'EMP001');

        // SPV001 cannot follow up EMP002's response
        $this->patchJson("/api/staff/team-csat/responses/{$respEmp2->id}/follow-up", [
            'follow_up_status' => 'contacted',
            'follow_up_notes' => 'Tidak berhak',
        ])->assertStatus(403);

        // Performance Review detail includes csat_reference for both Supervisor and HRD
        $period = PerformancePeriod::query()->create([
            'nama_periode' => 'Q4 2026',
            'start_date' => '2026-10-01',
            'end_date' => '2026-12-31',
            'status' => 'active',
        ]);
        $review = PerformanceReview::query()->create([
            'employee_nik' => 'EMP001',
            'performance_period_id' => $period->id,
            'jabatan_snapshot' => 'Staff Wahana',
            'departemen_snapshot' => 'Operasional',
            'reviewer_id' => $spv1->id,
            'status' => 'draft',
        ]);

        $this->getJson("/api/staff/performance-reviews/{$review->id}")
            ->assertOk()
            ->assertJsonPath('csat_reference.kpi.counted_responses', 1)
            ->assertJsonPath('csat_reference.kpi.csat_pct', 100)
            ->assertJsonPath('csat_reference.kpi.nps_score', 100)
            ->assertJsonPath('csat_reference.recent_comments.0.comment', 'Bawahan SPV1 luar biasa!');

        Sanctum::actingAs($hrUser);
        $this->getJson("/api/hr/talent/reviews/{$review->id}")
            ->assertOk()
            ->assertJsonPath('csat_reference.kpi.counted_responses', 1);
    }

    public function test_monthly_target_balance_achieved_notification_once_and_friday_under_reminder(): void
    {
        Notification::fake();

        $hrUser = User::query()->create([
            'name' => 'HRD Admin',
            'username' => 'HR001',
            'password' => bcrypt('secret123'),
            'level' => 2,
            'role_id' => 1,
            'is_active' => true,
        ]);

        $emp1User = User::query()->create([
            'name' => 'Staff Satu',
            'username' => 'EMP001',
            'password' => bcrypt('secret123'),
            'level' => 3,
            'role_id' => 2,
            'is_active' => true,
        ]);

        $emp2User = User::query()->create([
            'name' => 'Staff Dua',
            'username' => 'EMP002',
            'password' => bcrypt('secret123'),
            'level' => 3,
            'role_id' => 2,
            'is_active' => true,
        ]);

        Karyawan::query()->create([
            'nik' => 'EMP001',
            'pin' => '1001',
            'nama_karyawan' => 'Staff Satu',
            'jabatan' => 'Staff Wahana',
            'departement' => 'Operasional',
            'status_karyawan' => 'AKTIF',
        ]);
        Karyawan::query()->create([
            'nik' => 'EMP002',
            'pin' => '1002',
            'nama_karyawan' => 'Staff Dua',
            'jabatan' => 'Staff Wahana',
            'departement' => 'Operasional',
            'status_karyawan' => 'AKTIF',
        ]);

        FingerspotAttendanceLog::query()->create(['pin' => '1001', 'scan_date' => '2026-12-29 08:00:00', 'status_scan' => '0']);
        FingerspotAttendanceLog::query()->create(['pin' => '1002', 'scan_date' => '2026-12-29 08:00:00', 'status_scan' => '0']);

        Karyawan::query()->create([
            'nik' => 'EMP003',
            'pin' => '1003',
            'nama_karyawan' => 'Staff Backoffice Tanpa QR',
            'jabatan' => 'Admin Finance',
            'departement' => 'Finance',
            'status_karyawan' => 'AKTIF',
        ]);

        // Before QR is generated, monthlyProgressForEmployee returns null (card hidden on web & mobile)
        $targetService = app(\App\Services\EmployeeCsatTargetService::class);
        $this->assertNull($targetService->monthlyProgressForEmployee('EMP001', '2026-12'));
        $this->assertNull($targetService->monthlyProgressForEmployee('EMP003', '2026-12'));

        // HRD generates QR ONLY for EMP001 & EMP002 (NOT EMP003)
        EmployeeCsatProfile::ensureForNik('EMP001');
        EmployeeCsatProfile::ensureForNik('EMP002');

        // Once QR is generated (even before target number is assigned), card appears for EMP001
        $beforeTarget = $targetService->monthlyProgressForEmployee('EMP001', '2026-12');
        $this->assertNotNull($beforeTarget);
        $this->assertTrue($beforeTarget['has_qr']);
        $this->assertFalse($beforeTarget['has_target']);
        $this->assertSame('no_target', $beforeTarget['status']);

        // EMP003 without QR still gets null
        $this->assertNull($targetService->monthlyProgressForEmployee('EMP003', '2026-12'));

        // HRD assigns target = 2 per month to department Operasional (both have active QR)
        Sanctum::actingAs($hrUser);
        $this->postJson('/api/hr/csat/targets/assign', [
            'department' => 'Operasional',
            'target_count' => 2,
            'scope' => 'default',
            'period_month' => '2026-12',
        ])->assertOk()->assertJsonPath('data.updated', 2);

        $p1 = EmployeeCsatProfile::query()->where('employee_nik', 'EMP001')->firstOrFail();

        // 1 invalid review (before check-in) must NOT count toward target
        Carbon::setTestNow(Carbon::parse('2026-12-29 07:30:00'));
        $this->postJson("/api/public/employee-csat/{$p1->public_token}/submit", [
            'csat_score' => 5,
            'nps_score' => 10,
            'device_token' => 't-before',
        ])->assertStatus(201);

        // 1st valid review -> 1/2 (still under, no achieved notification yet)
        Carbon::setTestNow(Carbon::parse('2026-12-29 10:00:00'));
        $this->postJson("/api/public/employee-csat/{$p1->public_token}/submit", [
            'csat_score' => 5,
            'nps_score' => 10,
            'device_token' => 't-valid-1',
        ])->assertStatus(201);

        Notification::assertNothingSent();

        // 2nd valid review -> 2/2 (achieved! fires database + MobilePushChannel once)
        Carbon::setTestNow(Carbon::parse('2026-12-29 11:00:00'));
        $this->postJson("/api/public/employee-csat/{$p1->public_token}/submit", [
            'csat_score' => 5,
            'nps_score' => 9,
            'device_token' => 't-valid-2',
        ])->assertStatus(201);

        // 3rd valid review -> 3/2 (surplus +1, must NOT send duplicate achieved notification)
        Carbon::setTestNow(Carbon::parse('2026-12-29 12:00:00'));
        $this->postJson("/api/public/employee-csat/{$p1->public_token}/submit", [
            'csat_score' => 4,
            'nps_score' => 9,
            'device_token' => 't-valid-3',
        ])->assertStatus(201);

        Notification::assertSentToTimes($emp1User, EmployeeCsatTargetNotification::class, 1);
        Notification::assertSentTo(
            $emp1User,
            EmployeeCsatTargetNotification::class,
            function (EmployeeCsatTargetNotification $notification, array $channels) use ($emp1User): bool {
                $payload = $notification->toArray($emp1User);

                return $channels === ['database', MobilePushChannel::class]
                    && $payload['status'] === 'achieved'
                    && $payload['achieved'] === 2
                    && $payload['target'] === 2;
            }
        );

        // Verify target balance list for HRD
        $this->getJson('/api/hr/csat/targets?period_month=2026-12')
            ->assertOk()
            ->assertJsonPath('data.summary.assigned_employees', 2)
            ->assertJsonPath('data.summary.achieved_count', 1)
            ->assertJsonPath('data.summary.under_count', 1);

        // Run Friday under-target reminder -> notifies ONLY EMP002 (0/2), NOT EMP001 (3/2)
        Artisan::call('csat:send-target-reminders', ['--month' => '2026-12']);

        Notification::assertSentToTimes($emp1User, EmployeeCsatTargetNotification::class, 1);
        Notification::assertSentToTimes($emp2User, EmployeeCsatTargetNotification::class, 1);
        Notification::assertSentTo(
            $emp2User,
            EmployeeCsatTargetNotification::class,
            function (EmployeeCsatTargetNotification $notification, array $channels) use ($emp2User): bool {
                $payload = $notification->toArray($emp2User);

                return $channels === ['database', MobilePushChannel::class]
                    && $payload['status'] === 'under'
                    && $payload['achieved'] === 0
                    && $payload['target'] === 2
                    && $payload['remaining'] === 2;
            }
        );

        // If HRD deactivates EMP001's QR, card disappears again on web & mobile
        EmployeeCsatProfile::query()->where('employee_nik', 'EMP001')->update(['is_active' => false]);
        $this->assertNull($targetService->monthlyProgressForEmployee('EMP001', '2026-12'));
    }
}
