<?php

namespace App\Services\Reports\ResellerBranches;

class ResellerDeliveryOrderTotalsCalculator
{
    /**
     * Calculate raw and formatted totals for reseller delivery order report rows.
     *
     * @param  array<int, object>  $reportRows
     * @return array{
     *     total_quantity_raw: float,
     *     total_quantity: string,
     *     total_price_raw: float,
     *     total_price: string
     * }
     */
    public function calculate(array $reportRows): array
    {
        $totalQuantity = $this->sumQuantity($reportRows);
        $totalPrice = $this->sumSubtotal($reportRows);

        return [
            'total_quantity_raw' => $totalQuantity,
            'total_quantity' => formatQunantity($totalQuantity),
            'total_price_raw' => $totalPrice,
            'total_price' => formatMoneyWithCurrency($totalPrice),
        ];
    }

    /**
     * Sum net quantities using raw numeric values to avoid formatted-string truncation.
     *
     * @param  array<int, object>  $reportRows
     */
    private function sumQuantity(array $reportRows): float
    {
        $total = 0.0;

        foreach ($reportRows as $row) {
            $total += (float) ($row->quantity_raw ?? 0);
        }

        return $total;
    }

    /**
     * Sum cost-based subtotals across all report rows.
     *
     * @param  array<int, object>  $reportRows
     */
    private function sumSubtotal(array $reportRows): float
    {
        $total = 0.0;

        foreach ($reportRows as $row) {
            $total += (float) ($row->subtotal_raw ?? 0);
        }

        return $total;
    }
}
