<?php
// repositories/EventRepository.php

class EventRepository {
    private PDO $conn;

    public function __construct($db) {
        $this->conn = $db;
    }

    /**
     * Finds the latest snapshot for a specific document.
     * PRIMARY lookup: by document_code (internal PK sent by local agent).
     * FALLBACK lookup: by invoice_number (user-facing fshom), used when the agent
     *   sends the user-facing number instead of the internal Code.
     * document_type acts as namespace to prevent cross-document collisions.
     */
    public function findSnapshot(int $documentCode, string $documentType): ?stdClass {
        // Primary lookup by internal document_code
        $query = "SELECT snapshot_data FROM accounting_document_snapshots
                  WHERE document_code = :document_code AND document_type = :document_type
                  ORDER BY last_updated_at DESC
                  LIMIT 1";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':document_code', $documentCode);
        $stmt->bindParam(':document_type', $documentType);
        $stmt->execute();
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($result) {
            return json_decode($result['snapshot_data']);
        }

        // Fallback lookup by invoice_number (user-facing fshom)
        // Only used if document_code lookup returned nothing.
        $query2 = "SELECT snapshot_data FROM accounting_document_snapshots
                   WHERE invoice_number = :invoice_number AND document_type = :document_type
                   ORDER BY last_updated_at DESC
                   LIMIT 1";
        $stmt2 = $this->conn->prepare($query2);
        $stmt2->bindParam(':invoice_number', $documentCode);
        $stmt2->bindParam(':document_type', $documentType);
        $stmt2->execute();
        $result2 = $stmt2->fetch(PDO::FETCH_ASSOC);
        return $result2 ? json_decode($result2['snapshot_data']) : null;
    }

    /**
     * Saves a new snapshot or updates the existing one for a given document code and type.
     * Also stores the invoice_number (user-facing fshom) if it differs from document_code,
     * so future lookups can find this snapshot via either identifier.
     * Requires a UNIQUE index on (document_code, document_type) to work correctly.
     */
    public function saveSnapshot(int $documentCode, string $documentType, $snapshotData, ?int $invoiceNumber = null): bool {
        $jsonData = is_string($snapshotData) ? $snapshotData : json_encode($snapshotData);

        // Store invoice_number only if it genuinely differs from document_code
        $invNum = ($invoiceNumber !== null && $invoiceNumber !== $documentCode) ? $invoiceNumber : null;

        $query = "INSERT INTO accounting_document_snapshots (document_code, document_type, snapshot_data, invoice_number)
                  VALUES (:document_code, :document_type, :snapshot_data, :invoice_number)
                  ON DUPLICATE KEY UPDATE 
                    snapshot_data = VALUES(snapshot_data), 
                    invoice_number = COALESCE(VALUES(invoice_number), invoice_number),
                    last_updated_at = NOW()";

        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':document_code', $documentCode);
        $stmt->bindParam(':document_type', $documentType);
        $stmt->bindParam(':snapshot_data', $jsonData);
        $stmt->bindParam(':invoice_number', $invNum);

        return $stmt->execute();
    }
}
?>
