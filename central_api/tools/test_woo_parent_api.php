<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../services/WooCommerceService.php';

$woo = new WooCommerceService(
    WOOCOMMERCE_API_URL,
    WOOCOMMERCE_CONSUMER_KEY,
    WOOCOMMERCE_CONSUMER_SECRET
);

$id = 10651;
$start = microtime(true);
$result = $woo->getProductById($id);

printf(
    "Product ID: %d | Result: %s | HTTP: %d | Time: %.2f seconds\n",
    $id,
    is_array($result) ? 'OK' : 'FAIL',
    $woo->getLastHttpCode(),
    microtime(true) - $start
);

