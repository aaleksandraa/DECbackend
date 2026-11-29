<?php
$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$cols = Illuminate\Support\Facades\Schema::getColumnListing('staff');
echo 'staff_cols=' . implode(',', array_filter($cols, fn ($c) => str_contains($c, 'image') || str_contains($c, 'photo') || str_contains($c, 'avatar'))) . PHP_EOL;
$rows = Illuminate\Support\Facades\DB::table('staff')->where('salon_id', 5)->get();
foreach ($rows as $row) {
    echo "staff id={$row->id} name={$row->name} avatar=" . ($row->avatar ?: 'none') . ' profile_image=' . ($row->profile_image ?: 'none') . PHP_EOL;
}

$serviceImages = Illuminate\Support\Facades\DB::table('service_images')
    ->join('services', 'services.id', '=', 'service_images.service_id')
    ->where('services.salon_id', 5)
    ->get(['service_images.id', 'service_images.image_path']);
echo 'service_images=' . $serviceImages->count() . PHP_EOL;
foreach ($serviceImages as $image) {
    $full = storage_path('app/public/' . ltrim((string) $image->image_path, '/'));
    echo "service_img id={$image->id} path={$image->image_path} disk=" . (is_file($full) ? 'yes' : 'no') . PHP_EOL;
}
