<?php

namespace App\Console\Commands;

use App\Services\BookingSafetyService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;

class EnableOverlapConstraint extends Command
{
    protected $signature = 'appointments:enable-overlap-constraint
        {--force : Run even if overlap conflicts remain (not recommended)}';

    protected $description = 'Verify no overlap conflicts and apply the PostgreSQL EXCLUDE constraint migration.';

    public function handle(BookingSafetyService $bookingSafetyService): int
    {
        if ($bookingSafetyService->overlapConstraintActive()) {
            $this->info('Overlap constraint appointments_no_overlap is already active.');
            return self::SUCCESS;
        }

        $conflicts = $bookingSafetyService->findOverlapConflicts();
        if (!empty($conflicts) && !$this->option('force')) {
            $this->error('Cannot enable constraint: '.count($conflicts).' overlap conflict(s) remain.');
            $this->line('Run: php artisan appointments:resolve-overlap-conflicts --apply');
            $this->line('Then: php artisan appointments:audit-booking-safety --json');
            return self::FAILURE;
        }

        config(['booking.enable_overlap_exclusion_constraint' => true]);
        putenv('BOOKING_ENABLE_OVERLAP_EXCLUSION_CONSTRAINT=true');
        $_ENV['BOOKING_ENABLE_OVERLAP_EXCLUSION_CONSTRAINT'] = 'true';
        $_SERVER['BOOKING_ENABLE_OVERLAP_EXCLUSION_CONSTRAINT'] = 'true';

        $exitCode = Artisan::call('migrate', [
            '--path' => 'database/manual_migrations',
            '--force' => true,
        ]);

        $this->output->write(Artisan::output());

        if ($exitCode !== 0) {
            $this->error('Migration failed.');
            return self::FAILURE;
        }

        if ($bookingSafetyService->overlapConstraintActive()) {
            $this->info('Overlap constraint appointments_no_overlap is now active.');
            return self::SUCCESS;
        }

        $this->warn('Migration completed but constraint was not detected. Check env flag and PostgreSQL driver.');
        return self::FAILURE;
    }
}
