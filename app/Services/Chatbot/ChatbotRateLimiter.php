<?php

namespace App\Services\Chatbot;

use Illuminate\Support\Facades\RateLimiter;

class ChatbotRateLimiter
{
    public function tooManyMessages(int $salonId): bool
    {
        $limit = (int) config('chatbot.rate_limits.messages_per_minute', 60);

        return RateLimiter::tooManyAttempts($this->messageKey($salonId), $limit);
    }

    public function hitMessage(int $salonId): void
    {
        RateLimiter::hit($this->messageKey($salonId), 60);
    }

    public function tooManyAiCalls(int $salonId): bool
    {
        $limit = (int) config('chatbot.rate_limits.ai_calls_per_minute', 30);

        return RateLimiter::tooManyAttempts($this->aiKey($salonId), $limit);
    }

    public function hitAiCall(int $salonId): void
    {
        RateLimiter::hit($this->aiKey($salonId), 60);
    }

    public function messageRetryAfter(int $salonId): int
    {
        return RateLimiter::availableIn($this->messageKey($salonId));
    }

    private function messageKey(int $salonId): string
    {
        return 'chatbot:messages:salon:' . $salonId;
    }

    private function aiKey(int $salonId): string
    {
        return 'chatbot:ai:salon:' . $salonId;
    }
}
