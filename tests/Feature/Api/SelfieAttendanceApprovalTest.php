<?php

namespace Tests\Feature\Api;

use App\Http\Services\WhatsAppService;
use App\Models\FingerspotAttendanceLog;
use App\Models\FrontendMenu;
use App\Models\Karyawan;
use App\Models\SelfieAttendanceRequest;
use App\Models\User;
use App\Services\SelfieAttendanceApprovalService;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

class SelfieAttendanceApprovalTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-28 08:15:00');
        Cache::flush();
        Notification::fake();
        Storage::fake('public');

        foreach ([
            'selfie_attendance_requests',
            'fingerspot_attendance_logs',
            'frontend_menu_user_access',
            'frontend_menus',
            'm_karyawan',
            'users',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        $this->createTables();

        FrontendMenu::query()->create([
            'key' => 'staff-attendance',
            'label' => 'Absensi Saya',
            'path' => '/staff/attendance',
            'allowed_levels' => '3',
            'is_active' => true,
        ]);
        FrontendMenu::query()->create([
            'key' => 'staff-approvals',
            'label' => 'Persetujuan Pengajuan',
            'path' => '/staff/approvals',
            'allowed_levels' => '3',
            'is_active' => true,
        ]);

        Http::fake([
            'nominatim.openstreetmap.org/*' => Http::response([
                'display_name' => 'Jalan Dago No. 10, Coblong, Kota Bandung',
                'address' => ['road' => 'Jalan Dago', 'house_number' => '10', 'city' => 'Kota Bandung'],
            ], 200),
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_karyawan_is_staff_level_classification(): void
    {
        $this->assertTrue((new Karyawan(['posisi_title' => 'Staff']))->isStaffLevel());
        $this->assertTrue((new Karyawan(['posisi_title' => 'Sr. Staff']))->isStaffLevel());
        $this->assertTrue((new Karyawan(['posisi' => 'Jr. Staff']))->isStaffLevel());
        $this->assertTrue((new Karyawan(['posisi_title' => 'Sales Staff']))->isStaffLevel());

        $this->assertFalse((new Karyawan(['posisi_title' => 'Supervisor']))->isStaffLevel());
        $this->assertFalse((new Karyawan(['posisi_title' => 'Leader']))->isStaffLevel());
        $this->assertFalse((new Karyawan(['posisi_title' => 'Asst. Manager']))->isStaffLevel());
        $this->assertFalse((new Karyawan(['posisi_title' => 'Manager']))->isStaffLevel());
        $this->assertFalse((new Karyawan(['posisi_title' => 'General Manager']))->isStaffLevel());
        $this->assertFalse((new Karyawan(['posisi_title' => 'Staff Supervisor']))->isStaffLevel());
    }

    public function test_karyawan_requires_selfie_approval_includes_asman_sales_only(): void
    {
        // Staff semua departemen -> wajib approval
        $this->assertTrue((new Karyawan(['posisi_title' => 'Staff', 'departement' => 'HRBP']))->requiresSelfieAttendanceApproval());
        $this->assertTrue((new Karyawan(['posisi_title' => 'Staff', 'departement' => 'Sales']))->requiresSelfieAttendanceApproval());

        // Asman / Asst. Manager khusus Sales -> wajib approval
        $this->assertTrue((new Karyawan(['posisi_title' => 'Asst. Manager', 'departement' => 'Sales']))->requiresSelfieAttendanceApproval());
        $this->assertTrue((new Karyawan(['posisi_title' => 'Sr. Asst. Manager', 'departement' => 'Sales']))->requiresSelfieAttendanceApproval());
        $this->assertTrue((new Karyawan(['posisi_title' => 'Asst.Manager', 'departement' => 'Sales']))->requiresSelfieAttendanceApproval());
        $this->assertTrue((new Karyawan(['posisi_title' => 'Assistant Manager', 'divisi' => 'Sales']))->requiresSelfieAttendanceApproval());
        $this->assertTrue((new Karyawan(['posisi_title' => 'Asst. Manager', 'jabatan' => 'Asst. Manager Sales', 'departement' => 'Commercial']))->requiresSelfieAttendanceApproval());
        $this->assertTrue((new Karyawan(['posisi_title' => 'Asst. Manager', 'jabatan' => 'Asst. Manager Sales', 'departement' => 'Sales Marketing']))->requiresSelfieAttendanceApproval());
        $this->assertTrue((new Karyawan(['posisi' => 'Asman Sales', 'departement' => 'Commercial']))->requiresSelfieAttendanceApproval());

        // Asman departemen non-Sales -> TIDAK wajib approval
        $this->assertFalse((new Karyawan(['posisi_title' => 'Asst. Manager', 'departement' => 'HRBP']))->requiresSelfieAttendanceApproval());
        $this->assertFalse((new Karyawan(['posisi_title' => 'Asst. Manager', 'departement' => 'Finance']))->requiresSelfieAttendanceApproval());
        $this->assertFalse((new Karyawan(['posisi_title' => 'Asst. Manager', 'departement' => 'Marketing']))->requiresSelfieAttendanceApproval());
        $this->assertFalse((new Karyawan(['posisi_title' => 'Asst. Manager', 'jabatan' => 'Asst. Manager Marketing', 'departement' => 'Sales Marketing']))->requiresSelfieAttendanceApproval());
        $this->assertFalse((new Karyawan(['posisi_title' => 'Asman', 'departement' => 'Activity']))->requiresSelfieAttendanceApproval());

        // Level selain Staff & Asman di departemen Sales -> TIDAK wajib approval
        $this->assertFalse((new Karyawan(['posisi_title' => 'Manager', 'jabatan' => 'Manager Sales', 'departement' => 'Sales']))->requiresSelfieAttendanceApproval());
        $this->assertFalse((new Karyawan(['posisi_title' => 'Supervisor', 'jabatan' => 'SPV Sales', 'departement' => 'Sales']))->requiresSelfieAttendanceApproval());
        $this->assertFalse((new Karyawan(['posisi_title' => 'GM', 'departement' => 'Sales']))->requiresSelfieAttendanceApproval());
    }

    public function test_staff_selfie_requires_direct_supervisor_approval_via_public_link_before_entering_attendance_logs(): void
    {
        $sentMessages = [];
        $mockWa = Mockery::mock(WhatsAppService::class);
        $mockWa->shouldReceive('sendMessage')
            ->andReturnUsing(function (string $phone, string $message) use (&$sentMessages): bool {
                $sentMessages[] = ['phone' => $phone, 'message' => $message];
                return true;
            });
        $this->app->instance(WhatsAppService::class, $mockWa);

        $indirect = $this->createEmployee('MGR001', 'Manager Indirect', '100', 'Manager', null, null, '0811000001');
        $supervisor = $this->createEmployee('SPV001', 'Atasan Langsung', '101', 'Supervisor', 'MGR001', null, '0811000002');
        $staff = $this->createEmployee('STF001', 'Budi Canvassing', '225', 'Staff', 'SPV001', 'MGR001', '0811000003');

        Sanctum::actingAs($staff);

        $samplePhoto = 'data:image/jpeg;base64,'.base64_encode('fake-selfie-image-bytes');

        // 1. Staff check-in -> stays pending, NOT in fingerspot_attendance_logs
        $response = $this->postJson('/api/staff/attendance/selfie', [
            'photo' => $samplePhoto,
            'latitude' => -6.8702031,
            'longitude' => 107.6283523,
            'visit_note' => 'Canvassing ke Toko Harapan Dago',
        ]);

        $response->assertCreated()
            ->assertJsonPath('requires_approval', true)
            ->assertJsonPath('approval_status', 'pending')
            ->assertJsonPath('attendance_type', 'Masuk')
            ->assertJsonPath('visit_note', 'Canvassing ke Toko Harapan Dago');

        $this->assertDatabaseCount('fingerspot_attendance_logs', 0);
        $this->assertDatabaseCount('selfie_attendance_requests', 1);

        $pending = SelfieAttendanceRequest::firstOrFail();
        $this->assertSame('pending', $pending->status);
        $this->assertSame('SPV001', $pending->supervisor_nik);
        $this->assertNotNull($pending->approval_token);
        $this->assertCount(1, $sentMessages);
        $this->assertSame('62811000002', $sentMessages[0]['phone']);
        $this->assertStringContainsString('Canvassing ke Toko Harapan Dago', $sentMessages[0]['message']);
        $this->assertStringContainsString('/api/approval/'.$pending->approval_token, $sentMessages[0]['message']);

        // 2. Second selfie same day while first is still pending -> detected as Pulang
        Carbon::setTestNow('2026-12-28 17:10:00');
        $this->postJson('/api/staff/attendance/selfie', [
            'photo' => $samplePhoto,
            'latitude' => -6.8702031,
            'longitude' => 107.6283523,
            'visit_note' => 'Selesai canvassing Dago',
        ])
            ->assertCreated()
            ->assertJsonPath('attendance_type', 'Pulang')
            ->assertJsonPath('requires_approval', true);

        // 3. Public approval page & photo work with token
        $this->get('/api/approval/'.$pending->approval_token)
            ->assertOk()
            ->assertSee('Budi Canvassing')
            ->assertSee('Canvassing ke Toko Harapan Dago');

        $this->get('/api/approval/'.$pending->approval_token.'/photo')
            ->assertOk();

        // 4. Approve via public link -> moves to fingerspot_attendance_logs with ORIGINAL scan_date (08:15:00)
        $this->post('/api/approval/'.$pending->approval_token.'/approve')
            ->assertOk();

        $pending->refresh();
        $this->assertSame('approved', $pending->status);
        $this->assertNull($pending->approval_token);
        $this->assertNotNull($pending->fingerspot_attendance_log_id);

        $log = FingerspotAttendanceLog::findOrFail($pending->fingerspot_attendance_log_id);
        $this->assertSame('225', $log->pin);
        $this->assertSame('2026-12-28 08:15:00', $log->scan_date->format('Y-m-d H:i:s'));
        $this->assertSame('Canvassing ke Toko Harapan Dago', $log->raw_payload['visit_note']);

        // 5. Reminder command notifies direct supervisor for remaining pending Pulang request
        $pulangPending = SelfieAttendanceRequest::where('attendance_type', 'pulang')->firstOrFail();
        $reminded = app(SelfieAttendanceApprovalService::class)->sendReminder($pulangPending, 1);
        $this->assertTrue($reminded);
        $this->assertSame(1, $pulangPending->fresh()->reminder_count);
        // Same slot same day is deduplicated
        $this->assertFalse(app(SelfieAttendanceApprovalService::class)->sendReminder($pulangPending->fresh(), 1));

        // 6. Indirect supervisor cannot decide selfie approval (only direct supervisor can)
        Sanctum::actingAs($indirect);
        $this->postJson('/api/staff/approvals/selfie_attendance/'.$pulangPending->id, [
            'decision' => 'approved',
        ])->assertForbidden();

        // 7. Direct supervisor rejects via portal -> does NOT enter attendance logs
        Sanctum::actingAs($supervisor);
        $this->postJson('/api/staff/approvals/selfie_attendance/'.$pulangPending->id, [
            'decision' => 'rejected',
            'reason' => 'Lokasi tidak sesuai jadwal',
        ])->assertOk();

        $this->assertSame('rejected', $pulangPending->fresh()->status);
        $this->assertDatabaseCount('fingerspot_attendance_logs', 1);
    }

    public function test_non_staff_selfie_auto_records_without_approval(): void
    {
        $supervisor = $this->createEmployee('SPV002', 'Supervisor Lapangan', '301', 'Supervisor', null, null, '0811000099');
        Sanctum::actingAs($supervisor);

        $samplePhoto = 'data:image/jpeg;base64,'.base64_encode('fake-selfie-image-bytes');

        $this->postJson('/api/staff/attendance/selfie', [
            'photo' => $samplePhoto,
            'latitude' => -6.8702031,
            'longitude' => 107.6283523,
            'visit_note' => 'Kunjungan klien area Bandung',
        ])
            ->assertCreated()
            ->assertJsonPath('requires_approval', false)
            ->assertJsonPath('approval_status', 'approved');

        $this->assertDatabaseCount('selfie_attendance_requests', 0);
        $this->assertDatabaseCount('fingerspot_attendance_logs', 1);
        $this->assertSame('Kunjungan klien area Bandung', FingerspotAttendanceLog::first()->raw_payload['visit_note']);
    }

    public function test_asman_sales_requires_approval_while_asman_non_sales_auto_records(): void
    {
        $sentMessages = [];
        $mockWa = Mockery::mock(WhatsAppService::class);
        $mockWa->shouldReceive('sendMessage')
            ->andReturnUsing(function (string $phone, string $message) use (&$sentMessages): bool {
                $sentMessages[] = ['phone' => $phone, 'message' => $message];
                return true;
            });
        $this->app->instance(WhatsAppService::class, $mockWa);

        $salesManager = $this->createEmployee('MGR010', 'Manager Sales', '401', 'Manager', null, null, '0811000401', 'Sales', 'Manager Sales');
        $asmanSales = $this->createEmployee('ASM001', 'Andi Asman Sales', '402', 'Asst. Manager', 'MGR010', null, '0811000402', 'Sales', 'Asst. Manager Sales');
        $asmanFinance = $this->createEmployee('ASM002', 'Dewi Asman Finance', '403', 'Asst. Manager', 'MGR010', null, '0811000403', 'Finance', 'Asst. Manager Finance');

        $samplePhoto = 'data:image/jpeg;base64,'.base64_encode('fake-selfie-image-bytes');

        // 1. Asman Sales -> wajib approval atasan langsung (Manager Sales)
        Sanctum::actingAs($asmanSales);
        $this->postJson('/api/staff/attendance/selfie', [
            'photo' => $samplePhoto,
            'latitude' => -6.8702031,
            'longitude' => 107.6283523,
            'visit_note' => 'Kunjungan sekolah B2B',
        ])
            ->assertCreated()
            ->assertJsonPath('requires_approval', true)
            ->assertJsonPath('approval_status', 'pending');

        $this->assertDatabaseCount('selfie_attendance_requests', 1);
        $this->assertDatabaseCount('fingerspot_attendance_logs', 0);
        $this->assertCount(1, $sentMessages);
        $this->assertSame('62811000401', $sentMessages[0]['phone']);
        $this->assertStringContainsString('Asst. Manager Sales', $sentMessages[0]['message']);

        // 2. Asman Finance (non-Sales) -> langsung masuk log absensi tanpa approval
        Sanctum::actingAs($asmanFinance);
        $this->postJson('/api/staff/attendance/selfie', [
            'photo' => $samplePhoto,
            'latitude' => -6.8702031,
            'longitude' => 107.6283523,
            'visit_note' => 'Meeting bank',
        ])
            ->assertCreated()
            ->assertJsonPath('requires_approval', false)
            ->assertJsonPath('approval_status', 'approved');

        $this->assertDatabaseCount('selfie_attendance_requests', 1);
        $this->assertDatabaseCount('fingerspot_attendance_logs', 1);
    }

    private function createEmployee(
        string $nik,
        string $name,
        string $pin,
        string $positionTitle,
        ?string $directSupervisorNik,
        ?string $indirectSupervisorNik,
        string $phone,
        string $department = 'Sales',
        ?string $jabatan = null
    ): User {
        $user = User::query()->create([
            'username' => $nik,
            'name' => $name,
            'email' => strtolower($nik).'@example.test',
            'password' => 'password',
            'level' => 3,
            'is_active' => true,
            'allow_mobile_attendance' => true,
            'must_change_password' => false,
        ]);

        Karyawan::query()->create([
            'nik' => $nik,
            'pin' => $pin,
            'nama_karyawan' => $name,
            'jabatan' => $jabatan ?: $positionTitle,
            'posisi' => $positionTitle,
            'posisi_title' => $positionTitle,
            'departement' => $department,
            'unit' => 'HQ',
            'no_hp' => $phone,
            'atasan_langsung_nik' => $directSupervisorNik,
            'atasan_tidak_langsung_nik' => $indirectSupervisorNik,
            'status_karyawan' => 'AKTIF',
        ]);

        return $user;
    }

    private function createTables(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('username')->unique();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->unsignedTinyInteger('level')->default(3);
            $table->boolean('is_active')->default(true);
            $table->boolean('allow_mobile_attendance')->default(false);
            $table->boolean('must_change_password')->default(false);
            $table->timestamps();
        });

        Schema::create('m_karyawan', function (Blueprint $table): void {
            $table->string('nik')->primary();
            $table->string('pin')->nullable();
            $table->string('nama_karyawan');
            $table->string('jabatan')->nullable();
            $table->string('posisi')->nullable();
            $table->string('posisi_level')->nullable();
            $table->string('posisi_title')->nullable();
            $table->string('departement')->nullable();
            $table->string('divisi')->nullable();
            $table->string('unit')->nullable();
            $table->string('no_hp')->nullable();
            $table->string('atasan_langsung_nik')->nullable();
            $table->string('atasan_tidak_langsung_nik')->nullable();
            $table->string('status_karyawan')->default('AKTIF');
            $table->timestamps();
        });

        Schema::create('frontend_menus', function (Blueprint $table): void {
            $table->id();
            $table->string('key')->unique();
            $table->string('label');
            $table->string('path');
            $table->string('icon')->nullable();
            $table->string('allowed_levels')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('frontend_menu_user_access', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('frontend_menu_id');
            $table->foreignId('user_id');
            $table->boolean('is_allowed');
            $table->timestamps();
        });

        Schema::create('fingerspot_attendance_logs', function (Blueprint $table): void {
            $table->id();
            $table->string('pin');
            $table->dateTime('scan_date');
            $table->string('verify')->nullable();
            $table->string('status_scan')->nullable();
            $table->string('trans_id')->nullable();
            $table->string('cloud_id')->nullable();
            $table->string('source')->nullable();
            $table->json('raw_payload')->nullable();
            $table->timestamps();
        });

        Schema::create('selfie_attendance_requests', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('karyawan_nik');
            $table->string('pin');
            $table->string('supervisor_nik')->nullable();
            $table->dateTime('scan_date');
            $table->string('attendance_type')->default('masuk');
            $table->string('status_scan')->default('0');
            $table->decimal('latitude', 10, 7);
            $table->decimal('longitude', 10, 7);
            $table->decimal('distance_meters', 10, 2)->nullable();
            $table->boolean('attendance_radius_required')->default(false);
            $table->string('photo_path');
            $table->string('photo_type')->default('image/jpeg');
            $table->text('location_address')->nullable();
            $table->text('visit_note')->nullable();
            $table->string('status')->default('pending');
            $table->string('approval_code')->nullable();
            $table->string('approval_token')->nullable();
            $table->timestamp('approval_token_expires_at')->nullable();
            $table->timestamp('manager_approved_at')->nullable();
            $table->unsignedBigInteger('manager_approved_by')->nullable();
            $table->string('approved_via')->nullable();
            $table->text('reject_reason')->nullable();
            $table->unsignedBigInteger('fingerspot_attendance_log_id')->nullable();
            $table->unsignedTinyInteger('reminder_count')->default(0);
            $table->timestamp('last_reminded_at')->nullable();
            $table->timestamps();
        });
    }
}
