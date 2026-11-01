<?php
// run_queue_until_empty.php
$_SERVER['HTTP_HOST'] = '127.0.0.1';
require_once 'config/config.php';
require_once 'config/Database.php';
require_once 'services/MessengerQueueWorker.php';

$database = new Database();
$db = $database->getConnection();

echo "Running MessengerQueueWorker until queue is empty...\n";
$worker = new MessengerQueueWorker($db);

$totalProcessed = 0;
$maxRuns = 50; // Allow up to 50 batches
for ($run = 1; $run <= $maxRuns; $run++) {
    echo "--- Batch $run ---\n";
    $result = $worker->processQueue();
    print_r($result);
    
    if (isset($result['processed'])) {
        $totalProcessed += $result['processed'];
        if ($result['processed'] === 0) {
            echo "No more pending items.\n";
            break;
        }
    } else {
        break;
    }
    
    sleep(1);
}
echo "Worker run completed. Total processed: $totalProcessed items.\n";
?>
