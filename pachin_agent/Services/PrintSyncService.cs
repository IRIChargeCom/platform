using Microsoft.Extensions.Configuration;
using Microsoft.Extensions.Logging;
using Newtonsoft.Json;
using System;
using System.Collections.Generic;
using System.Linq;
using System.Net.Http;
using System.Text;
using System.Threading;
using System.Threading.Tasks;

namespace pachin_agent.Services
{
    /// <summary>
    /// سرویس هماهنگ‌سازی و ارتباط صف پرینت با سرور مرکزی
    /// 
    /// وظایف:
    /// ۱. استعلام چرخه‌ای سفارشات منتظر چاپ از سرور مرکزی (GET /api/print_queue.php)
    /// ۲. پایش سلامت پرینتر و به تعویق انداختن هوشمند پرینت در صورت خاموش بودن دستگاه
    /// ۳. ارسال وضعیت اتمام چاپ (PRINTED) یا خطا (FAILED) به سرور مرکزی
    /// ۴. نگهداری آخرین فاکتور چاپ‌شده جهت امکان چاپ مجدد فوری
    /// 
    /// تاریخ ایجاد: 1404/12/08
    /// </summary>
    public class PrintSyncService
    {
        private readonly ILogger<PrintSyncService> _logger;
        private readonly IConfiguration _config;
        private readonly ReceiptPrintService _printService;
        private readonly HttpClient _httpClient;

        // نگهداری آخرین سفارش/لیبل چاپ‌شده در حافظه برای قابلیت چاپ مجدد و تنظیمات اخیر لیبل
        private OrderPrintTask? _lastPrintedTask;
        private WarehouseLabelPrintSettings? _lastLabelSettings;
        private PrintSettingsModel _lastPrintSettings = new PrintSettingsModel();
        private DateTime _lastStoreHeartbeatUtc = DateTime.MinValue;
        private readonly SemaphoreSlim _syncLock = new SemaphoreSlim(1, 1);

        // رویدادهای اطلاع‌رسانی به فرم اصلی
        public event Action<string, string>? OnPrintCompleted;
        public event Action<string, string>? OnPrintError;
        public event Action<string, bool>? OnActivityStatus;

        public PrintSyncService(ILogger<PrintSyncService> logger, IConfiguration config, ReceiptPrintService printService)
        {
            _logger = logger;
            _config = config;
            _printService = printService;
            _httpClient = new HttpClient { Timeout = TimeSpan.FromSeconds(20) };
        }

