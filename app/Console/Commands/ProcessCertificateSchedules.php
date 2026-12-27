<?php

namespace App\Console\Commands;

use App\Services\Certificate\CertificateBulkService;
use App\Services\Certificate\CertificateIssueService;
use Illuminate\Console\Command;

class ProcessCertificateSchedules extends Command
{
    protected $signature = 'certificate:process-scheduled {--tenant= : Process a single tenant by ID}';

    protected $description = 'Issue scheduled (future-dated) certificates whose issue date is due and process pending bulk certificate batches asynchronously';

    public function handle(CertificateIssueService $issues, CertificateBulkService $bulk): int
    {
        $tenantId = $this->option('tenant') ?: null;

        $scheduled = $issues->processScheduled($tenantId);
        $batches = $bulk->processPendingBatches($tenantId);

        $this->info('Certificate schedules processed: '.json_encode([
            'scheduled' => $scheduled,
            'batches' => $batches,
        ]));

        return self::SUCCESS;
    }
}
