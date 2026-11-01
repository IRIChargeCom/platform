<?php
// central_api/services/ActivityLogger.php

require_once __DIR__ . '/../config/Database.php';

class ActivityLogger {
    private PDO $db;

    public function __construct() {
        $this->db = (new Database())->getConnection();
    }

    public function log($action, $details, $username = null, $user_id = null) {
        // Try to get User ID from Header if not provided
        if (!$user_id && isset($_SERVER['HTTP_X_USER_ID'])) {
            $user_id = (int)$_SERVER['HTTP_X_USER_ID'];
        }

        // Determine username context for description
        $userContext = $username ?? 'System/Guest';
        if ($user_id && !$username) {
            $userContext = "User ID: $user_id";
        }

        $ip_address = $_SERVER['REMOTE_ADDR'] ?? 'Unknown';
        
        // Map to DB columns: action -> action_type, description -> (composed), details -> details
        $description = "User: $userContext - $details";
        
        // Ensure details is JSON if array
        $detailsJson = is_array($details) || is_object($details) ? json_encode($details) : $details;

        $query = "INSERT INTO activity_logs (user_id, action_type, description, details, ip_address) 
                  VALUES (:user_id, :action, :desc, :details, :ip_address)";
        
        try {
            $stmt = $this->db->prepare($query);
            $stmt->bindValue(':user_id', $user_id, $user_id ? PDO::PARAM_INT : PDO::PARAM_NULL);
            $stmt->bindValue(':action', substr($action, 0, 50));
            $stmt->bindValue(':desc', $description);
            $stmt->bindValue(':details', $detailsJson);
            $stmt->bindValue(':ip_address', $ip_address);
            $stmt->execute();
        } catch(PDOException $e) {
            error_log("Activity Log Error: " . $e->getMessage());
        }
    }
    
    // Method to clean old logs
    public function cleanOldLogs(int $days = 100) {
        // Updated table name
        $stmt = $this->db->prepare("DELETE FROM activity_logs WHERE created_at < NOW() - INTERVAL :days DAY");
        $stmt->bindValue(':days', $days, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->rowCount();
    }
}