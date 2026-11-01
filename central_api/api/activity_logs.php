<?php
// central_api/api/activity_logs.php

require_once __DIR__ . '/cors.php';
header("Content-Type: application/json");
require_once __DIR__ . '/auth_check.php';
require_once __DIR__ . '/../config/Database.php';

check_api_key([UI_API_KEY]);

try {
    $db = (new Database())->getConnection();
    $method = $_SERVER['REQUEST_METHOD'];

    if ($method === 'GET') {
        $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 50;
        $offset = isset($_GET['offset']) ? (int)$_GET['offset'] : 0;
        $search = $_GET['search'] ?? '';

        $query = "SELECT * FROM user_activity_logs";
        $params = [];

        if (!empty($search)) {
            $query .= " WHERE username LIKE :search OR action LIKE :search OR details LIKE :search";
            $params[':search'] = "%$search%";
        }

        $query .= " ORDER BY created_at DESC LIMIT :limit OFFSET :offset";

        $stmt = $db->prepare($query);
        foreach ($params as $key => $val) {
            $stmt->bindValue($key, $val);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        
        $logs = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        // Count total
        $countQuery = "SELECT COUNT(*) FROM user_activity_logs";
        if (!empty($search)) {
            $countQuery .= " WHERE username LIKE :search OR action LIKE :search OR details LIKE :search";
        }
        $countStmt = $db->prepare($countQuery);
        foreach ($params as $key => $val) {
            $countStmt->bindValue($key, $val);
        }
        $countStmt->execute();
        $total = $countStmt->fetchColumn();

        echo json_encode(['success' => true, 'data' => $logs, 'total' => $total]);
    }
    
    elseif ($method === 'DELETE') {
        // Only admin can delete (check handled by UI usually, but safe to check role if possible)
        // Here we assume API key means authorized.
        
        $days = isset($_GET['days']) ? (int)$_GET['days'] : 100;
        
        $stmt = $db->prepare("DELETE FROM user_activity_logs WHERE created_at < NOW() - INTERVAL :days DAY");
        $stmt->bindParam(':days', $days, PDO::PARAM_INT);
        $stmt->execute();
        
        echo json_encode(['success' => true, 'message' => "Deleted logs older than $days days."]);
    }

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
?>
