<?php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/config/Database.php';

echo "Database included.<br>";

try {
    require_once __DIR__ . '/services/ProductService.php';
    echo "ProductService included.<br>";
    
    $database = new Database();
    $db = $database->getConnection();
    
    echo "DB Connection created.<br>";
    
    $productService = new ProductService($db);
    echo "ProductService instantiated.<br>";
    
} catch (Throwable $e) {
    echo "Error: " . $e->getMessage() . "<br>";
    echo "Trace: " . $e->getTraceAsString();
}
?>