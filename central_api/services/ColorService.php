<?php
// services/ColorService.php

require_once __DIR__ . '/../repositories/ColorRepository.php';
require_once __DIR__ . '/../models/Color.php';

class ColorService {
    private ColorRepository $colorRepository;

    public function __construct($db) {
        $this->colorRepository = new ColorRepository($db);
    }

    /**
     * تمام رنگ‌ها را برمی‌گرداند
     * @return array
     */
    public function getAllColors(string $search = '', int $limit = 10, int $offset = 0): array {
        $data = $this->colorRepository->findAll($search, $limit, $offset);
        $total = $this->colorRepository->countAll($search);

        return [
            'data' => $data,
            'total' => $total
        ];
    }

    /**
     * یک رنگ خاص را با شناسه آن برمی‌گرداند
     * @param int $id
     * @return Color|null
     */
    public function getColorById(int $id): ?Color {
        return $this->colorRepository->findById($id);
    }

    /**
     * یک رنگ را با کد آن پیدا می‌کند
     * @param int $code
     * @return Color|null
     */
    public function findColorByCode(int $code): ?Color {
        return $this->colorRepository->findByCode($code);
    }

    /**
     * یک رنگ جدید ایجاد می‌کند، به شرطی که نام و کد تکراری نباشد
     * @param Color $color
     * @return array|Color
     */
    public function createColor(Color $color): array|Color {
        if ($this->colorRepository->findByName($color->name)) {
            return ["error" => "رنگی با این نام از قبل وجود دارد."];
        }
        
        // اگر کد صفر یا منفی بود، خودکار تولید کن
        if ($color->code <= 0) {
            $color->code = $this->colorRepository->getMaxCode() + 1;
        } else {
            // اگر کد دستی وارد شده، چک کن تکراری نباشد
            if ($this->colorRepository->findByCode($color->code)) {
                return ["error" => "رنگی با این کد از قبل وجود دارد."];
            }
        }
        
        return $this->colorRepository->create($color);
    }

    /**
     * یک رنگ موجود را به‌روزرسانی می‌کند
     * @param int $id
     * @param stdClass $data
     * @return bool
     */
    public function updateColor(int $id, stdClass $data): bool {
        $color = new Color();
        $color->id = $id;
        $color->name = $data->name;
        $color->code = $data->code;
        return $this->colorRepository->update($color);
    }

    /**
     * یک رنگ را با شناسه آن حذف می‌کند
     * @param int $id
     * @return bool
     */
    public function deleteColor(int $id): bool {
        return $this->colorRepository->delete($id);
    }
}
?>