<?php
// central_api/api/queue.php
header('Content-Type: application/json');
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/auth_check.php'; // Using the new standardized auth check

// Authenticate: This endpoint is for the Pachin UI only.
check_api_key([UI_API_KEY]);

try {
    $database = new Database();
    $db = $database->getConnection();

    $base_query = "FROM product_sync_queue";
    $where_clauses = [];
    $params = [];

    if (!empty($_GET['sku'])) {
        $where_clauses[] = "sku LIKE :sku";
        $params[':sku'] = '%' . $_GET['sku'] . '%';
    }

    if (!empty($_GET['status'])) {
        if ($_GET['status'] === 'PENDING') {
            // If the user is asking for PENDING, also include PENDING_CREATE as they are both "unsynced" states
            $where_clauses[] = "status IN ('PENDING', 'PENDING_CREATE')";
        } else {
            $where_clauses[] = "status = :status";
            $params[':status'] = $_GET['status'];
        }
    }

    if (!empty($where_clauses)) {
        $base_query .= " WHERE " . implode(" AND ", $where_clauses);
    }

    // Get total count
    $count_stmt = $db->prepare("SELECT COUNT(*) " . $base_query);
    $count_stmt->execute($params);
    $total_items = $count_stmt->fetchColumn();

    if (isset($_GET['count_only']) && $_GET['count_only'] === 'true') {
        echo json_encode(['total_items' => $total_items]);
        exit();
    }

    $page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
    $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 10;
    $offset = ($page - 1) * $limit;

    // Get paginated results
    $query = "SELECT id, sku, status, payload, attempts, last_error, created_at, updated_at " . $base_query . " ORDER BY updated_at DESC LIMIT :limit OFFSET :offset";
    $stmt = $db->prepare($query);

    // Bind params for main query
    foreach ($params as $key => &$val) {
        $stmt->bindParam($key, $val);
    }
    $stmt->bindParam(':limit', $limit, PDO::PARAM_INT);
    $stmt->bindParam(':offset', $offset, PDO::PARAM_INT);

    $stmt->execute();
    $queue_items = $stmt->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode([
        'total_items' => $total_items,
        'items' => $queue_items
    ]);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['error' => 'An internal error occurred while fetching the queue data.']);
}
?>