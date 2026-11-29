<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('staff_payslip_inquiries')) {
            Schema::create('staff_payslip_inquiries', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('payroll_id')->index();
                $table->unsignedBigInteger('user_id')->index();
                $table->string('karyawan_nik', 50)->index();
                $table->string('category', 50)->default('general');
                $table->text('message');
                $table->string('status', 30)->default('open');
                $table->text('hr_response')->nullable();
                $table->unsignedBigInteger('responded_by')->nullable();
                $table->timestamp('responded_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('staff_letter_requests')) {
            Schema::create('staff_letter_requests', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('user_id')->index();
                $table->string('karyawan_nik', 50)->index();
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
        }

        if (Schema::hasTable('frontend_menus')) {
            $now = now();
            $menus = [
                [
                    'key' => 'staff-payslips',
                    'label' => 'Slip Gaji',
                    'path' => '/staff/payslips',
                    'icon' => 'i-lucide-wallet-cards',
                    'allowed_levels' => '3',
                    'sort_order' => 64,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'key' => 'staff-career',
                    'label' => 'Riwayat Karir',
                    'path' => '/staff/career',
                    'icon' => 'i-lucide-trending-up',
                    'allowed_levels' => '3',
                    'sort_order' => 65,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'key' => 'staff-letters',
                    'label' => 'Surat Keterangan',
                    'path' => '/staff/letters',
                    'icon' => 'i-lucide-file-badge',
                    'allowed_levels' => '3',
                    'sort_order' => 66,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            ];

            foreach ($menus as $menu) {
                DB::table('frontend_menus')->insertOrIgnore($menu);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('frontend_menus')) {
            DB::table('frontend_menus')
                ->whereIn('key', ['staff-payslips', 'staff-career', 'staff-letters'])
                ->delete();
        }

        Schema::dropIfExists('staff_letter_requests');
        Schema::dropIfExists('staff_payslip_inquiries');
    }
};
