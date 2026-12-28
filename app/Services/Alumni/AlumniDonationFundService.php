<?php

namespace App\Services\Alumni;

use App\Models\AlumniDonation;
use App\Models\AlumniDonationCampaign;
use App\Models\AlumniDonationFundReport;
use App\Models\AlumniDonationFundUsage;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Accounting\AccountingIncomeService;
use App\Services\Alumni\Concerns\AlumniHelpers;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AlumniDonationFundService
{
    use AlumniHelpers;

    public const EXPENSE_CATEGORIES = [
        'scholarship_disbursement' => 'Scholarship Disbursement',
        'infrastructure_work' => 'Infrastructure Work',
        'library_materials' => 'Library Materials',
        'sports_equipment' => 'Sports Equipment',
        'laboratory_equipment' => 'Laboratory Equipment',
        'student_support' => 'Student Support',
        'disaster_relief' => 'Disaster Relief',
        'administration' => 'Administration',
        'other' => 'Other',
    ];

    public const USAGE_PAYMENT_METHODS = ['cash', 'bank_transfer', 'bkash', 'nagad', 'rocket', 'cheque', 'card'];

    public const ANONYMIZED_CAMPAIGN_TYPES = [
        AlumniDonationCampaign::TYPE_SCHOLARSHIP,
        AlumniDonationCampaign::TYPE_POOR_STUDENT,
    ];

    public function __construct(
        protected AlumniDonationCampaignService $campaigns,
        protected AccountingIncomeService $income
    ) {
    }

    public function meta(): array
    {
        return [
            'report_types' => $this->keyOptions(AlumniDonationFundReport::TYPES),
            'expense_categories' => $this->keyOptions(self::EXPENSE_CATEGORIES),
            'payment_methods' => self::USAGE_PAYMENT_METHODS,
            'anonymized_campaign_types' => self::ANONYMIZED_CAMPAIGN_TYPES,
            'report_frequencies' => [
                ['value' => AlumniDonationFundReport::TYPE_QUARTERLY, 'label' => 'Quarterly Update'],
                ['value' => AlumniDonationFundReport::TYPE_ANNUAL, 'label' => 'Annual Report'],
                ['value' => AlumniDonationFundReport::TYPE_FINAL, 'label' => 'Final Report (Campaign Complete)'],
            ],
        ];
    }

    public function usagesIndex(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = AlumniDonationFundUsage::where('tenant_id', $tenantId)
            ->with(['campaign:id,title,campaign_type,status,slug', 'fund:id,name,balance']);

        if (! empty($filters['campaign_id'])) {
            $query->where('campaign_id', $filters['campaign_id']);
        }
        if (! empty($filters['expense_category'])) {
            $query->where('expense_category', $filters['expense_category']);
        }
        if (! empty($filters['date_from'])) {
            $query->whereDate('usage_date', '>=', Carbon::parse($filters['date_from'])->toDateString());
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('usage_date', '<=', Carbon::parse($filters['date_to'])->toDateString());
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('title', 'ilike', '%'.$search.'%')
                    ->orWhere('description', 'ilike', '%'.$search.'%')
                    ->orWhere('payee', 'ilike', '%'.$search.'%')
                    ->orWhere('expense_category', 'ilike', '%'.$search.'%');
            });
        }

        return $query->orderByDesc('usage_date')
            ->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (AlumniDonationFundUsage $usage) => $this->usagePayload($usage));
    }

    public function recordUsage(string $tenantId, array $data, User $actor): array
    {
        $campaignId = trim((string) ($data['campaign_id'] ?? ''));
        if ($campaignId === '') {
            $this->fail('Campaign is required.', 'campaign_id');
        }
        $campaign = $this->campaigns->findCampaign($tenantId, $campaignId);

        $category = trim((string) ($data['expense_category'] ?? 'other'));
        if ($category === '' || mb_strlen($category) > 100) {
            $this->fail('Expense category is required and must not exceed 100 characters.', 'expense_category');
        }
        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '') {
            $this->fail('Usage title is required.', 'title');
        }
        if (mb_strlen($title) > 200) {
            $this->fail('Usage title must not exceed 200 characters.', 'title');
        }
        $amount = round((float) ($data['amount'] ?? 0), 2);
        if ($amount <= 0) {
            $this->fail('Usage amount must be greater than zero.', 'amount');
        }
        $usageDate = Carbon::parse($data['usage_date'] ?? now())->toDateString();
        $paymentMethod = trim((string) ($data['payment_method'] ?? 'cash'));
        if (! in_array($paymentMethod, self::USAGE_PAYMENT_METHODS, true)) {
            $this->fail('Payment method is invalid.', 'payment_method');
        }
        foreach (['photo_evidence_url', 'before_image_url', 'after_image_url'] as $urlField) {
            if (! empty($data[$urlField]) && ! filter_var($data[$urlField], FILTER_VALIDATE_URL)) {
                $this->fail('Please provide a valid URL.', $urlField);
            }
        }
        $description = isset($data['description']) && trim((string) $data['description']) !== ''
            ? trim((string) $data['description'])
            : null;
        $payee = isset($data['payee']) && trim((string) $data['payee']) !== ''
            ? trim((string) $data['payee'])
            : null;
        $beneficiaryInfo = isset($data['beneficiary_info']) && trim((string) $data['beneficiary_info']) !== ''
            ? trim((string) $data['beneficiary_info'])
            : null;
        $isAnonymized = array_key_exists('is_beneficiary_anonymized', $data)
            ? $this->boolValue($data['is_beneficiary_anonymized'])
            : in_array($campaign->campaign_type, self::ANONYMIZED_CAMPAIGN_TYPES, true);
        if (in_array($campaign->campaign_type, self::ANONYMIZED_CAMPAIGN_TYPES, true)) {
            $isAnonymized = true;
        }

        $fund = $this->campaigns->ensureCampaignFund($campaign, $actor->id);

        $usage = DB::transaction(function () use (
            $tenantId, $campaign, $fund, $amount, $usageDate, $title, $description,
            $paymentMethod, $category, $payee, $beneficiaryInfo, $isAnonymized, $data, $actor
        ) {
            $accountingUsage = $this->income->recordFundUsage($fund, [
                'amount' => $amount,
                'usage_date' => $usageDate,
                'purpose' => $title,
                'description' => $description ?: ('Expense category: '.(self::EXPENSE_CATEGORIES[$category] ?? $category)),
                'payment_method' => $paymentMethod,
            ], $actor->id);

            $usage = AlumniDonationFundUsage::create([
                'tenant_id' => $tenantId,
                'campaign_id' => $campaign->id,
                'fund_id' => $fund->id,
                'accounting_usage_id' => $accountingUsage->id,
                'expense_category' => $category,
                'title' => $title,
                'description' => $description,
                'amount' => $amount,
                'usage_date' => $usageDate,
                'payee' => $payee,
                'payment_method' => $paymentMethod,
                'beneficiary_info' => $beneficiaryInfo,
                'is_beneficiary_anonymized' => $isAnonymized,
                'photo_evidence_url' => $this->nullableString($data['photo_evidence_url'] ?? null),
                'before_image_url' => $this->nullableString($data['before_image_url'] ?? null),
                'after_image_url' => $this->nullableString($data['after_image_url'] ?? null),
                'voucher_id' => $accountingUsage->voucher_id ?? null,
                'recorded_by' => $actor->id,
            ]);

            $this->donationAuditLog(
                $tenantId,
                $actor,
                'alumni_donation_fund_usage_recorded',
                'alumni_donation_fund_usage',
                $usage->id,
                null,
                [
                    'campaign_id' => $campaign->id,
                    'fund_id' => $fund->id,
                    'amount' => $amount,
                    'usage_date' => $usageDate,
                    'expense_category' => $category,
                    'accounting_usage_id' => $accountingUsage->id,
                    'voucher_id' => $accountingUsage->voucher_id ?? null,
                ],
                $campaign->id,
                null,
                ['fund_name' => $fund->name]
            );

            return $usage;
        });

        return $this->usagePayload($usage->fresh(['campaign:id,title,campaign_type,status,slug', 'fund:id,name,balance']));
    }

    public function usagePayload(AlumniDonationFundUsage $usage, bool $admin = true): array
    {
        $usage->loadMissing(['campaign:id,title,campaign_type,status,slug', 'fund:id,name,balance']);
        $beneficiary = $usage->beneficiary_info;
        if ($beneficiary !== null && $beneficiary !== '' && $usage->is_beneficiary_anonymized) {
            $beneficiary = $this->anonymizedBeneficiaryStatement(1);
        }
        $payload = [
            'id' => $usage->id,
            'tenant_id' => $usage->tenant_id,
            'campaign_id' => $usage->campaign_id,
            'campaign_title' => $usage->campaign?->title,
            'campaign_type' => $usage->campaign?->campaign_type,
            'fund_id' => $usage->fund_id,
            'fund_name' => $usage->fund?->name,
            'accounting_usage_id' => $usage->accounting_usage_id,
            'voucher_id' => $usage->voucher_id,
            'expense_category' => $usage->expense_category,
            'expense_category_label' => self::EXPENSE_CATEGORIES[$usage->expense_category] ?? $usage->expense_category,
            'title' => $usage->title,
            'description' => $usage->description,
            'amount' => (float) $usage->amount,
            'usage_date' => $usage->usage_date?->toDateString(),
            'payee' => $usage->payee,
            'payment_method' => $usage->payment_method,
            'beneficiary_info' => $beneficiary,
            'is_beneficiary_anonymized' => (bool) $usage->is_beneficiary_anonymized,
            'photo_evidence_url' => $usage->photo_evidence_url,
            'before_image_url' => $usage->before_image_url,
            'after_image_url' => $usage->after_image_url,
            'recorded_by' => $usage->recorded_by,
            'created_at' => $usage->created_at?->toIso8601String(),
            'updated_at' => $usage->updated_at?->toIso8601String(),
        ];
        if ($admin) {
            $payload['fund_balance'] = $usage->fund ? (float) $usage->fund->balance : null;
        }

        return $payload;
    }

    public function reportsIndex(string $tenantId, array $filters = [], int $perPage = 25, bool $publicOnly = false): LengthAwarePaginator
    {
        $query = AlumniDonationFundReport::where('tenant_id', $tenantId)
            ->with(['campaign:id,title,campaign_type,status,slug,cover_image_url,raised_amount,target_amount']);

        if ($publicOnly) {
            $query->where('is_published', true);
        } elseif (isset($filters['is_published']) && $filters['is_published'] !== '') {
            $query->where('is_published', filter_var($filters['is_published'], FILTER_VALIDATE_BOOLEAN));
        }
        if (! empty($filters['campaign_id'])) {
            $query->where('campaign_id', $filters['campaign_id']);
        }
        if (! empty($filters['report_type'])) {
            $query->where('report_type', $filters['report_type']);
        }
        if (! empty($filters['year'])) {
            $query->whereYear('period_end', (int) $filters['year']);
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('title', 'ilike', '%'.$search.'%')
                    ->orWhere('period_label', 'ilike', '%'.$search.'%')
                    ->orWhere('beneficiary_info', 'ilike', '%'.$search.'%');
            });
        }

        return $query->orderByDesc('period_end')
            ->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (AlumniDonationFundReport $report) => $this->reportPayload($report, ! $publicOnly));
    }

    public function generateReport(string $tenantId, array $data, User $actor, bool $publish = false): array
    {
        $campaignId = trim((string) ($data['campaign_id'] ?? ''));
        if ($campaignId === '') {
            $this->fail('Campaign is required.', 'campaign_id');
        }
        $campaign = $this->campaigns->findCampaign($tenantId, $campaignId);
        $type = (string) ($data['report_type'] ?? AlumniDonationFundReport::TYPE_QUARTERLY);
        if (! isset(AlumniDonationFundReport::TYPES[$type])) {
            $this->fail('Report type must be quarterly, annual or final.', 'report_type');
        }
        [$periodStart, $periodEnd] = $this->resolvePeriod($type, $data, $campaign);
        $periodLabel = trim((string) ($data['period_label'] ?? '')) ?: $this->defaultPeriodLabel($type, $periodStart, $periodEnd);
        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '') {
            $title = $campaign->title.' - '.AlumniDonationFundReport::TYPES[$type].' ('.$periodLabel.')';
        }
        if (mb_strlen($title) > 200) {
            $this->fail('Report title must not exceed 200 characters.', 'title');
        }
        if (mb_strlen($periodLabel) > 100) {
            $this->fail('Period label must not exceed 100 characters.', 'period_label');
        }

        $totalCollected = $this->collectedThrough($tenantId, $campaign->id, $periodEnd);
        $usages = AlumniDonationFundUsage::where('tenant_id', $tenantId)
            ->where('campaign_id', $campaign->id)
            ->whereDate('usage_date', '<=', $periodEnd)
            ->orderBy('usage_date')
            ->get();
        $expenseBreakdown = $usages->groupBy('expense_category')
            ->map(fn ($rows, $category) => [
                'category' => (string) $category,
                'label' => self::EXPENSE_CATEGORIES[$category] ?? (string) $category,
                'amount' => round((float) $rows->sum('amount'), 2),
                'count' => $rows->count(),
            ])
            ->sortByDesc('amount')
            ->values()
            ->all();
        $totalExpense = round((float) $usages->sum('amount'), 2);
        $remainingBalance = round($totalCollected - $totalExpense, 2);

        $beneficiaryInfo = $this->resolveBeneficiaryInfo($campaign, $usages, $data);
        $photoEvidence = $this->resolvePhotoEvidence($usages, $data);
        $beforeImage = $this->nullableString($data['before_image_url'] ?? null)
            ?: $this->nullableString($usages->pluck('before_image_url')->filter()->first());
        $afterImage = $this->nullableString($data['after_image_url'] ?? null)
            ?: $this->nullableString($usages->pluck('after_image_url')->filter()->first());
        $futurePlan = isset($data['future_plan']) && trim((string) $data['future_plan']) !== ''
            ? trim((string) $data['future_plan'])
            : $campaign->fund_usage_plan;

        $fund = $this->campaigns->ensureCampaignFund($campaign, $actor->id);
        $snapshot = $this->income->fundReport($tenantId, [
            'fund_id' => $fund->id,
            'date_to' => $periodEnd,
        ]);
        $accountingSnapshot = $snapshot + [
            'fund_id' => $fund->id,
            'captured_at' => now()->toIso8601String(),
            'report_period_end' => $periodEnd,
        ];

        $isPublished = array_key_exists('is_published', $data)
            ? $this->boolValue($data['is_published'])
            : $publish;

        $report = AlumniDonationFundReport::create([
            'tenant_id' => $tenantId,
            'campaign_id' => $campaign->id,
            'report_type' => $type,
            'title' => $title,
            'period_label' => $periodLabel,
            'period_start' => $periodStart,
            'period_end' => $periodEnd,
            'total_collected' => $totalCollected,
            'total_expense' => $totalExpense,
            'remaining_balance' => $remainingBalance,
            'expense_breakdown' => $expenseBreakdown,
            'beneficiary_info' => $beneficiaryInfo,
            'photo_evidence' => $photoEvidence,
            'before_image_url' => $beforeImage,
            'after_image_url' => $afterImage,
            'future_plan' => $futurePlan,
            'accounting_snapshot' => $accountingSnapshot,
            'is_published' => $isPublished,
            'published_at' => $isPublished ? now() : null,
            'generated_by' => $actor->id,
        ]);

        $this->donationAuditLog(
            $tenantId,
            $actor,
            'alumni_donation_fund_report_generated',
            'alumni_donation_fund_report',
            $report->id,
            null,
            [
                'campaign_id' => $campaign->id,
                'report_type' => $type,
                'period_start' => $periodStart,
                'period_end' => $periodEnd,
                'total_collected' => $totalCollected,
                'total_expense' => $totalExpense,
                'remaining_balance' => $remainingBalance,
                'is_published' => $isPublished,
            ],
            $campaign->id,
            null,
            ['fund_id' => $fund->id]
        );
        if ($isPublished) {
            $this->donationAuditLog(
                $tenantId,
                $actor,
                'alumni_donation_fund_report_published',
                'alumni_donation_fund_report',
                $report->id,
                ['is_published' => false],
                ['is_published' => true, 'published_at' => $report->published_at?->toIso8601String()],
                $campaign->id,
                null,
                ['report_type' => $type]
            );
        }

        return $this->reportPayload($report->fresh(['campaign']), true);
    }

    public function publishReport(string $tenantId, string $id, User $actor, bool $published = true): array
    {
        $report = $this->findReport($tenantId, $id);
        $oldPublished = (bool) $report->is_published;
        if ($oldPublished === $published) {
            return $this->reportPayload($report, true);
        }
        $old = ['is_published' => $oldPublished, 'published_at' => $report->published_at?->toIso8601String()];
        $report->update([
            'is_published' => $published,
            'published_at' => $published ? now() : null,
        ]);

        $this->donationAuditLog(
            $tenantId,
            $actor,
            'alumni_donation_fund_report_published',
            'alumni_donation_fund_report',
            $report->id,
            $old,
            ['is_published' => $published, 'published_at' => $report->fresh()->published_at?->toIso8601String()],
            $report->campaign_id,
            null,
            ['report_type' => $report->report_type, 'action' => $published ? 'publish' : 'unpublish']
        );

        return $this->reportPayload($report->fresh(['campaign']), true);
    }

    public function reportShow(string $tenantId, string $id, bool $publicOnly = false): array
    {
        $report = $this->findReport($tenantId, $id);
        if ($publicOnly && ! $report->is_published) {
            abort(404);
        }
        $report->loadMissing(['campaign:id,title,campaign_type,status,slug,cover_image_url,raised_amount,target_amount']);

        return $this->reportPayload($report, ! $publicOnly);
    }

    public function reportPrint(string $tenantId, string $id): array
    {
        $report = $this->findReport($tenantId, $id);
        $report->loadMissing(['campaign:id,title,campaign_type,status,slug,cover_image_url,raised_amount,target_amount']);

        return [
            'report' => $this->reportPayload($report, true),
            'print_html' => $this->reportHtml($report),
            'filename' => 'fund-report-'.$report->id.'.html',
            'mime_type' => 'text/html',
        ];
    }

    public function publicReports(string $tenantId, array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        return $this->reportsIndex($tenantId, $filters, $perPage, true);
    }

    public function reportPayload(AlumniDonationFundReport $report, bool $admin = true): array
    {
        $report->loadMissing(['campaign:id,title,campaign_type,status,slug,cover_image_url,raised_amount,target_amount']);
        $campaign = $report->campaign;
        $snapshot = $report->accounting_snapshot ?? [];
        $payload = [
            'id' => $report->id,
            'tenant_id' => $report->tenant_id,
            'campaign_id' => $report->campaign_id,
            'campaign_title' => $campaign?->title,
            'campaign_type' => $campaign?->campaign_type,
            'campaign_slug' => $campaign?->slug,
            'campaign_raised_amount' => $campaign ? (float) $campaign->raised_amount : null,
            'campaign_target_amount' => $campaign ? (float) $campaign->target_amount : null,
            'report_type' => $report->report_type,
            'report_type_label' => AlumniDonationFundReport::TYPES[$report->report_type] ?? $report->report_type,
            'title' => $report->title,
            'period_label' => $report->period_label,
            'period_start' => $report->period_start?->toDateString(),
            'period_end' => $report->period_end?->toDateString(),
            'total_collected' => (float) $report->total_collected,
            'total_expense' => (float) $report->total_expense,
            'remaining_balance' => (float) $report->remaining_balance,
            'expense_breakdown' => $report->expense_breakdown ?? [],
            'beneficiary_info' => $report->beneficiary_info,
            'photo_evidence' => $report->photo_evidence ?? [],
            'before_image_url' => $report->before_image_url,
            'after_image_url' => $report->after_image_url,
            'future_plan' => $report->future_plan,
            'accounting_snapshot_summary' => $snapshot['summary'] ?? null,
            'is_published' => (bool) $report->is_published,
            'published_at' => $report->published_at?->toIso8601String(),
            'created_at' => $report->created_at?->toIso8601String(),
            'updated_at' => $report->updated_at?->toIso8601String(),
        ];
        if ($admin) {
            $payload['accounting_snapshot'] = $report->accounting_snapshot;
            $payload['generated_by'] = $report->generated_by;
        }

        return $payload;
    }

    public function reportHtml(AlumniDonationFundReport $report): string
    {
        $report->loadMissing(['campaign:id,title,campaign_type,status,slug,raised_amount,target_amount,tenant_id']);
        $e = fn ($value) => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $school = $this->schoolInfo((string) $report->tenant_id);
        $campaign = $report->campaign;
        $typeLabel = AlumniDonationFundReport::TYPES[$report->report_type] ?? $report->report_type;
        $breakdown = $report->expense_breakdown ?? [];
        $photos = $report->photo_evidence ?? [];
        $snapshot = $report->accounting_snapshot ?? [];
        $summary = $snapshot['summary'] ?? null;

        $rows = '';
        if ($breakdown) {
            foreach ($breakdown as $row) {
                $rows .= '<tr><td>'.$e($row['label'] ?? $row['category'] ?? 'Other').'</td><td>'.$e($row['count'] ?? 0).'</td><td style="text-align:right">BDT '.$e(number_format((float) ($row['amount'] ?? 0), 2)).'</td></tr>';
            }
        } else {
            $rows = '<tr><td colspan="3">No expenses recorded for this period.</td></tr>';
        }

        $photoHtml = '';
        if ($photos) {
            $items = '';
            foreach ($photos as $photo) {
                $url = is_string($photo) ? $photo : ($photo['url'] ?? null);
                if (! $url) {
                    continue;
                }
                $caption = is_array($photo) ? ($photo['caption'] ?? '') : '';
                $items .= '<div style="margin:8px;display:inline-block;vertical-align:top"><img src="'.$e($url).'" alt="Evidence" style="max-width:260px;border:1px solid #e5e7eb"><div style="font-size:12px;color:#475569">'.$e($caption).'</div></div>';
            }
            if ($items !== '') {
                $photoHtml = '<h2>Photo Evidence</h2><div>'.$items.'</div>';
            }
        }

        $beforeAfter = '';
        if ($report->before_image_url || $report->after_image_url) {
            $beforeAfter = '<h2>Before / After</h2><div style="display:flex;gap:16px">';
            if ($report->before_image_url) {
                $beforeAfter .= '<div><div style="font-weight:bold;margin-bottom:4px">Before</div><img src="'.$e($report->before_image_url).'" alt="Before" style="max-width:320px;border:1px solid #e5e7eb"></div>';
            }
            if ($report->after_image_url) {
                $beforeAfter .= '<div><div style="font-weight:bold;margin-bottom:4px">After</div><img src="'.$e($report->after_image_url).'" alt="After" style="max-width:320px;border:1px solid #e5e7eb"></div>';
            }
            $beforeAfter .= '</div>';
        }

        $snapshotHtml = '';
        if (is_array($summary)) {
            $snapshotHtml = '<h2>Accounting Snapshot</h2><table>'
                .'<tr><th>Restricted Funds</th><td>'.$e($summary['total_funds'] ?? 0).'</td></tr>'
                .'<tr><th>Total Received</th><td>BDT '.$e(number_format((float) ($summary['total_received'] ?? 0), 2)).'</td></tr>'
                .'<tr><th>Total Used</th><td>BDT '.$e(number_format((float) ($summary['total_used'] ?? 0), 2)).'</td></tr>'
                .'<tr><th>Fund Balance</th><td>BDT '.$e(number_format((float) ($summary['balance'] ?? 0), 2)).'</td></tr>'
                .'<tr><th>Period Usage</th><td>BDT '.$e(number_format((float) ($summary['period_usage'] ?? 0), 2)).'</td></tr>'
                .'</table>';
        }

        $progress = '';
        if ($campaign) {
            $raised = (float) $campaign->raised_amount;
            $target = (float) $campaign->target_amount;
            $percent = $target > 0 ? min(100, round(($raised / $target) * 100, 2)) : 0;
            $progress = '<p><strong>Campaign:</strong> '.$e($campaign->title).' &nbsp;|&nbsp; <strong>Raised:</strong> BDT '.$e(number_format($raised, 2))
                .' of BDT '.$e(number_format($target, 2)).' ('.$e($percent).'%)</p>';
        }

        return '<!DOCTYPE html><html><head><meta charset="utf-8"><title>'.$e($report->title).'</title>'
            .'<style>body{font-family:Arial,sans-serif;color:#111827;margin:24px;line-height:1.5}h1,h2{margin:0 0 8px}h2{margin-top:24px;font-size:16px;border-bottom:2px solid #e5e7eb;padding-bottom:4px}table{width:100%;border-collapse:collapse;margin:12px 0}th,td{padding:8px;border-bottom:1px solid #e5e7eb;text-align:left;vertical-align:top}th{width:35%;color:#475569}.totals td{font-size:16px;font-weight:bold}.footer{margin-top:28px;border-top:1px solid #cbd5e1;padding-top:10px;font-size:12px;color:#475569}@media print{body{margin:0}}</style>'
            .'</head><body>'
            .'<h1>'.$e($school['name']).'</h1>'
            .'<div style="color:#475569">'.$e($school['address'] ?? '').'</div>'
            .'<h2>'.$e($typeLabel).' - Transparency Report</h2>'
            .'<div><strong>'.$e($report->title).'</strong></div>'
            .'<div>'.$e($report->period_label).' ('.$e($report->period_start?->format('d M Y') ?? '-').' to '.$e($report->period_end?->format('d M Y') ?? '-').')</div>'
            .$progress
            .'<h2>Fund Summary</h2>'
            .'<table class="totals">'
            .'<tr><th>Total Collected Amount</th><td>BDT '.$e(number_format((float) $report->total_collected, 2)).'</td></tr>'
            .'<tr><th>Total Expense</th><td>BDT '.$e(number_format((float) $report->total_expense, 2)).'</td></tr>'
            .'<tr><th>Remaining Balance</th><td>BDT '.$e(number_format((float) $report->remaining_balance, 2)).'</td></tr>'
            .'</table>'
            .'<h2>Expense Breakdown</h2>'
            .'<table><thead><tr><th style="width:auto">Category</th><th style="width:auto">Entries</th><th style="width:auto;text-align:right">Amount</th></tr></thead><tbody>'.$rows.'</tbody></table>'
            .($report->beneficiary_info ? '<h2>Beneficiary Information</h2><p>'.$e($report->beneficiary_info).'</p>' : '')
            .$photoHtml
            .$beforeAfter
            .($report->future_plan ? '<h2>Future Plan</h2><p>'.$e($report->future_plan).'</p>' : '')
            .$snapshotHtml
            .'<div class="footer">Generated on '.$e(now()->format('d M Y, h:i A')).'. This transparency report is published to show donors how their contributions were used.</div>'
            .'</body></html>';
    }

    protected function findReport(string $tenantId, string $id): AlumniDonationFundReport
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $report = AlumniDonationFundReport::where('tenant_id', $tenantId)->find($id);
        if (! $report) {
            abort(404);
        }

        return $report;
    }

    protected function resolvePeriod(string $type, array $data, AlumniDonationCampaign $campaign): array
    {
        $startInput = ! empty($data['period_start']) ? Carbon::parse($data['period_start'])->startOfDay() : null;
        $endInput = ! empty($data['period_end']) ? Carbon::parse($data['period_end'])->startOfDay() : null;

        if (! $startInput || ! $endInput) {
            $reference = $endInput ? $endInput->copy() : now();
            if ($type === AlumniDonationFundReport::TYPE_ANNUAL) {
                $defaultStart = $reference->copy()->startOfYear();
                $defaultEnd = $reference->copy()->endOfYear()->startOfDay();
            } elseif ($type === AlumniDonationFundReport::TYPE_FINAL) {
                $defaultStart = $campaign->start_date
                    ? Carbon::parse($campaign->start_date)->startOfDay()
                    : ($campaign->created_at ? Carbon::instance($campaign->created_at)->startOfDay() : $reference->copy()->startOfYear());
                $defaultEnd = $campaign->end_date
                    ? Carbon::parse($campaign->end_date)->startOfDay()
                    : ($campaign->completed_at ? Carbon::instance($campaign->completed_at)->startOfDay() : $reference->copy());
            } else {
                $quarterStartMonth = (int) (ceil($reference->month / 3) * 3 - 2);
                $defaultStart = $reference->copy()->month($quarterStartMonth)->startOfMonth();
                $defaultEnd = $defaultStart->copy()->addMonths(2)->endOfMonth()->startOfDay();
            }
            $start = $startInput ?: $defaultStart;
            $end = $endInput ?: $defaultEnd;
        } else {
            $start = $startInput;
            $end = $endInput;
        }

        if ($end->lt($start)) {
            $this->fail('Period end date must be on or after period start date.', 'period_end');
        }

        return [$start->toDateString(), $end->toDateString()];
    }

    protected function defaultPeriodLabel(string $type, string $periodStart, string $periodEnd): string
    {
        $start = Carbon::parse($periodStart);
        $end = Carbon::parse($periodEnd);
        if ($type === AlumniDonationFundReport::TYPE_ANNUAL) {
            return $start->year.' Annual';
        }
        if ($type === AlumniDonationFundReport::TYPE_FINAL) {
            return 'Final '.$start->format('d M Y').' - '.$end->format('d M Y');
        }
        $quarter = (int) ceil($start->month / 3);

        return 'Q'.$quarter.' '.$start->year;
    }

    protected function collectedThrough(string $tenantId, string $campaignId, string $periodEnd): float
    {
        $sum = AlumniDonation::where('tenant_id', $tenantId)
            ->where('campaign_id', $campaignId)
            ->whereIn('status', ['paid', 'confirmed', 'completed'])
            ->where(function ($q) use ($periodEnd) {
                $q->whereDate('paid_at', '<=', $periodEnd)
                    ->orWhere(function ($inner) use ($periodEnd) {
                        $inner->whereNull('paid_at')->whereDate('created_at', '<=', $periodEnd);
                    });
            })
            ->sum('amount');

        return round((float) $sum, 2);
    }

    protected function resolveBeneficiaryInfo(AlumniDonationCampaign $campaign, $usages, array $data): ?string
    {
        $isAnonymousType = in_array($campaign->campaign_type, self::ANONYMIZED_CAMPAIGN_TYPES, true)
            || $this->boolValue($data['anonymize_beneficiary'] ?? false);
        if ($isAnonymousType) {
            $count = $usages->filter(fn ($usage) => filled($usage->beneficiary_info))->count();
            $count = $count > 0 ? $count : $usages->count();
            if ($count > 0) {
                return $this->anonymizedBeneficiaryStatement((int) $count);
            }
            $provided = trim((string) ($data['beneficiary_info'] ?? ''));

            return $provided !== '' ? $this->anonymizedBeneficiaryStatement(1) : null;
        }

        $provided = trim((string) ($data['beneficiary_info'] ?? ''));
        if ($provided !== '') {
            return $provided;
        }
        $notes = $usages->pluck('beneficiary_info')->filter()->unique()->values()->all();

        return $notes ? implode('; ', $notes) : null;
    }

    protected function anonymizedBeneficiaryStatement(int $count): string
    {
        return 'Beneficiaries: '.$count.' student(s) / recipient(s) supported. Personal identity details are anonymized to protect beneficiary privacy.';
    }

    protected function resolvePhotoEvidence($usages, array $data): array
    {
        $input = $data['photo_evidence'] ?? null;
        if (is_string($input)) {
            $input = array_filter(array_map('trim', explode(',', $input)));
        }
        if (is_array($input) && $input !== []) {
            $items = [];
            foreach ($input as $item) {
                if (is_string($item) && trim($item) !== '') {
                    $items[] = trim($item);
                } elseif (is_array($item) && ! empty($item['url'])) {
                    $items[] = ['url' => (string) $item['url'], 'caption' => $item['caption'] ?? null];
                }
            }

            return $items;
        }
        $urls = $usages->pluck('photo_evidence_url')->filter()->unique()->values()->all();

        return array_map(fn ($url) => (string) $url, $urls);
    }

    protected function schoolInfo(string $tenantId): array
    {
        $tenant = Tenant::find($tenantId);
        $name = $tenant?->name_en ?: ($tenant?->name_bn ?: (string) config('app.name'));
        $address = null;
        if ($tenant) {
            try {
                $addressRow = $tenant->addresses()->where('is_primary', true)->first() ?: $tenant->addresses()->first();
                if ($addressRow) {
                    $address = $addressRow->full_address ?: trim(implode(', ', array_filter([
                        $addressRow->village_area ?? null,
                        $addressRow->upazila ?? null,
                        $addressRow->district ?? null,
                        $addressRow->division ?? null,
                        $addressRow->post_code ?? null,
                    ])));
                    $address = $address !== '' ? $address : null;
                }
            } catch (\Throwable) {
                $address = null;
            }
        }

        return [
            'name' => $name,
            'address' => $address,
            'email' => $tenant?->email,
            'phone' => $tenant?->phone_primary,
        ];
    }

    protected function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $text = trim((string) $value);

        return $text !== '' ? $text : null;
    }

    protected function boolValue(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        $parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        return $parsed ?? false;
    }
}
