<?php

namespace App\Console\Commands;

use App\Models\AssetMaintenanceRequest;
use App\Models\AssetMaintenanceSchedule;
use App\Services\Asset\AssetMaintenanceRequestService;
use App\Services\Asset\AssetMaintenanceScheduleService;
use Carbon\Carbon;
use Illuminate\Console\Command;

class ProcessAssetMaintenance extends Command
{
    protected $signature = 'asset:process-maintenance
        {--tenant= : Process a single tenant by ID}
        {--date= : Processing date (YYYY-MM-DD), defaults to today}';

    protected $description = 'Generate due preventive maintenance work orders, escalate overdue schedules and flag SLA-breached repair requests';

    public function handle(
        AssetMaintenanceScheduleService $schedules,
        AssetMaintenanceRequestService $requests
    ): int {
        $tenantId = $this->option('tenant') ?: null;
        $date = $this->option('date') ?: null;
        if ($date !== null && $date !== '') {
            try {
                $date = Carbon::parse($date)->toDateString();
            } catch (\Throwable) {
                $this->error('Invalid --date value. Use YYYY-MM-DD.');

                return self::FAILURE;
            }
        } else {
            $date = null;
        }
        $slaNow = $date !== null ? Carbon::parse($date)->endOfDay()->toIso8601String() : null;

        if ($tenantId) {
            $tenantIds = [(string) $tenantId];
        } else {
            $scheduleTenants = AssetMaintenanceSchedule::query()
                ->where('status', AssetMaintenanceSchedule::STATUS_ACTIVE)
                ->whereNotNull('next_due_date')
                ->distinct()
                ->pluck('tenant_id')
                ->all();
            $requestTenants = AssetMaintenanceRequest::query()
                ->whereNotNull('sla_due_at')
                ->where('sla_breached', false)
                ->whereNotIn('status', AssetMaintenanceRequest::DONE_STATUSES)
                ->distinct()
                ->pluck('tenant_id')
                ->all();
            $tenantIds = array_values(array_unique(array_merge($scheduleTenants, $requestTenants)));
        }

        $results = [];
        foreach ($tenantIds as $tid) {
            try {
                $generated = $schedules->processDueWorkOrders((string) $tid, $date);
                $escalated = $schedules->processOverdueEscalations((string) $tid, $date);
                $breaches = $requests->processSlaBreaches((string) $tid, $slaNow);
                $results[(string) $tid] = [
                    'work_orders_generated' => $generated['generated_count'],
                    'work_orders_skipped' => $generated['skipped_count'],
                    'overdue_escalated' => $escalated['escalated_count'],
                    'sla_breached' => $breaches['breached_count'],
                ];
            } catch (\Throwable $e) {
                $results[(string) $tid] = ['error' => $e->getMessage()];
            }
        }

        $this->info('Asset maintenance processing complete: '.json_encode([
            'process_date' => $date ?? now()->toDateString(),
            'tenants' => $results,
        ]));

        return self::SUCCESS;
    }
}
