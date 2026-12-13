<?php

namespace App\Console\Commands;

use App\Mail\DailyReportMail;
use App\Models\Salon;
use App\Services\DailyReportService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

class SendDailyReportsCommand extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected $signature = 'reports:send-daily
                            {--date= : Date to generate report for (Y-m-d format, defaults to today)}
                            {--salon= : Specific salon ID to send report for (optional)}
                            {--force : Force send even if already sent for same salon/date}
                            {--dry-run : Preview eligible salons without sending emails}';

    /**
     * The console command description.
     */
    protected $description = 'Send daily reports to salon owners';

    protected DailyReportService $reportService;

    public function __construct(DailyReportService $reportService)
    {
        parent::__construct();
        $this->reportService = $reportService;
    }

    public function handle(): int
    {
        $this->info('Starting daily report generation...');

        $timezone = 'Europe/Sarajevo';
        $now = Carbon::now($timezone);
        $force = (bool) $this->option('force');
        $dryRun = (bool) $this->option('dry-run');
        $salonId = $this->option('salon');

        // Use TODAY for automatic sending.
        $dateInput = $this->option('date');
        $date = $dateInput ? Carbon::parse($dateInput, $timezone)->startOfDay() : Carbon::today($timezone);

        $this->info("Generating reports for: {$date->format('d.m.Y')}");
        $this->info("Current scheduler time: {$now->format('H:i')} ({$timezone})");

        $query = Salon::whereHas('settings', function ($q) {
            $q->whereRaw('daily_report_enabled = true');
        })->with(['settings', 'owner']);

        if ($salonId) {
            $query->where('id', $salonId);
        }

        $salons = $query->get();

        if ($salons->isEmpty()) {
            $this->warn('No salons found with daily reports enabled.');
            Log::info('Daily reports: no salons enabled', [
                'now' => $now->toDateTimeString(),
                'date' => $date->format('Y-m-d'),
            ]);

            return Command::SUCCESS;
        }

        $isTargetedRun = !empty($salonId);
        $isScheduledMode = !$isTargetedRun && empty($dateInput);
        if ($isScheduledMode && !$force) {
            $currentMinute = $now->format('H:i');
            $salons = $salons
                ->filter(fn (Salon $salon) => $this->isDueForCurrentMinute($salon, $currentMinute))
                ->values();
        }

        if ($salons->isEmpty()) {
            $this->info('No salons are due for daily report at this minute.');

            return Command::SUCCESS;
        }

        $this->info("Found {$salons->count()} eligible salon(s).");
        Log::info('Daily reports: eligible salons', [
            'count' => $salons->count(),
            'salon_ids' => $salons->pluck('id')->all(),
            'now' => $now->toDateTimeString(),
            'date' => $date->format('Y-m-d'),
            'scheduled_mode' => $isScheduledMode,
        ]);

        $successCount = 0;
        $failureCount = 0;
        $skippedNoEmail = 0;
        $skippedDuplicate = 0;
        $previewCount = 0;

        foreach ($salons as $salon) {
            $lockKey = null;

            try {
                $recipientEmail = $salon->settings->daily_report_email ?: $salon->owner?->email;

                if (!$recipientEmail) {
                    $this->warn("Skipping {$salon->name}: No email address found");
                    $skippedNoEmail++;
                    Log::warning('Daily report skipped: no email', [
                        'salon_id' => $salon->id,
                        'salon_name' => $salon->name,
                    ]);
                    continue;
                }

                if ($dryRun) {
                    $this->line("DRY-RUN {$salon->name} -> {$recipientEmail}");
                    $previewCount++;
                    continue;
                }

                if (!$force) {
                    $lockKey = $this->buildSendLockKey((int) $salon->id, $date);
                    if (!Cache::add($lockKey, $now->timestamp, $this->sendLockTtlSeconds($now))) {
                        $skippedDuplicate++;
                        Log::info('Daily report skipped: already sent', [
                            'salon_id' => $salon->id,
                            'date' => $date->format('Y-m-d'),
                        ]);
                        continue;
                    }
                }

                $reportData = $this->reportService->generateReport($salon, $date);

                // Send synchronously so daily reports do not depend on the queue worker.
                Mail::to($recipientEmail)->send(new DailyReportMail($salon, $reportData, $date));

                $successCount++;

                Log::info('Daily report sent', [
                    'salon_id' => $salon->id,
                    'salon_name' => $salon->name,
                    'recipient' => $recipientEmail,
                    'date' => $date->format('Y-m-d'),
                ]);
                $this->info("Sent {$salon->name} -> {$recipientEmail}");
            } catch (Throwable $e) {
                if ($lockKey) {
                    Cache::forget($lockKey);
                }

                $failureCount++;

                $this->error("Failed to send report for {$salon->name}: {$e->getMessage()}");

                Log::error('Daily report failed', [
                    'salon_id' => $salon->id,
                    'salon_name' => $salon->name,
                    'error' => $e->getMessage(),
                    'trace' => $e->getTraceAsString(),
                ]);
            }
        }

        $this->info('Daily report generation completed!');
        $this->table(
            ['Status', 'Count'],
            [
                ['Preview (dry-run)', $previewCount],
                ['Success', $successCount],
                ['Failed', $failureCount],
                ['Skipped (no email)', $skippedNoEmail],
                ['Skipped (already sent)', $skippedDuplicate],
                ['Total', $salons->count()],
            ]
        );

        return $failureCount > 0 ? Command::FAILURE : Command::SUCCESS;
    }

    /**
     * Salon is due from its configured HH:MM through end of day,
     * so a missed cron minute can still catch up the same evening.
     */
    private function isDueForCurrentMinute(Salon $salon, string $currentMinute): bool
    {
        $configuredTime = (string) ($salon->settings?->daily_report_time ?? '');
        if ($configuredTime === '') {
            return false;
        }

        // Normalize possible DB formats: "20:00:00", "20:00", "1970-01-01 20:00:00".
        if (preg_match('/(\d{2}:\d{2})/', $configuredTime, $matches) !== 1) {
            return false;
        }

        return $matches[1] <= $currentMinute;
    }

    private function buildSendLockKey(int $salonId, Carbon $date): string
    {
        return "daily_report:{$date->format('Y-m-d')}:{$salonId}";
    }

    private function sendLockTtlSeconds(Carbon $now): int
    {
        return max(3600, (int) $now->copy()->endOfDay()->addMinutes(5)->diffInSeconds($now, true));
    }
}
