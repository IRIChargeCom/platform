<?php
/**
 * CurrencyRepository — لایه دسترسی دیتابیس برای جدول currencies
 */
class CurrencyRepository {
    private PDO $conn;

    public function __construct(PDO $pdo) {
        $this->conn = $pdo;
    }

    /**
     * لیست تمام ارزها
     */
    public function findAll(): array {
        $stmt = $this->conn->query("SELECT code, exchange_rate, last_updated FROM currencies ORDER BY code");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * یافتن ارز با کد
     */
    public function findByCode(string $code): ?array {
        $stmt = $this->conn->prepare("SELECT * FROM currencies WHERE code = :code LIMIT 1");
        $stmt->execute([':code' => $code]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * آپدیت نرخ ارز
     * @return bool true اگر ردیفی آپدیت شد
     */
    public function updateRate(string $code, float $rate): bool {
        $stmt = $this->conn->prepare("
            UPDATE currencies SET exchange_rate = :rate, last_updated = NOW() 
            WHERE code = :code
        ");
        $stmt->execute([':rate' => $rate, ':code' => $code]);
        return $stmt->rowCount() > 0;
    }

    /**
     * ایجاد ارز جدید (اگر هنوز وجود نداشت)
     */
    public function create(string $code, float $rate): bool {
        $stmt = $this->conn->prepare("
            INSERT INTO currencies (code, exchange_rate, last_updated) VALUES (:code, :rate, NOW())
        ");
        return $stmt->execute([':code' => $code, ':rate' => $rate]);
    }
}
