<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WidgetSetting extends Model
{
    use HasFactory;

    protected $fillable = [
        'salon_id',
        'api_key',
        'is_active',
        'allowed_domains',
        'theme',
        'settings',
        'last_used_at',
        'total_bookings',
    ];

    protected $casts = [
        'is_active' => 'boolean', // Laravel auto-converts SMALLINT 0/1 to boolean
        'allowed_domains' => 'array',
        'theme' => 'array',
        'settings' => 'array',
        'last_used_at' => 'datetime',
        'total_bookings' => 'integer',
    ];

    protected $hidden = [
        'api_key', // Hide API key from general queries
    ];

    /**
     * Get the salon that owns the widget
     */
    public function salon(): BelongsTo
    {
        return $this->belongsTo(Salon::class);
    }

    /**
     * Check if domain is allowed.
     *
     * When no whitelist is configured, all domains are allowed. The salon
     * admin screen says an empty list means the widget works everywhere, and
     * existing widgets are stored with an empty list. When a whitelist is
     * configured, a missing/empty origin is denied so it cannot be bypassed
     * by omitting the Referer header.
     */
    public function isDomainAllowed(?string $domain): bool
    {
        if (empty($this->allowed_domains)) {
            return true;
        }

        // A whitelist exists: an unknown/missing origin must not bypass it.
        if (empty($domain)) {
            return false;
        }

        return in_array($domain, $this->allowed_domains, true);
    }

    /**
     * Get default theme
     */
    public function getDefaultTheme(): array
    {
        return [
            'primaryColor' => '#FF6B35',
            'secondaryColor' => '#F7931E',
            'fontFamily' => 'Inter, sans-serif',
            'borderRadius' => '12px',
        ];
    }

    /**
     * Get merged theme (default + custom)
     */
    public function getMergedTheme(): array
    {
        return array_merge($this->getDefaultTheme(), $this->theme ?? []);
    }
}
