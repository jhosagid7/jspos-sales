<?php

namespace App\Services;

use App\Models\Product;
use App\Models\SaleDetail;
use Illuminate\Support\Facades\DB;

class BuyingTrendService
{
    /**
     * Get buying trends for a customer in a specific warehouse based strictly on the last 3 months.
     * Returns a clean array of associative arrays (safe for Livewire 3 hydration & instant morphing).
     *
     * @param int $customerId
     * @param int $warehouseId
     * @param int $limit
     * @param int $months
     * @return array<int, array<string, mixed>>
     */
    public function getTrends(int $customerId, int $warehouseId, int $limit = 10, int $months = 3): array
    {
        $cutoffDate = now()->subMonths($months)->startOfDay();

        $rows = SaleDetail::query()
            ->join('sales', 'sale_details.sale_id', '=', 'sales.id')
            ->where('sales.customer_id', $customerId)
            ->where('sales.created_at', '>=', $cutoffDate)
            ->whereNull('sale_details.deleted_at')
            ->whereNull('sales.deleted_at')
            ->whereNotIn('sales.status', ['returned', 'deleted', 'cancelled'])
            ->select(
                'sale_details.product_id',
                DB::raw('COUNT(DISTINCT sales.id) as purchase_count'),
                DB::raw('SUM(sale_details.quantity) as total_qty'),
                DB::raw('MAX(sales.created_at) as last_purchased_at')
            )
            ->groupBy('sale_details.product_id')
            ->orderByDesc('purchase_count')
            ->orderByDesc('total_qty')
            ->orderByDesc('last_purchased_at')
            ->limit($limit * 3)
            ->get();

        if ($rows->isEmpty()) {
            return [];
        }

        $productIds = $rows->pluck('product_id')->unique()->values()->all();

        $productsById = Product::query()
            ->whereIn('id', $productIds)
            ->whereNull('deleted_at')
            ->with(['warehouses' => function ($q) use ($warehouseId) {
                $q->where('warehouse_id', $warehouseId);
            }, 'images'])
            ->get()
            ->keyBy('id');

        $trends = [];
        foreach ($rows as $row) {
            $product = $productsById->get($row->product_id);
            if (!$product) {
                continue;
            }

            $warehouseRel = $product->warehouses->first();
            $stock = $warehouseRel ? (float) ($warehouseRel->pivot->stock_qty ?? 0) : 0.0;
            if ($stock <= 0) {
                continue;
            }

            $trends[] = [
                'id' => (int) $product->id,
                'name' => (string) $product->name,
                'photo' => $product->photo,
                'stock_qty' => $stock,
                'price' => (float) $product->price,
                'purchase_count' => (int) $row->purchase_count,
                'total_qty' => (float) $row->total_qty,
            ];

            if (count($trends) >= $limit) {
                break;
            }
        }

        return $trends;
    }
}
