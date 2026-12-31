<?php

namespace App\Services\Asset;

use App\Models\Asset;
use App\Models\AssetAllocation;
use App\Models\AssetAuditCampaign;
use App\Models\AssetAuditItem;
use App\Models\AssetCategory;
use App\Models\AssetDepreciationEntry;
use App\Models\AssetDisposal;
use App\Models\AssetMaintenanceCostRecord;
use App\Models\AssetMaintenanceRequest;
use App\Models\AssetMaintenanceSchedule;
use App\Services\Asset\Concerns\AssetHelpers;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class AssetReportService
{
    use AssetHelpers;

    public function meta(string $tenantId): array
    {
        return [
            'feature' => 'Asset Reports',
            'report_types' => [
                ['value' => 'asset_register', 'label' => 'Asset Register Report'],
                ['value' => 'depreciation', 'label' => 'Depreciation Report'],
                ['value' => 'maintenance', 'label' => 'Maintenance Report'],
                ['value' => 'disposal', 'label' => 'Disposal Report'],
                ['value' => 'audit', 'label' => 'Audit Report'],
            ],
            'formats' => ['json', 'xlsx', 'csv', 'pdf', 'print'],
            'categories' => AssetCategory::where('tenant_id', $tenantId)
                ->orderBy('name_en')
                ->get(['id', 'name_en', 'code'])
                ->map(fn (AssetCategory $c) => ['id' => $c->id, 'name_en' => $c->name_en, 'code' => $c->code])
                ->values()->all(),
            'statuses' => $this->keyOptions(Asset::STATUSES),
            'conditions' => $this->keyOptions(Asset::CONDITIONS),
            'depreciation_statuses' => $this->keyOptions(AssetDepreciationEntry::STATUSES),
            'current_year' => (int) now()->year,
            'current_month' => (int) now()->month,
        ];
    }

    public function assetRegister(string $tenantId, array $filters = []): array
    {
        $query = $this->assetRegisterQuery($tenantId, $filters);
        $assets = $query->orderBy('asset_code')->get();
        $items = $assets->map(fn (Asset $asset) => $this->assetRegisterRow($asset))->values()->all();
        $totalPurchase = round((float) $assets->sum(fn (Asset $a) => (float) $a->purchase_price), 2);
        $totalBook = round((float) $assets->sum(fn (Asset $a) => (float) $a->current_book_value), 2);
        $printHtml = $this->assetPrintHtml(
            'Official Asset Register',
            $this->schoolCodeForTenant($tenantId),
            [
                'Report' => 'Active Asset Register (Disposed assets excluded)',
                'Total Assets' => count($items),
                'Total Purchase Cost' => number_format($totalPurchase, 2),
                'Total Current Book Value' => number_format($totalBook, 2),
                'Generated At' => now()->toDateTimeString(),
            ],
            ['Code', 'Name', 'Category', 'Purchase Date', 'Purchase Cost', 'Current Book Value', 'Location', 'Custodian', 'Condition', 'Status'],
            array_map(fn ($r) => [
                $r['asset_code'], $r['name'], $r['category_name'], $r['purchase_date'],
                number_format($r['purchase_cost'], 2), number_format($r['current_book_value'], 2),
                $r['location'], $r['custodian'], $r['condition_label'], $r['status_label'],
            ], $items)
        );

        return [
            'report_type' => 'asset_register',
            'filters' => $this->normalizeFilters($filters),
            'summary' => [
                'total_assets' => count($items),
                'total_purchase_cost' => $totalPurchase,
                'total_current_book_value' => $totalBook,
                'excluded_disposed' => true,
            ],
            'items' => $items,
            'assets' => $items,
            'print_html' => $printHtml,
            'generated_at' => now()->toIso8601String(),
        ];
    }

    public function assetRegisterExport(string $tenantId, array $filters = []): array
    {
        $headers = ['Asset Code', 'Asset Name', 'Category', 'Purchase Date', 'Purchase Cost', 'Current Book Value', 'Location', 'Custodian', 'Condition', 'Status'];
        $rows = [];
        $query = $this->assetRegisterQuery($tenantId, $filters)->orderBy('asset_code');
        $query->chunkById(500, function ($assets) use (&$rows) {
            foreach ($assets as $asset) {
                $row = $this->assetRegisterRow($asset);
                $rows[] = [
                    $row['asset_code'], $row['name'], $row['category_name'], $row['purchase_date'],
                    $row['purchase_cost'], $row['current_book_value'], $row['location'],
                    $row['custodian'], $row['condition_label'], $row['status_label'],
                ];
            }
        }, 'assets.id', 'id');

        return ['filename' => 'asset_register_'.now()->format('Ymd_His'), 'headers' => $headers, 'rows' => $rows];
    }

    public function depreciationReport(string $tenantId, array $filters = []): array
    {
        $year = (int) ($filters['year'] ?? now()->year);
        $month = ! empty($filters['month']) ? (int) $filters['month'] : null;
        $assetId = ! empty($filters['asset_id']) ? (string) $filters['asset_id'] : null;
        $categoryId = ! empty($filters['category_id']) ? (string) $filters['category_id'] : null;
        $categoryIds = $categoryId ? $this->categoryAndDescendantIds($tenantId, $categoryId) : null;

        $base = AssetDepreciationEntry::query()
            ->from('asset_depreciation_entries as e')
            ->join('assets as a', function ($join) use ($tenantId) {
                $join->on('a.id', '=', 'e.asset_id')->where('a.tenant_id', '=', $tenantId);
            })
            ->leftJoin('asset_categories as c', function ($join) use ($tenantId) {
                $join->on('c.id', '=', 'a.category_id')->where('c.tenant_id', '=', $tenantId);
            })
            ->where('e.tenant_id', $tenantId)
            ->where('e.period_year', $year)
            ->where('e.status', AssetDepreciationEntry::STATUS_POSTED);
        if ($month !== null) {
            $base->where('e.period_month', $month);
        }
        if ($assetId !== null) {
            $base->where('e.asset_id', $assetId);
        }
        if ($categoryIds !== null) {
            $base->whereIn('a.category_id', $categoryIds);
        }

        $statementMonth = $month ?? (int) now()->month;
        $monthlyStatement = (clone $base)
            ->where('e.period_month', $statementMonth)
            ->select([
                'e.id', 'e.asset_id', 'e.period_year', 'e.period_month', 'e.period_date',
                'e.opening_value', 'e.depreciation_amount', 'e.accumulated_depreciation',
                'e.closing_value', 'e.method', 'e.rate_percent', 'e.status',
                'a.asset_code', 'a.name_en as asset_name', 'a.location',
                'c.name_en as category_name',
            ])
            ->orderBy('a.asset_code')
            ->limit(2000)
            ->get()
            ->map(fn ($row) => [
                'id' => $row->id,
                'asset_id' => $row->asset_id,
                'asset_code' => $row->asset_code,
                'asset_name' => $row->asset_name,
                'category_name' => $row->category_name,
                'period_year' => (int) $row->period_year,
                'period_month' => (int) $row->period_month,
                'period_date' => $row->period_date,
                'opening_value' => round((float) $row->opening_value, 2),
                'depreciation_amount' => round((float) $row->depreciation_amount, 2),
                'accumulated_depreciation' => round((float) $row->accumulated_depreciation, 2),
                'closing_value' => round((float) $row->closing_value, 2),
                'method' => $row->method,
                'rate_percent' => $row->rate_percent !== null ? (float) $row->rate_percent : null,
                'status' => $row->status,
            ])->values()->all();

        $monthly = (clone $base)
            ->groupBy('e.period_month')
            ->selectRaw('e.period_month as month_no, COUNT(*) as entries_count, COUNT(DISTINCT e.asset_id) as assets_count, COALESCE(SUM(e.depreciation_amount), 0) as depreciation_amount')
            ->orderBy('e.period_month')
            ->get()
            ->map(fn ($row) => [
                'month' => (int) $row->month_no,
                'entries_count' => (int) $row->entries_count,
                'assets_count' => (int) $row->assets_count,
                'depreciation_amount' => round((float) $row->depreciation_amount, 2),
            ])->values()->all();

        $yearTotals = (clone $base)
            ->selectRaw('COUNT(*) as entries_count, COUNT(DISTINCT e.asset_id) as assets_count, COALESCE(SUM(e.depreciation_amount), 0) as total_depreciation')
            ->first();
        $annualSummary = [
            'year' => $year,
            'month' => $month,
            'total_depreciation' => round((float) ($yearTotals->total_depreciation ?? 0), 2),
            'entries_count' => (int) ($yearTotals->entries_count ?? 0),
            'assets_count' => (int) ($yearTotals->assets_count ?? 0),
            'monthly_breakdown' => $monthly,
        ];

        $byCategory = (clone $base)
            ->groupBy('a.category_id', 'c.name_en', 'c.code')
            ->selectRaw('a.category_id, COALESCE(c.name_en, \'Uncategorized\') as category_name, c.code as category_code, COUNT(DISTINCT e.asset_id) as asset_count, COUNT(*) as entries_count, COALESCE(SUM(e.depreciation_amount), 0) as total_depreciation')
            ->orderByDesc('total_depreciation')
            ->get()
            ->map(fn ($row) => [
                'category_id' => $row->category_id,
                'category_name' => $row->category_name,
                'category_code' => $row->category_code,
                'asset_count' => (int) $row->asset_count,
                'entries_count' => (int) $row->entries_count,
                'total_depreciation' => round((float) $row->total_depreciation, 2),
            ])->values()->all();

        $assetWise = (clone $base)
            ->groupBy('e.asset_id', 'a.asset_code', 'a.name_en', 'a.category_id', 'c.name_en')
            ->selectRaw('e.asset_id, a.asset_code, a.name_en as asset_name, a.category_id, c.name_en as category_name, COUNT(*) as entries_count, MAX(e.opening_value) as opening_value, MAX(e.accumulated_depreciation) as accumulated_depreciation, MIN(e.closing_value) as closing_value, COALESCE(SUM(e.depreciation_amount), 0) as total_depreciation')
            ->orderBy('a.asset_code')
            ->limit(2000)
            ->get()
            ->map(fn ($row) => [
                'asset_id' => $row->asset_id,
                'asset_code' => $row->asset_code,
                'asset_name' => $row->asset_name,
                'category_id' => $row->category_id,
                'category_name' => $row->category_name,
                'entries_count' => (int) $row->entries_count,
                'opening_value' => round((float) $row->opening_value, 2),
                'total_depreciation' => round((float) $row->total_depreciation, 2),
                'accumulated_depreciation' => round((float) $row->accumulated_depreciation, 2),
                'closing_value' => round((float) $row->closing_value, 2),
            ])->values()->all();

        $printHtml = $this->assetPrintHtml(
            'Asset Depreciation Report',
            $this->schoolCodeForTenant($tenantId),
            [
                'Year' => $year,
                'Month' => $month ?? 'All',
                'Total Depreciation' => number_format($annualSummary['total_depreciation'], 2),
                'Assets Depreciated' => $annualSummary['assets_count'],
                'Entries' => $annualSummary['entries_count'],
            ],
            ['Code', 'Asset', 'Category', 'Entries', 'Opening Value', 'Total Depreciation', 'Accumulated Depreciation', 'Closing Value'],
            array_map(fn ($r) => [
                $r['asset_code'], $r['asset_name'], $r['category_name'], $r['entries_count'],
                number_format($r['opening_value'], 2), number_format($r['total_depreciation'], 2),
                number_format($r['accumulated_depreciation'], 2), number_format($r['closing_value'], 2),
            ], $assetWise)
        );

        return [
            'report_type' => 'depreciation',
            'filters' => $this->normalizeFilters($filters) + ['year' => $year, 'month' => $month],
            'annual_summary' => $annualSummary,
            'monthly_statement' => [
                'year' => $year,
                'month' => $statementMonth,
                'items' => $monthlyStatement,
                'total_depreciation' => round(array_sum(array_column($monthlyStatement, 'depreciation_amount')), 2),
            ],
            'category_wise' => $byCategory,
            'asset_wise' => $assetWise,
            'asset_wise_schedules' => $assetId !== null ? $monthlyStatement : $assetWise,
            'print_html' => $printHtml,
            'generated_at' => now()->toIso8601String(),
        ];
    }

    public function depreciationExport(string $tenantId, array $filters = []): array
    {
        $report = $this->depreciationReport($tenantId, $filters);
        $month = $report['filters']['month'] ?? null;
        if ($month !== null) {
            $headers = ['Asset Code', 'Asset Name', 'Category', 'Period Year', 'Period Month', 'Opening Value', 'Depreciation', 'Accumulated Depreciation', 'Closing Value', 'Method'];
            $rows = array_map(fn ($r) => [
                $r['asset_code'], $r['asset_name'], $r['category_name'], $r['period_year'], $r['period_month'],
                $r['opening_value'], $r['depreciation_amount'], $r['accumulated_depreciation'], $r['closing_value'], $r['method'],
            ], $report['monthly_statement']['items']);
        } else {
            $headers = ['Asset Code', 'Asset Name', 'Category', 'Year', 'Entries', 'Opening Value', 'Total Depreciation', 'Accumulated Depreciation', 'Closing Value'];
            $rows = array_map(fn ($r) => [
                $r['asset_code'], $r['asset_name'], $r['category_name'], $report['annual_summary']['year'], $r['entries_count'],
                $r['opening_value'], $r['total_depreciation'], $r['accumulated_depreciation'], $r['closing_value'],
            ], $report['asset_wise']);
        }

        return ['filename' => 'depreciation_report_'.now()->format('Ymd_His'), 'headers' => $headers, 'rows' => $rows];
    }

    public function maintenanceReport(string $tenantId, array $filters = []): array
    {
        $today = Carbon::today();
        $end = $today->copy()->addDays(30);
        $scheduleQuery = AssetMaintenanceSchedule::where('tenant_id', $tenantId)
            ->where('status', AssetMaintenanceSchedule::STATUS_ACTIVE)
            ->with(['asset:id,asset_code,name_en,status,category_id,location,purchase_price', 'asset.category:id,name_en,code']);
        if (! empty($filters['asset_id'])) {
            $scheduleQuery->where('asset_id', (string) $filters['asset_id']);
        }
        if (! empty($filters['category_id'])) {
            $ids = $this->categoryAndDescendantIds($tenantId, (string) $filters['category_id']);
            $scheduleQuery->whereHas('asset', fn ($q) => $q->where('tenant_id', $tenantId)->whereIn('category_id', $ids));
        }
        if (! empty($filters['location'])) {
            $loc = trim((string) $filters['location']);
            $scheduleQuery->whereHas('asset', fn ($q) => $q->where('tenant_id', $tenantId)->where('location', 'ilike', "%{$loc}%"));
        }
        $upcoming = (clone $scheduleQuery)
            ->whereNotNull('next_due_date')
            ->whereBetween('next_due_date', [$today->toDateString(), $end->toDateString()])
            ->orderBy('next_due_date')
            ->limit(500)
            ->get()
            ->map(fn (AssetMaintenanceSchedule $s) => $this->scheduleRow($s))
            ->values()->all();
        $overdue = (clone $scheduleQuery)
            ->whereNotNull('next_due_date')
            ->whereDate('next_due_date', '<', $today->toDateString())
            ->orderBy('next_due_date')
            ->limit(500)
            ->get()
            ->map(fn (AssetMaintenanceSchedule $s) => $this->scheduleRow($s))
            ->values()->all();

        $costQuery = AssetMaintenanceCostRecord::where('tenant_id', $tenantId)
            ->with(['asset:id,asset_code,name_en,category_id,purchase_price,status', 'asset.category:id,name_en,code', 'request:id,request_number,issue_type,status']);
        if (! empty($filters['asset_id'])) {
            $costQuery->where('asset_id', (string) $filters['asset_id']);
        }
        if (! empty($filters['category_id'])) {
            $ids = $this->categoryAndDescendantIds($tenantId, (string) $filters['category_id']);
            $costQuery->whereHas('asset', fn ($q) => $q->where('tenant_id', $tenantId)->whereIn('category_id', $ids));
        }
        if (! empty($filters['location'])) {
            $loc = trim((string) $filters['location']);
            $costQuery->whereHas('asset', fn ($q) => $q->where('tenant_id', $tenantId)->where('location', 'ilike', "%{$loc}%"));
        }
        if (! empty($filters['date_from'])) {
            $costQuery->whereDate('payment_date', '>=', (string) $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $costQuery->whereDate('payment_date', '<=', (string) $filters['date_to']);
        }
        $costItemsQuery = clone $costQuery;
        $costItems = $costItemsQuery->orderByDesc('payment_date')->orderByDesc('created_at')->limit(1000)->get();
        $costRows = $costItems->map(fn (AssetMaintenanceCostRecord $r) => [
            'id' => $r->id,
            'cost_number' => $r->cost_number,
            'asset_id' => $r->asset_id,
            'asset_code' => $r->asset?->asset_code,
            'asset_name' => $r->asset?->name_en,
            'category_name' => $r->asset?->category?->name_en,
            'request_number' => $r->request?->request_number,
            'labor_type' => $r->labor_type,
            'labor_cost' => (float) $r->labor_cost,
            'parts_cost' => (float) $r->parts_cost,
            'transportation_cost' => (float) $r->transportation_cost,
            'other_cost' => (float) $r->other_cost,
            'total_cost' => (float) $r->total_cost,
            'payment_method' => $r->payment_method,
            'payment_date' => $r->payment_date?->toDateString(),
            'status' => $r->status,
            'status_label' => AssetMaintenanceCostRecord::STATUSES[$r->status] ?? $r->status,
        ])->values()->all();
        $costSummary = [
            'records_count' => (int) (clone $costQuery)->count(),
            'total_labor_cost' => round((float) (clone $costQuery)->sum('labor_cost'), 2),
            'total_parts_cost' => round((float) (clone $costQuery)->sum('parts_cost'), 2),
            'total_transportation_cost' => round((float) (clone $costQuery)->sum('transportation_cost'), 2),
            'total_other_cost' => round((float) (clone $costQuery)->sum('other_cost'), 2),
            'total_cost' => round((float) (clone $costQuery)->sum('total_cost'), 2),
        ];
        $costByCategory = DB::table('asset_maintenance_cost_records as r')
            ->join('assets as a', function ($join) use ($tenantId) {
                $join->on('a.id', '=', 'r.asset_id')->where('a.tenant_id', '=', $tenantId);
            })
            ->leftJoin('asset_categories as c', function ($join) use ($tenantId) {
                $join->on('c.id', '=', 'a.category_id')->where('c.tenant_id', '=', $tenantId);
            })
            ->where('r.tenant_id', $tenantId)
            ->when(! empty($filters['asset_id']), fn ($q) => $q->where('r.asset_id', (string) $filters['asset_id']))
            ->when(! empty($filters['category_id']), fn ($q) => $q->whereIn('a.category_id', $this->categoryAndDescendantIds($tenantId, (string) $filters['category_id'])))
            ->when(! empty($filters['date_from']), fn ($q) => $q->whereDate('r.payment_date', '>=', (string) $filters['date_from']))
            ->when(! empty($filters['date_to']), fn ($q) => $q->whereDate('r.payment_date', '<=', (string) $filters['date_to']))
            ->groupBy('a.category_id', 'c.name_en', 'c.code')
            ->selectRaw('a.category_id, COALESCE(c.name_en, \'Uncategorized\') as category_name, c.code as category_code, COUNT(r.id) as records_count, COALESCE(SUM(r.total_cost), 0) as total_cost')
            ->orderByDesc('total_cost')
            ->get()
            ->map(fn ($row) => [
                'category_id' => $row->category_id,
                'category_name' => $row->category_name,
                'category_code' => $row->category_code,
                'records_count' => (int) $row->records_count,
                'total_cost' => round((float) $row->total_cost, 2),
            ])->values()->all();

        $highMaintenance = DB::table('assets as a')
            ->join('asset_maintenance_cost_records as r', function ($join) use ($tenantId) {
                $join->on('r.asset_id', '=', 'a.id')->where('r.tenant_id', '=', $tenantId);
            })
            ->leftJoin('asset_categories as c', function ($join) use ($tenantId) {
                $join->on('c.id', '=', 'a.category_id')->where('c.tenant_id', '=', $tenantId);
            })
            ->where('a.tenant_id', $tenantId)
            ->where('a.purchase_price', '>', 0)
            ->when(! empty($filters['asset_id']), fn ($q) => $q->where('a.id', (string) $filters['asset_id']))
            ->when(! empty($filters['category_id']), fn ($q) => $q->whereIn('a.category_id', $this->categoryAndDescendantIds($tenantId, (string) $filters['category_id'])))
            ->when(! empty($filters['location']), fn ($q) => $q->where('a.location', 'ilike', '%'.trim((string) $filters['location']).'%'))
            ->groupBy('a.id', 'a.asset_code', 'a.name_en', 'a.purchase_price', 'a.current_book_value', 'a.status', 'c.name_en')
            ->selectRaw('a.id as asset_id, a.asset_code, a.name_en as asset_name, a.purchase_price, a.current_book_value, a.status, c.name_en as category_name, COALESCE(SUM(r.total_cost), 0) as total_maintenance_cost')
            ->havingRaw('COALESCE(SUM(r.total_cost), 0) > (a.purchase_price * 0.30)')
            ->orderByDesc('total_maintenance_cost')
            ->limit(500)
            ->get()
            ->map(fn ($row) => [
                'asset_id' => $row->asset_id,
                'asset_code' => $row->asset_code,
                'asset_name' => $row->asset_name,
                'category_name' => $row->category_name,
                'purchase_price' => round((float) $row->purchase_price, 2),
                'current_book_value' => round((float) $row->current_book_value, 2),
                'total_maintenance_cost' => round((float) $row->total_maintenance_cost, 2),
                'cost_percent_of_purchase' => round(((float) $row->total_maintenance_cost / max(0.01, (float) $row->purchase_price)) * 100, 2),
                'high_maintenance_flag' => true,
                'status' => $row->status,
                'status_label' => Asset::STATUSES[$row->status] ?? $row->status,
            ])->values()->all();

        $performance = app(AssetMaintenanceReportService::class)->performanceOverview($tenantId);
        $reliability = [
            'as_of' => $performance['as_of'],
            'summary' => $performance['summary'],
            'lowest_reliability' => $performance['lowest_reliability'],
            'replacement_candidates' => $performance['replacement_candidates'],
        ];

        $printHtml = $this->assetPrintHtml(
            'Asset Maintenance Report',
            $this->schoolCodeForTenant($tenantId),
            [
                'Upcoming Maintenance (30 Days)' => count($upcoming),
                'Overdue Maintenance' => count($overdue),
                'Total Maintenance Cost' => number_format($costSummary['total_cost'], 2),
                'High Maintenance Assets' => count($highMaintenance),
                'Average Reliability Score' => $reliability['summary']['average_reliability_score'] ?? 'N/A',
            ],
            ['Asset Code', 'Asset Name', 'Category', 'Cost Number', 'Total Cost', 'Payment Date', 'Status'],
            array_map(fn ($r) => [
                $r['asset_code'], $r['asset_name'], $r['category_name'], $r['cost_number'],
                number_format($r['total_cost'], 2), $r['payment_date'], $r['status_label'],
            ], $costRows)
        );

        return [
            'report_type' => 'maintenance',
            'filters' => $this->normalizeFilters($filters),
            'upcoming_maintenance' => $upcoming,
            'overdue_maintenance' => $overdue,
            'maintenance_cost_report' => [
                'summary' => $costSummary,
                'by_category' => $costByCategory,
                'items' => $costRows,
            ],
            'high_maintenance_assets' => $highMaintenance,
            'reliability_report' => $reliability,
            'print_html' => $printHtml,
            'generated_at' => now()->toIso8601String(),
        ];
    }

    public function maintenanceExport(string $tenantId, array $filters = []): array
    {
        $report = $this->maintenanceReport($tenantId, $filters);
        $headers = ['Cost Number', 'Asset Code', 'Asset Name', 'Category', 'Request Number', 'Labor Cost', 'Parts Cost', 'Transportation Cost', 'Other Cost', 'Total Cost', 'Payment Date', 'Status'];
        $rows = array_map(fn ($r) => [
            $r['cost_number'], $r['asset_code'], $r['asset_name'], $r['category_name'], $r['request_number'],
            $r['labor_cost'], $r['parts_cost'], $r['transportation_cost'], $r['other_cost'], $r['total_cost'],
            $r['payment_date'], $r['status_label'],
        ], $report['maintenance_cost_report']['items']);

        return ['filename' => 'maintenance_report_'.now()->format('Ymd_His'), 'headers' => $headers, 'rows' => $rows];
    }

    public function disposalReport(string $tenantId, array $filters = []): array
    {
        $filters = $this->normalizeFilters($filters);
        $summary = app(AssetDisposalService::class)->summary($tenantId, [
            'year' => $filters['year'] ?? null,
            'date_from' => $filters['date_from'] ?? null,
            'date_to' => $filters['date_to'] ?? null,
        ]);
        $query = AssetDisposal::where('asset_disposals.tenant_id', $tenantId)
            ->where('asset_disposals.status', AssetDisposal::STATUS_DISPOSED)
            ->with([
                'asset:id,asset_code,name_en,status,category_id,location,purchase_date,purchase_price',
                'asset.category:id,name_en,code',
            ]);
        $this->applyDisposalFilters($query, $tenantId, $filters);
        $items = $query->orderByDesc('disposal_date')->orderByDesc('created_at')->limit(2000)->get()
            ->map(fn (AssetDisposal $d) => $this->disposalRow($d))->values()->all();
        $categoryWise = [];
        foreach ($items as $row) {
            $key = $row['category_id'] ?? 'uncategorized';
            if (! isset($categoryWise[$key])) {
                $categoryWise[$key] = [
                    'category_id' => $row['category_id'],
                    'category_name' => $row['category_name'] ?? 'Uncategorized',
                    'count' => 0,
                    'book_value' => 0.0,
                    'disposal_value' => 0.0,
                    'gain' => 0.0,
                    'loss' => 0.0,
                    'net_gain_loss' => 0.0,
                ];
            }
            $categoryWise[$key]['count']++;
            $categoryWise[$key]['book_value'] = round($categoryWise[$key]['book_value'] + $row['current_book_value'], 2);
            $categoryWise[$key]['disposal_value'] = round($categoryWise[$key]['disposal_value'] + $row['disposal_value'], 2);
            if ($row['gain_loss_type'] === AssetDisposal::GAIN_LOSS_GAIN) {
                $categoryWise[$key]['gain'] = round($categoryWise[$key]['gain'] + $row['gain_loss_amount'], 2);
                $categoryWise[$key]['net_gain_loss'] = round($categoryWise[$key]['net_gain_loss'] + $row['gain_loss_amount'], 2);
            } elseif ($row['gain_loss_type'] === AssetDisposal::GAIN_LOSS_LOSS) {
                $categoryWise[$key]['loss'] = round($categoryWise[$key]['loss'] + $row['gain_loss_amount'], 2);
                $categoryWise[$key]['net_gain_loss'] = round($categoryWise[$key]['net_gain_loss'] - $row['gain_loss_amount'], 2);
            }
        }
        $categoryWise = array_values($categoryWise);
        $printHtml = $this->assetPrintHtml(
            'Asset Disposal Report',
            $this->schoolCodeForTenant($tenantId),
            [
                'Total Disposed Assets' => $summary['annual_summary']['total_disposed_assets'],
                'Total Book Value' => number_format($summary['annual_summary']['total_book_value'], 2),
                'Total Disposal Value' => number_format($summary['annual_summary']['total_disposal_value'], 2),
                'Net Gain/Loss' => number_format($summary['annual_summary']['net_gain_loss'], 2),
            ],
            ['Disposal No', 'Asset Code', 'Asset Name', 'Category', 'Type', 'Disposal Date', 'Book Value', 'Disposal Value', 'Gain/Loss'],
            array_map(fn ($r) => [
                $r['disposal_number'], $r['asset_code'], $r['asset_name'], $r['category_name'],
                $r['disposal_type_label'], $r['disposal_date'], number_format($r['current_book_value'], 2),
                number_format($r['disposal_value'], 2),
                ($r['gain_loss_type'] === AssetDisposal::GAIN_LOSS_LOSS ? '-' : '').number_format($r['gain_loss_amount'], 2),
            ], $items)
        );

        return [
            'report_type' => 'disposal',
            'filters' => $filters,
            'annual_summary' => $summary['annual_summary'],
            'financial_impact' => $summary['financial_impact'],
            'by_type' => $summary['by_type'],
            'by_category' => $summary['by_category'],
            'category_wise' => $categoryWise,
            'monthly' => $summary['monthly'],
            'disposed_assets' => $items,
            'items' => $items,
            'print_html' => $printHtml,
            'generated_at' => now()->toIso8601String(),
        ];
    }

    public function disposalExport(string $tenantId, array $filters = []): array
    {
        $report = $this->disposalReport($tenantId, $filters);
        $headers = ['Disposal Number', 'Asset Code', 'Asset Name', 'Category', 'Disposal Type', 'Disposal Method', 'Disposal Date', 'Original Cost', 'Accumulated Depreciation', 'Book Value', 'Disposal Value', 'Gain/Loss Type', 'Gain/Loss Amount', 'Accounting Status'];
        $rows = array_map(fn ($r) => [
            $r['disposal_number'], $r['asset_code'], $r['asset_name'], $r['category_name'],
            $r['disposal_type_label'], $r['disposal_method_label'], $r['disposal_date'],
            $r['original_cost'], $r['accumulated_depreciation'], $r['current_book_value'],
            $r['disposal_value'], $r['gain_loss_type'], $r['gain_loss_amount'], $r['accounting_status'],
        ], $report['disposed_assets']);

        return ['filename' => 'disposal_report_'.now()->format('Ymd_His'), 'headers' => $headers, 'rows' => $rows];
    }

    public function auditReport(string $tenantId, array $filters = []): array
    {
        $campaignId = ! empty($filters['campaign_id']) ? (string) $filters['campaign_id'] : null;
        $campaignsQuery = AssetAuditCampaign::where('tenant_id', $tenantId)->orderByDesc('audit_year')->orderByDesc('start_date');
        if ($campaignId !== null) {
            $campaign = $this->findAssetAuditCampaign($tenantId, $campaignId);
            $campaignsQuery->whereKey($campaign->id);
        }
        $campaigns = $campaignsQuery->get();
        $campaignIds = $campaigns->pluck('id')->all();
        $itemQuery = AssetAuditItem::where('tenant_id', $tenantId)
            ->when($campaignIds !== [], fn ($q) => $q->whereIn('campaign_id', $campaignIds), fn ($q) => $q->whereRaw('1 = 0'))
            ->with([
                'campaign:id,audit_number,title,audit_year,start_date,end_date,status',
                'asset:id,asset_code,name_en,status,category_id,location,purchase_date,purchase_price,current_book_value',
                'asset.category:id,name_en,code',
            ]);
        if (! empty($filters['status'])) {
            $itemQuery->where('verification_status', (string) $filters['status']);
        }
        if (! empty($filters['category_id'])) {
            $ids = $this->categoryAndDescendantIds($tenantId, (string) $filters['category_id']);
            $itemQuery->whereIn('category_id', $ids);
        }
        $items = $itemQuery->orderByDesc('created_at')->limit(3000)->get();
        $itemRows = $items->map(fn (AssetAuditItem $item) => $this->auditItemRow($item))->values()->all();

        $statusCounts = [];
        foreach (array_keys(AssetAuditItem::STATUSES) as $status) {
            $statusCounts[$status] = 0;
        }
        foreach ($itemRows as $row) {
            $statusCounts[$row['verification_status']] = ($statusCounts[$row['verification_status']] ?? 0) + 1;
        }
        $totalItems = count($itemRows);
        $verifiedTotal = ($statusCounts[AssetAuditItem::STATUS_VERIFIED] ?? 0) + ($statusCounts[AssetAuditItem::STATUS_PRESENT_BUT_DAMAGED] ?? 0);
        $discrepancyCount = count(array_filter($itemRows, fn ($row) => (bool) $row['discrepancy_flag']));
        $checklist = $campaigns->map(function (AssetAuditCampaign $campaign) {
            $counts = AssetAuditItem::where('tenant_id', $campaign->tenant_id)
                ->where('campaign_id', $campaign->id)
                ->selectRaw('verification_status, COUNT(*) as total')
                ->groupBy('verification_status')
                ->pluck('total', 'verification_status')
                ->all();

            return [
                'campaign_id' => $campaign->id,
                'audit_number' => $campaign->audit_number,
                'title' => $campaign->title,
                'audit_year' => (int) $campaign->audit_year,
                'start_date' => $campaign->start_date?->toDateString(),
                'end_date' => $campaign->end_date?->toDateString(),
                'status' => $campaign->status,
                'status_label' => AssetAuditCampaign::STATUSES[$campaign->status] ?? $campaign->status,
                'expected_asset_count' => (int) $campaign->expected_asset_count,
                'asset_list_generated' => $campaign->asset_list_generated_at !== null,
                'verified_count' => (int) ($counts[AssetAuditItem::STATUS_VERIFIED] ?? 0),
                'present_but_damaged_count' => (int) ($counts[AssetAuditItem::STATUS_PRESENT_BUT_DAMAGED] ?? 0),
                'missing_count' => (int) ($counts[AssetAuditItem::STATUS_MISSING] ?? 0),
                'extra_count' => (int) ($counts[AssetAuditItem::STATUS_EXTRA] ?? 0),
                'pending_count' => (int) ($counts[AssetAuditItem::STATUS_PENDING] ?? 0),
                'total_items' => array_sum($counts),
                'certificate_number' => $campaign->certificate_number,
                'certificate_generated' => $campaign->certificate_generated_at !== null,
            ];
        })->values()->all();

        $missingAssets = array_values(array_filter($itemRows, fn ($row) => $row['verification_status'] === AssetAuditItem::STATUS_MISSING));
        $unverifiedAssets = array_values(array_filter($itemRows, fn ($row) => $row['verification_status'] === AssetAuditItem::STATUS_PENDING));
        $discrepancies = array_values(array_filter($itemRows, fn ($row) => (bool) $row['discrepancy_flag']));
        $unverifiedRegisterAssets = [];
        if ($campaignId !== null) {
            $auditedAssetIds = AssetAuditItem::where('tenant_id', $tenantId)
                ->where('campaign_id', $campaignId)
                ->whereNotNull('asset_id')
                ->pluck('asset_id')->all();
            $unverifiedRegisterAssets = Asset::where('tenant_id', $tenantId)
                ->whereNotIn('status', [Asset::STATUS_DISPOSED])
                ->when($auditedAssetIds !== [], fn ($q) => $q->whereNotIn('id', $auditedAssetIds))
                ->with('category:id,name_en,code')
                ->orderBy('asset_code')
                ->limit(1000)
                ->get()
                ->map(fn (Asset $asset) => [
                    'asset_id' => $asset->id,
                    'asset_code' => $asset->asset_code,
                    'asset_name' => $asset->name_en,
                    'category_name' => $asset->category?->name_en,
                    'location' => $asset->location,
                    'status' => $asset->status,
                    'status_label' => Asset::STATUSES[$asset->status] ?? $asset->status,
                    'current_book_value' => (float) $asset->current_book_value,
                ])->values()->all();
        }

        $physicalVerification = [
            'total_items' => $totalItems,
            'verified' => $statusCounts[AssetAuditItem::STATUS_VERIFIED] ?? 0,
            'present_but_damaged' => $statusCounts[AssetAuditItem::STATUS_PRESENT_BUT_DAMAGED] ?? 0,
            'missing' => $statusCounts[AssetAuditItem::STATUS_MISSING] ?? 0,
            'extra' => $statusCounts[AssetAuditItem::STATUS_EXTRA] ?? 0,
            'pending' => $statusCounts[AssetAuditItem::STATUS_PENDING] ?? 0,
            'discrepancies' => $discrepancyCount,
            'verified_total' => $verifiedTotal,
            'verification_percent' => $totalItems > 0 ? round(($verifiedTotal / $totalItems) * 100, 2) : 0.0,
            'status_counts' => $statusCounts,
        ];

        $printHtml = $this->assetPrintHtml(
            'Physical Asset Audit Report',
            $this->schoolCodeForTenant($tenantId),
            [
                'Total Audit Items' => $totalItems,
                'Verified' => $physicalVerification['verified'],
                'Present But Damaged' => $physicalVerification['present_but_damaged'],
                'Missing' => $physicalVerification['missing'],
                'Extra' => $physicalVerification['extra'],
                'Pending' => $physicalVerification['pending'],
                'Verification %' => $physicalVerification['verification_percent'],
            ],
            ['Campaign', 'Asset Code', 'Asset Name', 'Category', 'Expected Location', 'Status', 'Method', 'Physical Location', 'Condition', 'Discrepancy'],
            array_map(fn ($r) => [
                $r['audit_number'], $r['asset_code'], $r['asset_name'], $r['category_name'],
                $r['expected_location'], $r['verification_status_label'], $r['verification_method_label'],
                $r['physical_location'], $r['physical_condition'], $r['discrepancy_flag'] ? 'Yes' : 'No',
            ], $itemRows)
        );

        return [
            'report_type' => 'audit',
            'filters' => $this->normalizeFilters($filters),
            'audit_checklist' => $checklist,
            'physical_verification_status' => $physicalVerification,
            'missing_asset_report' => $missingAssets,
            'missing_assets' => $missingAssets,
            'unverified_asset_list' => $unverifiedAssets,
            'unverified_assets' => $unverifiedAssets,
            'unverified_register_assets' => $unverifiedRegisterAssets,
            'discrepancies' => $discrepancies,
            'items' => $itemRows,
            'print_html' => $printHtml,
            'generated_at' => now()->toIso8601String(),
        ];
    }

    public function auditExport(string $tenantId, array $filters = []): array
    {
        $report = $this->auditReport($tenantId, $filters);
        $headers = ['Campaign Audit Number', 'Campaign Title', 'Asset Code', 'Asset Name', 'Category', 'Expected Location', 'Verification Status', 'Method', 'Physical Location', 'Physical Condition', 'Discrepancy', 'Adjustment Status'];
        $rows = array_map(fn ($r) => [
            $r['audit_number'], $r['campaign_title'], $r['asset_code'], $r['asset_name'], $r['category_name'],
            $r['expected_location'], $r['verification_status_label'], $r['verification_method_label'],
            $r['physical_location'], $r['physical_condition'], $r['discrepancy_flag'] ? 'Yes' : 'No',
            $r['adjustment_status_label'],
        ], $report['items']);

        return ['filename' => 'audit_report_'.now()->format('Ymd_His'), 'headers' => $headers, 'rows' => $rows];
    }

    protected function assetRegisterQuery(string $tenantId, array $filters)
    {
        $query = Asset::where('assets.tenant_id', $tenantId)
            ->where('assets.status', '!=', Asset::STATUS_DISPOSED)
            ->with([
                'category:id,name_en,code',
                'department:id,name_en,code',
                'currentAllocation:id,asset_id,allocation_type,location_name,person_name,recipient_name,status',
            ]);
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('assets.asset_code', 'ilike', "%{$search}%")
                    ->orWhere('assets.name_en', 'ilike', "%{$search}%")
                    ->orWhere('assets.name_bn', 'ilike', "%{$search}%")
                    ->orWhere('assets.serial_number', 'ilike', "%{$search}%");
            });
        }
        if (! empty($filters['category_id'])) {
            $query->whereIn('assets.category_id', $this->categoryAndDescendantIds($tenantId, (string) $filters['category_id']));
        }
        if (! empty($filters['status'])) {
            $query->where('assets.status', (string) $filters['status']);
        }
        if (! empty($filters['condition'])) {
            $query->where('assets.condition_at_purchase', (string) $filters['condition']);
        }
        if (! empty($filters['department_id'])) {
            $query->where('assets.department_id', (string) $filters['department_id']);
        }
        if (! empty($filters['location'])) {
            $location = trim((string) $filters['location']);
            $query->where(function ($q) use ($location, $tenantId) {
                $q->where('assets.location', 'ilike', "%{$location}%")
                    ->orWhereHas('currentAllocation', fn ($aq) => $aq->where('tenant_id', $tenantId)->where('location_name', 'ilike', "%{$location}%"));
            });
        }

        return $query;
    }

    protected function assetRegisterRow(Asset $asset): array
    {
        $allocation = $asset->relationLoaded('currentAllocation') ? $asset->currentAllocation : null;
        $custodian = null;
        if ($allocation) {
            $custodian = $allocation->allocation_type === AssetAllocation::TYPE_LOCATION
                ? $this->assetCleanString($allocation->location_name)
                : ($this->assetCleanString($allocation->person_name) ?? $this->assetCleanString($allocation->recipient_name));
        }
        $location = $asset->location;
        if (! $location && $allocation && $allocation->allocation_type === AssetAllocation::TYPE_LOCATION) {
            $location = $allocation->location_name;
        }

        return [
            'id' => $asset->id,
            'asset_code' => $asset->asset_code,
            'name' => $asset->name_en,
            'name_en' => $asset->name_en,
            'name_bn' => $asset->name_bn,
            'category_id' => $asset->category_id,
            'category_name' => $asset->category?->name_en,
            'category_code' => $asset->category?->code,
            'department_name' => $asset->department?->name_en,
            'purchase_date' => $asset->purchase_date?->toDateString(),
            'purchase_cost' => round((float) $asset->purchase_price, 2),
            'accumulated_depreciation' => round((float) $asset->accumulated_depreciation, 2),
            'current_book_value' => round((float) $asset->current_book_value, 2),
            'location' => $location,
            'custodian' => $custodian,
            'condition' => $asset->condition_at_purchase,
            'condition_label' => Asset::CONDITIONS[$asset->condition_at_purchase] ?? $asset->condition_at_purchase,
            'status' => $asset->status,
            'status_label' => Asset::STATUSES[$asset->status] ?? $asset->status,
        ];
    }

    protected function scheduleRow(AssetMaintenanceSchedule $schedule): array
    {
        $asset = $schedule->relationLoaded('asset') ? $schedule->asset : null;
        $due = $schedule->next_due_date;
        $days = $due ? (int) Carbon::today()->diffInDays($due, false) : null;

        return [
            'id' => $schedule->id,
            'schedule_number' => $schedule->schedule_number,
            'task_name' => $schedule->task_name,
            'frequency' => $schedule->frequency,
            'asset_id' => $schedule->asset_id,
            'asset_code' => $asset?->asset_code,
            'asset_name' => $asset?->name_en,
            'category_name' => $asset?->category?->name_en,
            'asset_location' => $asset?->location,
            'next_due_date' => $due?->toDateString(),
            'days_until_due' => $days,
            'is_overdue' => $days !== null && $days < 0,
            'estimated_cost' => $schedule->estimated_cost !== null ? (float) $schedule->estimated_cost : null,
            'status' => $schedule->status,
        ];
    }

    protected function applyDisposalFilters($query, string $tenantId, array $filters): void
    {
        if (! empty($filters['year']) && empty($filters['date_from']) && empty($filters['date_to'])) {
            $query->whereRaw('EXTRACT(YEAR FROM asset_disposals.disposal_date) = ?', [(int) $filters['year']]);
        }
        if (! empty($filters['date_from'])) {
            $query->whereDate('asset_disposals.disposal_date', '>=', (string) $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('asset_disposals.disposal_date', '<=', (string) $filters['date_to']);
        }
        if (! empty($filters['disposal_type'])) {
            $query->where('asset_disposals.disposal_type', (string) $filters['disposal_type']);
        }
        if (! empty($filters['disposal_method'])) {
            $query->where('asset_disposals.disposal_method', (string) $filters['disposal_method']);
        }
        if (! empty($filters['category_id'])) {
            $ids = $this->categoryAndDescendantIds($tenantId, (string) $filters['category_id']);
            $query->whereHas('asset', fn ($q) => $q->where('tenant_id', $tenantId)->whereIn('category_id', $ids));
        }
    }

    protected function disposalRow(AssetDisposal $disposal): array
    {
        $asset = $disposal->relationLoaded('asset') ? $disposal->asset : null;
        $category = $asset && $asset->relationLoaded('category') ? $asset->category : null;

        return [
            'id' => $disposal->id,
            'disposal_number' => $disposal->disposal_number,
            'asset_id' => $disposal->asset_id,
            'asset_code' => $asset?->asset_code,
            'asset_name' => $asset?->name_en,
            'asset_location' => $asset?->location,
            'category_id' => $asset?->category_id,
            'category_name' => $category?->name_en,
            'category_code' => $category?->code,
            'disposal_type' => $disposal->disposal_type,
            'disposal_type_label' => AssetDisposal::TYPES[$disposal->disposal_type] ?? $disposal->disposal_type,
            'disposal_method' => $disposal->disposal_method,
            'disposal_method_label' => AssetDisposal::METHODS[$disposal->disposal_method] ?? $disposal->disposal_method,
            'disposal_date' => $disposal->disposal_date?->toDateString(),
            'reason' => $disposal->reason,
            'reason_label' => AssetDisposal::REASONS[$disposal->reason] ?? $disposal->reason,
            'original_cost' => round((float) $disposal->original_cost, 2),
            'accumulated_depreciation' => round((float) $disposal->accumulated_depreciation, 2),
            'current_book_value' => round((float) $disposal->current_book_value, 2),
            'disposal_value' => round((float) $disposal->disposal_value, 2),
            'gain_loss_type' => $disposal->gain_loss_type,
            'gain_loss_amount' => round((float) $disposal->gain_loss_amount, 2),
            'approval_level' => $disposal->approval_level,
            'approval_level_label' => $disposal->approval_level ? (AssetDisposal::APPROVAL_LEVELS[$disposal->approval_level] ?? $disposal->approval_level) : null,
            'accounting_status' => $disposal->accounting_status,
            'accounting_voucher_id' => $disposal->accounting_voucher_id,
            'disposed_at' => $disposal->disposed_at?->toIso8601String(),
        ];
    }

    protected function auditItemRow(AssetAuditItem $item): array
    {
        $campaign = $item->relationLoaded('campaign') ? $item->campaign : null;
        $asset = $item->relationLoaded('asset') ? $item->asset : null;
        $category = $item->relationLoaded('category') ? $item->category : ($asset && $asset->relationLoaded('category') ? $asset->category : null);

        return [
            'id' => $item->id,
            'campaign_id' => $item->campaign_id,
            'audit_number' => $campaign?->audit_number,
            'campaign_title' => $campaign?->title,
            'asset_id' => $item->asset_id,
            'asset_code' => $item->asset_code ?? $asset?->asset_code,
            'asset_name' => $item->asset_name ?? $asset?->name_en,
            'category_id' => $item->category_id ?? $asset?->category_id,
            'category_name' => $category?->name_en,
            'expected_location' => $item->expected_location,
            'expected_custodian' => $item->expected_custodian,
            'expected_condition' => $item->expected_condition,
            'is_extra' => (bool) $item->is_extra,
            'verification_status' => $item->verification_status,
            'verification_status_label' => AssetAuditItem::STATUSES[$item->verification_status] ?? $item->verification_status,
            'verification_method' => $item->verification_method,
            'verification_method_label' => $item->verification_method ? (AssetAuditItem::VERIFICATION_METHODS[$item->verification_method] ?? $item->verification_method) : null,
            'scanned_code' => $item->scanned_code,
            'physical_location' => $item->physical_location,
            'physical_condition' => $item->physical_condition,
            'physical_visit_at' => $item->physical_visit_at?->toIso8601String(),
            'verified_at' => $item->verified_at?->toIso8601String(),
            'discrepancy_flag' => (bool) $item->discrepancy_flag,
            'adjustment_status' => $item->adjustment_status,
            'adjustment_status_label' => $item->adjustment_status,
            'remarks' => $item->remarks,
        ];
    }

    protected function normalizeFilters(array $filters): array
    {
        $allowed = [
            'search', 'category_id', 'status', 'condition', 'department_id', 'location',
            'year', 'month', 'asset_id', 'date_from', 'date_to', 'disposal_type',
            'disposal_method', 'campaign_id',
        ];
        $normalized = [];
        foreach ($allowed as $key) {
            $value = $filters[$key] ?? null;
            if ($value !== null && $value !== '') {
                $normalized[$key] = $value;
            }
        }

        return $normalized;
    }
}
