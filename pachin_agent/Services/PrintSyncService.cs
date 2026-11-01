using Microsoft.Extensions.Configuration;
using Microsoft.Extensions.Logging;
using Newtonsoft.Json;
using System;
using System.Collections.Generic;
using System.Linq;
using System.Net.Http;
using System.Text;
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

        // نگهداری آخرین سفارش چاپ‌شده در حافظه برای قابلیت چاپ مجدد
        private OrderPrintTask? _lastPrintedTask;

        // رویدادهای اطلاع‌رسانی به فرم اصلی
        public event Action<string, string>? OnPrintCompleted;
        public event Action<string, string>? OnPrintError;

        public PrintSyncService(ILogger<PrintSyncService> logger, IConfiguration config, ReceiptPrintService printService)
        {
            _logger = logger;
            _config = config;
            _printService = printService;
            _httpClient = new HttpClient { Timeout = TimeSpan.FromSeconds(20) };
        }

        /// <summary>
        /// پردازش چرخه‌ای صف چاپ با هماهنگی سرور مرکزی
        /// </summary>
        public async Task CheckAndProcessPrintQueueAsync()
        {
            bool isEnabled = _config.GetValue<bool?>("PrinterSettings:Enabled") ?? true;
            if (!isEnabled) return;

            var centralApiUrl = _config.GetValue<string>("ApiSettings:CentralApiUrl");
            var apiKey = _config.GetValue<string>("ApiSettings:ApiKeyForCentral") ?? _config.GetValue<string>("ApiSettings:ApiKey");

            if (string.IsNullOrEmpty(centralApiUrl) || string.IsNullOrEmpty(apiKey)) return;

            string endpoint = centralApiUrl.TrimEnd('/') + "/print_queue.php?limit=5";

            try
            {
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

                if (queueRes == null || queueRes.Tasks == null || !queueRes.Tasks.Any())
                {
                    return; // هیچ سفارشی در صف پرینت نیست
                }

                _logger.LogInformation($"تعداد {queueRes.Tasks.Count} سفارش جدید در صف چاپ دریافت شد.");

                // بررسی وضعیت روشن بودن و سلامت پرینتر قبل از شروع عملیات
                var printerStatus = _printService.CheckPrinterStatus();
                if (!printerStatus.IsReady)
                {
                    _logger.LogWarning($"پرینتر در دسترس نیست ({printerStatus.Message}). سفارشات در صف باقی می‌مانند تا دستگاه روشن شود.");
                    return;
                }

                // چاپ سفارشات به ترتیب
                foreach (var task in queueRes.Tasks)
                {
                    _logger.LogInformation($"در حال چاپ فاکتور سفارش #{task.OrderId} (خریدار: {task.BuyerName})...");
                    
                    var printResult = await _printService.PrintOrderReceiptAsync(task);

                    if (printResult.Success)
                    {
                        _lastPrintedTask = task;
                        await ReportStatusToCentralAsync(task.Id, "PRINTED", null);
                        
                        string deliveryInfo = (task.IsExpress == 1 || task.DeliveryType == "EXPRESS") ? "🛵 پیک اسنپ (اکسپرس)" : "📦 ارسال عادی/انبار";
                        OnPrintCompleted?.Invoke("چاپ موفق فاکتور", $"فاکتور سفارش #{task.OrderId} ({task.BuyerName})\nنوع ارسال: {deliveryInfo}\nبا موفقیت چاپ شد.");
                        
                        // مکث کوتاه بین چاپ دو برگه متوالی
                        await Task.Delay(1200);
                    }
                    else
                    {
                        _logger.LogError($"خطا در چاپ فاکتور #{task.OrderId}: {printResult.Message}");
                        await ReportStatusToCentralAsync(task.Id, "FAILED", printResult.Message);
                        OnPrintError?.Invoke("خطای چاپ فاکتور", $"چاپ فاکتور #{task.OrderId} با خطا مواجه شد:\n{printResult.Message}");
                        
                        // در صورت خطا در یک آیتم، ادامه نده تا وضعیت پرینتر رفع شود
                        break;
                    }
                }
            }
            catch (Exception ex)
            {
                _logger.LogError(ex, "خطا در پردازش صف پرینت با سرور مرکزی.");
            }
        }

        /// <summary>
        /// ارسال گزارش وضعیت چاپ به سرور مرکزی
        /// </summary>
        private async Task ReportStatusToCentralAsync(int queueId, string status, string? error)
        {
            var centralApiUrl = _config.GetValue<string>("ApiSettings:CentralApiUrl");
            var apiKey = _config.GetValue<string>("ApiSettings:ApiKeyForCentral") ?? _config.GetValue<string>("ApiSettings:ApiKey");

            if (string.IsNullOrEmpty(centralApiUrl) || string.IsNullOrEmpty(apiKey)) return;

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
            }
            catch (Exception ex)
            {
                _logger.LogWarning(ex, $"خطا در ارسال وضعیت چاپ (QueueId: {queueId}) به سرور مرکزی.");
            }
        }

        /// <summary>
        /// چاپ مجدد آخرین سفارش چاپ‌شده (کلید فورس در فرم اصلی)
        /// </summary>
        public async Task<(bool Success, string Message)> ReprintLastOrderAsync()
        {
            if (_lastPrintedTask == null)
            {
                return (false, "هیچ فاکتوری از زمان شروع برنامه تاکنون چاپ نشده است.");
            }

            _logger.LogInformation($"درخواست چاپ مجدد آخرین سفارش #{_lastPrintedTask.OrderId}...");
            return await _printService.PrintOrderReceiptAsync(_lastPrintedTask);
        }

        /// <summary>
        /// دریافت آخرین سفارش چاپ‌شده
        /// </summary>
        public OrderPrintTask? GetLastPrintedTask() => _lastPrintedTask;
    }
}
