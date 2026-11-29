<?php

namespace App\Console\Commands;

use App\Mail\TokenExpiringMail;
use App\Models\SocialIntegration;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class MonitorMetaTokens extends Command
{
    protected $signature = 'chatbot:monitor-tokens {--days=5 : Days threshold for expiry warning}';

    protected $description = 'Monitor Meta access tokens for expiry and notify salon owners';

    public function handle(): int
    {
        $daysThreshold = (int) $this->option('days');

        $this->info("Checking for tokens expiring in {$daysThreshold} days...");

        $expiring = SocialIntegration::expiringTokens($daysThreshold)
            ->with(['salon.owner'])
            ->get();

        if ($expiring->isEmpty()) {
            $this->info('No tokens expiring soon');
            return Command::SUCCESS;
        }

        $this->warn("Found {$expiring->count()} token(s) expiring soon:");

        foreach ($expiring as $integration) {
            $daysRemaining = $integration->token_expires_at
                ? (int) now()->diffInDays($integration->token_expires_at, false)
                : null;
            if ($daysRemaining !== null && $daysRemaining < 0) {
                $daysRemaining = 0;
            }

            $salonName = $integration->salon?->name ?? 'Unknown salon';
            $this->line("  - Salon: {$salonName} (ID: {$integration->salon_id})");
            $this->line("    Platform: {$integration->platform}");
            $this->line("    Expires: {$integration->token_expires_at->format('Y-m-d H:i')}");
            $this->line("    Days remaining: {$daysRemaining}");
            $this->line('');

            Log::warning('Meta token expiring soon', [
                'salon_id' => $integration->salon_id,
                'salon_name' => $salonName,
                'platform' => $integration->platform,
                'expires_at' => $integration->token_expires_at,
                'days_remaining' => $daysRemaining,
            ]);

            $recipient = $integration->salon?->owner?->email ?: $integration->salon?->email;
            if ($recipient) {
                Mail::to($recipient)->queue(new TokenExpiringMail($integration, $daysRemaining));
            }
        }

        return Command::SUCCESS;
    }
}
