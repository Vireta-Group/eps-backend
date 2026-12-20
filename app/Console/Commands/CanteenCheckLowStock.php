<?php

namespace App\Console\Commands;

use App\Http\Controllers\Api\CanteenInventoryController;
use App\Models\CanteenPurchaseOrder;
use App\Models\CanteenRawMaterial;
use App\Models\CanteenStockUsage;
use App\Models\Tenant;
use App\Services\Notifications\NotificationEngine;
use Illuminate\Console\Command;

/**
 * Module 10 (Canteen §4) — Low Stock Alert:
 * Stock Minimum Level এর নিচে গেলে Canteen Manager/Admin কে notification।
 * Critical: ৩ দিনের Stock বাকি → Urgent Alert।
 * Stock নির্দিষ্ট Level এ নামলে Auto Purchase Order Draft হবে।
 */
class CanteenCheckLowStock extends Command
{
    protected $signature = 'canteen:check-low-stock';

    protected $description = 'Canteen low stock alerts (min level + critical 3-day) + auto purchase order draft';

    public function handle(NotificationEngine $notifications): int
    {
        $summary = ['alerts' => 0, 'critical' => 0, 'po_created' => 0];

        foreach (Tenant::all() as $tenant) {
            $materials = CanteenRawMaterial::where('tenant_id', $tenant->id)
                ->where('status', CanteenRawMaterial::STATUS_ACTIVE)
                ->whereColumn('current_stock', '<=', 'min_stock_level')
                ->get();

            foreach ($materials as $material) {
                // Average Daily Usage (শেষ ৩০ দিন)
                $avgDaily = (float) CanteenStockUsage::where('raw_material_id', $material->id)
                    ->where('created_at', '>=', now()->subDays(30))
                    ->sum('quantity') / 30;

                $daysLeft = $avgDaily > 0 ? (int) floor((float) $material->current_stock / $avgDaily) : null;
                $isCritical = $daysLeft !== null && $daysLeft <= 3; // ৩ দিনের Stock বাকি

                $notifications->trigger($tenant->id, 'canteen.stock.low', [
                    'material_name' => $material->name_bn,
                    'current_stock' => $material->current_stock . ' ' . $material->unit,
                    'min_level' => $material->min_stock_level . ' ' . $material->unit,
                    'days_left' => $daysLeft ?? 'অজানা',
                    'alert_level' => $isCritical ? 'জরুরি — ৩ দিনের কম stock' : 'Low stock',
                ]);

                $summary['alerts']++;

                if ($isCritical) {
                    $summary['critical']++;
                }
            }

            // Auto Purchase Order Draft (open auto PO না থাকলে)
            $openAuto = CanteenPurchaseOrder::where('tenant_id', $tenant->id)
                ->where('source', 'auto')
                ->whereIn('status', ['draft', 'approved', 'sent'])
                ->exists();

            if (! $openAuto && $materials->isNotEmpty()) {
                // Reorder Suggestion: avg daily usage × 7 days
                $po = $this->createAutoPo($tenant->id, $materials);

                if ($po) {
                    $summary['po_created']++;
                    $this->info("[{$tenant->name}] Auto PO draft created: {$po->po_number}");
                }
            }

            if ($materials->isNotEmpty()) {
                $this->info("[{$tenant->name}] {$materials->count()} low stock material(s).");
            }
        }

        $this->info('Alerts: ' . $summary['alerts'] . ', critical: ' . $summary['critical'] . ', PO drafts: ' . $summary['po_created']);

        return self::SUCCESS;
    }

    private function createAutoPo(string $tenantId, $materials): ?CanteenPurchaseOrder
    {
        $order = CanteenPurchaseOrder::create([
            'tenant_id' => $tenantId,
            'po_number' => 'PO-' . now()->format('ymd') . '-' . strtoupper(\Illuminate\Support\Str::random(4)),
            'source' => 'auto',
            'order_date' => today(),
            'status' => CanteenPurchaseOrder::STATUS_DRAFT,
        ]);

        $total = 0.0;

        foreach ($materials as $material) {
            $avgDaily = (float) CanteenStockUsage::where('raw_material_id', $material->id)
                ->where('created_at', '>=', now()->subDays(30))
                ->sum('quantity') / 30;

            $suggestedQty = max(round($avgDaily * 7, 3), (float) $material->min_stock_level);
            $estPrice = (float) $material->avg_cost_per_unit;
            $lineTotal = round($suggestedQty * $estPrice, 2);
            $total += $lineTotal;

            \App\Models\CanteenPurchaseOrderItem::create([
                'tenant_id' => $tenantId,
                'purchase_order_id' => $order->id,
                'raw_material_id' => $material->id,
                'quantity' => $suggestedQty,
                'estimated_unit_price' => $estPrice,
                'line_total' => $lineTotal,
                'reason' => "Low stock: {$material->current_stock} {$material->unit} (min {$material->min_stock_level})",
            ]);
        }

        $order->update([
            'total_amount' => round($total, 2),
            'supplier_name' => $materials->first()->supplier_name,
        ]);

        return $order->fresh();
    }
}
