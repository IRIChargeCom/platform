<?php
$domains = [
    "guard.zhaket.com"
];

$count = 5;

foreach ($domains as $domain) {
    echo "Ping {$domain}:\n";
    $output = shell_exec("ping -c {$count} {$domain}");
    echo "<pre>{$output}</pre>\n";
}

echo "\n MizbanFa";