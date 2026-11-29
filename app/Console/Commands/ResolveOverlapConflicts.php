<?php

namespace App\Console\Commands;

use App\Services\BookingSafetyService;
use Illuminate\Console\Command;

class ResolveOverlapConflicts extends Command
{
    protected $signature = 'appointments:resolve-overlap-conflicts
        {--apply : Cancel newer overlapping appointments (default is dry-run)}';

    protected $description = 'Resolve legacy appointment overlap conflicts by cancelling the newer appointment in each pair.';

    public function handle(BookingSafetyService $bookingSafetyService): int
    {
        $dryRun = !$this->option('apply');
        $result = $bookingSafetyService->resolveOverlapConflicts($dryRun);

        if ($result['resolved'] === 0) {
            $this->info('No overlap conflicts to resolve.');
            return self::SUCCESS;
        }

        $mode = $dryRun ? 'Would cancel' : 'Cancelled';
        $this->info("{$mode} {$result['resolved']} appointment(s): ".implode(', ', $result['cancelled_ids']));

        if ($dryRun) {
            $this->warn('Dry run only. Re-run with --apply to persist changes.');
        }

        $remaining = count($bookingSafetyService->findOverlapConflicts());
        $this->line("Remaining overlap conflicts: {$remaining}");

        return self::SUCCESS;
    }
}
