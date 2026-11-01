<?php
require_once 'config/config.php';
require_once 'config/Database.php';

$database = new Database();
$db = $database->getConnection();

echo "MESSENGER_QUEUE COLUMNS:\n";
$q = $db->query("DESCRIBE messenger_queue");
while ($row = $q->fetch(PDO::FETCH_ASSOC)) {
    echo $row['Field'] . " (" . $row['Type'] . ")\n";
}
?>
