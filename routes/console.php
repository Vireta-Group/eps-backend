<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Module 7 (Fee Management): daily auto bill generation, fine updates, reminders, block evaluation
Schedule::command('fees:process')->dailyAt('01:00');
