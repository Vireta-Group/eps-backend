<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Module 7 (Fee Management): daily auto bill generation, fine updates, reminders, block evaluation
Schedule::command('fees:process')->dailyAt('01:00');

// Module 8 (Transport Management): document/license/medical expiry alerts (60/30/7 days) + vehicle flagging
Schedule::command('transport:check-expiry')->dailyAt('06:00');

// Module 8: monthly rent invoices + overdue alerts + contract expiry
Schedule::command('transport:generate-rent-invoices')->dailyAt('07:00');

// Module 8: scheduled maintenance due alerts (upcoming 14 days / overdue)
Schedule::command('transport:check-maintenance-due')->dailyAt('07:30');

// Module 8: monthly vehicle depreciation expense (1st day of month)
Schedule::command('transport:process-depreciation')->monthlyOn(1, '05:00');

// Module 9 (Hostel): out pass late-return escalation (30min/1hr/2hr)
Schedule::command('hostel:check-out-passes')->everyThirtyMinutes();

// Module 9: auto-close resolved repair requests unconfirmed for 48 hours
Schedule::command('hostel:auto-close-repairs')->hourly();

// Module 26 (System Settings): pending notification dispatch + webhook retries
Schedule::command('settings:process-notifications')->everyMinute();
Schedule::command('settings:process-webhook-retries')->everyMinute();

// Module 26: automated backups (default schedule — tenant-specific settings থেকে override)
Schedule::command('settings:auto-backup')->dailyAt('02:00');
Schedule::command('settings:backup-retention')->dailyAt('03:00');
