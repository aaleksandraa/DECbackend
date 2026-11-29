<?php

namespace App\Jobs;

use App\Services\Chatbot\MetaInboundEventProcessor;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ProcessMetaWebhookEvent implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public array $backoff = [10, 30, 60];

    /**
     * @param array<string, mixed> $event
     */
    public function __construct(
        public array $event,
        public bool $markWebhookVerified = true,
    ) {}

    public function handle(MetaInboundEventProcessor $processor): void
    {
        try {
            $processor->process($this->event, $this->markWebhookVerified, true);
        } catch (\Throwable $e) {
            Log::error('Async Meta webhook event processing failed', [
                'thread_id' => $this->event['thread_id'] ?? null,
                'sender_psid' => $this->event['sender_psid'] ?? null,
                'recipient_id' => $this->event['recipient_id'] ?? null,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }
}
