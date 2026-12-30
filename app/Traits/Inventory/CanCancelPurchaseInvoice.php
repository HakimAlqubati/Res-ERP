<?php

namespace App\Traits\Inventory;

use App\Models\PurchaseInvoice;
use App\Modules\Stock\Actions\Cancellation\CancelPurchaseInvoiceAction;

trait CanCancelPurchaseInvoice
{
    public function cancelPurchaseInvoice(PurchaseInvoice $invoice, string $reason): array
    {
        return app(CancelPurchaseInvoiceAction::class)->execute($invoice, $reason);
    }
}
