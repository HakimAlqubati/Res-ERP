<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * فهرس مركّب لتسريع جلب آخر حركة (remaining_quantity) حتى تاريخ الجرد (inventory_date)
     * لكل (store_id, product_id) مع استبعاد السجلات المحذوفة منطقياً.
     */
    public function up(): void
    {
        Schema::table('inventory_transactions', function (Blueprint $table) {
            $table->index(
                ['store_id', 'deleted_at', 'product_id', 'movement_date', 'id'],
                'idx_inv_trx_store_deleted_product_date_id'
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('inventory_transactions', function (Blueprint $table) {
            $table->dropIndex('idx_inv_trx_store_deleted_product_date_id');
        });
    }
};