        /// <summary>
        /// پردازش چرخه‌ای صف چاپ با هماهنگی سرور مرکزی (دارای قفل همزمانی و وضعیت PRINTING)
        /// </summary>
        public async Task CheckAndProcessPrintQueueAsync()
        {
            if (!await _syncLock.WaitAsync(0))
            {
                return; // جلوگیری از اجرای هم‌زمان در تایمرهای سریع
            }

            try
            {
                bool isEnabled = _config.GetValue<bool?>("PrinterSettings:Enabled") ?? true;
                if (!isEnabled) return;

                var centralApiUrl = _config.GetValue<string>("ApiSettings:CentralApiUrl");
                var apiKey = _config.GetValue<string>("ApiSettings:ApiKeyForCentral") ?? _config.GetValue<string>("ApiSettings:ApiKey");

                if (string.IsNullOrEmpty(centralApiUrl) || string.IsNullOrEmpty(apiKey)) return;

                // ارسال پینگ دوره‌ای آی‌پی فروشگاه برای امنیت شبکه محلی (هر ۵ دقیقه)
                await SendStoreHeartbeatIfDueAsync(centralApiUrl, apiKey);

                string endpoint = centralApiUrl.TrimEnd('/') + "/print_queue.php?limit=5";

                using var request = new HttpRequestMessage(HttpMethod.Get, endpoint);
                request.Headers.Add("X-API-KEY", apiKey);

                var response = await _httpClient.SendAsync(request);
                if (!response.IsSuccessStatusCode)
                {
                    _logger.LogWarning($"عدم موفقیت در دریافت صف پرینت از سرور: {response.StatusCode}");
                    return;
                }

                var content = await response.Content.ReadAsStringAsync();
                var queueRes = JsonConvert.DeserializeObject<PrintQueueResponse>(content);

                if (queueRes?.LabelSettings != null)
                {
                    _lastLabelSettings = queueRes.LabelSettings;
                }
                if (queueRes?.PrintSettings != null)
                {
                    _lastPrintSettings = queueRes.PrintSettings;
                }

                if (queueRes == null || queueRes.Tasks == null || !queueRes.Tasks.Any())
                {
                    return; // هیچ تسکی در صف پرینت نیست
                }

                _logger.LogInformation($"تعداد {queueRes.Tasks.Count} تسک جدید در صف چاپ دریافت شد.");

                // بررسی وضعیت روشن بودن و سلامت پرینتر قبل از شروع عملیات
                var printerStatus = _printService.CheckPrinterStatus();
                if (!printerStatus.IsReady)
                {
                    _logger.LogWarning($"پرینتر در دسترس نیست ({printerStatus.Message}). تسک‌ها در صف باقی می‌مانند تا دستگاه روشن شود.");
                    return;
                }

                // چاپ تسک‌ها به ترتیب با ثبت وضعیت PRINTING پیش از شروع هر چاپ
                foreach (var task in queueRes.Tasks)
                {
                    bool isWarehouseLabel = string.Equals(task.PrintType, "WAREHOUSE_LABEL", StringComparison.OrdinalIgnoreCase);

                    if (!isWarehouseLabel && !task.IsManual && !_lastPrintSettings.AutoPrintNewOrders)
                    {
                        _logger.LogInformation($"چاپ خودکار سفارش جدید غیرفعال است؛ تسک #{task.Id} ({task.OrderId}) در حالت SKIPPED ثبت شد.");
                        await ReportStatusToCentralAsync(task.Id, "SKIPPED", "چاپ خودکار سفارش جدید غیرفعال است");
                        continue;
                    }

                    // قفل کردن رکورد روی سرور مرکزی پیش از ارسال به پرینتر تا تیک بعدی تایمر آن را برندارد
                    bool lockedOnServer = await ReportStatusToCentralAsync(task.Id, "PRINTING", null);
                    if (!lockedOnServer)
                    {
                        _logger.LogWarning($"ثبت وضعیت PRINTING برای تسک #{task.Id} ناموفق بود؛ جهت جلوگیری از چاپ تکراری، این دور رد شد.");
                        continue;
                    }

                    if (isWarehouseLabel)
                    {
                        _logger.LogInformation($"در حال چاپ {task.Items?.Count ?? 0} لیبل انبار اسنپ ({task.BuyerName})...");
                        OnActivityStatus?.Invoke($"در حال چاپ {task.Items?.Count ?? 0} لیبل انبار ({task.BuyerName})...", true);
                    }
                    else
                    {
                        _logger.LogInformation($"در حال چاپ فاکتور سفارش #{task.OrderId} (خریدار: {task.BuyerName})...");
                        OnActivityStatus?.Invoke($"در حال چاپ فاکتور سفارش #{task.OrderId}...", true);
                    }

                    var printResult = await DispatchPrintTaskAsync(task);

                    if (printResult.Success)
                    {
                        _lastPrintedTask = task;
                        await ReportStatusToCentralAsync(task.Id, "PRINTED", null);

                        if (isWarehouseLabel)
                        {
                            OnPrintCompleted?.Invoke("چاپ موفق لیبل انبار", $"{task.Items?.Count ?? 0} لیبل برای «{task.BuyerName}» با موفقیت چاپ شد.");
                            OnActivityStatus?.Invoke($"{task.Items?.Count ?? 0} لیبل انبار ({task.BuyerName}) چاپ شد.", false);
                        }
                        else
                        {
                            string deliveryInfo = (task.IsExpress == 1 || task.DeliveryType == "EXPRESS") ? "🛵 پیک اسنپ (اکسپرس)" : "📦 ارسال عادی/انبار";
                            OnPrintCompleted?.Invoke("چاپ موفق فاکتور", $"فاکتور سفارش #{task.OrderId} ({task.BuyerName})\nنوع ارسال: {deliveryInfo}\nبا موفقیت چاپ شد.");
                            OnActivityStatus?.Invoke($"فاکتور سفارش #{task.OrderId} چاپ شد.", false);
                        }

                        // مکث کوتاه بین چاپ دو برگه متوالی
                        await Task.Delay(1200);
                    }
                    else
                    {
                        string failTitle = isWarehouseLabel ? "خطای چاپ لیبل انبار" : "خطای چاپ فاکتور";
                        _logger.LogError($"خطا در چاپ تسک #{task.Id} ({task.OrderId}): {printResult.Message}");
                        await ReportStatusToCentralAsync(task.Id, "FAILED", printResult.Message);
                        OnPrintError?.Invoke(failTitle, $"چاپ #{task.OrderId} با خطا مواجه شد:\n{printResult.Message}");
                        OnActivityStatus?.Invoke($"خطا در چاپ: {printResult.Message}", false);

                        // در صورت خطا در یک آیتم، ادامه نده تا وضعیت پرینتر رفع شود
                        break;
                    }
                }
            }
            catch (Exception ex)
            {
                _logger.LogError(ex, "خطا در پردازش صف پرینت با سرور مرکزی.");
            }
            finally
            {
                _syncLock.Release();
            }
        }

