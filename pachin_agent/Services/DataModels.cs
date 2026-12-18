using Newtonsoft.Json;
using System.Collections.Generic;

namespace pachin_agent.Services
{
    // --- Models for Pull Logic (Server to Local) ---

    public class TaskPayload
    {
        [JsonProperty("TaskType")]
        public string TaskType { get; set; } = string.Empty;

        [JsonProperty("sku")]
        public string Sku { get; set; } = string.Empty;

        [JsonProperty("queue_id")]
        public long? QueueId { get; set; }

        [JsonProperty("payload")]
        public Newtonsoft.Json.Linq.JObject Payload { get; set; } = new Newtonsoft.Json.Linq.JObject();
    }

    public class ProductSyncRequest
    {
        [JsonProperty("sku")]
        public string Sku { get; set; } = string.Empty;

        [JsonProperty("full_name")]
        public string FullName { get; set; } = string.Empty;

        [JsonProperty("item_code")]
        public int? ItemCode { get; set; }

        [JsonProperty("default_accounting_warehouse_id")]
        public int? DefaultAccountingWarehouseId { get; set; }

        [JsonProperty("purchase_price")]
        public decimal PurchasePrice { get; set; }

        [JsonProperty("base_selling_price")]
        public decimal BaseSellingPrice { get; set; }

        [JsonProperty("initial_stock")]
        public int Stock { get; set; }

        [JsonProperty("initial_stock_secondary")]
        public int SecondaryStock { get; set; }

        [JsonProperty("secondary_accounting_warehouse_id")]
        public int? SecondaryAccountingWarehouseId { get; set; }
    }

    public class StockAdjustmentServiceRequest
    {
        [JsonProperty("invoice_date")]
        public string? InvoiceDate { get; set; }

        [JsonProperty("sku")]
        public string Sku { get; set; } = string.Empty;

        [JsonProperty("quantity")]
        public int Quantity { get; set; }

        [JsonProperty("purchase_price")]
        public decimal PurchasePrice { get; set; }

        [JsonProperty("item_code")]
        public int? ItemCode { get; set; }

        [JsonProperty("items")]
        public List<StockAdjustmentItem>? Items { get; set; }

        [JsonProperty("primary_warehouse_id")]
        public int PrimaryWarehouseId { get; set; }

        [JsonProperty("secondary_warehouse_id")]
        public int? SecondaryWarehouseId { get; set; }

        [JsonProperty("comment")]
        public string Comment { get; set; } = string.Empty;

        [JsonProperty("adjustment_type")]
        public string AdjustmentType { get; set; } = "stock_adjustment";

        [JsonProperty("allow_secondary_consumption")]
        public bool AllowSecondaryWarehouseConsumption { get; set; }

        [JsonProperty("is_delta")]
        public bool IsDelta { get; set; }

        [JsonProperty("tcode")]
        public int? TCode { get; set; }

        [JsonProperty("maliat_percent")]
        public decimal? MaliatPercent { get; set; }
    }

    public class StockAdjustmentItem
    {
        [JsonProperty("sku")]
        public string Sku { get; set; } = string.Empty;

        [JsonProperty("quantity")]
        public int Quantity { get; set; }
        
        [JsonProperty("purchase_price")]
        public decimal PurchasePrice { get; set; }

        [JsonProperty("unit_price")]
        public decimal? UnitPrice { get; set; }

        [JsonProperty("item_code")]
        public int? ItemCode { get; set; }

        [JsonProperty("warehouse_id")]
        public int? WarehouseId { get; set; }

        [JsonProperty("comment")]
        public string? Comment { get; set; }

        [JsonProperty("maliat_percent")]
        public decimal? MaliatPercent { get; set; }
    }

    /// <summary>
    /// مدل پی‌لود رویداد «رسید خرید خرده‌فروشی» که از سرور مرکزی می‌رسد.
    /// این رویداد توسط PurchaseOrderService در events_log درج می‌شود.
    /// نوع رویداد: retail_purchase_invoice
    /// </summary>
    public class RetailPurchasePayload
    {
        [JsonProperty("purchase_order_id")]
        public int PurchaseOrderId { get; set; }

