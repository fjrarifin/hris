<?php

namespace Tests\Feature\Api;

use App\Http\Services\WhatsAppService;
use App\Models\FrontendMenu;
use App\Models\Karyawan;
use App\Models\RecruitmentRequest;
use App\Models\RecruitmentVacancy;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

class HrRecruitmentRequestApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach (['hrd_audit_logs', 'recruitment_requests', 'recruitment_candidates', 'recruitment_vacancies', 'm_karyawan', 'frontend_menu_user_access', 'frontend_menus', 'users'] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('hrd_audit_logs', function (Blueprint $table): void {
            $table->id();
            $table->string('module');
            $table->string('action');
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

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('username')->unique();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->unsignedTinyInteger('level');
            $table->timestamps();
        });

        Schema::create('frontend_menus', function (Blueprint $table): void {
            $table->id();
            $table->string('key')->unique();
            $table->string('label');
            $table->string('path');
            $table->string('allowed_levels')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('frontend_menu_user_access', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('frontend_menu_id');
            $table->unsignedBigInteger('user_id');
            $table->boolean('is_allowed');
        });

        Schema::create('m_karyawan', function (Blueprint $table): void {
            $table->string('nik')->primary();
            $table->string('nama_karyawan');
            $table->string('jabatan')->nullable();
            $table->string('posisi_level')->nullable();
            $table->string('posisi_title')->nullable();
            $table->string('departement')->nullable();
            $table->string('unit')->nullable();
            $table->string('divisi')->nullable();
            $table->string('no_hp')->nullable();
            $table->string('nama_atasan_langsung')->nullable();
            $table->string('atasan_langsung_nik', 30)->nullable();
            $table->string('atasan_tidak_langsung_nik', 30)->nullable();
            $table->timestamps();
        });

        Schema::create('recruitment_vacancies', function (Blueprint $table): void {
            $table->id();
            $table->string('title', 150);
            $table->string('department', 100)->nullable();
            $table->string('unit', 100)->nullable();
            $table->text('description')->nullable();
            $table->enum('status', ['draft', 'open', 'closed'])->default('draft');
            $table->timestamps();
        });

        Schema::create('recruitment_requests', function (Blueprint $table): void {
            $table->id();
            $table->string('requester_nik', 30)->index();
            $table->string('title', 150);
            $table->string('position_level', 50)->nullable();
            $table->string('department', 100)->nullable();
            $table->string('unit', 100)->nullable();
            $table->integer('quantity')->default(1);
            $table->text('description')->nullable();
            $table->text('jobdesc')->nullable();
            $table->text('job_requirement')->nullable();
            $table->text('kpi')->nullable();
            $table->string('hiring_type', 30)->default('new_hiring');
            $table->string('replaced_employee_nik', 30)->nullable();
            $table->string('replaced_employee_name', 150)->nullable();
            $table->string('replaced_employee_position', 150)->nullable();
            $table->string('employment_status', 30)->default('pkwt');
            $table->string('direct_report_nik', 30)->nullable();
            $table->string('direct_report_name', 150)->nullable();
            $table->json('subordinates')->nullable();
            $table->boolean('requires_gm')->default(false);
            $table->string('approval_step', 30)->default('manager');
            $table->string('supervisor_nik', 30)->nullable();
            $table->string('supervisor_name', 150)->nullable();
            $table->string('supervisor_status', 30)->nullable();
            $table->timestamp('supervisor_approved_at')->nullable();
            $table->text('supervisor_notes')->nullable();
            $table->string('manager_nik', 30)->nullable();
            $table->string('manager_name', 150)->nullable();
            $table->string('manager_status', 30)->default('pending');
            $table->timestamp('manager_approved_at')->nullable();
            $table->text('manager_notes')->nullable();
            $table->string('gm_nik', 30)->nullable();
            $table->string('gm_name', 150)->nullable();
            $table->string('gm_status', 30)->nullable();
            $table->timestamp('gm_approved_at')->nullable();
            $table->text('gm_notes')->nullable();
            $table->string('hrbp_nik', 30)->nullable();
            $table->string('hrbp_name', 150)->nullable();
            $table->string('hrbp_status', 30)->default('pending');
            $table->timestamp('hrbp_approved_at')->nullable();
            $table->text('hrbp_notes')->nullable();
            $table->string('approval_token', 64)->nullable();
            $table->timestamp('approval_token_expires_at')->nullable();
            $table->string('hiring_status', 30)->default('pending');
            $table->date('request_date')->nullable();
            $table->date('start_date')->nullable();
            $table->date('finished_date')->nullable();
            $table->string('pic_hiring_nik', 30)->nullable();
            $table->string('pic_hiring_name', 150)->nullable();
            $table->enum('status', ['pending', 'approved', 'rejected'])->default('pending');
            $table->foreignId('vacancy_id')->nullable();
            $table->text('hrd_notes')->nullable();
            $table->timestamps();
        });

        FrontendMenu::query()->create([
            'key' => 'staff-recruitment-requests',
            'label' => 'Pengajuan Rekrutmen',
            'path' => '/staff/recruitment/requests',
            'allowed_levels' => '3',
        ]);

        FrontendMenu::query()->create([
            'key' => 'hr-recruitment-requests',
            'label' => 'Persetujuan Lowongan',
            'path' => '/hr/recruitment/requests',
            'allowed_levels' => '2',
        ]);
    }

    public function test_manager_can_submit_recruitment_request(): void
    {
        $managerUser = User::query()->create([
            'username' => 'MGR001',
            'name' => 'Manager HR',
            'email' => 'mgr@example.test',
            'password' => 'password',
            'level' => 3,
        ]);

        Karyawan::query()->create([
            'nik' => 'MGR001',
            'nama_karyawan' => 'Manager HR',
            'jabatan' => 'Manager',
            'posisi_title' => 'Manager',
            'departement' => 'Creative',
            'unit' => 'Design',
        ]);

        Sanctum::actingAs($managerUser);

        $response = $this->postJson('/api/staff/recruitment/requests', [
            'title' => 'Graphic Designer',
            'position_level' => 'Md.',
            'department' => 'Creative',
            'unit' => 'Design',
            'quantity' => 2,
            'description' => 'We need help for marketing designs.',
            'jobdesc' => 'Membuat materi visual harian dan kampanye promo.',
            'job_requirement' => 'Menguasai Adobe Photoshop, Illustrator, dan Figma.',
            'kpi' => 'Minimal 20 aset desain tepat waktu per bulan.',
            'hiring_type' => 'new_hiring',
            'employment_status' => 'pkwt',
            'requires_gm' => false,
        ]);

        $response->assertStatus(201);
        $this->assertDatabaseHas('recruitment_requests', [
            'title' => 'Graphic Designer',
            'position_level' => 'Md.',
            'requester_nik' => 'MGR001',
            'jobdesc' => 'Membuat materi visual harian dan kampanye promo.',
            'job_requirement' => 'Menguasai Adobe Photoshop, Illustrator, dan Figma.',
            'kpi' => 'Minimal 20 aset desain tepat waktu per bulan.',
            'hiring_type' => 'new_hiring',
            'employment_status' => 'pkwt',
        ]);
    }

    public function test_hrd_can_approve_recruitment_request_and_create_new_vacancy(): void
    {
        $hrdUser = User::query()->create([
            'username' => 'HRD001',
            'name' => 'HRD Staff',
            'email' => 'hrd@example.test',
            'password' => 'password',
            'level' => 2,
        ]);

        $request = RecruitmentRequest::query()->create([
            'requester_nik' => 'MGR001',
            'title' => 'Android Developer',
            'department' => 'IT Mobile',
            'unit' => 'Mobile Dev',
            'quantity' => 1,
            'status' => 'pending',
            'hiring_type' => 'new_hiring',
            'employment_status' => 'pkwt',
        ]);

        Sanctum::actingAs($hrdUser);

        $response = $this->postJson("/api/hr/recruitment/requests/{$request->id}/decide", [
            'status' => 'approved',
            'hrd_notes' => 'Approved and vacancy opened.',
            'vacancy_link_mode' => 'new',
        ]);

        $response->assertStatus(200);
        $request->refresh();
        $this->assertEquals('approved', $request->status);
        $this->assertEquals('accepted', $request->hiring_status);
        $this->assertNotNull($request->vacancy_id);
        $this->assertDatabaseHas('recruitment_vacancies', [
            'id' => $request->vacancy_id,
            'title' => 'Android Developer',
            'status' => 'open',
        ]);
    }

    public function test_hrd_can_manually_record_ongoing_replacement_request_without_approval_flow(): void
    {
        $whatsApp = Mockery::mock(WhatsAppService::class);
        $whatsApp->shouldNotReceive('sendMessage');
        $this->app->instance(WhatsAppService::class, $whatsApp);

        $hrdUser = User::query()->create([
            'username' => 'HRD001',
            'name' => 'Amalia HRBP',
            'email' => 'amalia@example.test',
            'password' => 'password',
            'level' => 2,
        ]);

        Karyawan::query()->create([
            'nik' => 'HRD001',
            'nama_karyawan' => 'Amalia HRBP',
            'jabatan' => 'HR Officer',
            'posisi_title' => 'HRBP',
            'departement' => 'HRBP',
            'unit' => 'People Partner',
        ]);

        Karyawan::query()->create([
            'nik' => 'SPV001',
            'nama_karyawan' => 'Budi Supervisor',
            'jabatan' => 'Supervisor',
            'posisi_title' => 'Supervisor',
            'departement' => 'Operasional',
            'unit' => 'Frontline',
        ]);

        Karyawan::query()->create([
            'nik' => 'EMP099',
            'nama_karyawan' => 'Siti Resign',
            'jabatan' => 'Cashier',
            'posisi_title' => 'Senior Cashier',
            'departement' => 'Operasional',
            'unit' => 'Frontline',
        ]);

        $vacancy = RecruitmentVacancy::query()->create([
            'title' => 'Senior Cashier',
            'department' => 'Operasional',
            'unit' => 'Frontline',
            'status' => 'open',
        ]);

        Sanctum::actingAs($hrdUser);

        $response = $this->postJson('/api/hr/recruitment/requests', [
            'input_mode' => 'manual_record',
            'requester_nik' => 'SPV001',
            'title' => 'Senior Cashier',
            'position_level' => 'Sr.',
            'department' => 'Operasional',
            'unit' => 'Frontline',
            'quantity' => 1,
            'hiring_type' => 'replacement',
            'replaced_employee_nik' => 'EMP099',
            'employment_status' => 'pkwt',
            'direct_report_nik' => 'SPV001',
            'request_date' => '2026-11-15',
            'start_date' => '2026-12-01',
            'hiring_status' => 'ongoing',
            'pic_hiring_nik' => 'HRD001',
            'vacancy_link_mode' => 'existing',
            'vacancy_id' => $vacancy->id,
            'description' => 'Menggantikan kasir yang resign.',
            'jobdesc' => 'Mengelola transaksi kasir dan rekonsiliasi harian.',
            'job_requirement' => 'Pengalaman kasir minimal 2 tahun, teliti dan jujur.',
            'kpi' => 'Selisih kas 0% dan akurasi laporan harian 100%.',
            'hrd_notes' => 'Input manual rekap hiring berjalan.',
        ]);

        $response->assertStatus(201);

        $created = RecruitmentRequest::query()->firstOrFail();
        $this->assertEquals('SPV001', $created->requester_nik);
        $this->assertEquals('Sr.', $created->position_level);
        $this->assertEquals('Mengelola transaksi kasir dan rekonsiliasi harian.', $created->jobdesc);
        $this->assertEquals('Pengalaman kasir minimal 2 tahun, teliti dan jujur.', $created->job_requirement);
        $this->assertEquals('Selisih kas 0% dan akurasi laporan harian 100%.', $created->kpi);
        $this->assertEquals('approved', $created->status);
        $this->assertEquals('completed', $created->approval_step);
        $this->assertEquals('ongoing', $created->hiring_status);
        $this->assertEquals('approved', $created->manager_status);
        $this->assertEquals('approved', $created->hrbp_status);
        $this->assertNull($created->approval_token);
        $this->assertEquals('Siti Resign', $created->replaced_employee_name);
        $this->assertEquals('Senior Cashier', $created->replaced_employee_position);
        $this->assertEquals('Budi Supervisor', $created->direct_report_name);
        $this->assertEquals('Amalia HRBP', $created->pic_hiring_name);
        $this->assertEquals($vacancy->id, $created->vacancy_id);
        $this->assertEquals('2026-11-15', $created->request_date->toDateString());
        $this->assertDatabaseHas('hrd_audit_logs', [
            'module' => 'RecruitmentRequest',
            'action' => 'created_manual',
            'subject_id' => (string) $created->id,
        ]);
    }

    public function test_hrd_manual_record_hired_creates_closed_vacancy_and_sets_finished_date(): void
    {
        $hrdUser = User::query()->create([
            'username' => 'HRD002',
            'name' => 'Amalia HRBP',
            'email' => 'amalia2@example.test',
            'password' => 'password',
            'level' => 2,
        ]);

        Karyawan::query()->create([
            'nik' => 'MGR002',
            'nama_karyawan' => 'Rina Manager',
            'jabatan' => 'Manager',
            'posisi_title' => 'Manager',
            'departement' => 'Finance',
            'unit' => 'Accounting',
        ]);

        Sanctum::actingAs($hrdUser);

        $response = $this->postJson('/api/hr/recruitment/requests', [
            'input_mode' => 'manual_record',
            'requester_nik' => 'MGR002',
            'title' => 'Tax Staff',
            'department' => 'Finance',
            'unit' => 'Accounting',
            'quantity' => 1,
            'hiring_type' => 'new_hiring',
            'employment_status' => 'pkwt',
            'requires_gm' => true,
            'hiring_status' => 'hired',
            'vacancy_link_mode' => 'new',
        ]);

        $response->assertStatus(201);

        $created = RecruitmentRequest::query()->firstOrFail();
        $this->assertEquals('hired', $created->hiring_status);
        $this->assertEquals('approved', $created->gm_status);
        $this->assertNotNull($created->finished_date);
        $this->assertNotNull($created->vacancy_id);
        $this->assertDatabaseHas('recruitment_vacancies', [
            'id' => $created->vacancy_id,
            'title' => 'Tax Staff',
            'status' => 'closed',
        ]);
    }

    public function test_hrd_can_submit_manual_request_with_approval_flow(): void
    {
        $whatsApp = Mockery::mock(WhatsAppService::class);
        $whatsApp->shouldReceive('sendMessage')
            ->once()
            ->with('081234567890', Mockery::type('string'))
            ->andReturn(['status' => true]);
        $this->app->instance(WhatsAppService::class, $whatsApp);

        $hrdUser = User::query()->create([
            'username' => 'HRD003',
            'name' => 'Amalia HRBP',
            'email' => 'amalia3@example.test',
            'password' => 'password',
            'level' => 2,
        ]);

        Karyawan::query()->create([
            'nik' => 'SPV010',
            'nama_karyawan' => 'Dedi SPV',
            'jabatan' => 'Supervisor',
            'posisi_title' => 'Supervisor',
            'departement' => 'Marketing',
            'unit' => 'Digital',
        ]);

        Karyawan::query()->create([
            'nik' => 'MGR010',
            'nama_karyawan' => 'Hendra Manager',
            'jabatan' => 'Manager',
            'posisi_title' => 'Manager',
            'departement' => 'Marketing',
            'unit' => 'Digital',
            'no_hp' => '081234567890',
        ]);

        Sanctum::actingAs($hrdUser);

        $response = $this->postJson('/api/hr/recruitment/requests', [
            'input_mode' => 'approval_flow',
            'requester_nik' => 'SPV010',
            'title' => 'Content Creator',
            'department' => 'Marketing',
            'unit' => 'Digital',
            'quantity' => 2,
            'hiring_type' => 'new_hiring',
            'employment_status' => 'pkwt',
            'requires_gm' => false,
        ]);

        $response->assertStatus(201);

        $created = RecruitmentRequest::query()->firstOrFail();
        $this->assertEquals('pending', $created->status);
        $this->assertEquals('pending', $created->hiring_status);
        $this->assertEquals('manager', $created->approval_step);
        $this->assertEquals('MGR010', $created->manager_nik);
        $this->assertNotNull($created->approval_token);
    }

    public function test_hrd_manual_request_validates_required_fields_and_options(): void
    {
        $hrdUser = User::query()->create([
            'username' => 'HRD004',
            'name' => 'Amalia HRBP',
            'email' => 'amalia4@example.test',
            'password' => 'password',
            'level' => 2,
        ]);

        Karyawan::query()->create([
            'nik' => 'SPV020',
            'nama_karyawan' => 'Andi SPV',
            'jabatan' => 'Supervisor',
            'posisi_title' => 'Supervisor',
            'departement' => 'IT',
            'unit' => 'Infra',
        ]);

        Sanctum::actingAs($hrdUser);

        $this->postJson('/api/hr/recruitment/requests', [
            'input_mode' => 'manual_record',
            'requester_nik' => 'SPV020',
            'title' => 'Network Engineer',
            'department' => 'IT',
            'unit' => 'Infra',
            'quantity' => 1,
            'hiring_type' => 'replacement',
            'employment_status' => 'pkwt',
        ])->assertStatus(422)->assertJsonValidationErrors(['replaced_employee_nik']);

        $this->getJson('/api/hr/recruitment/requests/options')
            ->assertStatus(200)
            ->assertJsonStructure([
                'recruiters',
                'all_employees',
                'position_titles',
                'position_levels',
                'departments',
                'units',
                'current_user',
            ]);
    }

    public function test_approval_chain_supervisor_manager_hrbp_notifies_recruitment_and_omits_kpi_in_wa(): void
    {
        $sentMessages = [];
        $whatsApp = Mockery::mock(WhatsAppService::class);
        $whatsApp->shouldReceive('sendMessage')
            ->andReturnUsing(function (string $phone, string $message) use (&$sentMessages) {
                $sentMessages[] = ['phone' => $phone, 'message' => $message];

                return ['status' => true];
            });
        $this->app->instance(WhatsAppService::class, $whatsApp);

        $leaderUser = User::query()->create([
            'username' => 'LDR001',
            'name' => 'Andi Leader',
            'email' => 'andi@example.test',
            'password' => 'password',
            'level' => 3,
        ]);

        Karyawan::query()->create([
            'nik' => 'LDR001',
            'nama_karyawan' => 'Andi Leader',
            'jabatan' => 'Leader',
            'posisi_level' => 'Sr.',
            'posisi_title' => 'Leader',
            'departement' => 'General Affair',
            'unit' => 'IT',
            'no_hp' => '081111111111',
            'atasan_langsung_nik' => 'SPV100',
        ]);

        Karyawan::query()->create([
            'nik' => 'SPV100',
            'nama_karyawan' => 'Fajar Supervisor',
            'jabatan' => 'Supervisor',
            'posisi_title' => 'Supervisor',
            'departement' => 'General Affair',
            'unit' => 'IT',
            'no_hp' => '082222222222',
            'atasan_langsung_nik' => 'MGR100',
        ]);

        Karyawan::query()->create([
            'nik' => 'MGR100',
            'nama_karyawan' => 'Prasetyo Manager',
            'jabatan' => 'Manager',
            'posisi_title' => 'Manager',
            'departement' => 'General Affair',
            'unit' => 'IT',
            'no_hp' => '083333333333',
        ]);

        Karyawan::query()->create([
            'nik' => 'HRBP01',
            'nama_karyawan' => 'Akmal Manager HRBP',
            'jabatan' => 'Manager',
            'posisi_title' => 'Manager',
            'departement' => 'HRBP',
            'unit' => 'HRBP',
            'no_hp' => '084444444444',
        ]);

        Karyawan::query()->create([
            'nik' => 'REC001',
            'nama_karyawan' => 'Amalia Recruitment',
            'jabatan' => 'Staff',
            'posisi_title' => 'Recruitment',
            'departement' => 'HRBP',
            'unit' => 'Recruitment',
            'no_hp' => '085555555555',
        ]);

        Karyawan::query()->create([
            'nik' => 'REC002',
            'nama_karyawan' => 'Nury HRBP',
            'jabatan' => 'Staff',
            'posisi_title' => 'HRBP',
            'departement' => 'HRBP',
            'unit' => 'HRBP',
            'no_hp' => '086666666666',
        ]);

        Karyawan::query()->create([
            'nik' => 'REC003',
            'nama_karyawan' => 'Irgi Back Office',
            'jabatan' => 'Staff',
            'posisi_title' => 'HRBP',
            'departement' => 'HRBP',
            'unit' => 'HRBP',
            'no_hp' => '087777777777',
        ]);

        Sanctum::actingAs($leaderUser);

        $this->postJson('/api/staff/recruitment/requests', [
            'title' => 'Staff',
            'position_level' => 'Jr.',
            'department' => 'General Affair',
            'unit' => 'IT',
            'quantity' => 1,
            'hiring_type' => 'new_hiring',
            'employment_status' => 'pkwt',
            'description' => 'Beban tiket IT harian meningkat 2x lipat.',
            'jobdesc' => 'Troubleshooting PC, printer, jaringan LAN, dan CCTV.',
            'job_requirement' => 'Minimal SMK/D3 IT, paham jaringan dasar.',
            'kpi' => 'SLA penyelesaian tiket maksimal 2 jam.',
            'requires_gm' => false,
        ])->assertStatus(201);

        $req = RecruitmentRequest::query()->firstOrFail();
        $this->assertEquals('supervisor', $req->approval_step);
        $this->assertEquals('SPV100', $req->supervisor_nik);
        $this->assertNull($req->start_date);
        $this->assertCount(1, $sentMessages);
        $this->assertEquals('082222222222', $sentMessages[0]['phone']);
        $this->assertStringContainsString('Posisi Pengaju', $sentMessages[0]['message']);
        $this->assertStringContainsString('Alasan Kebutuhan', $sentMessages[0]['message']);
        $this->assertStringContainsString('Jobdesc', $sentMessages[0]['message']);
        $this->assertStringContainsString('Job Requirement', $sentMessages[0]['message']);
        $this->assertStringNotContainsString('KPI', $sentMessages[0]['message']);

        // Step 1: Atasan Langsung approves -> moves to Manager Departemen
        $service = app(\App\Services\RecruitmentRequestApprovalService::class);
        $service->approve($req);
        $req->refresh();
        $this->assertEquals('approved', $req->supervisor_status);
        $this->assertEquals('manager', $req->approval_step);
        $this->assertNull($req->start_date);
        $this->assertEquals('083333333333', $sentMessages[1]['phone']);

        // Step 2: Manager Departemen approves -> moves to Manager HRBP
        $service->approve($req);
        $req->refresh();
        $this->assertEquals('approved', $req->manager_status);
        $this->assertEquals('hrbp', $req->approval_step);
        $this->assertNull($req->start_date);
        $this->assertEquals('084444444444', $sentMessages[2]['phone']);

        // Step 3: Manager HRBP approves -> completed, auto-sets start_date to today, notifies Requester + Amalia, Nury, Irgi!
        $service->approve($req);
        $req->refresh();
        $this->assertEquals('completed', $req->approval_step);
        $this->assertEquals('approved', $req->status);
        $this->assertEquals('accepted', $req->hiring_status);
        $this->assertEquals(now()->toDateString(), $req->start_date->toDateString());
        $notifiedPhones = array_column($sentMessages, 'phone');
        $this->assertContains('081111111111', $notifiedPhones); // Requester
        $this->assertContains('085555555555', $notifiedPhones); // Amalia
        $this->assertContains('086666666666', $notifiedPhones); // Nury
        $this->assertContains('087777777777', $notifiedPhones); // Irgi
        $amaliaMsg = collect($sentMessages)->firstWhere('phone', '085555555555')['message'];
        $this->assertStringContainsString('Tanggal Mulai Hiring', $amaliaMsg);
        $this->assertStringContainsString('Disetujui Oleh', $amaliaMsg);
        $this->assertStringContainsString('Prasetyo Manager', $amaliaMsg);
        $this->assertStringContainsString('Akmal Manager HRBP', $amaliaMsg);
    }
}
