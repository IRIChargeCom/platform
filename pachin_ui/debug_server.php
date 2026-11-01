<?php
echo "<pre>";
echo "Starting Server Sanity Check...\n\n";

// --- Step 1: Turn on Error Reporting ---
error_reporting(E_ALL);
ini_set('display_errors', 1);
echo "OK: Error reporting enabled.\n";

// Define a simple function to check and require files
function safe_require($file_path) {
    $full_path = __DIR__ . '/../central_api/' . $file_path;
    if (file_exists($full_path)) {
        require_once $full_path;
        echo "OK: Loaded file -> " . $file_path . "\n";
    } else {
        die("FATAL: File not found -> " . $file_path . "\n");
    }
}

// --- Step 2: Load Core Files ---
echo "\n--- Loading Core Files ---\n";
safe_require('config/config.php');
safe_require('config/Database.php');
safe_require('repositories/EventRepository.php');
safe_require('repositories/EventLogRepository.php');
safe_require('repositories/InventoryRepository.php');
safe_require('services/InventoryService.php');
safe_require('services/EventService.php');

// --- Step 3: Test Database Connection ---
echo "\n--- Testing Database Connection ---\n";
try {
    $database = new Database();
    $db = $database->getConnection();
    if ($db) {
        echo "OK: Database object created and connection successful.\n";
    } else {
        die("FATAL: Database connection returned null.\n");
    }
} catch (Exception $e) {
    die("FATAL: Database connection failed with exception: " . $e->getMessage() . "\n");
}

// --- Step 4: Test Service Instantiation ---
echo "\n--- Testing Service Instantiation ---\n";
try {
    $eventService = new EventService($db);
    if ($eventService) {
        echo "OK: EventService instantiated successfully.\n";
    } else {
        die("FATAL: EventService instantiation failed.\n");
    }
} catch (Throwable $t) {
    die("FATAL: EventService instantiation failed with error: " . $t->getMessage() . "\n");
}

echo "\n--- Test Event Logging --- \n";
try {
    $repo = new EventLogRepository($db);
    $test_payload = ['test_data' => 'hello world'];
    $result = $repo->log('DEBUG_TEST', 'debug_script', $test_payload, 'INFO', 'This is a test log entry.');
    if ($result) {
        echo "OK: Test log entry successfully written to events_log table.\n";
    } else {
        echo "FAIL: Could not write test log entry to database. Check table permissions and structure.\n";
    }
} catch (Exception $e) {
    die("FATAL: Event logging failed with exception: " . $e->getMessage() . "\n");
}


echo "\nSanity Check Completed.\n";
echo "If you see this message and no 'FATAL' or 'FAIL' errors above, the basic server setup is OK.\n";
echo "</pre>";
?>