        [JsonProperty("warehouse_id")]
        public int WarehouseId { get; set; }

        [JsonProperty("supplier_name")]
        public string SupplierName { get; set; } = string.Empty;

        [JsonProperty("supplier_invoice_ref")]
        public string SupplierInvoiceRef { get; set; } = string.Empty;

        [JsonProperty("items")]
        public List<RetailPurchaseItem> Items { get; set; } = new List<RetailPurchaseItem>();
    }

    /// <summary>
    /// یک آیتم در رسید خرید خرده‌فروشی.
    /// </summary>
    public class RetailPurchaseItem
    {
        [JsonProperty("sku")]
        public string Sku { get; set; } = string.Empty;

        [JsonProperty("quantity")]
        public int Quantity { get; set; }

        [JsonProperty("unit_price")]
        public decimal UnitPrice { get; set; }
    }

    public class ProductDetail
    {
        [JsonProperty("purchase_price")]
        public decimal PurchasePrice { get; set; }
    }

    // --- Models for Push Logic (Local to Server) ---

    public class LogEntry 
    { 
        public long sqlind { get; set; } 
        public int type { get; set; } 
        public int code { get; set; } 
        public string sh { get; set; } = ""; 
        public int userno { get; set; } 
        public string datetime { get; set; } = ""; 
    }

    public class QueuedEvent 
    { 
        public int Id { get; set; } 
        public string Payload { get; set; } = ""; 
    }
    
    public class InvoiceHeader { public int Code { get; set; } public int CustomerCode { get; set; } public double InvoiceNumber { get; set; } public int Date { get; set; } public double TotalAmount { get; set; } public int WarehouseId { get; set; } public string? Status { get; set; } public string? Comment { get; set; } }
    public class InvoiceItem { public int ItemCode { get; set; } public string? SKU { get; set; } public double Quantity { get; set; } public double Price { get; set; } public string? Description { get; set; } public int WarehouseId { get; set; } }

    // Result returned only after an order proforma is created or safely found by idempotency marker.
    public class OrderProformaResult
    {
        public int DocumentCode { get; set; }
        public int DocumentNumber { get; set; }
        public bool AlreadyExisted { get; set; }
    }

    // New Model for Batch Reporting
    public class SyncStatusReport
    {
        [JsonProperty("queue_id")]
        public long? QueueId { get; set; }

        [JsonProperty("order_id")]
        public string? OrderId { get; set; }

        [JsonProperty("document_code")]
        public int? DocumentCode { get; set; }

        [JsonProperty("document_number")]
        public int? DocumentNumber { get; set; }

        [JsonProperty("sku")]
        public string Sku { get; set; } = string.Empty;

        [JsonProperty("item_code")]
        public int? ItemCode { get; set; }

        [JsonProperty("TaskType")]
        public string TaskType { get; set; } = string.Empty; // SYNCED or FAILED

        [JsonProperty("error_message")]
        public string? ErrorMessage { get; set; }
    }

    // =========================================================================
    // --- مدل‌های مربوط به صف و چاپ فاکتور ۵۷ میلی‌متری (BIXON Thermal Printer) ---
    // تاریخ ایجاد: 1404/12/08
    // =========================================================================

    public class PrintQueueResponse
    {
        [JsonProperty("success")]
        public bool Success { get; set; }

        [JsonProperty("tasks")]
        public List<OrderPrintTask> Tasks { get; set; } = new List<OrderPrintTask>();

        [JsonProperty("label_settings")]
        public WarehouseLabelPrintSettings? LabelSettings { get; set; }

        [JsonProperty("print_settings")]
        public PrintSettingsModel? PrintSettings { get; set; }
    }

    public class PrintSettingsModel
    {
        [JsonProperty("auto_print_new_orders")]
        public bool AutoPrintNewOrders { get; set; } = true;

