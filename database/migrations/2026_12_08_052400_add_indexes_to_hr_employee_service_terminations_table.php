<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasTable('hr_employee_service_terminations')) {
            return;
        }

        Schema::table('hr_employee_service_terminations', function (Blueprint $table) {
            $table->index(['status', 'deleted_at'], 'hr_emp_term_status_deleted_idx');
            $table->index(['branch_id', 'status', 'deleted_at'], 'hr_emp_term_branch_status_deleted_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (! Schema::hasTable('hr_employee_service_terminations')) {
            return;
        }

        Schema::table('hr_employee_service_terminations', function (Blueprint $table) {
            $table->dropIndex('hr_emp_term_status_deleted_idx');
            $table->dropIndex('hr_emp_term_branch_status_deleted_idx');
        });
    }
};
