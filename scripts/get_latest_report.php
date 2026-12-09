<?php
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
use App\Models\SecurityReport;
$report = SecurityReport::orderByDesc('id')->first(['latitude','longitude','category','status']);
if ($report) {
    echo json_encode($report->toArray(), JSON_PRETTY_PRINT);
} else {
    echo "No report found";
}
?>
