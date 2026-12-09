<?php
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$request = Illuminate\Http\Request::create('/api/safety-score', 'GET');
$response = $kernel->handle($request);
echo "STATUS:".$response->getStatusCode()."\n";
echo $response->getContent();
?>