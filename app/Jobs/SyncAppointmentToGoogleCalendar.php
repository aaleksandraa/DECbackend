<?php

namespace App\Jobs;

use App\Models\Appointment;
use App\Services\GoogleCalendarSyncService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class SyncAppointmentToGoogleCalendar implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public array $backoff = [30, 120, 300];

    public function __construct(
        public int $appointmentId,
        public string $action = 'upsert',
    ) {}

    public function handle(GoogleCalendarSyncService $googleCalendarSyncService): void
    {
        $appointment = Appointment::withTrashed()
            ->with(['salon', 'service', 'staff.salon'])
            ->find($this->appointmentId);

        if (!$appointment) {
            return;
        }

        try {
            $googleCalendarSyncService->syncAppointment($appointment, $this->action);
        } catch (\Throwable $e) {
            Log::warning('SyncAppointmentToGoogleCalendar job failed', [
                'appointment_id' => $this->appointmentId,
                'action' => $this->action,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    public function uniqueId(): string
    {
        return 'google-calendar-sync-' . $this->appointmentId . '-' . $this->action;
    }
}
