<?php

namespace App\Services\Library;

use App\Models\LibraryAssetDepreciation;
use App\Models\LibraryBookCopy;
use App\Models\LibraryLostBook;
use App\Models\LibrarySetting;
use App\Models\LibraryWithdrawal;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

class LibraryAssetService
{
    public function settings(string $tenantId): LibrarySetting
    {
        return LibrarySetting::forTenant($tenantId);
    }

    /**
     * Value of a single copy under the given method.
     */
    public function copyValue(LibraryBookCopy $copy, string $method, float $ratePercent, ?Carbon $asOf = null): float
    {
        $asOf = ($asOf ? $asOf->copy() : now())->startOfDay();
        $purchasePrice = round(max(0, (float) ($copy->purchase_price ?? 0)), 2);

        if ($method === LibraryAssetDepreciation::METHOD_PURCHASE_PRICE) {
            return $purchasePrice;
        }

        if ($method === LibraryAssetDepreciation::METHOD_MARKET_VALUE) {
            $market = (float) ($copy->market_value ?? 0);

            return round(max(0, $market > 0 ? $market : $purchasePrice), 2);
        }

        // Straight-line depreciation by age.
        $purchaseDate = $copy->purchase_date
            ? Carbon::parse($copy->purchase_date)->startOfDay()
            : ($copy->created_at ? $copy->created_at->copy()->startOfDay() : null);
        if (! $purchaseDate) {
            return $purchasePrice;
        }

        $days = max(0, (int) round(abs($purchaseDate->diffInDays($asOf))));
        $ageYears = $days / 365.25;
        $rate = max(0, min(100, $ratePercent)) / 100;
        $remaining = max(0, 1 - ($rate * $ageYears));

        return round($purchasePrice * $remaining, 2);
    }

    /**
     * Total asset value with category-wise breakdown.
     */
    public function valuationReport(string $tenantId, string $method = LibraryAssetDepreciation::METHOD_PURCHASE_PRICE, ?Carbon $asOf = null): array
    {
        if (! in_array($method, LibraryAssetDepreciation::METHODS, true)) {
            throw new InvalidArgumentException('Invalid valuation method.');
        }

        $asOf = ($asOf ? $asOf->copy() : now())->startOfDay();
        $settings = $this->settings($tenantId);
        $rate = (float) ($settings->depreciation_rate_percent ?? 10);

        $copies = LibraryBookCopy::where('tenant_id', $tenantId)
            ->whereNotIn('status', [LibraryBookCopy::STATUS_WITHDRAWN, LibraryBookCopy::STATUS_LOST])
            ->with([
                'book:id,title_bn,title_en',
                'book.categories:id,name_bn,name_en',
            ])
            ->get();

        $totalValue = 0.0;
        $categories = [];

        foreach ($copies as $copy) {
            $value = $this->copyValue($copy, $method, $rate, $asOf);
            $totalValue += $value;

            $category = $copy->book?->categories?->first();
            $key = $category?->id ?? 'uncategorized';
            if (! isset($categories[$key])) {
                $categories[$key] = [
                    'category_id' => $category?->id,
                    'category_name' => $category
                        ? ($category->name_en ?: ($category->name_bn ?: 'Uncategorized'))
                        : 'Uncategorized',
                    'copies' => 0,
                    'total_value' => 0.0,
                ];
            }
            $categories[$key]['copies']++;
            $categories[$key]['total_value'] += $value;
        }

        $breakdown = array_map(function ($row) {
            $row['total_value'] = round($row['total_value'], 2);

            return $row;
        }, array_values($categories));
        usort($breakdown, fn ($a, $b) => $b['total_value'] <=> $a['total_value']);

        return [
            'method' => $method,
            'as_of' => $asOf->toDateString(),
            'depreciation_rate_percent' => $rate,
            'total_copies' => $copies->count(),
            'total_value' => round($totalValue, 2),
            'category_breakdown' => $breakdown,
        ];
    }

