<?php
// central_api/api/test_search.php
ini_set('display_errors', 1);
error_reporting(E_ALL);
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../repositories/ProductVariantRepository.php';

try {
    $db = (new Database())->getConnection();
    $repo = new ProductVariantRepository($db);
    
    echo "Testing search...<br>";
    
    // Test 1: Simple search
    $filters = ['search' => 'تست'];
    $results = $repo->search($filters, 10, 0);
    
    echo "Results found: " . count($results) . "<br>";
    echo "<pre>";
    print_r($results);
    echo "</pre>";

} catch (Exception $e) {
    echo "ERROR: " . $e->getMessage();
}
?>
