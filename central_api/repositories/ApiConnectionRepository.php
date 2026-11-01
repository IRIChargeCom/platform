<?php
// central_api/repositories/ApiConnectionRepository.php

class ApiConnectionRepository {
    private PDO $conn;

    public function __construct(PDO $db) {
        $this->conn = $db;
    }

    public function findAll(?string $status = null, ?string $type = null): array {
        $query = "SELECT id, name, type, description, status, key_prefix, expires_at, revoked_at, last_used_at, created_by, metadata_json, created_at, updated_at 
                  FROM api_connections WHERE 1=1";
        $params = [];

        if ($status !== null && $status !== '') {
            $query .= " AND status = :status";
            $params[':status'] = $status;
        }

        if ($type !== null && $type !== '') {
            $query .= " AND type = :type";
            $params[':type'] = $type;
        }

        $query .= " ORDER BY id DESC";

        $stmt = $this->conn->prepare($query);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function findById(int $id): ?array {
        $query = "SELECT id, name, type, description, status, key_prefix, expires_at, revoked_at, last_used_at, created_by, metadata_json, created_at, updated_at 
                  FROM api_connections WHERE id = :id LIMIT 1";
        $stmt = $this->conn->prepare($query);
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
        $res = $stmt->fetch(PDO::FETCH_ASSOC);
        return $res ?: null;
    }

    public function create(array $data): int {
        $query = "INSERT INTO api_connections (name, type, description, status, key_prefix, key_hash, expires_at, created_by, metadata_json)
                  VALUES (:name, :type, :description, :status, :key_prefix, :key_hash, :expires_at, :created_by, :metadata_json)";
        $stmt = $this->conn->prepare($query);
        $stmt->bindValue(':name', $data['name']);
        $stmt->bindValue(':type', $data['type'] ?? 'other');
        $stmt->bindValue(':description', $data['description'] ?? null);
        $stmt->bindValue(':status', $data['status'] ?? 'active');
        $stmt->bindValue(':key_prefix', $data['key_prefix']);
        $stmt->bindValue(':key_hash', $data['key_hash']);
        $stmt->bindValue(':expires_at', $data['expires_at'] ?? null);
        $stmt->bindValue(':created_by', $data['created_by'] ?? null, $data['created_by'] ? PDO::PARAM_INT : PDO::PARAM_NULL);
        $stmt->bindValue(':metadata_json', !empty($data['metadata_json']) ? (is_string($data['metadata_json']) ? $data['metadata_json'] : json_encode($data['metadata_json'])) : null);
        
        $stmt->execute();
        return (int)$this->conn->lastInsertId();
    }

    public function updateMetadata(int $id, array $data): bool {
        $query = "UPDATE api_connections 
                  SET name = :name, type = :type, description = :description, expires_at = :expires_at, metadata_json = :metadata_json 
                  WHERE id = :id";
        $stmt = $this->conn->prepare($query);
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->bindValue(':name', $data['name']);
        $stmt->bindValue(':type', $data['type']);
        $stmt->bindValue(':description', $data['description'] ?? null);
        $stmt->bindValue(':expires_at', $data['expires_at'] ?? null);
        $stmt->bindValue(':metadata_json', !empty($data['metadata_json']) ? (is_string($data['metadata_json']) ? $data['metadata_json'] : json_encode($data['metadata_json'])) : null);
        return $stmt->execute();
    }

    public function updateKey(int $id, string $keyPrefix, string $keyHash): bool {
        $query = "UPDATE api_connections 
                  SET key_prefix = :key_prefix, key_hash = :key_hash, updated_at = CURRENT_TIMESTAMP 
                  WHERE id = :id";
        $stmt = $this->conn->prepare($query);
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->bindValue(':key_prefix', $keyPrefix);
        $stmt->bindValue(':key_hash', $keyHash);
        return $stmt->execute();
    }

    public function setStatus(int $id, string $status): bool {
        $revokedClause = ($status === 'revoked') ? ", revoked_at = CURRENT_TIMESTAMP" : "";
        $query = "UPDATE api_connections SET status = :status $revokedClause WHERE id = :id";
        $stmt = $this->conn->prepare($query);
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->bindValue(':status', $status);
        return $stmt->execute();
    }

    public function markLastUsed(int $id): bool {
        $query = "UPDATE api_connections SET last_used_at = CURRENT_TIMESTAMP WHERE id = :id";
        $stmt = $this->conn->prepare($query);
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        return $stmt->execute();
    }

    // Sessions
    public function findSessionsByConnectionId(int $connectionId): array {
        $query = "SELECT * FROM api_connection_sessions WHERE connection_id = :connection_id ORDER BY id DESC";
        $stmt = $this->conn->prepare($query);
        $stmt->bindValue(':connection_id', $connectionId, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function findSessionById(int $sessionId): ?array {
        $query = "SELECT * FROM api_connection_sessions WHERE id = :id LIMIT 1";
        $stmt = $this->conn->prepare($query);
        $stmt->bindValue(':id', $sessionId, PDO::PARAM_INT);
        $stmt->execute();
        $res = $stmt->fetch(PDO::FETCH_ASSOC);
        return $res ?: null;
    }

    public function createSession(array $data): int {
        $query = "INSERT INTO api_connection_sessions (connection_id, session_identifier, protocol, client_name, remote_ip, user_agent, status, metadata_json)
                  VALUES (:connection_id, :session_identifier, :protocol, :client_name, :remote_ip, :user_agent, :status, :metadata_json)";
        $stmt = $this->conn->prepare($query);
        $stmt->bindValue(':connection_id', $data['connection_id'], PDO::PARAM_INT);
        $stmt->bindValue(':session_identifier', $data['session_identifier']);
        $stmt->bindValue(':protocol', $data['protocol'] ?? 'sse');
        $stmt->bindValue(':client_name', $data['client_name'] ?? null);
        $stmt->bindValue(':remote_ip', $data['remote_ip'] ?? null);
        $stmt->bindValue(':user_agent', $data['user_agent'] ?? null);
        $stmt->bindValue(':status', $data['status'] ?? 'active');
        $stmt->bindValue(':metadata_json', !empty($data['metadata_json']) ? (is_string($data['metadata_json']) ? $data['metadata_json'] : json_encode($data['metadata_json'])) : null);
        $stmt->execute();
        return (int)$this->conn->lastInsertId();
    }

    public function updateSessionLastSeen(int $sessionId): bool {
        $query = "UPDATE api_connection_sessions SET last_seen_at = CURRENT_TIMESTAMP WHERE id = :id";
        $stmt = $this->conn->prepare($query);
        $stmt->bindValue(':id', $sessionId, PDO::PARAM_INT);
        return $stmt->execute();
    }

    public function closeSession(int $sessionId, string $status = 'closed'): bool {
        $query = "UPDATE api_connection_sessions 
                  SET status = :status, disconnected_at = CURRENT_TIMESTAMP 
                  WHERE id = :id";
        $stmt = $this->conn->prepare($query);
        $stmt->bindValue(':id', $sessionId, PDO::PARAM_INT);
        $stmt->bindValue(':status', $status);
        return $stmt->execute();
    }

    public function revokeSession(int $sessionId): bool {
        return $this->closeSession($sessionId, 'revoked');
    }
}
?>
