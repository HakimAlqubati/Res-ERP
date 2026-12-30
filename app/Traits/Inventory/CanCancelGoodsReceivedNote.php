<?php

namespace App\Traits\Inventory;

use App\Models\GoodsReceivedNote;
use App\Modules\Stock\Actions\Cancellation\CancelGoodsReceivedNoteAction;

trait CanCancelGoodsReceivedNote
{
    public function cancelGoodsReceivedNote(GoodsReceivedNote $grn, string $reason): array
    {
        return app(CancelGoodsReceivedNoteAction::class)->execute($grn, $reason);
    }
}
