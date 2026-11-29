<?php

namespace App\Support;

use App\Services\CacheService;
use Illuminate\Support\Facades\Cache;

class SitemapCache
{
    /**
     * Centralized sitemap cache key suffixes.
     *
     * @var array<int, string>
     */
    private const KEY_SUFFIXES = [
        'index',
        'static',
        'cities',
        'salons',
        'staff',
        'services',
    ];

    public static function key(string $suffix): string
    {
        return 'sitemap_v' . CacheService::sitemapCacheVersion() . '_' . $suffix;
    }

    /**
     * Clear all sitemap cache fragments for the current version.
     */
    public static function clearAll(): void
    {
        foreach (self::KEY_SUFFIXES as $suffix) {
            Cache::forget(self::key($suffix));
        }

        CacheService::bumpSitemapCacheVersion();
    }
}
