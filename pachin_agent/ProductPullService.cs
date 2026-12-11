using Microsoft.Extensions.Configuration;
using Microsoft.Extensions.Logging;
using Newtonsoft.Json;
using System;
using System.Collections.Generic;
using System.Linq;
using System.Net.Http;
using System.Threading.Tasks;

namespace pachin_agent.Services
{
    public class ProductPullService
    {
        private readonly ILogger<ProductPullService> _logger;
        private readonly IConfiguration _config;
        private readonly CentralApiService _centralApi;
        private readonly ProductSyncService _productSyncService;
        private readonly StockAdjustmentService _stockAdjustmentService;

        // Events
        public event Action<string, string>? OnCriticalTaskCompleted; 
        public event Action<string, string>? OnGeneralNotification;   
        public event Action<bool, string>? OnConnectivityIssue;
        public event Action<string, bool>? OnActivityStatus;

        public ProductPullService(ILogger<ProductPullService> logger, IConfiguration config, CentralApiService centralApi, ProductSyncService productSync, StockAdjustmentService stockAdjustment)
        {
            _logger = logger;
            _config = config;
            _centralApi = centralApi;
            _productSyncService = productSync;
            _stockAdjustmentService = stockAdjustment;
        }

        public async Task PullAndProcessTasks()
        {
            var centralApiUrl = _config.GetValue<string>("ApiSettings:CentralApiUrl");
            var apiKey = _config.GetValue<string>("ApiSettings:ApiKeyForCentral") ?? _config.GetValue<string>("ApiSettings:ApiKey");

            if (string.IsNullOrEmpty(centralApiUrl) || string.IsNullOrEmpty(apiKey)) return;

            using var httpClient = new HttpClient();
            httpClient.DefaultRequestHeaders.Add("X-API-KEY", apiKey);

            // Limit 20 per request
            var pullEndpoint = centralApiUrl.TrimEnd('/') + "/products_to_pull.php?limit=20";

            try
            {
                var response = await httpClient.GetAsync(pullEndpoint);
                response.EnsureSuccessStatusCode();

                OnConnectivityIssue?.Invoke(false, "");

                var content = await response.Content.ReadAsStringAsync();
                var tasks = JsonConvert.DeserializeObject<List<TaskPayload>>(content);

                if (tasks != null && tasks.Any())
                {
                    _logger.LogInformation($"Pulled {tasks.Count} tasks.");
                    OnActivityStatus?.Invoke($"در حال دریافت و پردازش {tasks.Count} عملیات از سرور مرکزی...", true);
                    OnGeneralNotification?.Invoke("Pachin Agent", $"در حال دریافت و ثبت {tasks.Count} محصول جدید در حسابداری...");

                    var batchReports = new List<SyncStatusReport>();

                    foreach (var task in tasks)
                    {
                        var report = await ProcessTask(task);
                        if (report != null)
                        {
                            batchReports.Add(report);
                        }
                        
                        // Small delay for local DB stability, not network rate limit anymore
                        await Task.Delay(500); 
                    }

                    // --- BATCH SEND ---
                    if (batchReports.Any())
                    {
                        await _centralApi.SendBatchSyncStatus(batchReports);
                    }
                    
                    OnGeneralNotification?.Invoke("بروزرسانی موفق", "محصولات با موفقیت به دیتابیس حسابداری اضافه شدند.");
                    OnActivityStatus?.Invoke($"پردازش {tasks.Count} عملیات با موفقیت انجام شد.", false);
                }
            }
            catch (Exception ex)
            {
                _logger.LogError(ex, "Error pulling tasks.");
                OnConnectivityIssue?.Invoke(true, "عدم ارتباط با سرور مرکزی (دریافت وظایف)");
                await Task.Delay(60000); 
            }
        }

