<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('employee_csat_profiles') && ! Schema::hasColumn('employee_csat_profiles', 'monthly_target')) {
            Schema::table('employee_csat_profiles', function (Blueprint $table): void {
                $table->unsignedInteger('monthly_target')->default(0)->after('is_active');
            });
        }

        if (! Schema::hasTable('employee_csat_targets')) {
            Schema::create('employee_csat_targets', function (Blueprint $table): void {
                $table->id();
                $table->string('employee_nik', 50)->index();
                $table->string('period_month', 7)->index(); // YYYY-MM
                $table->unsignedInteger('target_count')->nullable();
                $table->timestamp('achieved_notified_at')->nullable();
                $table->timestamp('last_reminded_at')->nullable();
                $table->unsignedInteger('reminder_count')->default(0);
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();

                $table->unique(['employee_nik', 'period_month'], 'emp_csat_targets_nik_month_uq');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_csat_targets');

        if (Schema::hasTable('employee_csat_profiles') && Schema::hasColumn('employee_csat_profiles', 'monthly_target')) {
            Schema::table('employee_csat_profiles', function (Blueprint $table): void {
                $table->dropColumn('monthly_target');
            });
        }
    }
};
