<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('selfie_attendance_requests')) {
            return;
        }

        Schema::create('selfie_attendance_requests', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            $table->string('karyawan_nik', 50)->index();
            $table->string('pin', 50)->index();
            $table->string('supervisor_nik', 50)->nullable()->index();
            $table->dateTime('scan_date')->index();
            $table->string('attendance_type', 20)->default('masuk');
            $table->string('status_scan', 10)->default('0');
            $table->decimal('latitude', 10, 7);
            $table->decimal('longitude', 10, 7);
            $table->decimal('distance_meters', 10, 2)->nullable();
            $table->boolean('attendance_radius_required')->default(false);
            $table->string('photo_path', 255);
            $table->string('photo_type', 50)->default('image/jpeg');
            $table->text('location_address')->nullable();
            $table->text('visit_note')->nullable();
            $table->string('status', 20)->default('pending')->index();
            $table->string('approval_code', 30)->nullable()->unique();
            $table->string('approval_token', 100)->nullable()->unique();
            $table->timestamp('approval_token_expires_at')->nullable();
            $table->timestamp('manager_approved_at')->nullable();
            $table->unsignedBigInteger('manager_approved_by')->nullable();
            $table->string('approved_via', 30)->nullable();
            $table->text('reject_reason')->nullable();
            $table->unsignedBigInteger('fingerspot_attendance_log_id')->nullable()->index();
            $table->unsignedTinyInteger('reminder_count')->default(0);
            $table->timestamp('last_reminded_at')->nullable();
            $table->timestamps();

            $table->index(['supervisor_nik', 'status']);
            $table->index(['karyawan_nik', 'scan_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('selfie_attendance_requests');
    }
};
