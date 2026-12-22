<?php

namespace App\Console\Commands;

use App\Services\Event\EventBudgetService;
use App\Services\Event\EventChecklistService;
use App\Services\Event\EventTaskService;
use Illuminate\Console\Command;

class ProcessEventAlerts extends Command
{
    protected $signature = 'event:process-alerts {--tenant= : Process a single tenant by ID}';

    protected $description = 'Send event task overdue reminders, blocked dependency alerts context, incomplete checklist alerts and 90% over-budget warnings';

    public function handle(
        EventTaskService $tasks,
        EventChecklistService $checklists,
        EventBudgetService $budgets
    ): int {
        $tenantId = $this->option('tenant') ?: null;

        $overdue = $tasks->notifyOverdueTasks($tenantId);
        $checklistAlerts = $checklists->notifyIncomplete($tenantId);
        $budgetAlerts = $budgets->checkBudgetWarnings($tenantId);

        $this->info('Event planning alerts complete: '.json_encode([
            'overdue_tasks' => $overdue['notified_count'] ?? 0,
            'checklist_events_alerted' => $checklistAlerts['events_alerted'] ?? 0,
            'budget_warnings' => $budgetAlerts['notified_count'] ?? 0,
        ]));

        return self::SUCCESS;
    }
}
