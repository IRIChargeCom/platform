<?php
// api/test_pricing_engine.php
header('Content-Type: text/plain');

require_once __DIR__ . '/../services/CurrencyService.php';
require_once __DIR__ . '/../services/PriceCalculator.php';

try {
    echo "--- Testing Pricing Engine ---\n";

    // 1. Setup Currency
    $currencyService = new CurrencyService();
    $currencyService->updateRate('USD', 62000); // 62,000 Toman
    echo "Updated USD Rate to: " . $currencyService->getRate('USD') . "\n";

    // 2. Setup Profile (Manual SQL for test as we don't have ProfileService yet)
    $db = (new Database())->getConnection();
    $db->exec("INSERT INTO pricing_profiles (id, name, markup_percent, fixed_cost, currency_code) 
               VALUES (999, 'Test Profile', 20.00, 15000, 'USD') 
               ON DUPLICATE KEY UPDATE markup_percent=20, fixed_cost=15000");
    echo "Created/Updated Test Profile (ID 999)\n";

    // 3. Calculate Price
    $calculator = new PriceCalculator();
    $baseCost = 10; // $10 USD
    echo "Calculating Price for $10 USD Product...\n";
    
    // Formula: (10 * 62000) * 1.20 + 15000 = 620000 * 1.2 + 15000 = 744000 + 15000 = 759000
    $price = $calculator->calculateAndCache(101, 999, $baseCost);
    
    echo "Calculated Price: " . number_format($price) . " Toman\n";
    echo "Expected: 759,000 Toman\n";
    
    if ($price == 759000) {
        echo "✅ TEST PASSED\n";
    } else {
        echo "❌ TEST FAILED\n";
    }

} catch (Exception $e) {
    echo "Error: " . $e->getMessage();
}
