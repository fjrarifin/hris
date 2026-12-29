<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recruitment_requests', function (Blueprint $table): void {
            if (! Schema::hasColumn('recruitment_requests', 'position_level')) {
                $table->string('position_level', 50)->nullable()->after('title');
            }
            if (! Schema::hasColumn('recruitment_requests', 'jobdesc')) {
                $table->text('jobdesc')->nullable()->after('description');
            }
            if (! Schema::hasColumn('recruitment_requests', 'job_requirement')) {
                $table->text('job_requirement')->nullable()->after('jobdesc');
            }
            if (! Schema::hasColumn('recruitment_requests', 'kpi')) {
                $table->text('kpi')->nullable()->after('job_requirement');
            }
        });
    }

    public function down(): void
    {
        Schema::table('recruitment_requests', function (Blueprint $table): void {
            $columns = array_values(array_filter(
                ['position_level', 'jobdesc', 'job_requirement', 'kpi'],
                fn (string $column) => Schema::hasColumn('recruitment_requests', $column)
            ));

            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
