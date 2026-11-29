<?php
/**
 * Run on server: source .env && php scripts/health-check.php
 */
$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

echo 'app_key_len=' . strlen((string) config('app.key')) . PHP_EOL;
echo 'mail=' . config('mail.default') . PHP_EOL;
echo 'queue=' . config('queue.default') . PHP_EOL;
echo 'jobs=' . Illuminate\Support\Facades\DB::table('jobs')->count() . PHP_EOL;
echo 'failed_jobs=' . Illuminate\Support\Facades\DB::table('failed_jobs')->count() . PHP_EOL;
$host = config('mail.mailers.smtp.host');
echo 'smtp_host=' . ($host ?: 'none') . PHP_EOL;

try {
    $redis = Illuminate\Support\Facades\Redis::connection();
    echo 'redis_ping=' . $redis->ping() . PHP_EOL;
    echo 'redis_queue_len=' . $redis->llen('queues:default') . PHP_EOL;
} catch (Throwable $e) {
    echo 'redis_error=' . $e->getMessage() . PHP_EOL;
}

echo 'push_notifications_enabled=' . (config('push.enabled', true) ? '1' : '0') . PHP_EOL;
echo 'sanctum_web_token_expiration_min=' . config('sanctum.web_token_expiration', 0) . PHP_EOL;

if (Illuminate\Support\Facades\Schema::hasTable('device_tokens')) {
    echo 'device_tokens_active=' . Illuminate\Support\Facades\DB::table('device_tokens')->where('is_active', true)->count() . PHP_EOL;
} else {
    echo 'device_tokens_table=0' . PHP_EOL;
}

echo 'reminder_commands=appointments:send-reminders (18:00 day_before, 08:00 same_day Europe/Sarajevo)' . PHP_EOL;
echo 'hint_reminder_dry_run=php artisan appointments:send-reminders --dry-run' . PHP_EOL;
echo 'hint_queue=supervisorctl status frizerino-queue' . PHP_EOL;
echo 'hint_cron=crontab -l | grep schedule:run' . PHP_EOL;