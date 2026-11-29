<?php

namespace App\Models;

use App\Support\SitemapCache;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;
use Carbon\Carbon;

class Salon extends Model
{
    use HasFactory, SoftDeletes;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'slug',
        'meta_title',
        'meta_description',
        'meta_keywords',
        'description',
        'address',
        'city',
        'city_slug',
        'postal_code',
        'country',
        'phone',
        'email',
        'website',
        'working_hours',
        'location',
        'latitude',
        'longitude',
        'google_maps_url',
        'target_audience',
        'amenities',
        'social_media',
        'rating',
        'review_count',
        'owner_id',
        'status',
        'is_hidden',
        'is_verified',
        'auto_confirm',
        'booking_slot_interval',
        'show_service_gallery',
        'category_order',
        'email_notifications_enabled',
        'chatbot_enabled',
        'social_integrations_enabled',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'working_hours' => 'json',
        'location' => 'json',
        'category_order' => 'json',
        'show_service_gallery' => 'boolean',
        'target_audience' => 'json',
        'amenities' => 'json',
        'social_media' => 'json',
        'meta_keywords' => 'json',
        'is_hidden' => 'boolean',
        'is_verified' => 'boolean',
        'auto_confirm' => 'boolean',
        'email_notifications_enabled' => 'boolean',
        'chatbot_enabled' => 'boolean',
        'social_integrations_enabled' => 'boolean',
        'rating' => 'float',
        'review_count' => 'integer',
        'latitude' => 'float',
        'longitude' => 'float',
        'booking_slot_interval' => 'integer',
    ];

    /**
     * Boot the model.
     */
    protected static function boot()
    {
        parent::boot();

        static::creating(function ($salon) {
            if (empty($salon->slug)) {
                $salon->slug = static::generateUniqueSlug($salon->name);
            }
            if (empty($salon->city_slug) && !empty($salon->city)) {
                $salon->city_slug = Str::slug($salon->city);
            }
        });

        static::updating(function ($salon) {
            // Regenerate slug if name changed
            if ($salon->isDirty('name') && !$salon->isDirty('slug')) {
                $salon->slug = static::generateUniqueSlug($salon->name, $salon->id);
            }
            // Regenerate city_slug if city changed
            if ($salon->isDirty('city')) {
                $salon->city_slug = Str::slug($salon->city);
            }
        });

        static::saved(function () {
            SitemapCache::clearAll();
        });

        static::deleted(function () {
            SitemapCache::clearAll();
        });

        static::restored(function () {
            SitemapCache::clearAll();
        });
    }

    /**
     * Generate a unique slug for the salon.
     */
    public static function generateUniqueSlug(string $name, ?int $excludeId = null): string
    {
        $baseSlug = Str::slug($name);
        $slug = $baseSlug;
        $counter = 1;

        $query = static::where('slug', $slug);
        if ($excludeId) {
            $query->where('id', '!=', $excludeId);
        }

        while ($query->exists()) {
            $slug = $baseSlug . '-' . $counter;
            $counter++;

            $query = static::where('slug', $slug);
            if ($excludeId) {
                $query->where('id', '!=', $excludeId);
            }
        }

        return $slug;
    }

    /**
     * Get the route key for the model.
     */
    public function getRouteKeyName(): string
    {
        return 'id'; // Keep ID for admin routes, use slug for public
    }

    /**
     * Resolve route binding by slug or ID.
     */
    public function resolveRouteBinding($value, $field = null)
    {
        // If numeric, find by ID; otherwise, find by slug
        if (is_numeric($value)) {
            return $this->where('id', $value)->first();
        }

        return $this->where('slug', $value)->first();
    }

    /**
     * Get the owner of the salon.
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /**
     * Get the staff members for the salon.
     */
    public function staff(): HasMany
    {
        return $this->hasMany(Staff::class);
    }

    /**
     * Get the settings for the salon.
     */
    public function settings(): HasOne
    {
        return $this->hasOne(SalonSettings::class);
    }

    /**
     * Get the services for the salon.
     */
    public function services(): HasMany
    {
        return $this->hasMany(Service::class);
    }

    /**
     * Get the appointments for the salon.
     */
    public function appointments(): HasMany
    {
        return $this->hasMany(Appointment::class);
    }

    /**
     * Get the reviews for the salon.
     */
    public function reviews(): HasMany
    {
        return $this->hasMany(Review::class);
    }

    /**
     * Get the salon breaks for the salon.
     */
    public function salonBreaks(): HasMany
    {
        return $this->hasMany(SalonBreak::class);
    }

    /**
     * Get the salon vacations for the salon.
     */
    public function salonVacations(): HasMany
    {
        return $this->hasMany(SalonVacation::class);
    }

    /**
     * Get the images for the salon.
     */
    public function images(): HasMany
    {
        return $this->hasMany(SalonImage::class);
    }

    /**
     * Get the users who favorited this salon.
     */
    public function favoritedBy(): HasMany
    {
        return $this->hasMany(Favorite::class);
    }

    /**
     * Get social integrations (Instagram/Facebook chatbot) for the salon.
     */
    public function socialIntegrations(): HasMany
    {
        return $this->hasMany(SocialIntegration::class);
    }

    /**
     * Check whether salon is currently within configured business hours.
     */
    public function isWithinBusinessHours(?Carbon $dateTime = null): bool
    {
        $dateTime = $dateTime ?? now(config('app.business_timezone', 'Europe/Sarajevo'));
        $dayOfWeek = strtolower($dateTime->format('l'));

        if (!is_array($this->working_hours)) {
            return false;
        }

        $dayHours = $this->working_hours[$dayOfWeek] ?? null;
        if (!is_array($dayHours)) {
            return false;
        }

        $isOpen = (bool) ($dayHours['is_open'] ?? $dayHours['is_working'] ?? false);
        if (!$isOpen) {
            return false;
        }

        $open = $dayHours['open'] ?? $dayHours['start'] ?? null;
        $close = $dayHours['close'] ?? $dayHours['end'] ?? null;
        if (!$open || !$close) {
            return false;
        }

        $openTime = substr((string) $open, 0, 5);
        $closeTime = substr((string) $close, 0, 5);
        $currentTime = $dateTime->format('H:i');

        return $currentTime >= $openTime && $currentTime <= $closeTime;
    }

    /**
     * Normalize salon working hours for a day into open/close/is_open keys.
     *
     * @return array{is_open: bool, open: string, close: string}|null
     */
    public function getNormalizedDayHours(string $dayOfWeek): ?array
    {
        if (!is_array($this->working_hours)) {
            return null;
        }

        $dayHours = $this->working_hours[$dayOfWeek] ?? null;
        if (!is_array($dayHours)) {
            return null;
        }

        $open = $dayHours['open'] ?? $dayHours['start'] ?? null;
        $close = $dayHours['close'] ?? $dayHours['end'] ?? null;
        $isOpen = (bool) ($dayHours['is_open'] ?? $dayHours['is_working'] ?? ($open && $close));

        if (!$isOpen || !$open || !$close) {
            return null;
        }

        return [
            'is_open' => true,
            'open' => substr((string) $open, 0, 5),
            'close' => substr((string) $close, 0, 5),
        ];
    }

    /**
     * Scope a query to only include approved salons.
     */
    public function scopeApproved($query)
    {
        return $query->where('status', 'approved');
    }

    /**
     * Approved salons that are shown on public search, maps, and profile pages.
     */
    public function scopePubliclyListed($query)
    {
        return $query->where('status', 'approved')->whereRaw('is_hidden = false');
    }

    public function isHiddenFromPublic(): bool
    {
        return (bool) $this->is_hidden;
    }

    /**
     * Scope a query to only include pending salons.
     */
    public function scopePending($query)
    {
        return $query->where('status', 'pending');
    }

    /**
     * Scope a query to only include suspended salons.
     */
    public function scopeSuspended($query)
    {
        return $query->where('status', 'suspended');
    }

    /**
     * Scope a query to filter by target audience.
     */
    public function scopeForAudience($query, array $audience)
    {
        foreach ($audience as $type => $value) {
            if ($value) {
                $query->whereJsonContains('target_audience->' . $type, true);
            }
        }

        return $query;
    }

    /**
     * Calculate the average rating for the salon.
     */
    public function calculateRating(): void
    {
        $reviews = $this->reviews()->get();
        $count = $reviews->count();

        if ($count > 0) {
            $this->rating = $reviews->avg('rating');
            $this->review_count = $count;
            $this->save();
        }
    }
}
