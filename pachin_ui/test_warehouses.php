<?php
ini_set('display_errors', 1);
error_reporting(E_ALL);

echo "<pre>";
echo "Attempting to call API...\n";

require_once 'api_client.php';

try {
    $warehouses = api_get('warehouses.php');
    echo "API call successful!\n";
    echo "Response:\n";
    print_r($warehouses);
} catch (Exception $e) {
    echo "API call failed!\n";
    echo "Error Message: " . $e->getMessage();
}

echo "</pre>";

