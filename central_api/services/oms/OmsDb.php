<?php
/**
 * Database transaction, savepoint nesting, deadlock retry, and deterministic lock helpers
 * for Pachin OMS/WMS services (MariaDB 10.4+ InnoDB).
 */

require_once __DIR__ . '/OmsExceptions.php';

class OmsDb
{
    public const SANDBOX_DB_NAME = 'dafeir_oms_sandbox';
    private static int $savepointSeq = 0;

    public static function isSandbox(?PDO $db = null): bool
    {
        if (defined('OMS_SANDBOX_ACTIVE') && OMS_SANDBOX_ACTIVE === true) {
            return true;
        }
        if ($db !== null) {
            try {
                if ((string) $db->query('SELECT DATABASE()')->fetchColumn() === self::SANDBOX_DB_NAME) {
                    return true;
                }
            } catch (Throwable $ignore) {
            }
        }
        return false;
    }

    /**
     * Execute $callback inside a transaction (or savepoint if already inside a transaction).
     * Automatically retries on InnoDB deadlock (1213) or lock wait timeout (1205) when owning
     * the outermost transaction.
     */
    public static function transactional(PDO $db, callable $callback, int $maxRetries = 3)
    {
        if ($db->inTransaction()) {
            $sp = 'oms_sp_' . (++self::$savepointSeq);
            $db->exec("SAVEPOINT {$sp}");
            try {
                $result = $callback($db);
                $db->exec("RELEASE SAVEPOINT {$sp}");
                return $result;
            } catch (Throwable $e) {
                if ($db->inTransaction()) {
                    try {
                        $db->exec("ROLLBACK TO SAVEPOINT {$sp}");
                    } catch (Throwable $ignore) {
                    }
                }
                throw $e;
            }
        }

        $attempt = 0;
        while (true) {
            $attempt++;
            $db->beginTransaction();
            try {
                $result = $callback($db);
                if ($db->inTransaction()) {
                    $db->commit();
                }
                return $result;
            } catch (PDOException $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                if ($attempt < $maxRetries && self::isRetryableLockException($e)) {
                    usleep(20000 * $attempt);
                    continue;
                }
                throw $e;
            } catch (Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                throw $e;
            }
        }
    }

    /**
     * Deterministically lock variant rows and their oms_stock_balances rows in sorted order
     * (sku ASC, location_id ASC) to prevent InnoDB deadlocks across concurrent workers.
     *
     * Locking product_variants(sku) FOR UPDATE before inserting missing oms_stock_balances rows
     * avoids InnoDB REPEATABLE-READ INSERT-IGNORE + FOR UPDATE gap-lock deadlocks.
     *
     * @param string[] $skus
     * @param int[]    $locationIds
     * @return array<string, array<int, array{sku:string,location_id:int,on_hand:int,stock_version:int}>>
     */
    public static function lockSkusAndBalances(PDO $db, array $skus, array $locationIds): array
    {
        $cleanSkus = array_values(array_unique(array_filter(array_map('trim', $skus), static fn(string $s): bool => $s !== '')));
        sort($cleanSkus, SORT_STRING);

        $cleanLocs = array_values(array_unique(array_filter(array_map('intval', $locationIds), static fn(int $id): bool => $id > 0)));
        sort($cleanLocs, SORT_NUMERIC);

        if (empty($cleanSkus)) {
            throw new OmsValidationException('At least one SKU is required for balance locking.');
        }

        $skuPlaceholders = implode(',', array_fill(0, count($cleanSkus), '?'));
        $pvStmt = $db->prepare("SELECT sku FROM product_variants WHERE sku IN ({$skuPlaceholders}) ORDER BY sku ASC FOR UPDATE");
        $pvStmt->execute($cleanSkus);
        $lockedSkus = $pvStmt->fetchAll(PDO::FETCH_COLUMN);

        if (count($lockedSkus) !== count($cleanSkus)) {
            $missing = array_values(array_diff($cleanSkus, $lockedSkus));
            throw new OmsNotFoundException('SKU(s) not found in product_variants: ' . implode(', ', $missing), ['missing_skus' => $missing]);
        }

        $balances = [];
        foreach ($cleanSkus as $sku) {
            $balances[$sku] = [];
        }

        if (empty($cleanLocs)) {
            return $balances;
        }

        // Ensure zero balance rows exist in deterministic sorted order while holding the parent variant lock.
        $insertStmt = $db->prepare(
            "INSERT IGNORE INTO oms_stock_balances (sku, location_id, on_hand, stock_version) VALUES (:sku, :loc_id, 0, 1)"
        );
        foreach ($cleanSkus as $sku) {
            foreach ($cleanLocs as $locId) {
                $insertStmt->execute([':sku' => $sku, ':loc_id' => $locId]);
            }
        }

        $locPlaceholders = implode(',', array_fill(0, count($cleanLocs), '?'));
        $balStmt = $db->prepare(
            "SELECT sku, location_id, on_hand, stock_version
             FROM oms_stock_balances
             WHERE sku IN ({$skuPlaceholders})
               AND location_id IN ({$locPlaceholders})
             ORDER BY sku ASC, location_id ASC
             FOR UPDATE"
        );
        $balStmt->execute(array_merge($cleanSkus, $cleanLocs));

        foreach ($balStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $balances[$row['sku']][(int) $row['location_id']] = [
                'sku' => $row['sku'],
                'location_id' => (int) $row['location_id'],
                'on_hand' => (int) $row['on_hand'],
                'stock_version' => (int) $row['stock_version'],
            ];
        }

        return $balances;
    }

    public static function isRetryableLockException(PDOException $e): bool
    {
        $sqlState = (string) $e->getCode();
        $driverCode = isset($e->errorInfo[1]) ? (int) $e->errorInfo[1] : 0;
        return $sqlState === '40001' || $driverCode === 1213 || $driverCode === 1205;
    }

    public static function isDuplicateKeyException(PDOException $e): bool
    {
        $sqlState = (string) $e->getCode();
        $driverCode = isset($e->errorInfo[1]) ? (int) $e->errorInfo[1] : 0;
        return $sqlState === '23000' && $driverCode === 1062;
    }

    public static function generateUuidV4(): string
    {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}