        private async Task<(bool Success, string Message)> DispatchPrintTaskAsync(OrderPrintTask task)
        {
            if (string.Equals(task.PrintType, "WAREHOUSE_LABEL", StringComparison.OrdinalIgnoreCase))
            {
                return await _printService.PrintWarehouseLabelsAsync(task, _lastLabelSettings);
            }

            var receiptResult = await _printService.PrintOrderReceiptAsync(task, _lastPrintSettings);
            if (!receiptResult.Success)
            {
                return receiptResult;
            }

            if (_lastPrintSettings.AutoPrintUnitBarcodesWithInvoice && task.UnitBarcodes != null && task.UnitBarcodes.Any())
            {
                string mode = (_lastPrintSettings.UnitBarcodePrintMode ?? "RECEIPT_57MM").Trim().ToUpperInvariant();
                if (mode == "BIXOLON")
                {
                    var labelTask = new OrderPrintTask
                    {
                        Id = task.Id,
                        PrintType = "WAREHOUSE_LABEL",
                        OrderId = task.OrderId,
                        SnappOrderNumber = task.SnappOrderNumber,
                        BuyerName = task.BuyerName,
                        Items = task.UnitBarcodes.Select(ub => new OrderPrintItem
                        {
                            Barcode = !string.IsNullOrWhiteSpace(ub.Barcode) ? ub.Barcode : ub.Sku,
                            Sku = ub.Sku ?? string.Empty,
                            ProductName = ub.ProductName ?? string.Empty,
                            Size = ub.Size,
                            CounterLabel = ub.CounterLabel,
                            OrderNumber = !string.IsNullOrWhiteSpace(ub.OrderNumber) ? ub.OrderNumber : task.OrderId,
                            CustomerName = !string.IsNullOrWhiteSpace(ub.CustomerName) ? ub.CustomerName : task.BuyerName,
                            PanelLabel = !string.IsNullOrWhiteSpace(ub.CustomerName) ? ub.CustomerName : task.BuyerName,
                            Quantity = 1
                        }).ToList()
                    };

                    var labelRes = await _printService.PrintWarehouseLabelsAsync(labelTask, _lastLabelSettings);
                    if (!labelRes.Success)
                    {
                        return (false, $"فاکتور چاپ شد اما چاپ بارکد BIXOLON با خطا مواجه شد: {labelRes.Message}");
                    }
                }
                else
                {
                    var slipRes = await _printService.PrintUnitBarcodeSlips57mmAsync(task, task.UnitBarcodes);
                    if (!slipRes.Success)
                    {
                        return (false, $"فاکتور چاپ شد اما چاپ بارکد ۵۷mm با خطا مواجه شد: {slipRes.Message}");
                    }
                }
            }

            return receiptResult;
        }

