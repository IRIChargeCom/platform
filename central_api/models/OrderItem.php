<?php
/**
 * کلاس مدل برای نمایش یک آیتم در سفارش
 */
class OrderItem {
    public int $id;
    public string $order_id;
    public string $sku;
    public int $quantity;
    public float $price_per_item;
    public float $total_cost;
}
?>