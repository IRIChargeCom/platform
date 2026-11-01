<?php
$_SERVER['HTTP_HOST'] = '127.0.0.1';
require_once 'config/config.php';
require_once 'config/Database.php';

$database = new Database();
$db = $database->getConnection();

$q = $db->query("SELECT NOW() as db_now, UTC_TIMESTAMP() as utc_now");
$row = $q->fetch(PDO::FETCH_ASSOC);
echo "DB NOW(): " . $row['db_now'] . "\n";
echo "UTC NOW(): " . $row['utc_now'] . "\n";
echo "PHP NOW: " . date('Y-m-d H:i:s') . "\n";
?>
