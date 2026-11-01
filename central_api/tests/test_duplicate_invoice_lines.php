<?php
/**
 * Test: Duplicate Invoice Lines Bug Fix
 * 
 * Scenario: When an invoice has the same product in multiple lines,
 * the system should aggregate the quantities, not replace them.
 * 
 * Example:
 * - Line 1: Product A, Qty 5, Warehouse 1
 * - Line 2: Product A, Qty 3, Warehouse 1
 * Expected Result: Total deduction = 8 units
 * 
 * Date: 1404-12-11 (2026-03-03)
 */

require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../services/EventService.php';

echo "=== Test: Duplicate Invoice Lines Aggregation ===\n\n";

try {
    $db = (new Database())->getConnection();
    $eventService = new EventService($db);
    
    // Create a mock event with duplicate product lines
    $mockEvent = new stdClass();
    $mockEvent->DocumentCode = 99999;
    $mockEvent->EventType = 'SALE_INVOICE_UPDATED';
    $mockEvent->SourceLogId = 99999;
    $mockEvent->Timestamp = date('Y-m-d H:i:s');
    
    // Snapshot with duplicate lines (same ItemCode + WarehouseId)
    $mockEvent->Snapshot = new stdClass();
    $mockEvent->Snapshot->Header = new stdClass();
    $mockEvent->Snapshot->Header->Code = 99999;
    $mockEvent->Snapshot->Header->WarehouseId = 1;
    
    $mockEvent->Snapshot->Items = [];
    
    // Line 1: Product 100, Qty 5, Warehouse 1
    $item1 = new stdClass();
    $item1->ItemCode = 100;
    $item1->SKU = 'TEST-SKU-001';
    $item1->Quantity = 5;
    $item1->WarehouseId = 1;
    $item1->Price = 10000;
    $mockEvent->Snapshot->Items[] = $item1;
    
    // Line 2: Product 100, Qty 3, Warehouse 1 (DUPLICATE!)
    $item2 = new stdClass();
    $item2->ItemCode = 100;
    $item2->SKU = 'TEST-SKU-001';
    $item2->Quantity = 3;
    $item2->WarehouseId = 1;
    $item2->Price = 10000;
    $mockEvent->Snapshot->Items[] = $item2;
    
    // Line 3: Product 200, Qty 2, Warehouse 2 (Different product)
    $item3 = new stdClass();
    $item3->ItemCode = 200;
    $item3->SKU = 'TEST-SKU-002';
    $item3->Quantity = 2;
    $item3->WarehouseId = 2;
    $item3->Price = 20000;
    $mockEvent->Snapshot->Items[] = $item3;
    
    echo "Mock Event Created:\n";
    echo "- Line 1: ItemCode=100, Qty=5, Warehouse=1\n";
    echo "- Line 2: ItemCode=100, Qty=3, Warehouse=1 (DUPLICATE)\n";
    echo "- Line 3: ItemCode=200, Qty=2, Warehouse=2\n\n";
    
    // Use reflection to access private method for testing
    $reflection = new ReflectionClass($eventService);
    $method = $reflection->getMethod('calculateInventoryDelta');
    $method->setAccessible(true);
    
    // Test with no previous snapshot (new invoice)
    $operations = $method->invoke($eventService, null, $mockEvent->Snapshot, 'SALE_INVOICE_UPDATED');
    
    echo "Calculated Inventory Operations:\n";
    echo json_encode($operations, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n\n";
    
    // Verify results
    $passed = true;
    
    // Check if we have exactly 2 operations
    if (count($operations) !== 2) {
        echo "❌ FAILED: Expected 2 operations, got " . count($operations) . "\n";
        $passed = false;
    } else {
        echo "✓ Correct number of operations (2)\n";
    }
    
    // Find operation for ItemCode 100
    $op100 = null;
    foreach ($operations as $op) {
        if ($op['sku'] === 'TEST-SKU-001' && $op['warehouse_id'] === 1) {
            $op100 = $op;
            break;
        }
    }
    
    if ($op100 === null) {
        echo "❌ FAILED: Operation for ItemCode 100 not found\n";
        $passed = false;
    } else {
        // Expected: oldQty(0) - newQty(5+3) = 0 - 8 = -8
        if ($op100['delta'] === -8) {
            echo "✓ ItemCode 100: Quantities correctly aggregated (5+3=8, delta=-8)\n";
        } else {
            echo "❌ FAILED: ItemCode 100 delta should be -8, got " . $op100['delta'] . "\n";
            $passed = false;
        }
    }
    
    // Find operation for ItemCode 200
    $op200 = null;
    foreach ($operations as $op) {
        if ($op['sku'] === 'TEST-SKU-002' && $op['warehouse_id'] === 2) {
            $op200 = $op;
            break;
        }
    }
    
    if ($op200 === null) {
        echo "❌ FAILED: Operation for ItemCode 200 not found\n";
        $passed = false;
    } else {
        if ($op200['delta'] === -2) {
            echo "✓ ItemCode 200: Correct delta (-2)\n";
        } else {
            echo "❌ FAILED: ItemCode 200 delta should be -2, got " . $op200['delta'] . "\n";
            $passed = false;
        }
    }
    
    echo "\n";
    if ($passed) {
        echo "🎉 ALL TESTS PASSED! Duplicate lines are correctly aggregated.\n";
    } else {
        echo "⚠️  SOME TESTS FAILED. Please review the logic.\n";
    }
    
} catch (Exception $e) {
    echo "❌ ERROR: " . $e->getMessage() . "\n";
    echo "Stack trace:\n" . $e->getTraceAsString() . "\n";
}

echo "\n=== Test Complete ===\n";
?>
