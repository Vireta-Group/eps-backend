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

// Module 26 (System Settings): pending notification dispatch + webhook retries
Schedule::command('settings:process-notifications')->everyMinute();
Schedule::command('settings:process-webhook-retries')->everyMinute();

// Module 26: automated backups (default schedule — tenant-specific settings থেকে override)
Schedule::command('settings:auto-backup')->dailyAt('02:00');
Schedule::command('settings:backup-retention')->dailyAt('03:00');
