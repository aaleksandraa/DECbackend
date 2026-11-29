<?php
$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$images = App\Models\SalonImage::query()->where('salon_id', 5)->orderBy('order')->get();
foreach ($images as $image) {
    echo $image->url . PHP_EOL;
}
