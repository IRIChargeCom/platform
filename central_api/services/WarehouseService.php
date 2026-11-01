<?php
/**
 * WarehouseService
 * 
 * لایه منطق کسب‌وکار برای مدیریت انبارها.
 */
require_once __DIR__ . '/../repositories/WarehouseRepository.php';

class WarehouseService {
    private WarehouseRepository $warehouseRepository;

    public function __construct($db) {
        $this->warehouseRepository = new WarehouseRepository($db);
    }

    /**
     * تمام انبارهای متصل به سیستم حسابداری را برمی‌گرداند.
     * @return array لیستی از انبارها.
     */
    public function getLinkedToAccountingWarehouses(): array {
        return $this->warehouseRepository->findAllLinkedToAccounting();
    }

    public function getAllWarehouses() {
        return $this->warehouseRepository->findAll();
    }

    public function getWarehouseById(int $id) {
        return $this->warehouseRepository->findById($id);
    }

    public function createWarehouse(string $name, bool $is_linked) {
        // میتوان منطق جلوگیری از نام تکراری را اینجا اضافه کرد
        return $this->warehouseRepository->create($name, $is_linked);
    }

    public function updateWarehouse(int $id, string $name, bool $is_linked) {
        return $this->warehouseRepository->update($id, $name, $is_linked);
    }

    public function deleteWarehouse(int $id) {
        return $this->warehouseRepository->delete($id);
    }
}
?>