<?php
// check_db_health.php
header('Content-Type: text/plain');
require_once __DIR__ . '/central_api/config/config.php';
require_once __DIR__ . '/central_api/config/Database.php';

try {
    $db = (new Database())->getConnection();
    
    echo "--- Analyzing 'taggables' table structure ---
";
    
    // 1. Check Columns and Indexes
    $stmt = $db->query("SHOW CREATE TABLE taggables");
    $row = $stmt->fetch(PDO::FETCH_NUM);
    echo $row[1] . "\n\n";

    // 2. Check for Duplicates
    echo "--- Checking for Duplicate Tags ---
";
    $sql = "SELECT tag_id, taggable_id, COUNT(*) as c 
            FROM taggables 
            GROUP BY tag_id, taggable_id, taggable_type 
            HAVING c > 1";
    $stmt = $db->query($sql);
    $duplicates = $stmt->fetchAll();
    
    if (count($duplicates) > 0) {
        echo "WARNING: Found " . count($duplicates) . " duplicate assignments!\n";
        foreach($duplicates as $d) {
            echo "Tag ID {$d['tag_id']} assigned to {$d['taggable_id']} -> {$d['c']} times.\n";
        }
    } else {
        echo "OK: No duplicate assignments found.\n";
    }

    // 3. Check Index Performance (Explain)
    echo "\n--- Checking Query Performance ---
";
    // Test finding products by tag
    $stmt = $db->query("EXPLAIN SELECT * FROM taggables WHERE tag_id = 1");
    $plan = $stmt->fetch(PDO::FETCH_ASSOC);
    echo "Query Plan for Tag Search: Key used -> " . ($plan['key'] ?? 'NULL') . " (NULL means BAD)\n";

    // Test finding tags by product (SKU)
    $stmt = $db->query("EXPLAIN SELECT * FROM taggables WHERE taggable_id = 'TEST-SKU'");
    $plan = $stmt->fetch(PDO::FETCH_ASSOC);
    echo "Query Plan for Product Search: Key used -> " . ($plan['key'] ?? 'NULL') . " (NULL means BAD)\n";

} catch (Exception $e) {
    echo "Error: " . $e->getMessage();
}
?>
