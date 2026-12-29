<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('employee_csat_profiles')) {
            Schema::create('employee_csat_profiles', function (Blueprint $table): void {
                $table->id();
                $table->string('employee_nik', 50)->unique();
                $table->string('public_token', 40)->unique();
                $table->boolean('is_active')->default(true)->index();
                $table->timestamp('token_rotated_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('employee_csat_indicators')) {
            Schema::create('employee_csat_indicators', function (Blueprint $table): void {
                $table->id();
                $table->string('code', 60)->unique();
                $table->string('label', 120);
                $table->string('description', 255)->nullable();
                $table->unsignedInteger('sort_order')->default(0);
                $table->boolean('is_active')->default(true)->index();
                $table->timestamps();
            });

            $now = now();
            DB::table('employee_csat_indicators')->insertOrIgnore([
                [
                    'code' => 'keramahan',
                    'label' => 'Keramahan & Sikap',
                    'description' => 'Senyum, salam, kesopanan, dan kenyamanan interaksi.',
                    'sort_order' => 1,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'code' => 'kecepatan',
                    'label' => 'Kecepatan & Ketanggapan',
                    'description' => 'Cepat merespons permintaan dan tidak membuat menunggu lama.',
                    'sort_order' => 2,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'code' => 'informasi',
                    'label' => 'Kejelasan Informasi',
                    'description' => 'Penjelasan aturan, promo, atau arahan mudah dipahami.',
                    'sort_order' => 3,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'code' => 'kerapian',
                    'label' => 'Kerapian & Profesionalisme',
                    'description' => 'Penampilan rapi, sigap, dan sikap profesional saat bertugas.',
                    'sort_order' => 4,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'code' => 'perhatian',
                    'label' => 'Kepedulian & Kesabaran',
                    'description' => 'Sabar menghadapi pengunjung dan peduli keselamatan anak/keluarga.',
                    'sort_order' => 5,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'code' => 'solusi',
                    'label' => 'Penyelesaian Masalah',
                    'description' => 'Membantu menyelesaikan kendala dengan tuntas.',
                    'sort_order' => 6,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            ]);
        }

        if (! Schema::hasTable('employee_csat_responses')) {
            Schema::create('employee_csat_responses', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('profile_id')->nullable()->index();
                $table->string('employee_nik', 50)->index();
                $table->unsignedTinyInteger('csat_score');
                $table->unsignedTinyInteger('nps_score')->nullable();
                $table->string('nps_category', 20)->nullable()->index();
                $table->json('indicator_codes')->nullable();
                $table->text('comment')->nullable();
                $table->string('customer_name', 120)->nullable();
                $table->string('customer_phone', 30)->nullable();

                $table->timestamp('submitted_at')->index();
                $table->date('attendance_date')->index();
                $table->string('attendance_scan_in', 12)->nullable();
                $table->string('attendance_scan_out', 12)->nullable();
                $table->string('attendance_status', 32)->default('no_checkin')->index();
                $table->string('validity_status', 32)->default('excluded_attendance')->index();
                $table->boolean('is_counted')->default(false)->index();
                $table->json('audit_flags')->nullable();
                $table->text('audit_note')->nullable();
                $table->unsignedBigInteger('audited_by')->nullable()->index();
                $table->timestamp('audited_at')->nullable();

                $table->string('ip_address', 45)->nullable();
                $table->string('device_hash', 64)->nullable()->index();
                $table->unsignedInteger('submit_duration_ms')->nullable();

                $table->string('follow_up_status', 20)->default('none')->index();
                $table->text('follow_up_notes')->nullable();
                $table->unsignedBigInteger('followed_up_by')->nullable()->index();
                $table->timestamp('followed_up_at')->nullable();

                $table->timestamps();

                $table->index(['employee_nik', 'submitted_at'], 'emp_csat_resp_nik_submitted_idx');
                $table->index(['employee_nik', 'is_counted', 'submitted_at'], 'emp_csat_resp_nik_counted_idx');
                $table->index(['attendance_date', 'validity_status'], 'emp_csat_resp_attdate_val_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_csat_responses');
        Schema::dropIfExists('employee_csat_indicators');
        Schema::dropIfExists('employee_csat_profiles');
    }
};
