<?php
require __DIR__.'/vendor/autoload.php';
$app = require __DIR__.'/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use App\Models\User;

$users = User::all(['id','email','role','password']);
$emails = [];
foreach ($users as $u) {
    echo "ID: {$u->id} | Email: {$u->email} | Role: {$u->role}\n";
    $emails[$u->email] = ($emails[$u->email] ?? 0) + 1;
}

// detect duplicates
foreach ($emails as $email => $cnt) {
    if ($cnt > 1) {
        echo "Duplicate email detected: $email (count=$cnt)\n";
    }
}
?>