<?php

namespace App\Console\Commands;

use App\Services\PayrollRatingSyncService;
use Illuminate\Console\Command;

class SyncPayrollRatingsCommand extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected $signature = 'hims:sync-payroll-ratings
                            {--all : Resend all final ratings from the target periods, including already sent}
                            {--all-periods : Include all rating periods instead of only the last two}
                            {--review= : Sync a single review ID to Payroll}
                            {--cancel : When used with --review, send a cancellation for that review}';

    /**
     * The console command description.
     */
    protected $description = 'Push final SPMS/IPCR performance ratings to the Payroll & Benefits API';

    /**
     * Execute the console command.
     */
    public function handle(PayrollRatingSyncService $service): int
    {
        $reviewId = $this->option('review');

        if ($reviewId) {
            $result = $service->syncReview((string) $reviewId, (bool) $this->option('cancel'));
        } else {
            $forceResend = (bool) $this->option('all');
            $lastPeriods = $this->option('all-periods') ? null : 2;
            $result = $service->syncPendingBatch($forceResend, $lastPeriods);
        }

        if ($result['success']) {
            $this->info('✓ '.$result['message']);

            return self::SUCCESS;
        }

        $this->error('✗ '.$result['message']);

        return self::FAILURE;
    }
}