    /**
     * Annual asset report: opening stock, additions, deductions, closing
     * stock, total depreciation and net asset value.
     */
    public function annualReport(string $tenantId, int $year, ?string $method = null, ?float $ratePercent = null): array
    {
        $method ??= LibraryAssetDepreciation::METHOD_DEPRECIATION;
        if (! in_array($method, LibraryAssetDepreciation::METHODS, true)) {
            throw new InvalidArgumentException('Invalid valuation method.');
        }

        $settings = $this->settings($tenantId);
        $rate = $ratePercent ?? (float) ($settings->depreciation_rate_percent ?? 10);

        $yearStart = Carbon::create($year, 1, 1)->startOfDay();
        $yearEnd = Carbon::create($year, 12, 31)->endOfDay();
        $prevEnd = Carbon::create($year - 1, 12, 31)->endOfDay();

        $copies = LibraryBookCopy::where('tenant_id', $tenantId)
            ->with([
                'book:id,title_bn,title_en',
                'book.categories:id,name_bn,name_en',
            ])
            ->get();

        $withdrawals = LibraryWithdrawal::where('tenant_id', $tenantId)
            ->get(['copy_id', 'disposal_date', 'created_at'])
            ->keyBy('copy_id');

        $lostBooks = LibraryLostBook::where('tenant_id', $tenantId)
            ->whereNotNull('copy_id')
            ->get(['copy_id', 'lost_date', 'reported_at', 'created_at'])
            ->keyBy('copy_id');

        $opening = 0.0;
        $additions = 0.0;
        $deductions = 0.0;
        $closing = 0.0;
        $categories = [];

        foreach ($copies as $copy) {
            $acquired = $copy->purchase_date
                ? Carbon::parse($copy->purchase_date)->startOfDay()
                : ($copy->created_at ? $copy->created_at->copy()->startOfDay() : $yearStart);

            if ($acquired->gt($yearEnd)) {
                continue;
            }

            $deductedAt = $this->deductedDate($copy, $withdrawals->get($copy->id), $lostBooks->get($copy->id));

            $acquisitionValue = $this->copyValue($copy, $method, $rate, $acquired);

            $inStockPrev = $acquired->lte($prevEnd) && (! $deductedAt || $deductedAt->gt($prevEnd));
            $inStockEnd = $acquired->lte($yearEnd) && (! $deductedAt || $deductedAt->gt($yearEnd));

            $valuePrev = $inStockPrev ? $this->copyValue($copy, $method, $rate, $prevEnd) : 0.0;
            $valueEnd = $inStockEnd ? $this->copyValue($copy, $method, $rate, $yearEnd) : 0.0;

            $opening += $valuePrev;

            if ($acquired->gte($yearStart) && $acquired->lte($yearEnd)) {
                $additions += $acquisitionValue;
            }

            if ($deductedAt && $deductedAt->gte($yearStart) && $deductedAt->lte($yearEnd)) {
                $deductions += $acquired->gte($yearStart) ? $acquisitionValue : $valuePrev;
            }

            $closing += $valueEnd;

            if ($inStockEnd) {
                $category = $copy->book?->categories?->first();
                $key = $category?->id ?? 'uncategorized';
                if (! isset($categories[$key])) {
                    $categories[$key] = [
                        'category_id' => $category?->id,
                        'category_name' => $category
                            ? ($category->name_en ?: ($category->name_bn ?: 'Uncategorized'))
                            : 'Uncategorized',
                        'copies' => 0,
                        'total_value' => 0.0,
                    ];
                }
                $categories[$key]['copies']++;
                $categories[$key]['total_value'] += $valueEnd;
            }
        }

        $breakdown = array_map(function ($row) {
            $row['total_value'] = round($row['total_value'], 2);

            return $row;
        }, array_values($categories));
        usort($breakdown, fn ($a, $b) => $b['total_value'] <=> $a['total_value']);

        $preDepreciationClosing = $opening + $additions - $deductions;
        $totalDepreciation = $method === LibraryAssetDepreciation::METHOD_DEPRECIATION
            ? max(0, round($preDepreciationClosing - $closing, 2))
            : 0.0;

        return [
            'year' => $year,
            'method' => $method,
            'rate_percent' => round($rate, 2),
            'opening_stock_value' => round($opening, 2),
            'additions_value' => round($additions, 2),
            'deductions_value' => round($deductions, 2),
            'total_depreciation' => round($totalDepreciation, 2),
            'closing_stock_value' => round($closing, 2),
            'net_asset_value' => round($closing, 2),
            'category_breakdown' => $breakdown,
        ];
    }

