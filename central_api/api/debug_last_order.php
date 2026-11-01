<?php
// central_api/api/debug_last_order.php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';

$id = $_GET['id'] ?? '10672';

$db = (new Database())->getConnection();
$stmt = $db->prepare("SELECT * FROM orders WHERE id = :id");
$stmt->execute([':id' => $id]);
$order = $stmt->fetch(PDO::FETCH_ASSOC);

header('Content-Type: application/json');
echo json_encode($order);
?>
