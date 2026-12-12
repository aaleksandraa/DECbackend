<?php

namespace App\Jobs;

use App\Models\Staff;
use App\Services\GoogleCalendarSyncService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class BackfillStaffGoogleCalendar implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public function __construct(
        public int $staffId,
    ) {}

    public function handle(GoogleCalendarSyncService $googleCalendarSyncService): void
    {
        $staff = Staff::find($this->staffId);
        if (!$staff) {
            return;
        }

        try {
            $count = $googleCalendarSyncService->backfillStaff($staff);
            Log::info('Google Calendar backfill completed', [
                'staff_id' => $this->staffId,
                'synced' => $count,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Google Calendar backfill failed', [
                'staff_id' => $this->staffId,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }
}
