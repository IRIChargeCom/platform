<?php
// central_api/repositories/TelegramPostRepository.php

class TelegramPostRepository {
    private PDO $db;

    public function __construct(PDO $db) {
        $this->db = $db;
    }

    public function save(string $sku, int $channelId, int $messageId, bool $hasMedia = false, string $messengerType = 'telegram') {
        $stmt = $this->db->prepare("INSERT INTO telegram_posts (product_sku, channel_id, message_id, has_media, messenger_type) VALUES (:sku, :cid, :mid, :has_media, :mtype)");
        $stmt->execute([
            'sku' => $sku, 
            'cid' => $channelId, 
            'mid' => $messageId,
            'has_media' => $hasMedia ? 1 : 0,
            'mtype' => $messengerType
        ]);
    }

    public function findBySku(string $sku): array {
        $stmt = $this->db->prepare("SELECT * FROM telegram_posts WHERE product_sku = :sku");
        $stmt->execute(['sku' => $sku]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function findBySkuAndChannel(string $sku, int $channelId) {
        $stmt = $this->db->prepare("SELECT * FROM telegram_posts WHERE product_sku = :sku AND channel_id = :cid");
        $stmt->execute(['sku' => $sku, 'cid' => $channelId]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public function findChannelChatId(int $channelId): ?string {
        $stmt = $this->db->prepare("SELECT chat_id FROM telegram_channels WHERE id = :id");
        $stmt->execute(['id' => $channelId]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        return $result ? $result['chat_id'] : null;
    }

    public function delete(int $id): bool {
        $stmt = $this->db->prepare("DELETE FROM telegram_posts WHERE id = :id");
        return $stmt->execute(['id' => $id]);
    }

    public function deleteBySku(string $sku): bool {
        $stmt = $this->db->prepare("DELETE FROM telegram_posts WHERE product_sku = :sku");
        return $stmt->execute(['sku' => $sku]);
    }
}
?>