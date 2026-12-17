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
        if (Schema::hasTable('users') && ! Schema::hasColumn('users', 'can_send_order_directly_to_store')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('can_send_order_directly_to_store')
                    ->default(false)
                    ->after('can_add_branch_order');
            });
        }

        if (Schema::hasTable('hr_employees') && ! Schema::hasColumn('hr_employees', 'can_send_order_directly_to_store')) {
            Schema::table('hr_employees', function (Blueprint $table) {
                $table->boolean('can_send_order_directly_to_store')
                    ->default(false)
                    ->after('can_add_branch_order');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('users') && Schema::hasColumn('users', 'can_send_order_directly_to_store')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('can_send_order_directly_to_store');
            });
        }

        if (Schema::hasTable('hr_employees') && Schema::hasColumn('hr_employees', 'can_send_order_directly_to_store')) {
            Schema::table('hr_employees', function (Blueprint $table) {
                $table->dropColumn('can_send_order_directly_to_store');
            });
        }
    }
};
