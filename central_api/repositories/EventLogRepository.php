<?php
// repositories/EventLogRepository.php

class EventLogRepository {
    private PDO $db;

    public function __construct(PDO $db) {
        $this->db = $db;
    }

    /**
     * Logs an event into the events_log table.
     *
     * @param string $eventType The type of the event.
     * @param string $source The source of the event (e.g., 'local_agent').
     * @param array|object $payload The full payload of the event.
     * @param string|null $status The processing status ('SUCCESS', 'FAILED').
     * @param string|null $message An optional message, typically for errors.
     * @return bool True on success, false on failure.
     */
    public function log(string $eventType, string $source, $payload, ?string $status = null, ?string $message = null): bool {
        
        // Enhance payload with status and message if provided
        $logPayload = [
            'original_payload' => $payload,
            'processing_status' => $status,
            'processing_message' => $message
        ];

        $sql = "INSERT INTO events_log (event_type, source, payload) VALUES (:event_type, :source, :payload)";
        
        try {
            $stmt = $this->db->prepare($sql);
            $stmt->bindValue(':event_type', $eventType, PDO::PARAM_STR);
            $stmt->bindValue(':source', $source, PDO::PARAM_STR);
            $stmt->bindValue(':payload', json_encode($logPayload, JSON_UNESCAPED_UNICODE), PDO::PARAM_STR);
            
            return $stmt->execute();
        } catch (PDOException $e) {
            // In a real app, you might want to log this error to a file instead of echoing
            error_log("Failed to log event to database: " . $e->getMessage());
            return false;
        }
    }
}
?>