        /// <summary>
        /// ارسال گزارش وضعیت چاپ به سرور مرکزی
        /// </summary>
        private async Task<bool> ReportStatusToCentralAsync(int queueId, string status, string? error)
        {
            var centralApiUrl = _config.GetValue<string>("ApiSettings:CentralApiUrl");
            var apiKey = _config.GetValue<string>("ApiSettings:ApiKeyForCentral") ?? _config.GetValue<string>("ApiSettings:ApiKey");

            if (string.IsNullOrEmpty(centralApiUrl) || string.IsNullOrEmpty(apiKey)) return false;

            string endpoint = centralApiUrl.TrimEnd('/') + "/print_queue.php";

            try
            {
                var payload = new
                {
                    action = "update_status",
                    id = queueId,
                    status = status,
                    error = error
                };

                var content = new StringContent(JsonConvert.SerializeObject(payload), Encoding.UTF8, "application/json");
                using var request = new HttpRequestMessage(HttpMethod.Post, endpoint) { Content = content };
                request.Headers.Add("X-API-KEY", apiKey);

                var response = await _httpClient.SendAsync(request);
                response.EnsureSuccessStatusCode();
                return true;
            }
            catch (Exception ex)
            {
                _logger.LogWarning(ex, $"خطا در ارسال وضعیت چاپ '{status}' (QueueId: {queueId}) به سرور مرکزی.");
                return false;
            }
        }

        /// <summary>
        /// چاپ مجدد آخرین تسک چاپ‌شده (کلید فورس در فرم اصلی)
        /// </summary>
        public async Task<(bool Success, string Message)> ReprintLastOrderAsync()
        {
            if (_lastPrintedTask == null)
            {
                return (false, "هیچ فاکتور یا لیبلی از زمان شروع برنامه تاکنون چاپ نشده است.");
            }

            _logger.LogInformation($"درخواست چاپ مجدد آخرین تسک #{_lastPrintedTask.OrderId}...");
            return await DispatchPrintTaskAsync(_lastPrintedTask);
        }

        /// <summary>
        /// ارسال پینگ دوره‌ای آی‌پی عمومی فروشگاه به سرور مرکزی برای کاربران محدود به شبکه فروشگاه (SHOP_NETWORK_ONLY)
        /// </summary>
        private async Task SendStoreHeartbeatIfDueAsync(string centralApiUrl, string apiKey)
        {
            bool heartbeatEnabled = _config.GetValue<bool?>("ApiSettings:StoreHeartbeatEnabled") ?? true;
            if (!heartbeatEnabled) return;

            int intervalMinutes = Math.Max(1, _config.GetValue<int?>("ApiSettings:StoreHeartbeatIntervalMinutes") ?? 5);
            if ((DateTime.UtcNow - _lastStoreHeartbeatUtc) < TimeSpan.FromMinutes(intervalMinutes))
            {
                return;
            }

            _lastStoreHeartbeatUtc = DateTime.UtcNow;

            try
            {
                string storeCode = _config.GetValue<string>("ApiSettings:StoreCode") ?? "PACHIN";
                if (string.IsNullOrWhiteSpace(storeCode)) storeCode = "PACHIN";
                string agentLabel = _config.GetValue<string>("ApiSettings:AgentLabel") ?? Environment.MachineName;

                string hbEndpoint = centralApiUrl.TrimEnd('/') + "/store_heartbeat.php";
                var payload = new
                {
                    store_code = storeCode.Trim().ToUpperInvariant(),
                    agent_label = agentLabel
                };

                var body = new StringContent(JsonConvert.SerializeObject(payload), Encoding.UTF8, "application/json");
                using var req = new HttpRequestMessage(HttpMethod.Post, hbEndpoint) { Content = body };
                req.Headers.Add("X-API-KEY", apiKey);

                var res = await _httpClient.SendAsync(req);
                if (!res.IsSuccessStatusCode)
                {
                    _logger.LogWarning($"پینگ آی‌پی فروشگاه ({storeCode}) با وضعیت {res.StatusCode} پاسخ گرفت.");
                }
            }
            catch (Exception ex)
            {
                _logger.LogWarning(ex, "خطا در ارسال پینگ آی‌پی فروشگاه (store_heartbeat.php).");
            }
        }

        /// <summary>
        /// دریافت آخرین سفارش چاپ‌شده
        /// </summary>
        public OrderPrintTask? GetLastPrintedTask() => _lastPrintedTask;
    }
}
