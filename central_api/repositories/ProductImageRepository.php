<?php
// repositories/ProductImageRepository.php

class ProductImageRepository {
    private PDO $conn;

    public function __construct($db) {
        $this->conn = $db;
    }

    /**
     * Replaces all images for a given SKU with a new set of images.
     * This is done within a transaction to ensure data integrity.
     *
     * @param string $sku The product SKU.
     * @param array $images An array of image objects from the WooCommerce webhook.
     *                     Each object should have 'src' and 'position' keys.
     * @return bool True on success, false on failure.
     */
    public function syncImages(string $sku, array $images): bool {
        $this->conn->beginTransaction();
        try {
            // 1. Delete all existing images for this SKU
            $deleteQuery = "DELETE FROM product_images WHERE sku = :sku";
            $deleteStmt = $this->conn->prepare($deleteQuery);
            $deleteStmt->bindParam(':sku', $sku);
            $deleteStmt->execute();

            // 2. Insert the new images
            $insertQuery = "INSERT INTO product_images (sku, image_url, sort_order) VALUES (:sku, :image_url, :sort_order)";
            $insertStmt = $this->conn->prepare($insertQuery);

            foreach ($images as $image) {
                $insertStmt->bindParam(':sku', $sku);
                $insertStmt->bindParam(':image_url', $image['src']);
                $insertStmt->bindParam(':sort_order', $image['position'], PDO::PARAM_INT);
                $insertStmt->execute();
            }

            $this->conn->commit();
            return true;

        } catch (Exception $e) {
            $this->conn->rollBack();
            // Optionally log the error message
            error_log("Error in ProductImageRepository::syncImages for SKU {$sku}: " . $e->getMessage());
            return false;
        }
    }

    public function getFirstImage(string $sku): ?string {
        $query = "SELECT image_url FROM product_images WHERE sku = :sku ORDER BY sort_order ASC LIMIT 1";
        $stmt = $this->conn->prepare($query);
        $stmt->execute(['sku' => $sku]);
        return $stmt->fetchColumn() ?: null;
    }

    public function getImages(string $sku, int $limit = 4): array {
        $query = "SELECT image_url FROM product_images WHERE sku = :sku ORDER BY sort_order ASC LIMIT :limit";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':sku', $sku);
        $stmt->bindParam(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }
}
