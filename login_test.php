<?php
require __DIR__.'/vendor/autoload.php';
$app = require __DIR__.'/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use App\Models\User;
use Illuminate\Support\Facades\Hash;

$user = User::where('email','test@example.com')->first();
if(!$user){
    echo "User not found\n";
    exit;
}

echo "User ID: {$user->id}\n";

echo "Email: {$user->email}\n";

echo "Password hash: {$user->password}\n";

// Try a generic password (maybe 'secret')
$testPassword = 'secret';
if (Hash::check($testPassword, $user->password)) {
    echo "Password matches 'secret'\n";
} else {
    echo "Password does not match 'secret'\n";
}
?>