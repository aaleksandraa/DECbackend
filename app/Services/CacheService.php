<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

class CacheService
{
    /**
     * Cache durations in seconds
     */
    const SALON_LIST_TTL = 300;      // 5 minuta
    const SALON_PROFILE_TTL = 600;   // 10 minuta
    const SERVICES_TTL = 1800;       // 30 minuta
    const REVIEWS_TTL = 300;         // 5 minuta
    const STAFF_TTL = 600;           // 10 minuta

    public const SEARCH_VERSION_KEY = 'cache.search_version';
    public const SITEMAP_VERSION_KEY = 'cache.sitemap_version';

    /**
     * Generate cache key for salon list
     */
    public static function salonListKey(array $filters = []): string
    {
        return 'salons.list.' . md5(json_encode($filters));
    }

    /**
     * Generate cache key for salon profile
     */
    public static function salonProfileKey(string $slug): string
    {
        return "salon.profile.{$slug}";
    }

    /**
     * Generate cache key for salon services
     */
    public static function salonServicesKey(int $salonId): string
    {
        return "salon.{$salonId}.services";
    }

    /**
     * Generate cache key for salon reviews
     */
    public static function salonReviewsKey(int $salonId): string
    {
        return "salon.{$salonId}.reviews";
    }

    /**
     * Generate cache key for salon staff
     */
    public static function salonStaffKey(int $salonId): string
    {
        return "salon.{$salonId}.staff";
    }

    /**
     * Current search cache version (included in public search cache keys).
     */
    public static function searchCacheVersion(): int
    {
        return (int) Cache::get(self::SEARCH_VERSION_KEY, 1);
    }

    /**
     * Current sitemap cache version.
     */
    public static function sitemapCacheVersion(): int
    {
        return (int) Cache::get(self::SITEMAP_VERSION_KEY, 1);
    }

    /**
     * Bump search cache version so new search keys miss stale entries.
     */
    public static function bumpSearchCacheVersion(): void
    {
        if (!Cache::has(self::SEARCH_VERSION_KEY)) {
            Cache::forever(self::SEARCH_VERSION_KEY, 2);

            return;
        }

        Cache::increment(self::SEARCH_VERSION_KEY);
    }

    /**
     * Bump sitemap cache version.
     */
    public static function bumpSitemapCacheVersion(): void
    {
        if (!Cache::has(self::SITEMAP_VERSION_KEY)) {
            Cache::forever(self::SITEMAP_VERSION_KEY, 2);

            return;
        }

        Cache::increment(self::SITEMAP_VERSION_KEY);
    }

    /**
     * Invalidate all salon-related cache without flushing the entire store.
     */
    public static function invalidateSalon(int $salonId, ?string $slug = null): void
    {
        Cache::forget(self::salonServicesKey($salonId));
        Cache::forget(self::salonReviewsKey($salonId));
        Cache::forget(self::salonStaffKey($salonId));
        Cache::forget("salon_dashboard_stats_{$salonId}");
        Cache::forget('homepage.categories.public');
        Cache::forget('services.popular');
        Cache::forget('cities.list');

        if ($slug) {
            Cache::forget(self::salonProfileKey($slug));
        }

        self::forgetSalonAnalyticsKeys($salonId);
        self::invalidateSalonList();
        self::bumpSitemapCacheVersion();
    }

    /**
     * Invalidate salon list / search caches.
     */
    public static function invalidateSalonList(): void
    {
        self::bumpSearchCacheVersion();

        if (self::supportsTags()) {
            Cache::tags(['salons'])->flush();
        }
    }

    /**
     * Forget dashboard analytics keys for a salon (pattern-based keys use version suffix).
     */
    private static function forgetSalonAnalyticsKeys(int $salonId): void
    {
        // Analytics keys embed salon id; bumping search version handles public search.
        // Dashboard analytics keys include dynamic version from DB — clear common prefixes.
        for ($version = 0; $version <= 20; $version++) {
            foreach (['week', 'month', 'year', 'all'] as $period) {
                Cache::forget("salon_analytics_l1_{$salonId}_v{$version}_{$period}");
                Cache::forget("salon_analytics_l2_{$salonId}_v{$version}_{$period}");
            }
        }
    }

    private static function supportsTags(): bool
    {
        $store = config('cache.default');

        return in_array($store, ['redis', 'memcached', 'dynamodb'], true);
    }

    /**
     * Remember with automatic cache key generation
     */
    public static function remember(string $key, int $ttl, callable $callback)
    {
        return Cache::remember($key, $ttl, $callback);
    }

    /**
     * Forget cache by key
     */
    public static function forget(string $key): void
    {
        Cache::forget($key);
    }

    /**
     * Flush all cache (admin use only).
     */
    public static function flush(): void
    {
        Cache::flush();
    }

    /**
     * Alias for invalidateSalon (for backward compatibility)
     */
    public function invalidateSalonCache(int $salonId, ?string $slug = null): void
    {
        self::invalidateSalon($salonId, $slug);
    }
}
