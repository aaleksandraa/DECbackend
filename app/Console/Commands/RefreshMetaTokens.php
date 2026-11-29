<?php

namespace App\Console\Commands;

use App\Models\SocialIntegration;
use App\Services\Chatbot\MetaService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

class RefreshMetaTokens extends Command
{
    protected $signature = 'chatbot:refresh-tokens {--days=14 : Refresh tokens expiring within this many days}';

    protected $description = 'Refresh expiring Meta access tokens where supported';

    public function handle(MetaService $metaService): int
    {
        $daysThreshold = max(1, (int) $this->option('days'));

        $integrations = SocialIntegration::query()
            ->where('provider', 'meta')
            ->where('status', 'active')
            ->whereNotNull('token_expires_at')
            ->where('token_expires_at', '<=', now()->addDays($daysThreshold))
            ->get();

        if ($integrations->isEmpty()) {
            $this->info('No tokens require refresh');

            return Command::SUCCESS;
        }

        $refreshed = 0;
        $failed = 0;

        foreach ($integrations as $integration) {
            if (!$integration->access_token) {
                continue;
            }

            if (($integration->connection_mode ?? SocialIntegration::CONNECTION_MODE_FACEBOOK_PAGE) === SocialIntegration::CONNECTION_MODE_FACEBOOK_PAGE) {
                $this->line("Skipping page token for salon {$integration->salon_id} (page tokens are typically non-expiring)");
                continue;
            }

            try {
                $tokenData = $metaService->refreshLongLivedToken((string) $integration->access_token);
                $expiresAt = null;

                if (!empty($tokenData['expires_in'])) {
                    $expiresAt = now()->addSeconds((int) $tokenData['expires_in']);
                } else {
                    $debugResult = $metaService->debugToken((string) $tokenData['access_token']);
                    $expiresAtRaw = data_get($debugResult, 'data.expires_at');
                    if (is_numeric($expiresAtRaw) && (int) $expiresAtRaw > 0) {
                        $expiresAt = Carbon::createFromTimestamp((int) $expiresAtRaw);
                    }
                }

                $integration->update([
                    'access_token' => $tokenData['access_token'],
                    'token_expires_at' => $expiresAt,
                    'status' => 'active',
                ]);

                $refreshed++;
                $this->info("Refreshed token for salon {$integration->salon_id}");
            } catch (\Throwable $e) {
                $failed++;
                $integration->update(['status' => 'expired']);

                Log::error('Meta token refresh failed', [
                    'integration_id' => $integration->id,
                    'salon_id' => $integration->salon_id,
                    'error' => $e->getMessage(),
                ]);

                $this->warn("Failed to refresh token for salon {$integration->salon_id}: {$e->getMessage()}");
            }
        }

        $this->info("Refresh complete. Refreshed: {$refreshed}, Failed: {$failed}");

        return $failed > 0 ? Command::FAILURE : Command::SUCCESS;
    }
}
