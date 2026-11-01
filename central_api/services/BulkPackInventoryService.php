<?php
/**
 * BulkPackInventoryService - منطق بسته‌بندی و فروش تک/عمده از بسته
 */
require_once __DIR__ . '/../repositories/BulkPackInventoryRepository.php';
require_once __DIR__ . '/../repositories/BulkProductRepository.php';
require_once __DIR__ . '/../models/BulkPackInventory.php';

class BulkPackInventoryService {
    private PDO $db;
    private BulkPackInventoryRepository $packRepo;
    private BulkProductRepository $bulkProductRepo;

    public function __construct($db) {
        $this->db = $db;
        $this->packRepo = new BulkPackInventoryRepository($db);
        $this->bulkProductRepo = new BulkProductRepository($db);
    }

    public function listPacks(int $bulk_product_id, ?int $warehouse_id = null): array {
        return $this->packRepo->listByBulkProductId($bulk_product_id, $warehouse_id);
    }

    public function getPackById(int $pack_id): ?array {
        return $this->packRepo->findById($pack_id);
    }

    /**
     * افزودن یک یا چند بسته با همان سایز
     */
    public function addPacks(int $bulk_product_id, int $pack_size, int $number_of_packs = 1, ?int $warehouse_id = null): array {
        $bulk = $this->bulkProductRepo->findById($bulk_product_id);
        if (!$bulk) {
            return ['success' => false, 'error' => 'محصول عمده یافت نشد.'];
        }
        if ($pack_size < 1 || $number_of_packs < 1) {
            return ['success' => false, 'error' => 'pack_size و number_of_packs باید مثبت باشند.'];
        }

        $added = 0;
        for ($i = 0; $i < $number_of_packs; $i++) {
            $pack = new BulkPackInventory();
            $pack->bulk_product_id = $bulk_product_id;
            $pack->pack_size = $pack_size;
            $pack->current_count = $pack_size;
            $pack->warehouse_id = $warehouse_id;
            if ($this->packRepo->add($pack)) {
                $added++;
            }
        }
        return ['success' => true, 'added' => $added];
    }

    /**
     * فروش تک: کم کردن از یک بسته مشخص (برای انتخاب کاربر از کدام بسته برداشته شود)
     */
    public function sellSingleFromPack(int $pack_id, int $quantity = 1): array {
        $pack = $this->packRepo->findById($pack_id);
        if (!$pack) {
            return ['success' => false, 'error' => 'بسته یافت نشد.'];
        }
        if ($quantity < 1) {
            return ['success' => false, 'error' => 'quantity باید مثبت باشد.'];
        }
        if ((int)$pack['current_count'] < $quantity) {
            return ['success' => false, 'error' => 'تعداد موجود در این بسته کافی نیست.'];
        }

        $ok = $this->packRepo->decrementPack($pack_id, $quantity);
        if (!$ok) {
            return ['success' => false, 'error' => 'خطا در کم کردن موجودی.'];
        }
        $newCount = (int)$pack['current_count'] - $quantity;
        return ['success' => true, 'pack_id' => $pack_id, 'previous_count' => (int)$pack['current_count'], 'new_count' => $newCount];
    }

    /**
     * فروش بسته کامل: حذف یک بسته (یک واحد از لیست بسته‌ها)
     */
    public function sellFullPack(int $pack_id): array {
        $pack = $this->packRepo->findById($pack_id);
        if (!$pack) {
            return ['success' => false, 'error' => 'بسته یافت نشد.'];
        }
        $pack_size = (int)$pack['pack_size'];
        $current = (int)$pack['current_count'];
        if ($current < $pack_size) {
            return ['success' => false, 'error' => 'این بسته ناقص است؛ برای فروش بسته کامل از بسته پر استفاده کنید.'];
        }

        $ok = $this->packRepo->removePackOrZero($pack_id, true);
        if (!$ok) {
            return ['success' => false, 'error' => 'خطا در ثبت فروش بسته.'];
        }
        return ['success' => true, 'pack_id' => $pack_id, 'quantity_sold' => $pack_size];
    }

    public function totalUnits(int $bulk_product_id, ?int $warehouse_id = null): int {
        return $this->packRepo->totalUnitsByBulkProductId($bulk_product_id, $warehouse_id);
    }
}
?>