        [JsonProperty("auto_print_unit_barcodes_with_invoice")]
        public bool AutoPrintUnitBarcodesWithInvoice { get; set; } = true;

        [JsonProperty("unit_barcode_print_mode")]
        public string UnitBarcodePrintMode { get; set; } = "RECEIPT_57MM"; // RECEIPT_57MM | BIXOLON

        [JsonProperty("receipt_header_title")]
        public string ReceiptHeaderTitle { get; set; } = "برگه آماده‌سازی و تحویل";

        [JsonProperty("receipt_show_phone")]
        public bool ReceiptShowPhone { get; set; } = true;

        [JsonProperty("receipt_copies")]
        public int ReceiptCopies { get; set; } = 1;

        [JsonProperty("receipt_promo_enabled")]
        public bool ReceiptPromoEnabled { get; set; } = true;

        [JsonProperty("receipt_promo_text")]
        public string ReceiptPromoText { get; set; } = "از خرید شما سپاسگزاریم! برای مشاهده مدل‌های جدید و سفارش مستقیم با ما در تماس باشید:";

        [JsonProperty("receipt_promo_phone")]
        public string ReceiptPromoPhone { get; set; } = string.Empty;
    }

    public class UnitBarcodeItem
    {
        [JsonProperty("unit_id")]
        public int UnitId { get; set; }

        [JsonProperty("barcode")]
        public string Barcode { get; set; } = string.Empty;

        [JsonProperty("sku")]
        public string Sku { get; set; } = string.Empty;

        [JsonProperty("product_name")]
        public string ProductName { get; set; } = string.Empty;

        [JsonProperty("size")]
        public string? Size { get; set; }

        [JsonProperty("counter_label")]
        public string? CounterLabel { get; set; }

        [JsonProperty("order_number")]
        public string? OrderNumber { get; set; }

        [JsonProperty("customer_name")]
        public string? CustomerName { get; set; }
    }

    public class WarehouseLabelPrintSettings
    {
        [JsonProperty("roll_mode")]
        public string RollMode { get; set; } = "CONTINUOUS_ROLL"; // CONTINUOUS_ROLL | DIE_CUT_LABEL

        [JsonProperty("paper_width_mm")]
        public float PaperWidthMm { get; set; } = 55f;

        [JsonProperty("label_width_mm")]
        public float LabelWidthMm { get; set; } = 50f;

        [JsonProperty("label_height_mm")]
        public float LabelHeightMm { get; set; } = 30f;

        [JsonProperty("continuous_label_height_mm")]
        public float ContinuousLabelHeightMm { get; set; } = 30f;

        [JsonProperty("columns")]
        public int Columns { get; set; } = 1;

        [JsonProperty("gap_x_mm")]
        public float GapXMm { get; set; } = 2f;

        [JsonProperty("gap_y_mm")]
        public float GapYMm { get; set; } = 2f;

        [JsonProperty("margin_top_mm")]
        public float MarginTopMm { get; set; } = 1f;

        [JsonProperty("margin_left_mm")]
        public float MarginLeftMm { get; set; } = 1f;

        [JsonProperty("show_product_name")]
        public bool ShowProductName { get; set; } = true;

        [JsonProperty("show_sku")]
        public bool ShowSku { get; set; } = true;

        [JsonProperty("show_panel_label")]
        public bool ShowPanelLabel { get; set; } = true;

        [JsonProperty("panel_position")]
        public string PanelPosition { get; set; } = "top"; // top | bottom

        [JsonProperty("panel_style")]
        public string PanelStyle { get; set; } = "pill-dark"; // pill-dark | pill-outline | bold-plain

        [JsonProperty("panel_font_size_pt")]
        public float PanelFontSizePt { get; set; } = 8.5f;

        [JsonProperty("panel_height_px")]
        public int PanelHeightPx { get; set; } = 28;

        [JsonProperty("font_size_pt")]
        public float FontSizePt { get; set; } = 7.5f;

        [JsonProperty("title_height_px")]
        public int TitleHeightPx { get; set; } = 38;

