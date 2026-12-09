<?php
$context = stream_context_create([
    'http' => [
        'ignore_errors' => true,
        'timeout' => 5,
    ],
]);
$response = @file_get_contents('http://127.0.0.1:8000', false, $context);
if ($response === false) {
    echo "FAIL";
} else {
    // get status code from $http_response_header
    $status = null;
    if (isset($http_response_header[0])) {
        preg_match('#HTTP/[0-9\.]+\s+(\d+)#', $http_response_header[0], $m);
        $status = $m[1] ?? '';
    }
    echo "STATUS:$status\n";
    echo substr($response, 0, 200);
}
?>