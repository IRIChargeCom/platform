<?php
require_once __DIR__ . '/../central_api/config/config.php';
require_once __DIR__ . '/../central_api/config/Database.php';

echo "<pre>";
echo "Running Test to find stuck 'SYNCING' items...\n\n";

try {
    $database = new Database();
    $db = $database->getConnection();
    if ($db) {
        $query = "SELECT id, sku, status, updated_at
                  FROM product_sync_queue
                  WHERE status = 'SYNCING' AND updated_at < NOW() - INTERVAL 30 MINUTE";

        $stmt = $db->query($query);
        $stuck_items = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (empty($stuck_items)) {
            echo "Result: No stuck items found.\n";
            echo "This means the SQL query is not finding any items that have been in 'SYNCING' for more than 30 minutes.";
        } else {
            echo "SUCCESS! Found " . count($stuck_items) . " stuck item(s):\n";
            print_r($stuck_items);
        }

    } else {
        echo "Database Connection:  Failed to connect.";
    }
} catch (Exception $e) {
    echo "An error occurred: " . $e->getMessage();
}

echo "</pre>";
?>