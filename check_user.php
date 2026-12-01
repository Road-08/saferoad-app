<?php
require __DIR__.'/vendor/autoload.php';
$app = require __DIR__.'/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use App\Models\User;
use Illuminate\Support\Facades\Hash;

$email = 'test@example.com';
$user = User::where('email', $email)->first();
if ($user) {
    echo "User found\n";
    echo "Email: {$user->email}\n";
    $hash = $user->password;
    if (preg_match('/^\$2[aby]\$/', $hash)) {
        echo "Password hash appears to be bcrypt.\n";
    } else {
        echo "Password hash format unrecognized.\n";
    }
    $test = 'password'; // original seeded password
    echo "Hash check with 'password': " . (Hash::check($test, $hash) ? 'match' : 'no match') . "\n";
} else {
    echo "User NOT found\n";
}
?>