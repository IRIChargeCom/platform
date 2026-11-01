<?php
/**
 * کلاس مدل برای نمایش یک سفارش در سیستم
 */
class Order {
    public string $id;
    public int $channel_id;
    public ?int $customer_id;
    public string $order_date;
    public float $total_amount;
    public string $current_status;
    public ?int $accounting_document_code = null;
    public ?int $accounting_document_number = null;
    public ?string $accounting_document_type = null;
    public ?string $snapp_order_number = null;
    public ?string $snapp_buyer_name = null;
    public ?string $snapp_delivery_type = null;
}
?>