<?php

use App\Models\GoodsReceivedNote;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('goods_received_notes')) {
            return;
        }

        DB::table('goods_received_notes')
            ->where('status', GoodsReceivedNote::STATUS_CANCELLED)
            ->where('cancelled', false)
            ->update(['cancelled' => true]);
    }

    public function down(): void
    {
        // Intentionally left empty: reverting synced cancelled flags would re-introduce inconsistent state.
    }
};
