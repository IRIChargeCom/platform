<?php
/**
 * CurrencyService — منطق کسب‌وکار نرخ ارز + تریگر خودکار قیمت‌گذاری
 * 
 * از CurrencyRepository برای دسترسی DB و PackPricingService برای تریگر قیمت استفاده می‌کند.
 */
require_once __DIR__ . '/../repositories/CurrencyRepository.php';

class CurrencyService {
    private PDO $conn;
    private CurrencyRepository $repo;

    /**
     * پشتیبانی از هر دو حالت: inject PDO یا ساخت خودکار از Database
     */
    public function __construct(?PDO $pdo = null) {
        if ($pdo) {
            $this->conn = $pdo;
        } else {
            require_once __DIR__ . '/../config/Database.php';
            $database = new Database();
            $this->conn = $database->getConnection();
        }
        $this->repo = new CurrencyRepository($this->conn);
    }

    /**
     * لیست تمام ارزها
     */
    public function listAll(): array {
        return $this->repo->findAll();
    }

    /**
     * Get all currencies (backward compatible alias)
     */
    public function getAll(): array {
        return $this->repo->findAll();
    }

    /**
     * Get exchange rate for a currency
     */
    public function getRate(string $code): float {
        if ($code === 'IRR' || $code === 'TOMAN') return 1;
        $row = $this->repo->findByCode($code);
        return $row ? (float)$row['exchange_rate'] : 0;
    }

    /**
     * آپدیت نرخ ارز (بدون تریگر — سازگار با کد قدیمی)
     */
    public function updateRate(string $code, float $rate): bool {
        $updated = $this->repo->updateRate($code, $rate);
        if (!$updated) {
            return $this->repo->create($code, $rate);
        }
        return true;
    }

    /**
     * آپدیت نرخ ارز + تریگر محاسبه مجدد قیمت بسته‌ها (برای Currency Dashboard)
     * 
     * @param string $code  کد ارز
     * @param float  $rate  نرخ جدید تومان
     * @param bool   $applyDownward  کاهش قیمت برای موجودی‌های قبلی اعمال شود؟
     * @return array نتیجه شامل تعداد بسته‌های آپدیت‌شده
     */
    public function updateRateAndReprice(string $code, float $rate, bool $applyDownward = false): array {
        if (empty($code) || $rate <= 0) {
            throw new InvalidArgumentException('کد ارز و نرخ تبدیل الزامی است.');
        }

        // آپدیت نرخ
        $this->updateRate($code, $rate);

        // تریگر هوشمند: محاسبه مجدد قیمت تمام بسته‌ها
        $pricingResult = ['updated' => 0, 'queued' => 0];
        try {
            require_once __DIR__ . '/PackPricingService.php';
            $pricingService = new PackPricingService($this->conn);
            $pricingResult = $pricingService->recalculateByCurrency($code, $applyDownward);
            error_log("[CurrencyService] Rate updated: {$code}={$rate}. Packs repriced: {$pricingResult['updated']}, Queued: {$pricingResult['queued']}");
        } catch (Exception $e) {
            error_log("[CurrencyService] Pricing recalc warning: " . $e->getMessage());
        }

        return [
            'code'           => $code,
            'new_rate'       => $rate,
            'packs_repriced' => $pricingResult['updated'],
            'packs_queued'   => $pricingResult['queued'],
        ];
    }
}
