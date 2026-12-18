<?php
/**
 * PrintSettingsService
 *
 * لایه منطق کسب‌وکار برای مدیریت تنظیمات چاپ، وضعیت مامور محلی و ثبت چاپ تستی.
 */
require_once __DIR__ . '/../repositories/PrintSettingsRepository.php';
require_once __DIR__ . '/../repositories/OrderPrintQueueRepository.php';

class PrintSettingsService
{
    private PrintSettingsRepository $settingsRepo;
    private OrderPrintQueueRepository $queueRepo;

    public function __construct(PDO $db)
    {
        $this->settingsRepo = new PrintSettingsRepository($db);
        $this->queueRepo = new OrderPrintQueueRepository($db);
    }

    public function getUnifiedSettings(): array
    {
        return [
            'print_settings' => $this->settingsRepo->getPrintSettings(),
            'label_settings' => $this->settingsRepo->getLabelPrintSettings(),
            'agent_status'   => $this->settingsRepo->getAgentHeartbeatStatus(),
        ];
    }

    public function saveUnifiedSettings(array $input): array
    {
        $printInput = is_array($input['print_settings'] ?? null) ? $input['print_settings'] : $input;
        $savedPrint = $this->settingsRepo->savePrintSettings($printInput);

        if (is_array($input['label_settings'] ?? null)) {
            $savedLabel = $this->settingsRepo->saveLabelPrintSettings($input['label_settings']);
        } else {
            $savedLabel = $this->settingsRepo->getLabelPrintSettings();
        }

        return [
            'print_settings' => $savedPrint,
            'label_settings' => $savedLabel,
            'agent_status'   => $this->settingsRepo->getAgentHeartbeatStatus(),
        ];
    }

    public function enqueueTestPrint(array $actor = []): array
    {
        $orderId = 'TEST-' . date('His');
        $sampleSku = 'TST-10-10-42';
        $actorLabel = trim((string)($actor['username'] ?? 'اپراتور'));

        $queueId = $this->queueRepo->enqueueOrderReceipt([
            'order_id'           => $orderId,
            'snapp_order_number' => $orderId,
            'channel_name'       => 'تست تنظیمات چاپ',
            'buyer_name'         => "آزمایش چاپ ({$actorLabel})",
            'buyer_phone'        => '09120000000',
            'delivery_type'      => 'EXPRESS',
            'is_express'         => 1,
            'is_manual'          => 1,
            'order_date'         => date('Y-m-d H:i:s'),
            'items' => [
                [
                    'sku'          => $sampleSku,
                    'product_name' => 'کتونی تست چاپ ۵۷mm پاچین',
                    'color_name'   => 'مشکی',
                    'size'         => '42',
                    'quantity'     => 1,
                ],
            ],
            'unit_barcodes' => [
                [
                    'unit_id'       => 0,
                    'barcode'       => 'U-999001',
                    'sku'           => $sampleSku,
                    'product_name'  => 'کتونی تست چاپ ۵۷mm پاچین | مشکی | سایز 42',
                    'size'          => '42',
                    'counter_label' => '1/1',
                    'order_number'  => $orderId,
                    'customer_name' => "آزمایش چاپ ({$actorLabel})",
                ],
            ],
        ]);

        if ($queueId <= 0) {
            throw new RuntimeException('خطا در ثبت تست چاپ در صف پرینتر.');
        }

        return [
            'queue_id'   => $queueId,
            'order_id'   => $orderId,
            'is_manual'  => true,
        ];
    }
}
