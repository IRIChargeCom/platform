<?php
// central_api/api/debug_tags.php
ini_set('display_errors', 1);
error_reporting(E_ALL);
header('Content-Type: text/plain');

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../services/TaggableService.php';

echo "--- STARTING TAG DEBUG ---
";

try {
    $db = (new Database())->getConnection();
    $service = new TaggableService($db);

    // 1. Create a dummy tag if not exists
    $tagName = "تست_دیباگ_" . time();
    $stmt = $db->prepare("INSERT INTO tags (name) VALUES (?)");
    $stmt->execute([$tagName]);
    $tagId = $db->lastInsertId();
    echo "1. Created dummy tag: '$tagName' with ID: $tagId\n";

    // 2. Define a dummy SKU
    $sku = "DEBUG-SKU-" . time();
    echo "2. Using dummy SKU: $sku\n";

    // 3. Try to sync tags using the service
    echo "3. Calling TaggableService::syncTags('variant', '$sku', [$tagId])...
";
    $result = $service->syncTags('variant', $sku, [$tagId]);

    if ($result) {
        echo "   Result: TRUE (Service reported success)\n";
    } else {
        echo "   Result: FALSE (Service reported failure)\n";
    }

    // 4. Verify in database
    $stmt = $db->prepare("SELECT * FROM taggables WHERE taggable_id = ?");
    $stmt->execute([$sku]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    echo "4. Database check for '$sku':\n";
    if (count($rows) > 0) {
        echo "   SUCCESS! Found " . count($rows) . " row(s).\n";
        print_r($rows);
    } else {
        echo "   FAILURE! No rows found in 'taggables' table.\n";
    }

    // 5. Clean up
    $db->prepare("DELETE FROM taggables WHERE taggable_id = ?")->execute([$sku]);
    $db->prepare("DELETE FROM tags WHERE id = ?")->execute([$tagId]);
    echo "5. Cleaned up test data.\n";

} catch (Exception $e) {
    echo "!!! EXCEPTION: " . $e->getMessage() . "\n";
    echo $e->getTraceAsString();
}

echo "--- END TAG DEBUG ---
";
?>