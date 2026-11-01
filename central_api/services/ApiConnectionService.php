<?php
// central_api/services/ApiConnectionService.php

require_once __DIR__ . '/../repositories/ApiConnectionRepository.php';
require_once __DIR__ . '/ActivityLogger.php';

class ApiConnectionService {
    private ApiConnectionRepository $repository;
    private ?ActivityLogger $logger;

    public function __construct(ApiConnectionRepository $repository, ?ActivityLogger $logger = null) {
        $this->repository = $repository;
        $this->logger = $logger;
    }

    /**
     * Generate secure API Key
     * Format: pch_<random 32 bytes hex>
     */
    public function generateApiKey(): array {
        $rawBytes = random_bytes(24);
        $secret = 'pch_' . bin2hex($rawBytes);
        $keyPrefix = substr($secret, 0, 10) . '...';
        $keyHash = hash('sha256', $secret);

        return [
            'secret' => $secret,
            'key_prefix' => $keyPrefix,
            'key_hash' => $keyHash
        ];
    }

    public function listConnections(?string $status = null, ?string $type = null): array {
        return $this->repository->findAll($status, $type);
    }

    public function getConnection(int $id): ?array {
        return $this->repository->findById($id);
    }

    public function createConnection(array $params, ?int $userId = null, ?string $username = null): array {
        if (empty($params['name'])) {
            throw new InvalidArgumentException("نام اتصال الزامی است.");
        }

        $allowedTypes = ['mcp', 'ai', 'internal_api', 'woocommerce', 'telegram', 'local_agent', 'partner', 'other'];
        $type = $params['type'] ?? 'other';
        if (!in_array($type, $allowedTypes, true)) {
            $type = 'other';
        }

        $keyInfo = $this->generateApiKey();

        $data = [
            'name' => trim($params['name']),
            'type' => $type,
            'description' => !empty($params['description']) ? trim($params['description']) : null,
            'status' => 'active',
            'key_prefix' => $keyInfo['key_prefix'],
            'key_hash' => $keyInfo['key_hash'],
            'expires_at' => !empty($params['expires_at']) ? $params['expires_at'] : null,
            'created_by' => $userId,
            'metadata_json' => !empty($params['metadata_json']) ? $params['metadata_json'] : null
        ];

        $connectionId = $this->repository->create($data);

        if ($this->logger) {
            $this->logger->log(
                'connection_created',
                "اتصال جدید ایجاد شد: ID {$connectionId} - نام: {$data['name']} - نوع: {$data['type']}",
                $username,
                $userId
            );
        }

        return [
            'id' => $connectionId,
            'name' => $data['name'],
            'type' => $data['type'],
            'key_prefix' => $keyInfo['key_prefix'],
            'secret' => $keyInfo['secret'] // Shown only ONCE upon creation
        ];
    }

    public function updateConnection(int $id, array $params, ?int $userId = null, ?string $username = null): bool {
        $existing = $this->repository->findById($id);
        if (!$existing) {
            throw new RuntimeException("اتصال مورد نظر یافت نشد.");
        }

        $allowedTypes = ['mcp', 'ai', 'internal_api', 'woocommerce', 'telegram', 'local_agent', 'partner', 'other'];
        $type = $params['type'] ?? $existing['type'];
        if (!in_array($type, $allowedTypes, true)) {
            $type = $existing['type'];
        }

        $data = [
            'name' => !empty($params['name']) ? trim($params['name']) : $existing['name'],
            'type' => $type,
            'description' => isset($params['description']) ? trim($params['description']) : $existing['description'],
            'expires_at' => array_key_exists('expires_at', $params) ? $params['expires_at'] : $existing['expires_at'],
            'metadata_json' => array_key_exists('metadata_json', $params) ? $params['metadata_json'] : $existing['metadata_json']
        ];

        $success = $this->repository->updateMetadata($id, $data);

        if ($success && $this->logger) {
            $this->logger->log(
                'connection_updated',
                "اطلاعات متادیتای اتصال بروزرسانی شد: ID {$id}",
                $username,
                $userId
            );
        }

        return $success;
    }

    public function rotateKey(int $id, ?int $userId = null, ?string $username = null): array {
        $existing = $this->repository->findById($id);
        if (!$existing) {
            throw new RuntimeException("اتصال مورد نظر یافت نشد.");
        }

        $keyInfo = $this->generateApiKey();
        $this->repository->updateKey($id, $keyInfo['key_prefix'], $keyInfo['key_hash']);

        if ($this->logger) {
            $this->logger->log(
                'connection_key_rotated',
                "کلید اتصال چرخش یافت (Rotate): ID {$id} - پیشوند جدید: {$keyInfo['key_prefix']}",
                $username,
                $userId
            );
        }

        return [
            'id' => $id,
            'key_prefix' => $keyInfo['key_prefix'],
            'secret' => $keyInfo['secret'] // Shown only ONCE upon rotation
        ];
    }

    public function setStatus(int $id, string $status, ?int $userId = null, ?string $username = null): bool {
        if (!in_array($status, ['active', 'disabled', 'revoked'], true)) {
            throw new InvalidArgumentException("وضعیت نامعتبر است.");
        }

        $existing = $this->repository->findById($id);
        if (!$existing) {
            throw new RuntimeException("اتصال مورد نظر یافت نشد.");
        }

        $success = $this->repository->setStatus($id, $status);

        if ($success && $this->logger) {
            $action = 'connection_' . ($status === 'active' ? 'enabled' : ($status === 'disabled' ? 'disabled' : 'revoked'));
            $this->logger->log(
                $action,
                "وضعیت اتصال تغییر یافت: ID {$id} به {$status}",
                $username,
                $userId
            );
        }

        return $success;
    }

    // Sessions management
    public function getSessions(int $connectionId): array {
        return $this->repository->findSessionsByConnectionId($connectionId);
    }

    public function createSession(int $connectionId, array $sessionData): int {
        $sessionData['connection_id'] = $connectionId;
        if (empty($sessionData['session_identifier'])) {
            $sessionData['session_identifier'] = bin2hex(random_bytes(16));
        }
        return $this->repository->createSession($sessionData);
    }

    public function updateSessionActivity(int $sessionId): bool {
        return $this->repository->updateSessionLastSeen($sessionId);
    }

    public function revokeSession(int $sessionId, ?int $userId = null, ?string $username = null): bool {
        $success = $this->repository->revokeSession($sessionId);
        if ($success && $this->logger) {
            $this->logger->log(
                'session_revoked',
                "سشن اتصال باطل شد: Session ID {$sessionId}",
                $username,
                $userId
            );
        }
        return $success;
    }
}
?>