    public function generateAnnualRecord(
        string $tenantId,
        int $year,
        ?string $method = null,
        ?string $userId = null,
        ?float $ratePercent = null,
        ?string $notes = null
    ): LibraryAssetDepreciation {
        $method ??= LibraryAssetDepreciation::METHOD_DEPRECIATION;
        $settings = $this->settings($tenantId);
        $rate = $ratePercent ?? (float) ($settings->depreciation_rate_percent ?? 10);

        $existing = LibraryAssetDepreciation::where('tenant_id', $tenantId)
            ->where('year', $year)
            ->first();

        if ($existing && $existing->status === 'recorded') {
            throw new InvalidArgumentException('Annual asset report for '.$year.' is already recorded in accounts.');
        }

        $report = $this->annualReport($tenantId, $year, $method, $rate);

        $payload = [
            'tenant_id' => $tenantId,
            'year' => $year,
            'method' => $method,
            'rate_percent' => round($rate, 2),
            'opening_stock_value' => $report['opening_stock_value'],
            'additions_value' => $report['additions_value'],
            'deductions_value' => $report['deductions_value'],
            'total_depreciation' => $report['total_depreciation'],
            'closing_stock_value' => $report['closing_stock_value'],
            'net_asset_value' => $report['net_asset_value'],
            'category_breakdown' => $report['category_breakdown'],
            'status' => 'generated',
            'generated_by' => $userId,
            'notes' => $notes,
        ];

        if ($existing) {
            $existing->update($payload);

            return $existing->fresh(['generator:id,name_bn,name_en']);
        }

        return LibraryAssetDepreciation::create($payload)
            ->fresh(['generator:id,name_bn,name_en']);
    }

    public function markRecorded(LibraryAssetDepreciation $record, array $data, ?string $userId): LibraryAssetDepreciation
    {
        if ($record->status === 'recorded') {
            throw new InvalidArgumentException('This asset report is already marked as recorded in accounts.');
        }

        $record->update([
            'status' => 'recorded',
            'accounts_recorded_at' => now(),
            'accounts_reference' => $data['accounts_reference'] ?? null,
        ]);

        return $record->fresh(['generator:id,name_bn,name_en']);
    }

    private function deductedDate(LibraryBookCopy $copy, ?LibraryWithdrawal $withdrawal, ?LibraryLostBook $lostBook): ?Carbon
    {
        if ($copy->status === LibraryBookCopy::STATUS_WITHDRAWN) {
            if ($withdrawal) {
                return $withdrawal->disposal_date
                    ? Carbon::parse($withdrawal->disposal_date)->startOfDay()
                    : $withdrawal->created_at?->copy()->startOfDay();
            }

            return $copy->updated_at?->copy()->startOfDay();
        }

        if ($copy->status === LibraryBookCopy::STATUS_LOST) {
            if ($lostBook) {
                $date = $lostBook->lost_date ?? $lostBook->reported_at ?? $lostBook->created_at;

                return $date ? Carbon::parse($date)->startOfDay() : null;
            }

            return $copy->updated_at?->copy()->startOfDay();
        }

        return null;
    }
}
