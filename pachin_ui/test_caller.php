<?php
ini_set('display_errors', 1);
error_reporting(E_ALL);

require_once 'api_client.php';

echo "<pre>";
echo "Attempting to call: /api/api_test_target.php\n";

try {
    $result = api_get('api_test_target.php');
    echo "SUCCESS! \nResponse: \n";
    print_r($result);
} catch (Exception $e) {
    echo "FAILED! \nError: " . $e->getMessage();
}

echo "</pre>";

