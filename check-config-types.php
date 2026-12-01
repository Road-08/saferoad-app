<?php
$files = glob(__DIR__.'/config/*.php');
foreach ($files as $f) {
    $c = include $f;
    if (!is_array($c)) {
        echo $f.' => '.gettype($c)."\n";
    }
}
?>