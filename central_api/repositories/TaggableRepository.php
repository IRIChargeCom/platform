<?php
class TaggableRepository {
    private PDO $conn;
    public function __construct($db) { $this->conn = $db; }

    public function findTagsByTaggable(string $taggable_type, string $taggable_id): array {
        $query = "SELECT t.id, t.name 
                  FROM tags t
                  JOIN taggables tbl ON t.id = tbl.tag_id
                  WHERE tbl.taggable_type = :taggable_type 
                  AND tbl.taggable_id = :taggable_id";
        $stmt = $this->conn->prepare($query);
        $stmt->execute([
            ':taggable_type' => $taggable_type,
            ':taggable_id' => $taggable_id
        ]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function syncTags(string $taggable_type, string $taggable_id, array $tag_ids): bool {
        $this->conn->beginTransaction();
        try {
            $stmt_delete = $this->conn->prepare("DELETE FROM taggables WHERE taggable_id = :taggable_id AND taggable_type = :taggable_type");
            $stmt_delete->execute([':taggable_id' => $taggable_id, ':taggable_type' => $taggable_type]);

            if (!empty($tag_ids)) {
                $stmt_insert = $this->conn->prepare("INSERT INTO taggables (tag_id, taggable_id, taggable_type) VALUES (:tag_id, :taggable_id, :taggable_type)");
                foreach ($tag_ids as $tag_id) {
                    $stmt_insert->execute([':tag_id' => (int)$tag_id, ':taggable_id' => $taggable_id, ':taggable_type' => $taggable_type]);
                }
            }
            $this->conn->commit();
            return true;
        } catch (Exception $e) {
            $this->conn->rollBack();
            return false;
        }
    }
}
?>