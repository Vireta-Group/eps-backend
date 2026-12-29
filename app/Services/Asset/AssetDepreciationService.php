<?php

namespace App\Services\Asset;

use App\Models\AccountingVoucher;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AssetDepreciationEntry;
use App\Models\User;
use App\Services\Accounting\AccountingLedgerService;
use App\Services\Asset\Concerns\AssetHelpers;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class AssetDepreciationService
{
    use AssetHelpers;

    public function __construct(protected AccountingLedgerService $ledger)
    {
    }

    public function meta(string $tenantId): array
    {
        $currentYear = (int) now()->year;
        $depreciable = Asset::where('tenant_id', $tenantId)
            ->whereNotIn('status', [Asset::STATUS_DISPOSED, Asset::STATUS_LOST_STOLEN]);

        return [
            'feature' => 'Asset Depreciation & Valuation',
            'methods' => $this->keyOptions(AssetCategory::METHODS),
            'entry_statuses' => $this->keyOptions(AssetDepreciationEntry::STATUSES),
            'default_rates' => [
                ['category' => 'Building', 'method' => AssetCategory::METHOD_SLM, 'rate' => 2.5],
                ['category' => 'Furniture', 'method' => AssetCategory::METHOD_SLM, 'rate' => 10],
                ['category' => 'Computer/IT', 'method' => AssetCategory::METHOD_WDV, 'rate' => 25],
                ['category' => 'Vehicle', 'method' => AssetCategory::METHOD_WDV, 'rate' => 20],
                ['category' => 'Lab Equipment', 'method' => AssetCategory::METHOD_SLM, 'rate' => 15],
                ['category' => 'Audio/Visual', 'method' => AssetCategory::METHOD_SLM, 'rate' => 20],
                ['category' => 'Sports Equipment', 'method' => AssetCategory::METHOD_SLM, 'rate' => 25],
                ['category' => 'Medical Equipment', 'method' => AssetCategory::METHOD_SLM, 'rate' => 15],
            ],
            'current_year' => $currentYear,
            'stats' => [
                'total_assets' => Asset::where('tenant_id', $tenantId)->count(),
                'depreciable_assets' => (clone $depreciable)->count(),
                'fully_depreciated_assets' => (clone $depreciable)->where('is_fully_depreciated', true)->count(),
                'total_purchase_cost' => round((float) Asset::where('tenant_id', $tenantId)->sum('purchase_price'), 2),
                'total_accumulated_depreciation' => round((float) Asset::where('tenant_id', $tenantId)->sum('accumulated_depreciation'), 2),
                'total_net_book_value' => round((float) Asset::where('tenant_id', $tenantId)->sum('current_book_value'), 2),
                'posted_entries' => AssetDepreciationEntry::where('tenant_id', $tenantId)
                    ->where('status', AssetDepreciationEntry::STATUS_POSTED)
                    ->count(),
                'current_year_depreciation' => round((float) AssetDepreciationEntry::where('tenant_id', $tenantId)
                    ->where('period_year', $currentYear)
                    ->where('status', AssetDepreciationEntry::STATUS_POSTED)
                    ->sum('depreciation_amount'), 2),
            ],
        ];
    }

    /**
     * Resolve the effective depreciation setup (asset-level override, else category default).
     */
    public function setupFor(Asset $asset): array
    {
        if (! $asset->relationLoaded('category')) {
            $asset->load('category');
        }
        $category = $asset->category;
        $method = $asset->depreciation_method ?: ($category?->depreciation_method ?: AssetCategory::METHOD_SLM);
        $rate = $asset->depreciation_rate !== null
            ? (float) $asset->depreciation_rate
            : (float) ($category?->depreciation_rate ?? 0);
        $life = $asset->useful_life_years !== null
            ? (float) $asset->useful_life_years
            : ($category?->useful_life_years !== null ? (float) $category->useful_life_years : null);
        $start = $asset->depreciation_start_date ?: $asset->purchase_date;
        $cost = round((float) $asset->purchase_price, 2);
        $salvage = round((float) $asset->salvage_value, 2);
        $accumulated = round((float) $asset->accumulated_depreciation, 2);
        $bookValue = round((float) $asset->current_book_value, 2);
        if ($bookValue == 0.0 && $cost > 0 && $accumulated == 0.0) {
            $bookValue = $cost;
        }
        $remainingLife = null;
        if ($life !== null && $start) {
            $elapsedMonths = Carbon::parse($start)->startOfMonth()->diffInMonths(Carbon::today()->startOfMonth(), false);
            $usedYears = max(0, (int) $elapsedMonths) / 12;
            $remainingLife = round(max(0.0, $life - $usedYears), 2);
        }
        $isOverride = $asset->depreciation_method !== null
            || $asset->depreciation_rate !== null
            || $asset->useful_life_years !== null
            || $asset->depreciation_start_date !== null;

        return [
            'method' => $method,
            'method_label' => AssetCategory::METHODS[$method] ?? $method,
            'rate' => $rate,
            'useful_life_years' => $life,
            'start_date' => $start ? Carbon::parse($start)->toDateString() : null,
            'purchase_cost' => $cost,
            'salvage_value' => $salvage,
            'accumulated_depreciation' => $accumulated,
            'current_book_value' => $bookValue,
            'remaining_depreciable' => round(max(0.0, $cost - $salvage - $accumulated), 2),
            'remaining_useful_life_years' => $remainingLife,
            'source' => $isOverride ? 'asset_override' : 'category_default',
        ];
    }

    /**
     * Calculate depreciation for a single asset for one calendar month.
     *
     * SLM: Annual = (Cost - Salvage) / Useful Life (or Cost x Rate when no life), Monthly = Annual / 12.
     * WDV: Annual = Opening Book Value of the year x Rate, Monthly = Annual / 12.
     *
     * @return array<string, mixed>
     */
    public function calculateMonthlyDepreciation(Asset $asset, Carbon $monthDate): array
    {
        $setup = $this->setupFor($asset);
        $method = $setup['method'];
        $rate = $setup['rate'];
        $life = $setup['useful_life_years'];
        $cost = $setup['purchase_cost'];
        $salvage = $setup['salvage_value'];
        $accumulated = $setup['accumulated_depreciation'];
        $remaining = $setup['remaining_depreciable'];
        $monthDate = $monthDate->copy()->startOfMonth();
        $monthEnd = $monthDate->copy()->endOfMonth();

        $base = [
            'method' => $method,
            'rate' => $rate,
            'useful_life' => $life,
            'amount' => 0.0,
            'opening_value' => round($cost - $accumulated, 2),
            'accumulated_before' => $accumulated,
            'accumulated_after' => $accumulated,
            'closing_value' => round($cost - $accumulated, 2),
            'book_value_after' => round($cost - $accumulated, 2),
            'remaining_depreciable' => $remaining,
            'fully_depreciated_after' => false,
            'eligible' => false,
            'reason' => null,
        ];

        if (in_array($asset->status, [Asset::STATUS_DISPOSED, Asset::STATUS_LOST_STOLEN], true)) {
            $base['reason'] = 'Asset is disposed or lost/stolen.';

            return $base;
        }
        if ($setup['start_date'] && Carbon::parse($setup['start_date'])->gt($monthEnd)) {
            $base['reason'] = 'Depreciation start date is after this month.';

            return $base;
        }
        if ($asset->is_fully_depreciated || $remaining <= 0.004) {
            $base['reason'] = 'Asset is fully depreciated.';

            return $base;
        }

        $base['eligible'] = true;

        if ($method === AssetCategory::METHOD_WDV) {
            $year = (int) $monthDate->year;
            $month = (int) $monthDate->month;
            $yearOpeningBook = max(0.0, $cost - $accumulated);
            if ($month > 1) {
                $currentYearPosted = (float) AssetDepreciationEntry::where('tenant_id', $asset->tenant_id)
                    ->where('asset_id', $asset->id)
                    ->where('period_year', $year)
                    ->where('period_month', '<', $month)
                    ->where('status', AssetDepreciationEntry::STATUS_POSTED)
                    ->sum('depreciation_amount');
                $yearOpeningBook = max(0.0, $cost - max(0.0, $accumulated - $currentYearPosted));
            }
            $monthly = ($yearOpeningBook * ($rate / 100)) / 12;
        } else {
            $annual = ($life !== null && $life > 0)
                ? (($cost - $salvage) / $life)
                : ($cost * ($rate / 100));
            $monthly = $annual / 12;
        }

        $amount = round(max(0.0, min($monthly, $remaining)), 2);
        if ($amount <= 0) {
            $base['reason'] = 'Monthly depreciation amount is zero.';

            return $base;
        }

        $accumulatedAfter = round(min($cost - $salvage, $accumulated + $amount), 2);
        $bookAfter = round($cost - $accumulatedAfter, 2);

        $base['amount'] = $amount;
        $base['accumulated_after'] = $accumulatedAfter;
        $base['closing_value'] = $bookAfter;
        $base['book_value_after'] = $bookAfter;
        $base['fully_depreciated_after'] = ($cost - $salvage - $accumulatedAfter) <= 0.004;

        return $base;
    }

    public function previewMonthly(string $tenantId, int $year, int $month, ?string $assetId = null): array
    {
        $this->assertPeriod($year, $month);
        $monthDate = Carbon::create($year, $month, 1)->startOfMonth();
        $monthEnd = $monthDate->copy()->endOfMonth();
        $periodDate = $monthEnd->toDateString();

        $assets = Asset::where('tenant_id', $tenantId)
            ->when($assetId, fn ($q) => $q->where('id', $assetId))
            ->whereNotIn('status', [Asset::STATUS_DISPOSED, Asset::STATUS_LOST_STOLEN])
            ->whereDate('purchase_date', '<=', $periodDate)
            ->where(function ($q) use ($periodDate) {
                $q->whereNull('depreciation_start_date')->orWhereDate('depreciation_start_date', '<=', $periodDate);
            })
            ->with('category:id,name_en,code')
            ->orderBy('asset_code')
            ->get();

        $summary = [
            'tenant_id' => $tenantId,
            'period_year' => $year,
            'period_month' => $month,
            'period_date' => $periodDate,
            'eligible_assets' => $assets->count(),
            'eligible_count' => 0,
            'skipped_count' => 0,
            'total_depreciation' => 0.0,
            'items' => [],
        ];

        foreach ($assets as $asset) {
            $existing = AssetDepreciationEntry::where('tenant_id', $tenantId)
                ->where('asset_id', $asset->id)
                ->where('period_year', $year)
                ->where('period_month', $month)
                ->first();
            $calc = $this->calculateMonthlyDepreciation($asset, $monthDate);
            if ($existing) {
                $summary['skipped_count']++;
                $summary['items'][] = [
                    'asset_id' => $asset->id,
                    'asset_code' => $asset->asset_code,
                    'asset_name' => $asset->name_en,
                    'status' => 'already_posted',
                    'amount' => (float) $existing->depreciation_amount,
                    'entry_id' => $existing->id,
                ];
                continue;
            }
            if (! $calc['eligible'] || $calc['amount'] <= 0) {
                $summary['skipped_count']++;
                $summary['items'][] = [
                    'asset_id' => $asset->id,
                    'asset_code' => $asset->asset_code,
                    'asset_name' => $asset->name_en,
                    'status' => 'skipped',
                    'amount' => 0.0,
                    'reason' => $calc['reason'],
                ];
                continue;
            }
            $summary['eligible_count']++;
            $summary['total_depreciation'] = round($summary['total_depreciation'] + $calc['amount'], 2);
            $summary['items'][] = [
                'asset_id' => $asset->id,
                'asset_code' => $asset->asset_code,
                'asset_name' => $asset->name_en,
                'status' => 'eligible',
                'method' => $calc['method'],
                'rate' => $calc['rate'],
                'opening_value' => $calc['opening_value'],
                'amount' => $calc['amount'],
                'accumulated_after' => $calc['accumulated_after'],
                'closing_value' => $calc['closing_value'],
                'fully_depreciated_after' => $calc['fully_depreciated_after'],
            ];
        }

        return $summary;
    }

    /**
     * Monthly auto calculation + auto accounting posting:
     * Dr. Depreciation Expense / Cr. Accumulated Depreciation.
     */
    public function postMonthly(string $tenantId, int $year, int $month, ?User $actor = null, ?string $assetId = null): array
    {
        $this->assertPeriod($year, $month);
        $monthDate = Carbon::create($year, $month, 1)->startOfMonth();
        $monthEnd = $monthDate->copy()->endOfMonth();
        $periodDate = $monthEnd->toDateString();
        $periodMonth = $monthDate->format('Y-m');

        $expenseAccount = $this->ledger->resolveAccount($tenantId, 'depreciation_expense', 'expense');
        $accumulatedAccount = $this->ledger->resolveAccount($tenantId, 'accumulated_depreciation', 'asset');

        $assets = Asset::where('tenant_id', $tenantId)
            ->when($assetId, fn ($q) => $q->where('id', $assetId))
            ->whereNotIn('status', [Asset::STATUS_DISPOSED, Asset::STATUS_LOST_STOLEN])
            ->whereDate('purchase_date', '<=', $periodDate)
            ->where(function ($q) use ($periodDate) {
                $q->whereNull('depreciation_start_date')->orWhereDate('depreciation_start_date', '<=', $periodDate);
            })
            ->with('category:id,name_en,code')
            ->orderBy('asset_code')
            ->get();

        $summary = [
            'tenant_id' => $tenantId,
            'period_year' => $year,
            'period_month' => $month,
            'period_month_key' => $periodMonth,
            'period_date' => $periodDate,
            'eligible_assets' => $assets->count(),
            'posted_count' => 0,
            'already_posted_count' => 0,
            'skipped_count' => 0,
            'failed_count' => 0,
            'total_depreciation' => 0.0,
            'items' => [],
        ];

        foreach ($assets as $asset) {
            $existing = AssetDepreciationEntry::where('tenant_id', $tenantId)
                ->where('asset_id', $asset->id)
                ->where('period_year', $year)
                ->where('period_month', $month)
                ->first();
            if ($existing) {
                $summary['already_posted_count']++;
                $summary['items'][] = [
                    'asset_id' => $asset->id,
                    'asset_code' => $asset->asset_code,
                    'asset_name' => $asset->name_en,
                    'status' => 'already_posted',
                    'amount' => round((float) $existing->depreciation_amount, 2),
                    'entry_id' => $existing->id,
                ];
                continue;
            }

            $calc = $this->calculateMonthlyDepreciation($asset, $monthDate);
            if (! $calc['eligible'] || $calc['amount'] <= 0) {
                $summary['skipped_count']++;
                if (! $asset->is_fully_depreciated && $calc['remaining_depreciable'] <= 0.004) {
                    $asset->update([
                        'is_fully_depreciated' => true,
                        'current_book_value' => round((float) $asset->purchase_price - (float) $asset->accumulated_depreciation, 2),
                    ]);
                }
                $summary['items'][] = [
                    'asset_id' => $asset->id,
                    'asset_code' => $asset->asset_code,
                    'asset_name' => $asset->name_en,
                    'status' => 'skipped',
                    'amount' => 0.0,
                    'reason' => $calc['reason'],
                ];
                continue;
            }

            try {
                $outcome = DB::transaction(function () use (
                    $tenantId,
                    $asset,
                    $periodMonth,
                    $periodDate,
                    $year,
                    $month,
                    $calc,
                    $actor,
                    $expenseAccount,
                    $accumulatedAccount
                ) {
                    $voucher = $this->ledger->postVoucher([
                        'tenant_id' => $tenantId,
                        'voucher_type' => AccountingVoucher::TYPE_JOURNAL,
                        'voucher_date' => $periodDate,
                        'narration' => "Monthly asset depreciation - {$asset->asset_code} {$asset->name_en} ({$periodMonth})",
                        'module' => 'asset_management',
                        'reference_type' => 'asset',
                        'reference_id' => $asset->id,
                        'reference_action' => 'depreciate:'.$periodMonth,
                        'entries' => [
                            [
                                'account_id' => $expenseAccount->id,
                                'debit' => $calc['amount'],
                                'credit' => 0,
                                'description' => 'Depreciation expense - '.$asset->asset_code,
                            ],
                            [
                                'account_id' => $accumulatedAccount->id,
                                'debit' => 0,
                                'credit' => $calc['amount'],
                                'description' => 'Accumulated depreciation - '.$asset->asset_code,
                            ],
                        ],
                        'created_by' => $actor?->id,
                        'prepared_by' => $actor?->id,
                    ]);

                    $entry = AssetDepreciationEntry::create([
                        'tenant_id' => $tenantId,
                        'asset_id' => $asset->id,
                        'period_year' => $year,
                        'period_month' => $month,
                        'period_date' => $periodDate,
                        'opening_value' => $calc['opening_value'],
                        'depreciation_amount' => $calc['amount'],
                        'accumulated_depreciation' => $calc['accumulated_after'],
                        'closing_value' => $calc['closing_value'],
                        'method' => $calc['method'],
                        'rate_percent' => $calc['rate'],
                        'status' => AssetDepreciationEntry::STATUS_POSTED,
                        'voucher_id' => $voucher->id,
                        'posted_at' => now(),
                        'posted_by' => $actor?->id,
                        'notes' => 'Auto depreciation '.$periodMonth,
                    ]);

                    $asset->update([
                        'accumulated_depreciation' => $calc['accumulated_after'],
                        'current_book_value' => $calc['closing_value'],
                        'is_fully_depreciated' => $calc['fully_depreciated_after'],
                    ]);

                    return ['entry' => $entry, 'voucher' => $voucher];
                });

                $summary['posted_count']++;
                $summary['total_depreciation'] = round($summary['total_depreciation'] + $calc['amount'], 2);
                $summary['items'][] = [
                    'asset_id' => $asset->id,
                    'asset_code' => $asset->asset_code,
                    'asset_name' => $asset->name_en,
                    'status' => 'posted',
                    'method' => $calc['method'],
                    'rate' => $calc['rate'],
                    'amount' => $calc['amount'],
                    'opening_value' => $calc['opening_value'],
                    'accumulated_after' => $calc['accumulated_after'],
                    'closing_value' => $calc['closing_value'],
                    'fully_depreciated_after' => $calc['fully_depreciated_after'],
                    'voucher_id' => $outcome['voucher']->id,
                    'voucher_number' => $outcome['voucher']->voucher_number,
                    'entry_id' => $outcome['entry']->id,
                ];
            } catch (\Throwable $e) {
                $summary['failed_count']++;
                $summary['items'][] = [
                    'asset_id' => $asset->id,
                    'asset_code' => $asset->asset_code,
                    'asset_name' => $asset->name_en,
                    'status' => 'failed',
                    'amount' => $calc['amount'],
                    'error' => $e->getMessage(),
                ];
            }
        }

        if ($summary['posted_count'] > 0) {
            $this->assetLogAudit($tenantId, $actor, 'asset_depreciation_posted', 'asset', null, null, [
                'period_year' => $year,
                'period_month' => $month,
                'posted_count' => $summary['posted_count'],
                'total_depreciation' => $summary['total_depreciation'],
                'failed_count' => $summary['failed_count'],
            ]);
        }

        return $summary;
    }

    /**
     * Year-wise projected asset schedule with actual recorded depreciation for comparison.
     */
    public function assetSchedule(string $tenantId, string $assetId, ?int $fromYear = null, ?int $toYear = null): array
    {
        $asset = $this->findAsset($tenantId, $assetId);
        $asset->loadMissing('category:id,name_en,code');
        $setup = $this->setupFor($asset);
        $cost = $setup['purchase_cost'];
        $salvage = $setup['salvage_value'];
        $method = $setup['method'];
        $rate = $setup['rate'];
        $life = $setup['useful_life_years'];
        if (! $setup['start_date']) {
            $this->fail('asset', 'Asset has no purchase or depreciation start date.');
        }
        $start = Carbon::parse($setup['start_date']);
        $startYear = (int) $start->year;
        $startMonth = (int) $start->month;
        $fromYear = $fromYear ?: $startYear;
        if (! $toYear) {
            if ($life !== null && $life > 0) {
                $toYear = $startYear + (int) ceil($life) - 1;
            } elseif ($method === AssetCategory::METHOD_WDV && $rate > 0) {
                $toYear = $startYear + 50;
            } else {
                $toYear = $startYear;
            }
        }
        $toYear = max($fromYear, min($toYear, $fromYear + 100));

        $rows = [];
        $accumulated = 0.0;
        $totalDepreciation = 0.0;
        for ($year = $startYear; $year <= $toYear; $year++) {
            $months = $year === $startYear ? (12 - $startMonth + 1) : 12;
            $yearOpening = round($cost - $accumulated, 2);
            if ($method === AssetCategory::METHOD_WDV) {
                $annual = $yearOpening * ($rate / 100);
                $depreciation = $annual * ($months / 12);
            } else {
                $annual = ($life !== null && $life > 0)
                    ? (($cost - $salvage) / $life)
                    : ($cost * ($rate / 100));
                $depreciation = $annual * ($months / 12);
            }
            $remaining = round(max(0.0, $cost - $salvage - $accumulated), 2);
            $depreciation = round(min($depreciation, $remaining), 2);
            $accumulated = round(min(max(0.0, $cost - $salvage), $accumulated + $depreciation), 2);
            $yearClosing = round($cost - $accumulated, 2);
            if ($year >= $fromYear) {
                $recorded = round((float) AssetDepreciationEntry::where('tenant_id', $tenantId)
                    ->where('asset_id', $asset->id)
                    ->where('period_year', $year)
                    ->sum('depreciation_amount'), 2);
                $rows[] = [
                    'year' => $year,
                    'months' => $months,
                    'opening_value' => $yearOpening,
                    'depreciation' => $depreciation,
                    'closing_value' => $yearClosing,
                    'recorded_depreciation' => $recorded,
                ];
                $totalDepreciation = round($totalDepreciation + $depreciation, 2);
            }
            if ($remaining <= 0.004) {
                break;
            }
        }

        $entries = AssetDepreciationEntry::where('tenant_id', $tenantId)
            ->where('asset_id', $asset->id)
            ->orderBy('period_year')
            ->orderBy('period_month')
            ->get()
            ->map(fn (AssetDepreciationEntry $e) => [
                'id' => $e->id,
                'period_year' => (int) $e->period_year,
                'period_month' => (int) $e->period_month,
                'period_date' => $e->period_date?->toDateString(),
                'opening_value' => (float) $e->opening_value,
                'depreciation_amount' => (float) $e->depreciation_amount,
                'accumulated_depreciation' => (float) $e->accumulated_depreciation,
                'closing_value' => (float) $e->closing_value,
                'method' => $e->method,
                'rate_percent' => $e->rate_percent !== null ? (float) $e->rate_percent : null,
                'status' => $e->status,
                'voucher_id' => $e->voucher_id,
                'posted_at' => $e->posted_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        $last = $rows !== [] ? $rows[count($rows) - 1] : null;

        return [
            'asset_id' => $asset->id,
            'asset_code' => $asset->asset_code,
            'asset_name' => $asset->name_en,
            'category' => $asset->category?->name_en,
            'method' => $method,
            'method_label' => $setup['method_label'],
            'rate' => $rate,
            'useful_life_years' => $life,
            'purchase_cost' => $cost,
            'salvage_value' => $salvage,
            'start_date' => $start->toDateString(),
            'from_year' => $fromYear,
            'to_year' => $toYear,
            'rows' => $rows,
            'schedule' => $rows,
            'entries' => $entries,
            'totals' => [
                'depreciation' => $totalDepreciation,
                'closing_value' => $last['closing_value'] ?? round($cost, 2),
            ],
        ];
    }

    public function annualDepreciationReport(string $tenantId, int $year, ?string $categoryId = null): array
    {
        if ($year < 2000 || $year > 2100) {
            $this->fail('year', 'Year must be between 2000 and 2100.');
        }
        $start = "{$year}-01-01";
        $end = "{$year}-12-31";

        $query = Asset::where('tenant_id', $tenantId)
            ->whereDate('purchase_date', '<=', $end)
            ->with(['category:id,name_en,code'])
            ->when($categoryId, function ($q) use ($tenantId, $categoryId) {
                $q->whereIn('category_id', $this->categoryAndDescendantIds($tenantId, $categoryId));
            })
            ->orderBy('asset_code');

        $rows = [];
        $totals = [
            'assets_count' => 0,
            'opening_value' => 0.0,
            'depreciation' => 0.0,
            'closing_value' => 0.0,
        ];

        $query->chunk(200, function ($assets) use ($tenantId, $year, $end, &$rows, &$totals) {
            foreach ($assets as $asset) {
                $startDate = $asset->depreciation_start_date ?: $asset->purchase_date;
                if ($startDate && Carbon::parse($startDate)->toDateString() > $end) {
                    continue;
                }
                $priorDepreciation = round((float) AssetDepreciationEntry::where('tenant_id', $tenantId)
                    ->where('asset_id', $asset->id)
                    ->where('period_year', '<', $year)
                    ->where('status', AssetDepreciationEntry::STATUS_POSTED)
                    ->sum('depreciation_amount'), 2);
                $yearEntries = AssetDepreciationEntry::where('tenant_id', $tenantId)
                    ->where('asset_id', $asset->id)
                    ->where('period_year', $year)
                    ->where('status', AssetDepreciationEntry::STATUS_POSTED)
                    ->orderBy('period_month')
                    ->get();
                $depreciation = round((float) $yearEntries->sum('depreciation_amount'), 2);
                $opening = round(max(0.0, (float) $asset->purchase_price - $priorDepreciation), 2);
                $closing = round(max(0.0, $opening - $depreciation), 2);
                $row = [
                    'asset_id' => $asset->id,
                    'asset_code' => $asset->asset_code,
                    'asset_name' => $asset->name_en,
                    'category_id' => $asset->category_id,
                    'category' => $asset->category?->name_en,
                    'status' => $asset->status,
                    'purchase_date' => $asset->purchase_date?->toDateString(),
                    'purchase_cost' => round((float) $asset->purchase_price, 2),
                    'salvage_value' => round((float) $asset->salvage_value, 2),
                    'opening_value' => $opening,
                    'depreciation' => $depreciation,
                    'closing_value' => $closing,
                    'months_posted' => $yearEntries->count(),
                    'accumulated_depreciation' => round((float) $asset->accumulated_depreciation, 2),
                    'net_book_value' => round((float) $asset->current_book_value, 2),
                    'is_fully_depreciated' => (bool) $asset->is_fully_depreciated,
                ];
                $rows[] = $row;
                $totals['assets_count']++;
                $totals['opening_value'] += $opening;
                $totals['depreciation'] += $depreciation;
                $totals['closing_value'] += $closing;
            }
        });

        foreach ($totals as $key => $value) {
            $totals[$key] = $key === 'assets_count' ? (int) $value : round($value, 2);
        }

        return [
            'title' => 'Annual Depreciation Report',
            'year' => $year,
            'period_start' => $start,
            'period_end' => $end,
            'rows' => $rows,
            'totals' => $totals,
        ];
    }

    public function yearEndSummary(string $tenantId, int $year, ?string $categoryId = null): array
    {
        $report = $this->annualDepreciationReport($tenantId, $year, $categoryId);
        $groups = [];
        $fullyDepreciatedCount = 0;
        foreach ($report['rows'] as $row) {
            $key = $row['category_id'] ?: 'uncategorized';
            if (! isset($groups[$key])) {
                $groups[$key] = [
                    'category_id' => $row['category_id'],
                    'category' => $row['category'] ?: 'Uncategorized',
                    'assets_count' => 0,
                    'opening_value' => 0.0,
                    'depreciation' => 0.0,
                    'closing_value' => 0.0,
                    'fully_depreciated_count' => 0,
                ];
            }
            $groups[$key]['assets_count']++;
            $groups[$key]['opening_value'] += $row['opening_value'];
            $groups[$key]['depreciation'] += $row['depreciation'];
            $groups[$key]['closing_value'] += $row['closing_value'];
            if ($row['is_fully_depreciated']) {
                $groups[$key]['fully_depreciated_count']++;
                $fullyDepreciatedCount++;
            }
        }
        $categories = [];
        foreach ($groups as $group) {
            foreach (['opening_value', 'depreciation', 'closing_value'] as $field) {
                $group[$field] = round($group[$field], 2);
            }
            $categories[] = $group;
        }
        usort($categories, fn ($a, $b) => strcmp((string) $a['category'], (string) $b['category']));

        return [
            'title' => 'Year End Depreciation Summary',
            'year' => $year,
            'period_start' => $report['period_start'],
            'period_end' => $report['period_end'],
            'categories' => $categories,
            'totals' => $report['totals'],
            'fully_depreciated_count' => $fullyDepreciatedCount,
        ];
    }

    public function valuationReport(string $tenantId, array $filters = []): array
    {
        $query = Asset::where('tenant_id', $tenantId)
            ->with(['category:id,name_en,code', 'department:id,name_en,code'])
            ->orderBy('asset_code');

        if (! empty($filters['category_id'])) {
            $query->whereIn('category_id', $this->categoryAndDescendantIds($tenantId, (string) $filters['category_id']));
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        } else {
            $query->whereNotIn('status', [Asset::STATUS_DISPOSED, Asset::STATUS_LOST_STOLEN]);
        }
        if (! empty($filters['department_id'])) {
            $query->where('department_id', $filters['department_id']);
        }

        $assets = $query->get();
        $rows = [];
        $categoryTotals = [];
        $totals = [
            'assets_count' => 0,
            'purchase_cost' => 0.0,
            'total_depreciation' => 0.0,
            'net_book_value' => 0.0,
            'salvage_value' => 0.0,
        ];

        foreach ($assets as $asset) {
            $setup = $this->setupFor($asset);
            $purchaseCost = $setup['purchase_cost'];
            $accumulated = $setup['accumulated_depreciation'];
            $bookValue = $setup['current_book_value'];
            $row = [
                'asset_id' => $asset->id,
                'asset_code' => $asset->asset_code,
                'asset_name' => $asset->name_en,
                'category_id' => $asset->category_id,
                'category' => $asset->category?->name_en,
                'department' => $asset->department?->name_en,
                'status' => $asset->status,
                'purchase_date' => $asset->purchase_date?->toDateString(),
                'purchase_cost' => $purchaseCost,
                'salvage_value' => $setup['salvage_value'],
                'accumulated_depreciation' => $accumulated,
                'total_depreciation_to_date' => $accumulated,
                'net_book_value' => $bookValue,
                'current_book_value' => $bookValue,
                'method' => $setup['method'],
                'rate' => $setup['rate'],
                'useful_life_years' => $setup['useful_life_years'],
                'remaining_useful_life_years' => $setup['remaining_useful_life_years'],
                'remaining_depreciable' => $setup['remaining_depreciable'],
                'is_fully_depreciated' => (bool) $asset->is_fully_depreciated,
            ];
            $rows[] = $row;

            $catKey = $asset->category_id ?: 'uncategorized';
            if (! isset($categoryTotals[$catKey])) {
                $categoryTotals[$catKey] = [
                    'category_id' => $asset->category_id,
                    'category' => $asset->category?->name_en ?: 'Uncategorized',
                    'assets_count' => 0,
                    'purchase_cost' => 0.0,
                    'total_depreciation' => 0.0,
                    'net_book_value' => 0.0,
                ];
            }
            $categoryTotals[$catKey]['assets_count']++;
            $categoryTotals[$catKey]['purchase_cost'] += $purchaseCost;
            $categoryTotals[$catKey]['total_depreciation'] += $accumulated;
            $categoryTotals[$catKey]['net_book_value'] += $bookValue;

            $totals['assets_count']++;
            $totals['purchase_cost'] += $purchaseCost;
            $totals['total_depreciation'] += $accumulated;
            $totals['net_book_value'] += $bookValue;
            $totals['salvage_value'] += $setup['salvage_value'];
        }

        $categories = [];
        foreach ($categoryTotals as $group) {
            $group['purchase_cost'] = round($group['purchase_cost'], 2);
            $group['total_depreciation'] = round($group['total_depreciation'], 2);
            $group['net_book_value'] = round($group['net_book_value'], 2);
            $categories[] = $group;
        }
        usort($categories, fn ($a, $b) => strcmp((string) $a['category'], (string) $b['category']));
        foreach (['purchase_cost', 'total_depreciation', 'net_book_value', 'salvage_value'] as $field) {
            $totals[$field] = round($totals[$field], 2);
        }

        return [
            'title' => 'Asset Valuation Report',
            'as_of_date' => now()->toDateString(),
            'rows' => $rows,
            'category_totals' => $categories,
            'category_wise_total_value' => $categories,
            'school_total_asset_value' => $totals['net_book_value'],
            'total_purchase_cost' => $totals['purchase_cost'],
            'total_depreciation' => $totals['total_depreciation'],
            'total_net_book_value' => $totals['net_book_value'],
            'excluded_statuses' => empty($filters['status']) ? [Asset::STATUS_DISPOSED, Asset::STATUS_LOST_STOLEN] : [],
            'totals' => $totals,
        ];
    }

    public function annualRegisterReport(string $tenantId, int $year, array $filters = []): array
    {
        if ($year < 2000 || $year > 2100) {
            $this->fail('year', 'Year must be between 2000 and 2100.');
        }
        $start = "{$year}-01-01";
        $end = "{$year}-12-31";

        $query = Asset::where('tenant_id', $tenantId)
            ->whereBetween('purchase_date', [$start, $end])
            ->with(['category:id,name_en,code', 'department:id,name_en,code', 'supplierVendor:id,code,name'])
            ->orderBy('purchase_date')
            ->orderBy('asset_code');

        if (! empty($filters['category_id'])) {
            $query->whereIn('category_id', $this->categoryAndDescendantIds($tenantId, (string) $filters['category_id']));
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['department_id'])) {
            $query->where('department_id', $filters['department_id']);
        }

        $rows = [];
        $totals = [
            'assets_count' => 0,
            'total_purchase_value' => 0.0,
            'total_accumulated_depreciation' => 0.0,
            'total_net_book_value' => 0.0,
        ];
        $byCategory = [];
        $byStatus = [];

        $query->chunk(200, function ($assets) use (&$rows, &$totals, &$byCategory, &$byStatus) {
            foreach ($assets as $asset) {
                $purchasePrice = round((float) $asset->purchase_price, 2);
                $accumulated = round((float) $asset->accumulated_depreciation, 2);
                $bookValue = round((float) $asset->current_book_value, 2);
                if ($bookValue == 0.0 && $purchasePrice > 0 && $accumulated == 0.0) {
                    $bookValue = $purchasePrice;
                }
                $rows[] = [
                    'asset_id' => $asset->id,
                    'asset_code' => $asset->asset_code,
                    'category_asset_code' => $asset->category_asset_code,
                    'asset_name' => $asset->name_en,
                    'asset_name_bn' => $asset->name_bn,
                    'category_id' => $asset->category_id,
                    'category' => $asset->category?->name_en,
                    'department_id' => $asset->department_id,
                    'department' => $asset->department?->name_en,
                    'status' => $asset->status,
                    'condition_at_purchase' => $asset->condition_at_purchase,
                    'purchase_date' => $asset->purchase_date?->toDateString(),
                    'purchase_price' => $purchasePrice,
                    'purchase_currency' => $asset->purchase_currency,
                    'supplier_name' => $asset->supplier_name ?: $asset->supplierVendor?->name,
                    'invoice_number' => $asset->invoice_number,
                    'payment_method' => $asset->payment_method,
                    'asset_tag_number' => $asset->asset_tag_number,
                    'serial_number' => $asset->serial_number,
                    'model_number' => $asset->model_number,
                    'location' => $asset->location,
                    'accumulated_depreciation' => $accumulated,
                    'net_book_value' => $bookValue,
                ];

                $totals['assets_count']++;
                $totals['total_purchase_value'] += $purchasePrice;
                $totals['total_accumulated_depreciation'] += $accumulated;
                $totals['total_net_book_value'] += $bookValue;

                $catKey = $asset->category_id ?: 'uncategorized';
                if (! isset($byCategory[$catKey])) {
                    $byCategory[$catKey] = [
                        'category_id' => $asset->category_id,
                        'category' => $asset->category?->name_en ?: 'Uncategorized',
                        'assets_count' => 0,
                        'total_purchase_value' => 0.0,
                        'total_net_book_value' => 0.0,
                    ];
                }
                $byCategory[$catKey]['assets_count']++;
                $byCategory[$catKey]['total_purchase_value'] += $purchasePrice;
                $byCategory[$catKey]['total_net_book_value'] += $bookValue;

                if (! isset($byStatus[$asset->status])) {
                    $byStatus[$asset->status] = 0;
                }
                $byStatus[$asset->status]++;
            }
        });

        foreach (['total_purchase_value', 'total_accumulated_depreciation', 'total_net_book_value'] as $field) {
            $totals[$field] = round($totals[$field], 2);
        }
        $categories = [];
        foreach ($byCategory as $group) {
            $group['total_purchase_value'] = round($group['total_purchase_value'], 2);
            $group['total_net_book_value'] = round($group['total_net_book_value'], 2);
            $categories[] = $group;
        }
        usort($categories, fn ($a, $b) => strcmp((string) $a['category'], (string) $b['category']));

        return [
            'title' => 'Annual Asset Register Report',
            'year' => $year,
            'period_start' => $start,
            'period_end' => $end,
            'rows' => $rows,
            'by_category' => $categories,
            'by_status' => $byStatus,
            'totals' => $totals,
        ];
    }

    protected function assertPeriod(int $year, int $month): void
    {
        if ($year < 2000 || $year > 2100 || $month < 1 || $month > 12) {
            $this->fail('period', 'Invalid depreciation period (year/month).');
        }
    }
}
