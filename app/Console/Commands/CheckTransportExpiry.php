<?php

namespace App\Console\Commands;

use App\Models\DriverLicense;
use App\Models\DriverMedicalCertificate;
use App\Models\Tenant;
use App\Models\TransportExpiryAlert;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleDocument;
use App\Services\Notifications\NotificationEngine;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * Module 8 (Transport) — Document/License/Medical expiry alert sweep।
 *
 * Vehicle documents: ৬০ দিন (Admin), ৩০ দিন (Admin + Transport Manager),
 * ৭ দিন (সবাই) + expired হলে vehicle auto-flagged।
 * Driver license: ৬০/৩০/৭ ধাপে alert।
 * Driver medical fitness: expiry alert।
 */
class CheckTransportExpiry extends Command
{
    protected $signature = 'transport:check-expiry';

    protected $description = 'Transport document/license/medical expiry alerts (60/30/7 days) + expired vehicle flagging';

    public function handle(NotificationEngine $notifications): int
    {
        $today = Carbon::today();
        $summary = ['documents' => 0, 'licenses' => 0, 'medical' => 0, 'flagged' => 0];

        foreach (Tenant::all() as $tenant) {
            // ── ১) Vehicle documents (RC, Fitness, Permit, Insurance, Tax, Emission) ──
            $documents = VehicleDocument::where('tenant_id', $tenant->id)
                ->whereNotNull('expiry_date')
                ->whereDate('expiry_date', '<=', $today->copy()->addDays(60))
                ->with('vehicle:id,vehicle_name,registration_number')
                ->get();

            foreach ($documents as $document) {
                $daysLeft = (int) ceil($today->diffInDays($document->expiry_date, false));
                $threshold = $this->thresholdFor($daysLeft);

                if ($threshold === null) {
                    continue;
                }

                $already = TransportExpiryAlert::where('reference_id', $document->id)
                    ->where('threshold', $threshold)
                    ->exists();

                if ($already) {
                    continue;
                }

                $notifications->trigger($tenant->id, 'transport.document.expiring', [
                    'vehicle_name' => $document->vehicle?->vehicle_name,
                    'registration_number' => $document->vehicle?->registration_number,
                    'document_type' => $document->doc_type === 'custom' ? ($document->custom_title ?? 'Custom Document') : $this->docTypeLabel($document->doc_type),
                    'expiry_date' => $document->expiry_date->format('Y-m-d'),
                    'days_left' => (string) max($daysLeft, 0),
                ], ['user_ids' => $this->recipientsFor($tenant->id, $threshold)]);

                TransportExpiryAlert::create([
                    'tenant_id' => $tenant->id,
                    'alert_type' => TransportExpiryAlert::TYPE_VEHICLE_DOCUMENT,
                    'vehicle_id' => $document->vehicle_id,
                    'reference_id' => $document->id,
                    'threshold' => $threshold,
                    'alerted_at' => now(),
                ]);

                $summary['documents']++;

                if ($threshold === TransportExpiryAlert::THRESHOLD_EXPIRED) {
                    $this->info("[{$tenant->name_en}] EXPIRED document: {$document->doc_type} on {$document->vehicle?->registration_number}");
                }
            }

            // ── ২) Vehicle auto-flag (expired doc থাকলে flagged, না থাকলে un-flag) ──
            $vehiclesWithExpiredDocs = VehicleDocument::where('tenant_id', $tenant->id)
                ->whereNotNull('expiry_date')
                ->whereDate('expiry_date', '<', $today)
                ->pluck('vehicle_id')
                ->unique();

            $flagged = Vehicle::where('tenant_id', $tenant->id)
                ->where('has_expired_documents', false)
                ->whereIn('id', $vehiclesWithExpiredDocs)
                ->update(['has_expired_documents' => true]);

            $unflagged = Vehicle::where('tenant_id', $tenant->id)
                ->where('has_expired_documents', true)
                ->whereNotIn('id', $vehiclesWithExpiredDocs)
                ->update(['has_expired_documents' => false]);

            $summary['flagged'] += $flagged + $unflagged;

            // ── ৩) Driver licenses (current license) ──
            $licenses = DriverLicense::where('tenant_id', $tenant->id)
                ->where('is_current', true)
                ->whereDate('expiry_date', '<=', $today->copy()->addDays(60))
                ->with('driver:id,name_en,name_bn,phone_primary')
                ->get();

            foreach ($licenses as $license) {
                $daysLeft = (int) ceil($today->diffInDays($license->expiry_date, false));
                $threshold = $this->thresholdFor($daysLeft);

                if ($threshold === null) {
                    continue;
                }

                $already = TransportExpiryAlert::where('reference_id', $license->id)
                    ->where('threshold', $threshold)
                    ->exists();

                if ($already) {
                    continue;
                }

                $notifications->trigger($tenant->id, 'transport.license.expiring', [
                    'driver_name' => $license->driver?->name_bn ?? $license->driver?->name_en,
                    'license_number' => $license->license_number,
                    'license_type' => $license->license_type,
                    'expiry_date' => $license->expiry_date->format('Y-m-d'),
                    'days_left' => (string) max($daysLeft, 0),
                ], ['user_ids' => $this->recipientsFor($tenant->id, $threshold)]);

                TransportExpiryAlert::create([
                    'tenant_id' => $tenant->id,
                    'alert_type' => TransportExpiryAlert::TYPE_DRIVER_LICENSE,
                    'driver_id' => $license->driver_id,
                    'reference_id' => $license->id,
                    'threshold' => $threshold,
                    'alerted_at' => now(),
                ]);

                $summary['licenses']++;
            }

            // ── ৪) Driver medical fitness expiry ──
            $medical = DriverMedicalCertificate::where('tenant_id', $tenant->id)
                ->whereNotNull('expiry_date')
                ->whereDate('expiry_date', '<=', $today->copy()->addDays(60))
                ->with('driver:id,name_en,name_bn,phone_primary')
                ->get();

            foreach ($medical as $certificate) {
                $daysLeft = (int) ceil($today->diffInDays($certificate->expiry_date, false));
                $threshold = $this->thresholdFor($daysLeft);

                if ($threshold === null) {
                    continue;
                }

                $already = TransportExpiryAlert::where('reference_id', $certificate->id)
                    ->where('threshold', $threshold)
                    ->exists();

                if ($already) {
                    continue;
                }

                $notifications->trigger($tenant->id, 'transport.medical.expiring', [
                    'driver_name' => $certificate->driver?->name_bn ?? $certificate->driver?->name_en,
                    'expiry_date' => $certificate->expiry_date->format('Y-m-d'),
                    'days_left' => (string) max($daysLeft, 0),
                ], ['user_ids' => $this->recipientsFor($tenant->id, $threshold)]);

                TransportExpiryAlert::create([
                    'tenant_id' => $tenant->id,
                    'alert_type' => TransportExpiryAlert::TYPE_DRIVER_MEDICAL,
                    'driver_id' => $certificate->driver_id,
                    'reference_id' => $certificate->id,
                    'threshold' => $threshold,
                    'alerted_at' => now(),
                ]);

                $summary['medical']++;
            }
        }

        $this->info("Transport expiry sweep done: {$summary['documents']} document alerts, {$summary['licenses']} license alerts, {$summary['medical']} medical alerts, {$summary['flagged']} vehicle flags updated.");

        return self::SUCCESS;
    }