        [JsonProperty("barcode_height_px")]
        public int BarcodeHeightPx { get; set; } = 54;

        [JsonProperty("barcode_module_px")]
        public int BarcodeModulePx { get; set; } = 0;

        [JsonProperty("meta_height_px")]
        public int MetaHeightPx { get; set; } = 22;

        [JsonProperty("section_gap_px")]
        public int SectionGapPx { get; set; } = 4;

        [JsonProperty("show_border")]
        public bool ShowBorder { get; set; } = true;

        [JsonProperty("show_order_number")]
        public bool ShowOrderNumber { get; set; } = true;

        [JsonProperty("show_size")]
        public bool ShowSize { get; set; } = true;

        [JsonProperty("header_full_width")]
        public bool HeaderFullWidth { get; set; } = true;

        [JsonProperty("font_family")]
        public string FontFamily { get; set; } = string.Empty;

        [JsonProperty("monochrome_threshold")]
        public int MonochromeThreshold { get; set; } = 185;
    }

    public class OrderPrintTask
    {
        [JsonProperty("id")]
        public int Id { get; set; }

        [JsonProperty("print_type")]
        public string PrintType { get; set; } = "ORDER_RECEIPT";

        [JsonProperty("order_id")]
        public string OrderId { get; set; } = string.Empty;

        [JsonProperty("channel_name")]
        public string ChannelName { get; set; } = "ووکامرس";

        [JsonProperty("snapp_order_number")]
        public string? SnappOrderNumber { get; set; }

        [JsonProperty("buyer_name")]
        public string BuyerName { get; set; } = string.Empty;

        [JsonProperty("buyer_phone")]
        public string? BuyerPhone { get; set; }

        [JsonProperty("buyer_address")]
        public string? BuyerAddress { get; set; }

        [JsonProperty("buyer_neighborhood")]
        public string? BuyerNeighborhood { get; set; }

        [JsonProperty("biker_name")]
        public string? BikerName { get; set; }

        [JsonProperty("delivery_type")]
        public string DeliveryType { get; set; } = "REGULAR";

        [JsonProperty("is_express")]
        public int IsExpress { get; set; }

        [JsonProperty("is_manual")]
        public bool IsManual { get; set; }

        [JsonProperty("order_date")]
        public string? OrderDate { get; set; }

        [JsonProperty("items")]
        public List<OrderPrintItem> Items { get; set; } = new List<OrderPrintItem>();

        [JsonProperty("unit_barcodes")]
        public List<UnitBarcodeItem> UnitBarcodes { get; set; } = new List<UnitBarcodeItem>();

        [JsonProperty("status")]
        public string Status { get; set; } = "PENDING";
    }

    public class OrderPrintItem
    {
        [JsonProperty("sku")]
        public string Sku { get; set; } = string.Empty;

        [JsonProperty("product_name")]
        public string ProductName { get; set; } = string.Empty;

        [JsonProperty("color_name")]
        public string? ColorName { get; set; }

        [JsonProperty("size")]
        public string? Size { get; set; }

        [JsonProperty("quantity")]
        public int Quantity { get; set; } = 1;

        [JsonProperty("barcode")]
        public string? Barcode { get; set; }

        [JsonProperty("snapp_title")]
        public string? SnappTitle { get; set; }

        [JsonProperty("panel_label")]
        public string? PanelLabel { get; set; }

        [JsonProperty("pickup_time")]
        public string? PickupTime { get; set; }

        [JsonProperty("order_number")]
        public string? OrderNumber { get; set; }

        [JsonProperty("customer_name")]
        public string? CustomerName { get; set; }

        [JsonProperty("counter_label")]
        public string? CounterLabel { get; set; }

        [JsonProperty("counter_fa")]
        public string? CounterFa { get; set; }

        [JsonProperty("model_color_size")]
        public string? ModelColorSize { get; set; }

        [JsonProperty("location_code")]
        public string? LocationCode { get; set; }
    }
}