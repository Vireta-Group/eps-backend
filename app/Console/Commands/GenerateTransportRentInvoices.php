<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Models\TransportRentInvoice;
use App\Models\User;
use App\Models\VehicleRentContract;
use App\Services\Notifications\NotificationEngine;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * Module 8 (Transport) — monthly rent invoice auto-generate + overdue alert + contract expiry।
 * "Monthly Rent Auto Invoice Generate হবে — Payment Track — Overdue Rent Alert — Contract Expiry Alert"
 */
class GenerateTransportRentInvoices extends Command
{
    protected $signature = 'transport:generate-rent-invoices';

    protected $description = 'Auto-generate monthly vehicle rent invoices, mark overdue with alerts, and flag contract expiry';

    public function handle(NotificationEngine $notifications): int
    {
        $today = Carbon::today();
        $summary = ['invoices' => 0, 'overdue' => 0, 'expired_contracts' => 0];

        foreach (Tenant::all() as $tenant) {
            $adminIds = User::where('tenant_id', $tenant->id)
                ->where('user_status', 'active')
                ->where('user_type', 'tenant_admin')
                ->pluck('id')
                ->all();

            // ── ১) Monthly rent invoice generate (payment_day এ) ──
            $contracts = VehicleRentContract::where('tenant_id', $tenant->id)
                ->where('status', VehicleRentContract::STATUS_ACTIVE)
                ->whereDate('rent_start_date', '<=', $today)
                ->whereDate('rent_end_date', '>=', $today->startOfMonth())
                ->get();

            foreach ($contracts as $contract) {
                $invoiceMonth = $today->copy()->startOfMonth();

                // এই মাসের invoice payment_day এসেছে কিনা + আগে বানানো হয়নি
                $already = TransportRentInvoice::where('contract_id', $contract->id)
                    ->where('period_year', $invoiceMonth->year)
                    ->where('period_month', $invoiceMonth->month)
                    ->exists();

                if ($already || (int) $today->format('d') < (int) $contract->payment_day) {
                    continue;
                }

                $invoice = TransportRentInvoice::create([
                    'tenant_id' => $tenant->id,
                    'contract_id' => $contract->id,
                    'invoice_number' => 'RTI-' . $invoiceMonth->format('ym') . '-' . strtoupper(substr($contract->contract_number, -3)),
                    'invoice_date' => $today->toDateString(),
                    'period_year' => $invoiceMonth->year,
                    'period_month' => $invoiceMonth->month,
                    'amount' => $contract->monthly_rent_amount,
                    'due_date' => $invoiceMonth->copy()->setDay(min((int) $contract->payment_day + 7, $invoiceMonth->daysInMonth))->toDateString(),
                    'status' => TransportRentInvoice::STATUS_PENDING,
                ]);

                $summary['invoices']++;
                $this->info("[{$tenant->name_en}] Rent invoice {$invoice->invoice_number} for {$contract->renter_name}: ৳{$contract->monthly_rent_amount}");
            }

            // ── ২) Overdue marking + alert ──
            $overdue = TransportRentInvoice::where('tenant_id', $tenant->id)
                ->where('status', TransportRentInvoice::STATUS_PENDING)
                ->whereDate('due_date', '<', $today)
                ->with('contract:id,renter_name,renter_phone')
                ->get();

            foreach ($overdue as $invoice) {
                $invoice->update(['status' => TransportRentInvoice::STATUS_OVERDUE]);
                $summary['overdue']++;

                if ($adminIds !== []) {
                    $notifications->trigger($tenant->id, 'transport.rent.overdue', [
                        'renter_name' => $invoice->contract?->renter_name,
                        'invoice_number' => $invoice->invoice_number,
                        'amount' => number_format((float) $invoice->amount, 2),
                        'due_date' => $invoice->due_date->format('Y-m-d'),
                    ], ['user_ids' => $adminIds]);
                }
            }

            // ── ৩) Contract expiry alert (৩০ দিন) + expired status ──
            $expiring = VehicleRentContract::where('tenant_id', $tenant->id)
                ->where('status', VehicleRentContract::STATUS_ACTIVE)
                ->whereDate('rent_end_date', '<=', $today->copy()->addDays(30))
                ->get();

            foreach ($expiring as $contract) {
                if ($contract->rent_end_date->isPast()) {
                    $contract->update(['status' => VehicleRentContract::STATUS_EXPIRED]);
                    $summary['expired_contracts']++;
                }
            }
        }

        $this->info("Transport rent sweep done: {$summary['invoices']} invoices, {$summary['overdue']} overdue alerts, {$summary['expired_contracts']} contracts expired.");

        return self::SUCCESS;
    }
}
