<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Log;

class StaffCalendarConnection extends Model
{
    public const PROVIDER_GOOGLE = 'google';

    public const STATUS_ACTIVE = 'active';
    public const STATUS_REVOKED = 'revoked';
    public const STATUS_ERROR = 'error';

    protected $fillable = [
        'staff_id',
        'provider',
        'google_account_email',
        'access_token',
        'refresh_token',
        'token_expires_at',
        'scopes',
        'status',
        'calendar_id',
        'connected_at',
        'last_synced_at',
        'last_error',
    ];

    protected $casts = [
        'scopes' => 'array',
        'token_expires_at' => 'datetime',
        'connected_at' => 'datetime',
        'last_synced_at' => 'datetime',
    ];

    protected $hidden = [
        'access_token',
        'refresh_token',
    ];

    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }

    public function calendarEvents(): HasMany
    {
        return $this->hasMany(AppointmentCalendarEvent::class, 'staff_id', 'staff_id');
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public function setAccessTokenAttribute($value): void
    {
        if ($value) {
            $this->attributes['access_token'] = encrypt($value);
        } else {
            $this->attributes['access_token'] = null;
        }
    }

    public function getAccessTokenAttribute($value): ?string
    {
        if (!$value) {
            return null;
        }

        try {
            return decrypt($value);
        } catch (\Throwable $e) {
            Log::error('Failed to decrypt calendar access token', [
                'connection_id' => $this->id,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    public function setRefreshTokenAttribute($value): void
    {
        if ($value) {
            $this->attributes['refresh_token'] = encrypt($value);
        } else {
            $this->attributes['refresh_token'] = null;
        }
    }

    public function getRefreshTokenAttribute($value): ?string
    {
        if (!$value) {
            return null;
        }

        try {
            return decrypt($value);
        } catch (\Throwable $e) {
            Log::error('Failed to decrypt calendar refresh token', [
                'connection_id' => $this->id,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }
}
