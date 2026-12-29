<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recruitment_requests', function (Blueprint $table): void {
            if (! Schema::hasColumn('recruitment_requests', 'supervisor_nik')) {
                $table->string('supervisor_nik', 30)->nullable()->after('approval_step');
            }
            if (! Schema::hasColumn('recruitment_requests', 'supervisor_name')) {
                $table->string('supervisor_name', 150)->nullable()->after('supervisor_nik');
            }
            if (! Schema::hasColumn('recruitment_requests', 'supervisor_status')) {
                $table->string('supervisor_status', 30)->nullable()->after('supervisor_name');
            }
            if (! Schema::hasColumn('recruitment_requests', 'supervisor_approved_at')) {
                $table->timestamp('supervisor_approved_at')->nullable()->after('supervisor_status');
            }
            if (! Schema::hasColumn('recruitment_requests', 'supervisor_notes')) {
                $table->text('supervisor_notes')->nullable()->after('supervisor_approved_at');
            }
        });

        $driver = DB::getDriverName();
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE recruitment_requests MODIFY COLUMN approval_step VARCHAR(30) NOT NULL DEFAULT 'manager'");
        } elseif ($driver === 'pgsql') {
            DB::statement('ALTER TABLE recruitment_requests DROP CONSTRAINT IF EXISTS recruitment_requests_approval_step_check');
            DB::statement("ALTER TABLE recruitment_requests ADD CONSTRAINT recruitment_requests_approval_step_check CHECK (approval_step IN ('supervisor', 'manager', 'gm', 'hrbp', 'completed', 'rejected'))");
        }
    }

    public function down(): void
    {
        Schema::table('recruitment_requests', function (Blueprint $table): void {
            $columns = array_values(array_filter(
                ['supervisor_nik', 'supervisor_name', 'supervisor_status', 'supervisor_approved_at', 'supervisor_notes'],
                fn (string $column) => Schema::hasColumn('recruitment_requests', $column)
            ));

            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