        private async Task<SyncStatusReport?> ProcessTask(TaskPayload task)
        {
            if (task is null)
            {
                _logger.LogError("Received a null task from the central API.");
                return null;
            }

            var payload = task.Payload;
            if (payload is null)
            {
                _logger.LogError("Task {Sku} has a null payload.", task.Sku);
                return new SyncStatusReport
                {
                    Sku = task.Sku,
                    QueueId = task.QueueId,
                    TaskType = "FAILED",
                    ErrorMessage = "Task payload is null."
                };
            }
            var report = new SyncStatusReport
            {
                Sku = task.Sku,
                QueueId = task.QueueId,
                OrderId = payload["order_id"]?.ToString()
            };

            try
            {
                switch (task.TaskType)
                {
                    case "PENDING_SYNC":
                    case "PENDING_CREATE":
                    case "PENDING_UPDATE":
                        OnActivityStatus?.Invoke(
                            task.TaskType == "PENDING_CREATE"
                                ? $"در حال ساخت محصول جدید ({task.Sku})..."
                                : $"در حال اعمال تغییر قیمت / بروزرسانی کالا ({task.Sku})...",
                            true
                        );
                        if (payload["adjustment_type"] != null)
                        {
                            report.TaskType = "FAILED";
                            report.ErrorMessage = "Invalid payload type.";
                            break;
                        }
                        var prodReq = payload.ToObject<ProductSyncRequest>();
                        if (prodReq != null)
                        {
                            prodReq.Sku = task.Sku;
                            int itemCode = await _productSyncService.SyncProductToLocal(prodReq);
                            
                            report.TaskType = "SYNCED";
                            report.ItemCode = itemCode;
                        }
                        else
                        {
                            report.TaskType = "FAILED";
                            report.ErrorMessage = "Deserialization failed.";
                        }
                        break;

                    case "PENDING_ORDER_PROFORMA":
                        var orderRequest = payload.ToObject<StockAdjustmentServiceRequest>();
                        var orderId = payload["order_id"]?.ToString();
                        OnActivityStatus?.Invoke($"در حال دریافت فاکتور جدید (سفارش {orderId})...", true);
                        if (orderRequest == null ||
                            string.IsNullOrWhiteSpace(orderId) ||
                            !task.QueueId.HasValue || task.QueueId.Value <= 0 ||
                            orderRequest.Items == null || !orderRequest.Items.Any())
                        {
                            report.TaskType = "FAILED";
                            report.ErrorMessage = "Invalid aggregated order-proforma payload (queue_id, order_id and items are required).";
                            break;
                        }

                        var orderDocument = await _stockAdjustmentService.CreateOrderProformaAsync(orderRequest, orderId);
                        report.OrderId = orderId;
                        report.DocumentCode = orderDocument.DocumentCode;
                        report.DocumentNumber = orderDocument.DocumentNumber;
                        report.TaskType = "SYNCED";
                        OnCriticalTaskCompleted?.Invoke(
                            "پیش‌فاکتور تجمیعی پاچین",
                            $"سفارش {orderId} در یک سند برلیان ثبت شد. شماره سند: {orderDocument.DocumentNumber}"
                        );
                        break;

                    case "PENDING_STOCK_ADJUSTMENT":
                        OnActivityStatus?.Invoke("در حال ثبت سند انبارگردانی...", true);
                        var stockReq = payload.ToObject<StockAdjustmentServiceRequest>();
                        if (stockReq != null)
                        {
                            stockReq.Sku = task.Sku;
                            int adjustedCount = await _stockAdjustmentService.AdjustStockAsync(stockReq);
                            
                            if (adjustedCount > 0)
                            {
                                string msgType = stockReq.AdjustmentType == "sale" ? "پیش فاکتور فروش" : "سفارش خرید/مرجوعی";
                                OnCriticalTaskCompleted?.Invoke("پیام سیستم مرکزی", $"یک {msgType} جدید برای فرم انبارگردانی با موفقیت در حسابداری ثبت شد.\nلطفا بررسی کنید.");
                            }
                            
                            // AdjustStockAsync handles its own specific feedback, but we mark this batch item as SYNCED
                            report.TaskType = "SYNCED"; 
                        }
                        else
                        {
                            report.TaskType = "FAILED";
                            report.ErrorMessage = "Deserialization failed.";
                        }
                        break;
                    
                    // -----------------------------------------------------------
                    // رویداد: PENDING_RETAIL_PURCHASE
                    // ارسال‌کننده: PurchaseOrderService (سرور مرکزی)
                    // هدف: ثبت رسید خرید خرده‌فروشی در نرم‌افزار حسابداری محلی
                    // برای هر آیتم رسید، یک سفارش خرید (TCode=33) جداگانه ثبت می‌شود.
                    // -----------------------------------------------------------
                    case "PENDING_RETAIL_PURCHASE":
                        OnActivityStatus?.Invoke("در حال ثبت رسید خرید جدید در حسابداری...", true);
                        var retailPayload = payload.ToObject<RetailPurchasePayload>();
                        if (retailPayload == null || !retailPayload.Items.Any())
                        {
                            report.TaskType = "FAILED";
                            report.ErrorMessage = "RetailPurchasePayload خالی یا نامعتبر است.";
                            break;
                        }

                        // آیتم‌های رسید را به فرمت StockAdjustmentServiceRequest تبدیل می‌کنیم
                        var retailItems = retailPayload.Items.Select(i => new StockAdjustmentItem
                        {
                            Sku           = i.Sku,
                            Quantity      = i.Quantity,
                            PurchasePrice = i.UnitPrice,
                            WarehouseId   = retailPayload.WarehouseId,
                        }).ToList();

                        var retailAdjReq = new StockAdjustmentServiceRequest
                        {
                            Items              = retailItems,
                            PrimaryWarehouseId = retailPayload.WarehouseId,
                            IsDelta            = true,  // مقدار ورودی به عنوان تغییر نسبی تلقی می‌شود
                            AdjustmentType     = "retail_purchase_invoice",
                            Comment            = $"ورود#{retailPayload.PurchaseOrderId} | {retailPayload.SupplierName} | {retailPayload.SupplierInvoiceRef}",
                        };

                        int retailAdjustedCount = await _stockAdjustmentService.AdjustStockAsync(retailAdjReq);

                        if (retailAdjustedCount > 0)
                        {
                            OnCriticalTaskCompleted?.Invoke(
                                "رسید خرید از پاچین",
                                $"رسید خرید #{retailPayload.PurchaseOrderId} با {retailAdjustedCount} کالا در حسابداری ثبت شد.\n(تأمین‌کننده: {retailPayload.SupplierName})"
                            );
                        }

                        report.Sku      = $"PO-{retailPayload.PurchaseOrderId}";
                        report.TaskType = "SYNCED";
                        break;

                    default:
                        // رویداد ناشناخته - نادیده گرفته می‌شود
                        return null; 
                }
            }
            catch (Exception ex)
            {
                _logger.LogError(ex, "Error processing task {Sku}", task.Sku);
                report.TaskType = "FAILED";
                report.ErrorMessage = ex.Message;
            }

            return report;
        }
    }
}