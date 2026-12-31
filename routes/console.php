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

// Module 10 (Canteen): approved price changes auto-apply on effective date
Schedule::command('canteen:apply-price-changes')->dailyAt('05:30');

// Module 10: morning low/zero balance wallet alert (daily frequency)
Schedule::command('canteen:check-low-balance')->dailyAt('08:00');

// Module 10: stock expiry alerts (7/3/0 days) + expired flagging + wastage record
Schedule::command('canteen:check-expiry')->dailyAt('06:30');

// Module 10: low stock alerts (min level + 3-day critical) + auto PO draft
Schedule::command('canteen:check-low-stock')->dailyAt('07:00');

// Module 10: vendor monthly rent invoices + overdue alerts + contract expiry (30-day)
Schedule::command('canteen:generate-rent-invoices')->dailyAt('07:30');

// Module 10: monthly resident meal bill generation (previous month, 1st day)
Schedule::command('canteen:generate-meal-bills')->monthlyOn(1, '06:00');

// Module 11 (Library): digital borrowing/reservation expiry, queue promotion, reminders
Schedule::command('library:process-digital-access')->everyTenMinutes();

// Module 11 (Library): overdue flagging, fine sync, due/overdue reminders, hold expiry/promotion
Schedule::command('library:process-overdue')->dailyAt('06:15');

// Module 11 (Library): auto-generate weeding + purchase recommendations (monthly)
Schedule::command('library:refresh-recommendations')->monthlyOn(1, '05:30');

// Module 12 (Accounting & Finance): process due recurring incomes (auto-post or reminder)
Schedule::command('accounting:process-recurring')->dailyAt('05:45');

// Module 12 (Accounting & Finance): process due recurring expenses (auto-post or due alert)
Schedule::command('accounting:process-recurring-expenses')->dailyAt('05:50');

// Module 12 (Accounting & Finance): expense approval SLA overdue + vendor payment overdue alerts
Schedule::command('accounting:check-due-alerts')->dailyAt('06:00');

// Module 12 (Accounting & Finance): monthly fixed asset depreciation posting + fully depreciated alerts
Schedule::command('accounting:post-depreciation')->monthlyOn(1, '05:55');

// Module 15 (Event Management): overdue task reminders, incomplete checklist + 90% budget alerts
Schedule::command('event:process-alerts')->dailyAt('06:30');

// Module 15 (Event Management): expire pending online ticket orders + sync ticket type sale statuses
Schedule::command('event:process-ticket-orders')->everyFiveMinutes();

// Module 15 (Event Management): volunteer absent alerts after grace period
Schedule::command('event:process-volunteer-alerts')->everyTenMinutes();

// Module 16 (Security Management): visitor host timeouts, overstay reminders/alerts, badge & blacklist expiry
Schedule::command('security:process-visitor-alerts')->everyTenMinutes();

// Module 16 (Security Management): CCTV camera offline alerts, recording retention purge & storage capacity alerts
Schedule::command('security:process-cctv-alerts')->everyTenMinutes();

// Module 16 (Security Management): emergency drill reminders & 6-month emergency contact update reminders
Schedule::command('security:process-emergency-reminders')->everyTenMinutes();

// Module 26 (System Settings): pending notification dispatch + webhook retries
Schedule::command('settings:process-notifications')->everyMinute();
Schedule::command('settings:process-webhook-retries')->everyMinute();

// Module 17 (Health Management): medicine expiry alerts (90/60/30/15 days + expired flag) + low stock alerts
Schedule::command('health:process-inventory-alerts')->dailyAt('06:45');

// Module 17 (Health Management): weekly medicine stock summary to principal
Schedule::command('health:weekly-stock-summary')->weeklyOn(1, '08:00');

// Module 17 (Health Management 4): health campaign reminders and follow-up auto-identification
Schedule::command('health:process-campaign-reminders')->dailyAt('07:00');

// Module 26: automated backups (default schedule — tenant-specific settings থেকে override)
Schedule::command('settings:auto-backup')->dailyAt('02:00');
Schedule::command('settings:backup-retention')->dailyAt('03:00');

// Module 18 (Certificate Management): future-dated scheduled certificate issue + pending bulk issue batch processing
Schedule::command('certificate:process-scheduled')->everyFiveMinutes();

// Module 20 (Asset Management): monthly auto depreciation calculation + accounting posting
Schedule::command('asset:process-depreciation')->monthlyOn(1, '06:10');

// Module 20 (Asset Management Phase 2): allocation acknowledgement reminders
Schedule::command('asset:send-allocation-reminders')->dailyAt('08:00');

// Module 20 (Asset Management Phase 3): due preventive work orders, overdue escalation and SLA breach alerts
Schedule::command('asset:process-maintenance')->hourly();