    /** daysLeft অনুযায়ী threshold (৭০ দিন বাকি → null, ৬০ দিন → '60', expired → 'expired')। */
    private function thresholdFor(int $daysLeft): ?string
    {
        if ($daysLeft < 0) {
            return TransportExpiryAlert::THRESHOLD_EXPIRED;
        }

        if ($daysLeft <= 7) {
            return TransportExpiryAlert::THRESHOLD_7;
        }

        if ($daysLeft <= 30) {
            return TransportExpiryAlert::THRESHOLD_30;
        }

        if ($daysLeft <= 60) {
            return TransportExpiryAlert::THRESHOLD_60;
        }

        return null;
    }

    /**
     * Alert escalation:
     * ৬০ দিন → Admin; ৩০ দিন → Admin + Transport Manager; ৭ দিন/expired → সবাই।
     */
    private function recipientsFor(string $tenantId, string $threshold): array
    {
        $admins = User::where('tenant_id', $tenantId)
            ->where('user_status', 'active')
            ->where('user_type', 'tenant_admin')
            ->pluck('id')
            ->all();

        if ($threshold === TransportExpiryAlert::THRESHOLD_30) {
            $managers = User::where('tenant_id', $tenantId)
                ->where('user_status', 'active')
                ->whereHas('roles', fn ($q) => $q->where('slug', 'transport_manager'))
                ->pluck('id')
                ->all();

            return array_values(array_unique(array_merge($admins, $managers)));
        }

        if (in_array($threshold, [TransportExpiryAlert::THRESHOLD_7, TransportExpiryAlert::THRESHOLD_EXPIRED], true)) {
            return User::where('tenant_id', $tenantId)
                ->where('user_status', 'active')
                ->pluck('id')
                ->all();
        }

        return $admins;
    }

    private function docTypeLabel(string $docType): string
    {
        return match ($docType) {
            'registration_certificate' => 'Registration Certificate (RC)',
            'fitness_certificate' => 'Fitness Certificate',
            'route_permit' => 'Route Permit',
            'insurance' => 'Insurance',
            'tax_token' => 'Tax Token',
            'emission_certificate' => 'Emission Certificate',
            default => 'Document',
        };
    }
}
