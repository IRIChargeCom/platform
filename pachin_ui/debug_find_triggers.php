<?php
// debug_find_triggers.php

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

echo "<!DOCTYPE html>";
echo "<html lang='en'>";
echo "<head>";
echo "    <meta charset='UTF-8'>";
echo "    <meta name='viewport' content='width=device-width, initial-scale=1.0'>";
echo "    <title>Database Trigger Inspector</title>";
echo "    <link href='https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css' rel='stylesheet'>";
echo "    <style> body { padding: 2rem; } table { table-layout: fixed; } td { word-wrap: break-word; } pre { white-space: pre-wrap; background-color: #f8f9fa; padding: 1rem; border-radius: 5px; } </style>";
echo "</head>";
echo "<body>";
echo "<div class='container'>";
echo "<h1 class='mb-4'>Trigger Inspector for `product_sync_queue`</h1>";

try {
    // Corrected paths assuming this file is in the 'pachin_ui' directory
    require_once __DIR__ . '/../central_api/config/config.php';
    require_once __DIR__ . '/../central_api/config/Database.php';
    
    echo "<p class='text-muted'>Attempting to connect to the database...</p>";
    
    $database = new Database();
    $db = $database->getConnection();

    if ($db === null) {
        throw new Exception("Database connection returned null. Check your config.");
    }

    echo "<p class='text-success'>Database connection successful.</p>";

    // The query to find triggers
    $query = "
        SELECT
            trigger_name,
            event_manipulation AS trigger_event,
            action_timing AS trigger_timing,
            action_statement AS trigger_logic
        FROM
            information_schema.TRIGGERS
        WHERE
            event_object_table = 'product_sync_queue'
            AND trigger_schema = DATABASE();
    ";

    echo "<p>Executing query...</p>";
    $stmt = $db->prepare($query);
    $stmt->execute();

    $triggers = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (count($triggers) > 0) {
        echo "<h2>Found " . count($triggers) . " trigger(s) on `product_sync_queue` table:</h2>";
        echo "<table class='table table-bordered table-striped mt-3'>";
        echo "<thead class='table-dark'><tr><th>Name</th><th>Event</th><th>Timing</th><th>Logic (The Code)</th></tr></thead>";
        echo "<tbody>";
        foreach ($triggers as $trigger) {
            echo "<tr>";
            echo "<td>" . htmlspecialchars($trigger['trigger_name']) . "</td>";
            echo "<td>" . htmlspecialchars($trigger['trigger_event']) . "</td>";
            echo "<td>" . htmlspecialchars($trigger['trigger_timing']) . "</td>";
            echo "<td><pre><code>" . htmlspecialchars($trigger['trigger_logic']) . "</code></pre></td>";
            echo "</tr>";
        }
        echo "</tbody>";
        echo "</table>";
    } else {
        echo "<div class='alert alert-warning'><strong>No triggers found</strong> on the `product_sync_queue` table in the current database.</div>";
    }

} catch (PDOException $e) {
    echo "<div class='alert alert-danger'><strong>Database Error:</strong> " . htmlspecialchars($e->getMessage()) . "</div>";
} catch (Exception $e) {
    echo "<div class='alert alert-danger'><strong>General Error:</strong> " . htmlspecialchars($e->getMessage()) . "</div>";
}

echo "</div>";
echo "</body>";
echo "</html>";

?>