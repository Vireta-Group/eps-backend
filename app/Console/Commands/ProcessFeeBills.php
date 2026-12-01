<?php

namespace App\Console\Commands;

use App\Models\FeeNotification;
use App\Models\FeeSetting;
use App\Models\StudentFeeBill;
use App\Services\Fee\BillGenerationService;
use App\Services\Fee\BlockService;
use App\Services\Fee\LateFineService;
use App\Models\Tenant;
use Carbon\Carbon;
use Illuminate\Console\Command;

class ProcessFeeBills extends Command
{
    protected $signature = 'fees:process
                            {--year= : Bill year (defaults to current)}
                            {--month= : Bill month (defaults to current)}
                            {--force : Run even when today is not the configured generation day}';

    protected $description = 'Auto monthly bill generation (per-tenant generation day), late fine daily update, reminders, and block evaluation';

    public function handle(
        BillGenerationService $generator,
        LateFineService $fines,
        BlockService $blocks
    ): int {
        $now = Carbon::today();
        $year = (int) ($this->option('year') ?: $now->year);
        $month = (int) ($this->option('month') ?: $now->month);
        $force = (bool) $this->option('force');

        $tenants = Tenant::all();
        $summary = ['tenants' => 0, 'bills_generated' => 0, 'fines_updated' => 0, 'reminders' => 0, 'blocks_evaluated' => 0];

        foreach ($tenants as $tenant) {
            $settings = FeeSetting::firstOrCreate(['tenant_id' => $tenant->id]);
            $summary['tenants']++;

            // ১) Auto bill generation on the configured day (প্রতি মাসে নির্ধারিত Date এ Auto Generate)
            if ($force || (int) $now->format('d') === (int) $settings->generation_day) {
                $result = $generator->generateBills($tenant->id, $year, $month, $tenant->id);
                $summary['bills_generated'] += $result['generated'];

                $this->info("[{$tenant->name_en}] Generated {$result['generated']} bills for {$year}-{$month}.");

                foreach ($result['failed'] as $failure) {
                    $this->warn("[{$tenant->name_en}] Failed: ".($failure['reason'] ?? 'unknown'));
                }
            }

            // ২) Daily late fine update (Fine Amount প্রতিদিন Bill এ Update হবে)
            $fineResult = $fines->recalculateForTenant($tenant->id, $year, $month);
            $summary['fines_updated'] += $fineResult['updated'];

            // ৩) Reminders: 7d / 3d before due, due date, weekly (max 4) after due
            $summary['reminders'] += $this->sendReminders($tenant->id, $now);

            // ৪) Fee block evaluation sweep
            $students = \App\Models\Student::where('tenant_id', $tenant->id)->where('is_active', true)->get();
            foreach ($students as $student) {
                $blocks->evaluateForStudent($student);
                $summary['blocks_evaluated']++;
            }
        }

        $this->info('Fee processing complete: '.json_encode($summary));

        return self::SUCCESS;
    }

    /**
     * Reminder rules: 7 days before, 3 days before, due date, weekly after due (max 4).
     */
    protected function sendReminders(string $tenantId, Carbon $today): int
    {
        $openBills = StudentFeeBill::where('tenant_id', $tenantId)
            ->whereIn('status', [StudentFeeBill::STATUS_ISSUED, StudentFeeBill::STATUS_PARTIALLY_PAID])
            ->whereDate('due_date', '>=', $today->copy()->subWeeks(5))
            ->get();

        $count = 0;

        foreach ($openBills as $bill) {
            $due = Carbon::parse($bill->due_date);
            $daysUntil = $today->diffInDays($due, false);

            $type = null;

            if ($daysUntil === 7) {
                $type = FeeNotification::TYPE_REMINDER_7D; // প্রথম Reminder
            } elseif ($daysUntil === 3) {
                $type = FeeNotification::TYPE_REMINDER_3D; // দ্বিতীয় Reminder
            } elseif ($daysUntil === 0) {
                $type = FeeNotification::TYPE_REMINDER_DUE_DATE; // তৃতীয় Reminder
            } elseif ($daysUntil < 0 && abs($daysUntil) % 7 === 0 && abs($daysUntil) <= 28) {
                $type = FeeNotification::TYPE_REMINDER_OVERDUE_WEEKLY; // সাপ্তাহিক (সর্বোচ্চ ৪ বার)
            }

            if (! $type) {
                continue;
            }

            // Avoid duplicate reminders of the same type for the same bill
            $exists = FeeNotification::where('bill_id', $bill->id)
                ->where('notification_type', $type)
                ->exists();

            if ($exists) {
                continue;
            }

            $studentName = $bill->student?->name_bn ?? $bill->student?->name_en ?? '';
            $content = "Reminder: আপনার সন্তান {$studentName} এর ফি বিল ({$bill->bill_number}) ৳".number_format((float) $bill->due_amount, 2).'. Due Date: '.$due->format('d-m-Y').'. Payment করুন.';

            FeeNotification::create([
                'tenant_id' => $tenantId,
                'student_id' => $bill->student_id,
                'bill_id' => $bill->id,
                'notification_type' => $type,
                'channel' => FeeNotification::CHANNEL_SMS,
                'content' => $content,
                'status' => FeeNotification::STATUS_QUEUED,
            ]);

            $count++;
        }

        return $count;
    }
}
