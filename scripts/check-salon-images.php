<?php
$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$needle = $argv[1] ?? 'barber';
$salons = Illuminate\Support\Facades\DB::table('salons')
    ->where('name', 'ilike', '%' . $needle . '%')
    ->orWhere('slug', 'ilike', '%' . $needle . '%')
    ->get(['id', 'name', 'slug']);

echo 'matches=' . $salons->count() . PHP_EOL;
foreach ($salons as $salon) {
    echo "salon id={$salon->id} slug={$salon->slug} name={$salon->name}" . PHP_EOL;
    $images = Illuminate\Support\Facades\DB::table('salon_images')
        ->where('salon_id', $salon->id)
        ->orderBy('order')
        ->get(['id', 'path', 'is_primary']);
    echo 'images=' . $images->count() . PHP_EOL;
    $publicRoot = storage_path('app/public');
    $link = $root . '/public/storage';
    echo 'storage_link=' . (is_link($link) ? readlink($link) : (is_dir($link) ? 'dir' : 'missing')) . PHP_EOL;
    echo 'public_disk=' . $publicRoot . ' exists=' . (is_dir($publicRoot) ? '1' : '0') . PHP_EOL;
    foreach ($images as $image) {
        $full = $publicRoot . '/' . ltrim((string) $image->path, '/');
        $publicFile = $root . '/public/storage/' . ltrim((string) $image->path, '/');
        echo "img id={$image->id} primary={$image->is_primary} path={$image->path} disk=" . (is_file($full) ? 'yes' : 'no') . ' public=' . (is_file($publicFile) ? 'yes' : 'no') . PHP_EOL;
    }
}
