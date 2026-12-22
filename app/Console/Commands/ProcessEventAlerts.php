<?php

namespace App\Console\Commands;

use App\Services\Event\EventBudgetService;
use App\Services\Event\EventChecklistService;
use App\Services\Event\EventRegistrationService;
use App\Services\Event\EventTaskService;
use Illuminate\Console\Command;

class ProcessEventAlerts extends Command
{
    protected $signature = 'event:process-alerts {--tenant= : Process a single tenant by ID}';

    protected $description = 'Send event task overdue reminders, blocked dependency alerts context, incomplete checklist alerts, 90% over-budget warnings and expired waiting-list offer handling';

    public function handle(
        EventTaskService $tasks,
        EventChecklistService $checklists,
        EventBudgetService $budgets,
        EventRegistrationService $registrations
    ): int {
        $tenantId = $this->option('tenant') ?: null;

        $overdue = $tasks->notifyOverdueTasks($tenantId);
        $checklistAlerts = $checklists->notifyIncomplete($tenantId);
        $budgetAlerts = $budgets->checkBudgetWarnings($tenantId);
        $waitlistExpiry = $registrations->processExpiredWaitlistOffers($tenantId);

        $this->info('Event planning alerts complete: '.json_encode([
            'overdue_tasks' => $overdue['notified_count'] ?? 0,
            'checklist_events_alerted' => $checklistAlerts['events_alerted'] ?? 0,
            'budget_warnings' => $budgetAlerts['notified_count'] ?? 0,
            'waitlist_offers_expired' => $waitlistExpiry['expired_count'] ?? 0,
            'waitlist_offers_promoted' => $waitlistExpiry['promoted_count'] ?? 0,
        ]));

        return self::SUCCESS;
    }
}
