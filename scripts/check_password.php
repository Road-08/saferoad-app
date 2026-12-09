<?php
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use App\Models\User;

$email = 'test@example.com';
$password = 'password'; // default? we don't know actual password. we need to get stored hash.
$user = User::where('email', $email)->first();
if (!$user) {
    echo "User not found\n";
    exit;
}
$hash = $user->password;
echo "HASH:$hash\n";
$check = Hash::check($password, $hash);
var_export($check);
?>