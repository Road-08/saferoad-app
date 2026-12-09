<?php
require __DIR__.'/vendor/autoload.php';
$app = require __DIR__.'/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use App\Models\User;

$users = User::all();
foreach ($users as $u) {
    echo "ID: {$u->id}\n";
    echo "Email: {$u->email}\n";
    echo "Role: {$u->role}\n";
    echo "Password: {$u->password}\n";
    echo "Created: {$u->created_at}\n";
    echo "Verified: ".($u->email_verified_at ?? 'null')."\n";
    echo "Identity status: {$u->identity_status}\n";
    echo "-------------------\n";
}
?>