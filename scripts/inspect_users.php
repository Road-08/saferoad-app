<?php
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
use App\Models\User;

// Show DB connection info
$config = config('database.default');
$dbName = config('database.connections.' . $config . '.database');
$driver = config('database.connections.' . $config . '.driver');

echo "DB_DRIVER:$driver\n";
echo "DB_DATABASE:$dbName\n";

$users = User::all(['id','email','created_at']);
$cnt = $users->count();
echo "USER_COUNT:$cnt\n";
foreach ($users as $u) {
    echo "USER_ID:{$u->id} EMAIL:{$u->email}\n";
}
?>