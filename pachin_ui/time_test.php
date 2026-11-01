<?php
// First, include the main configuration file
require_once __DIR__ . '/../central_api/config/config.php';
require_once __DIR__ . '/../central_api/config/Database.php';

echo "<pre>";

// 1. Get time from PHP Server
$php_time = date('Y-m-d H:i:s');
echo "PHP Server Time:      " . $php_time . "\n";

// 2. Get time from Database Server
try {
    $database = new Database();
    $db = $database->getConnection();
    if ($db) {
        $stmt = $db->query("SELECT NOW() as db_time");
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        $db_time = $result['db_time'];
        echo "Database Server Time: " . $db_time . "\n";

        // Simple string comparison is enough for equality check here
        if ($php_time === $db_time) {
             echo "\nResult: Timezones appear to be in sync.";
        } else {
            // Calculate difference for informative output
            $time_diff_seconds = strtotime($php_time) - strtotime($db_time);
            $time_diff_hours = round(abs($time_diff_seconds) / 3600, 2);
            echo "\nResult: WARNING! Time difference detected: " . $time_diff_hours . " hours.";
            echo "\n(PHP time is " . ($time_diff_seconds > 0 ? "ahead of" : "behind") . " DB time)";
        }

    } else {
        echo "Database Connection:  Failed to connect.";
    }
} catch (Exception $e) {
    echo "An error occurred: " . $e->getMessage();
}

echo "</pre>";
?>