<?php

namespace App\Console\Commands;

use App\Services\Security\CctvCameraService;
use App\Services\Security\CctvRecordingService;
use Illuminate\Console\Command;

class ProcessCctvAlerts extends Command
{
    protected $signature = 'security:process-cctv-alerts {--tenant= : Process a single tenant by ID}';

    protected $description = 'Process CCTV alerts: camera heartbeat offline alerts, recording retention purge, storage usage sync, auto-delete oldest when storage full and low/full storage alerts';

    public function handle(CctvCameraService $cameras, CctvRecordingService $recordings): int
    {
        $tenantId = $this->option('tenant') ?: null;
        $offline = $cameras->processOfflineAlerts($tenantId);
        $storage = $recordings->processAlerts($tenantId);
        $result = [
            'offline' => $offline,
            'storage' => $storage,
        ];

        $this->info('CCTV alerts processed: '.json_encode($result));

        return self::SUCCESS;
    }
}
