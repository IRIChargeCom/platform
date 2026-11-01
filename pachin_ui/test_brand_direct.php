<?php
// تست مستقیم brands.php
require_once '../central_api/config/config.php';
require_once '../central_api/config/Database.php';
require_once '../central_api/services/BrandService.php';

echo "Testing BrandService directly:\n";

try {
    $database = new Database();
    $db = $database->getConnection();
    
    $brandService = new BrandService($db);
    
    echo "\n1. Get all brands:\n";
    $brands = $brandService->getBrands();
    print_r($brands);
    
    echo "\n2. Get brand by ID 1:\n";
    $brand = $brandService->getBrandById(1);
    print_r($brand);
    
    if ($brand) {
        echo "\nBrand Name: " . $brand['name'] . "\n";
    } else {
        echo "\nBrand ID 1 NOT FOUND!\n";
    }
    
} catch (Exception $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
    echo "Trace: " . $e->getTraceAsString() . "\n";
}
