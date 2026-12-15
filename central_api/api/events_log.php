<?php
// central_api/api/events_log.php
header('Content-Type: application/json');
require_once __DIR__ . '/../config/Database.php';
require_once 'auth_check.php'; // Use the same authentication as other API endpoints
require_once __DIR__ . '/cors.php';
check_api_key([UI_API_KEY]);

try {
    $database = new Database();
    $db = $database->getConnection();

    $base_query = "FROM events_log";
    $where_clauses = [];
    $params = [];

    if (!empty($_GET['event_type'])) {
        $where_clauses[] = "event_type LIKE :event_type";
        $params[':event_type'] = '%' . $_GET['event_type'] . '%';
    }

    if (!empty($_GET['source'])) {
        $where_clauses[] = "source = :source";
        $params[':source'] = $_GET['source'];
    }

    if (!empty($where_clauses)) {
        $base_query .= " WHERE " . implode(" AND ", $where_clauses);
    }

    // Get total count
    $count_stmt = $db->prepare("SELECT COUNT(*) " . $base_query);
    $count_stmt->execute($params);
    $total_items = $count_stmt->fetchColumn();

    $page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
    $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 20; // Show more logs per page
    $offset = ($page - 1) * $limit;

    // Get paginated results
    $query = "SELECT id, event_type, source, payload, created_at " . $base_query . " ORDER BY created_at DESC LIMIT :limit OFFSET :offset";
    $stmt = $db->prepare($query);

    // Bind params for main query
    foreach ($params as $key => &$val) {
        $stmt->bindParam($key, $val);
    }
    $stmt->bindParam(':limit', $limit, PDO::PARAM_INT);
    $stmt->bindParam(':offset', $offset, PDO::PARAM_INT);

    $stmt->execute();
    $log_items = $stmt->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode([
        'total_items' => (int)$total_items,
        'items' => $log_items
    ]);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['error' => 'An internal error occurred while fetching the events log. ' . $e->getMessage()]);
}
?>
