<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeviceToken extends Model
{
    protected $fillable = [
        'user_id',
        'platform',
        'token',
        'device_id',
        'app_version',
        'last_used_at',
        'is_active',
    ];

    protected $casts = [
        'last_used_at' => 'datetime',
        'is_active' => 'boolean',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function markInactive(): void
    {
        $this->forceFill(['is_active' => false])->saveQuietly();
    }

    public function touchLastUsed(): void
    {
        $this->forceFill([
            'last_used_at' => now(),
            'is_active' => true,
        ])->saveQuietly();
    }
}
