using Dapper;
using Microsoft.Data.SqlClient;
using Microsoft.Extensions.Configuration;
using Microsoft.Extensions.DependencyInjection;
using Microsoft.Extensions.Logging;
using pachin_agent.Services;
using System;
using System.Collections.Generic;
using System.Data;
using System.Drawing;
using System.IO;
using System.Linq;
using System.Net.Http;
using System.Text;
using System.Text.Json;
using System.Text.Json.Serialization;
using System.Threading;
using System.Threading.Tasks;
using System.Windows.Forms;

namespace pachin_agent
{
    public class MainForm : Form
    {
        private RichTextBox txtLog = null!;
        private ListBox lstSimpleEvents = null!;
        private Label lblCurrentStatus = null!;
        private Label lblLastCheck = null!;
        private Label lblNetBadge = null!;
        private Label lblDbBadge = null!;
        private Button btnToggleLogs = null!;
        private Panel statusHeaderPanel = null!;
        private NotifyIcon notifyIcon = null!;
        private ContextMenuStrip contextMenu = null!;
        private System.Windows.Forms.Timer mainTimer;
        private System.Windows.Forms.Timer printTimer;
        
        private readonly ILogger<MainForm> _logger;
        private readonly IConfiguration _config;
        private readonly ProductPullService _pullService;
        // --- سرویس‌های مدیریت پرینتر حرارتی ۵۷mm (تاریخ ایجاد: 1404/12/08) ---
        private readonly PrintSyncService _printSyncService;
        private readonly ReceiptPrintService _receiptPrintService;
        
        private static readonly SemaphoreSlim _semaphore = new SemaphoreSlim(1, 1);
        private static readonly HttpClient _httpClient = new HttpClient();

        private long lastProcessedLogId = 0;
        private readonly string lastLogIdFilePath = Path.Combine(AppContext.BaseDirectory, "last_log_id.txt");
        private readonly string _accountingConn;
        private readonly string _queueConn;
        private readonly string _centralApiUrl;
        private readonly string _apiKey;

        private bool _isNetworkHealthy = true;
        private bool _isDbHealthy = true;
        private DateTime _lastHeartbeat = DateTime.MinValue;

        public MainForm(IConfiguration config, ILoggerFactory loggerFactory, ProductPullService pullService, PrintSyncService printSyncService, ReceiptPrintService receiptPrintService)
        {
            _config = config;
            _pullService = pullService;
            _printSyncService = printSyncService;
            _receiptPrintService = receiptPrintService;
            
            _accountingConn = _config.GetConnectionString("DefaultConnection") ?? "";
            _queueConn = _config.GetConnectionString("QueueConnection") ?? "";
            _centralApiUrl = _config["ApiSettings:CentralApiUrl"] ?? "";
            _apiKey = _config["ApiSettings:ApiKeyForCentral"] ?? _config["ApiSettings:ApiKey"] ?? "";
            _httpClient.Timeout = TimeSpan.FromSeconds(30);

            InitializeComponent();
            SetupTrayIcon();

            loggerFactory.AddProvider(new GuiLoggerProvider(txtLog));
            _logger = loggerFactory.CreateLogger<MainForm>();

            _logger.LogInformation("--- سامانه یکپارچه پاچین نسخه ۳.۶ (مجهز به سیستم چاپ فاکتور ۵۷mm) شروع به کار کرد ---");
            _logger.LogInformation("وضعیت: کنترل سرعت ارسال برای جلوگیری از مسدود شدن IP فعال است.");

            LoadLastProcessedLogId();
            _logger.LogInformation($"اسکن لاگ‌ها: شروع از شناسه {lastProcessedLogId}");
            
            _pullService.OnCriticalTaskCompleted += ShowPopupAlert;
            _pullService.OnConnectivityIssue += HandleConnectivityIssue;
            _pullService.OnGeneralNotification += ShowBalloonTip;
            _pullService.OnActivityStatus += (msg, busy) => SetUserStatus(msg, busy, logToFeed: !busy);

            // اتصال رویدادهای چاپ فاکتور به بالن سیستم و وضعیت کاربرپسند
            _printSyncService.OnPrintCompleted += (title, msg) => ShowBalloonTip(title, msg);
            _printSyncService.OnPrintError += (title, msg) => ShowBalloonTip(title, msg);
            _printSyncService.OnActivityStatus += (msg, busy) => SetUserStatus(msg, busy, logToFeed: !busy);

            Task.Run(async () => { await Task.Delay(1000); await OrchestrateTasks(); });

            mainTimer = new System.Windows.Forms.Timer { Interval = 60000 }; 
            mainTimer.Tick += async (s, e) => await OrchestrateTasks();
            mainTimer.Start();

            // تایمر سریع ۱۲ ثانیه‌ای اختصاصی صف پرینت (با قفل همزمانی SemaphoreSlim در PrintSyncService)
            printTimer = new System.Windows.Forms.Timer { Interval = 12000 };
            printTimer.Tick += async (s, e) =>
            {
                try { await _printSyncService.CheckAndProcessPrintQueueAsync(); }
                catch (Exception exPrint) { _logger.LogError(exPrint, "خطا در تایمر صف پرینت."); }
            };
            printTimer.Start();
        }

        private void SetupTrayIcon()
        {
            notifyIcon = new NotifyIcon();
            notifyIcon.Text = "Pachin Agent - متصل";
            notifyIcon.Icon = SystemIcons.Application; 
            notifyIcon.Visible = true;
            notifyIcon.DoubleClick += (s, e) => RestoreWindow();

            contextMenu = new ContextMenuStrip();
            contextMenu.Items.Add("باز کردن پنل", null, (s, e) => RestoreWindow());
            contextMenu.Items.Add("خروج کامل", null, (s, e) => Application.Exit());
            notifyIcon.ContextMenuStrip = contextMenu;
        }

        private void ShowBalloonTip(string title, string message)
        {
            if (this.InvokeRequired) { this.Invoke((MethodInvoker)(() => ShowBalloonTip(title, message))); return; }
            notifyIcon.ShowBalloonTip(3000, title, message, ToolTipIcon.Info);
        }

        private void HandleConnectivityIssue(bool isError, string message)
        {
             if (this.InvokeRequired) { this.Invoke((MethodInvoker)(() => HandleConnectivityIssue(isError, message))); return; }
             if (isError)
             {
                 if (_isNetworkHealthy)
                 {
                     _isNetworkHealthy = false;
                     notifyIcon.Icon = SystemIcons.Error;
                     notifyIcon.Text = "Pachin Agent - خطا در شبکه";
                     notifyIcon.ShowBalloonTip(3000, "خطای شبکه", message, ToolTipIcon.Error);
                     AddSimpleFeed($"⚠️ خطای ارتباط با سرور: {message}");
                 }
                 UpdateConnectionBadges();
             }
             else
             {
                 if (!_isNetworkHealthy)
                 {
                     _isNetworkHealthy = true;
                     notifyIcon.Icon = SystemIcons.Application;
                     notifyIcon.Text = "Pachin Agent - متصل";
                     notifyIcon.ShowBalloonTip(3000, "اتصال مجدد", "ارتباط با مرکز برقرار شد.", ToolTipIcon.Info);
                     AddSimpleFeed("✅ ارتباط با سرور مرکزی دوباره برقرار شد.");
                 }
                 UpdateConnectionBadges();
             }
        }

        private void RestoreWindow() { this.Show(); this.WindowState = FormWindowState.Normal; this.BringToFront(); }

        protected override void OnResize(EventArgs e) { base.OnResize(e); if (this.WindowState == FormWindowState.Minimized) this.Hide(); }

        private void ShowPopupAlert(string title, string message)
        {
            if (this.InvokeRequired) { this.Invoke((MethodInvoker)(() => ShowPopupAlert(title, message))); return; }
            AddSimpleFeed($"🔔 {title}: {message.Replace("\n", " | ")}");
            StickyNotificationForm.ShowSticky(title, message);
        }

        private void SetUserStatus(string statusText, bool isBusy, bool logToFeed = false)
        {
            if (this.IsDisposed) return;
            if (this.InvokeRequired) { this.Invoke((MethodInvoker)(() => SetUserStatus(statusText, isBusy, logToFeed))); return; }

            if (lblCurrentStatus != null)
            {
                lblCurrentStatus.Text = isBusy ? $"⏳ {statusText}" : $"✅ {statusText}";
                lblCurrentStatus.ForeColor = isBusy ? Color.FromArgb(180, 83, 9) : Color.FromArgb(15, 118, 110);
            }
            if (lblLastCheck != null)
            {
                lblLastCheck.Text = $"آخرین بروزرسانی: {DateTime.Now:HH:mm:ss}";
            }
            if (logToFeed)
            {
                AddSimpleFeed(statusText);
            }
        }

        private void AddSimpleFeed(string text)
        {
            if (this.IsDisposed || lstSimpleEvents == null) return;
            if (this.InvokeRequired) { this.Invoke((MethodInvoker)(() => AddSimpleFeed(text))); return; }

            string line = $"[{DateTime.Now:HH:mm:ss}]  {text}";
            lstSimpleEvents.Items.Insert(0, line);
            while (lstSimpleEvents.Items.Count > 60)
            {
                lstSimpleEvents.Items.RemoveAt(lstSimpleEvents.Items.Count - 1);
            }
        }

        private void UpdateConnectionBadges()
        {
            if (lblNetBadge != null)
            {
                lblNetBadge.Text = _isNetworkHealthy ? "● سرور مرکزی: متصل" : "● سرور مرکزی: قطع";
                lblNetBadge.ForeColor = _isNetworkHealthy ? Color.FromArgb(21, 128, 61) : Color.FromArgb(185, 28, 28);
            }
            if (lblDbBadge != null)
            {
                lblDbBadge.Text = _isDbHealthy ? "● حسابداری: متصل" : "● حسابداری: خطا";
                lblDbBadge.ForeColor = _isDbHealthy ? Color.FromArgb(21, 128, 61) : Color.FromArgb(185, 28, 28);
            }
        }

        private async Task OrchestrateTasks()
        {
            if (!await _semaphore.WaitAsync(0)) return; 
            try
            {
                SetUserStatus("در حال بررسی سفارش‌ها و صف‌ها...", true);

                if ((DateTime.Now - _lastHeartbeat).TotalHours >= 1)
                {
                    _logger.LogInformation("مانیتورینگ: سیستم فعال است.");
                    _lastHeartbeat = DateTime.Now;
                }
                
                await _pullService.PullAndProcessTasks();
                
                // --- پردازش هوشمند صف چاپ فاکتورهای ۵۷ میلی‌متری (تاریخ: 1404/12/08) ---
                try
                {
                    await _printSyncService.CheckAndProcessPrintQueueAsync();
                }
                catch (Exception exPrint)
                {
                    _logger.LogError(exPrint, "خطا در پردازش صف پرینت فاکتورها.");
                }
                
                try {
                    SetUserStatus("در حال بررسی اسناد جدید حسابداری...", true);
                    await ScanAccountingLogs();
                    await ProcessQueueBatch(20); // --- Send MAX 20 items per 1-minute cycle ---
                    if (!_isDbHealthy) _isDbHealthy = true;
                    UpdateConnectionBadges();
                    SetUserStatus("آماده و در حال پایش خودکار", false);
                }
                catch (Exception ex)
                {
                    _isDbHealthy = false;
                    UpdateConnectionBadges();
                    _logger.LogError(ex, "خطا در پردازش وظایف.");
                    SetUserStatus("خطا در ارتباط با دیتابیس حسابداری", false, logToFeed: true);
                }
            }
            finally { _semaphore.Release(); }
        }

        private async Task ScanAccountingLogs()
        {
            using var conn = new SqlConnection(_accountingConn);
            var logs = (await conn.QueryAsync<LogEntry>(
                "SELECT TOP 50 sqlind, type, code, sh, userno, datetime FROM log WHERE sqlind > @LastId ORDER BY sqlind",
                new { LastId = lastProcessedLogId })).ToList();

            if (!logs.Any()) return;

            foreach (var log in logs)
            {
                // Skip logs explicitly tagged for no-sync
                if (!string.IsNullOrEmpty(log.sh) && log.sh.Contains("[AUTO_NO_SYNC]"))
                {
                    _logger.LogInformation($"Skipping no-sync log (LogID: {log.sqlind}): {log.sh}");
                    lastProcessedLogId = log.sqlind;
                    continue;
                }

                var details = await GetEventDetails(log, conn);
                if (details != null)
                {
                    var payload = JsonSerializer.Serialize(new { 
                        SourceLogId = log.sqlind, 
                        EventType = details.Value.EventType, 
                        DocumentCode = log.code, 
                        BerelianUserNo = log.userno,
                        Timestamp = log.datetime, 
                        Snapshot = details.Value.Snapshot 
                    });

                    using var qConn = new SqlConnection(_queueConn);
                    await qConn.ExecuteAsync("INSERT INTO CentralSyncQueue (SourceLogId, EventType, Payload) VALUES (@Sid, @Type, @Pay)", 
                        new { Sid = log.sqlind, Type = details.Value.EventType, Pay = payload });
                    
                    _logger.LogInformation($" Captured: {details.Value.EventType} (LogID: {log.sqlind})");
                }
                lastProcessedLogId = log.sqlind;
            }
            SaveLastProcessedLogId(lastProcessedLogId);
        }

        private async Task ProcessQueueBatch(int maxItems)
        {
            using var conn = new SqlConnection(_queueConn);
            
            while (true)
            {
                var batch = (await conn.QueryAsync<QueuedEvent>(
                    $"SELECT TOP {maxItems} Id, SourceLogId, Payload FROM CentralSyncQueue WHERE Status = 'Pending' ORDER BY Id")).ToList();

                if (!batch.Any()) break;

                try
                {
                    var sb = new StringBuilder();
                    sb.Append("[");
                    for (int i = 0; i < batch.Count; i++)
                    {
                        sb.Append(batch[i].Payload);
                        if (i < batch.Count - 1) sb.Append(",");
                    }
                    sb.Append("]");

                    var requestContent = new StringContent(sb.ToString(), Encoding.UTF8, "application/json");
                    
                    _httpClient.DefaultRequestHeaders.Remove("X-API-KEY");
                    if (!string.IsNullOrEmpty(_apiKey))
                    {
                        _httpClient.DefaultRequestHeaders.Add("X-API-KEY", _apiKey);
                    }

                    var res = await _httpClient.PostAsync(_centralApiUrl.TrimEnd('/') + "/events.php", requestContent);

                    if (res.IsSuccessStatusCode)
                    {
                        var responseJson = await res.Content.ReadAsStringAsync();
                        using var doc = JsonDocument.Parse(responseJson);
                        var root = doc.RootElement;
                        
                        if (root.TryGetProperty("results", out var resultsElement) && resultsElement.ValueKind == JsonValueKind.Array)
                        {
                            foreach (var result in resultsElement.EnumerateArray())
                            {
                                long sourceLogId = 0;
                                if (result.TryGetProperty("id", out var idProp))
                                {
                                    if (idProp.ValueKind == JsonValueKind.Number)
                                    {
                                        sourceLogId = (long)idProp.GetDouble();
                                    }
                                    else if (idProp.ValueKind == JsonValueKind.String)
                                    {
                                        if (double.TryParse(idProp.GetString(), out var dVal)) sourceLogId = (long)dVal;
                                    }
                                }

                                string status = result.GetProperty("status").GetString() ?? "unknown";
                                
                                if (sourceLogId > 0)
                                {
                                    if (status == "success")
                                    {
                                        await conn.ExecuteAsync("DELETE FROM CentralSyncQueue WHERE SourceLogId = @Sid", new { Sid = sourceLogId });
                                        _logger.LogInformation($"ارسال موفق: LogId {sourceLogId}");
                                    }
                                    else
                                    {
                                        string error = result.TryGetProperty("error", out var errProp) ? errProp.GetString() : "Unknown error";
                                        await conn.ExecuteAsync("UPDATE CentralSyncQueue SET Status = 'Failed', LastError = @Err WHERE SourceLogId = @Sid", new { Err = error, Sid = sourceLogId });
                                        _logger.LogWarning($"خطا در سرور برای LogId {sourceLogId}: {error}");
                                    }
                                }
                            }
                        }
                        _logger.LogInformation($"بسته {batch.Count} تایی پردازش شد.");
                    }
                    else
                    {
                        string error = await res.Content.ReadAsStringAsync();
                        _logger.LogError($"خطای کلی در ارسال بسته: {res.StatusCode} - {error}");
                        break;
                    }
                }
                catch (Exception ex)
                {
                    _logger.LogError($"خطای شبکه در ارسال بسته: {ex.Message}");
                    HandleConnectivityIssue(true, "عدم ارتباط با سرور");
                    break;
                }
            }
        }

        private static string Normalize(string text) => text.Replace('ي', 'ی').Replace('ك', 'ک').Replace(" ", "").Trim();

        private async Task<(string EventType, object Snapshot)?> GetEventDetails(LogEntry log, SqlConnection conn)
        {
            string shNormalized = Normalize(log.sh);
            string table = "";
            bool isDelete = shNormalized.Contains("حذف");

            if (shNormalized.Contains("سندورود") || shNormalized.Contains("سفارش") || shNormalized.Contains("خرید")) { table = "vorod"; }
            else if (shNormalized.Contains("سندخروج") || shNormalized.Contains("پیش") || shNormalized.Contains("فروش")) { table = "khoroj"; }
            else return null;

            // Use log.code directly as the unique identifier (Code) for the invoice
            int docId = (int)log.code;

            var header = await conn.QueryFirstOrDefaultAsync<InvoiceHeader>($@"
                SELECT code as Code, tcode as CustomerCode, fshom as InvoiceNumber, 
                       tarikh as Date, m_kol as TotalAmount, node as WarehouseId, 
                       nfacsh as Status, sh as Comment FROM {table} WITH (NOLOCK) WHERE code = @Id", new { Id = docId });
            
            // DATE: 1404-12-03 (2026-02-22) BUGFIX
            // HARD DELETION HANDLING: If record is completely deleted from vorod/khoroj, header will be null.
            // We MUST still send the *_DELETED event so the central server can restore inventory!
            if (header == null) 
            {
                if (!isDelete) return null; // If not delete and not found, ignore

                string fallbackType = "UNKNOWN";
                if (table == "vorod")
                {
                    if (shNormalized.Contains("مرجوع") || shNormalized.Contains("برگشت")) 
                        fallbackType = "SALE_RETURN_DELETED";
                    else if (shNormalized.Contains("تغيير") || shNormalized.Contains("تغییر")) 
                        fallbackType = "UNKNOWN_VOROD_DOCUMENT_UPDATED"; // should not happen on delete but just in case
                    else if (shNormalized.Contains("سفارش")) 
                        fallbackType = "PURCHASE_ORDER_DELETED";
                    else if (shNormalized.Contains("خريد") || shNormalized.Contains("خرید")) 
                        fallbackType = "PURCHASE_INVOICE_DELETED";
                    else 
                        fallbackType = "UNKNOWN_VOROD_DOCUMENT_DELETED";
                }
                else if (table == "khoroj")
                {
                    if (shNormalized.Contains("پيش") || shNormalized.Contains("پیش")) 
                        fallbackType = "PROFORMA_INVOICE_DELETED";
                    else if (shNormalized.Contains("فروش")) 
                        fallbackType = "SALE_INVOICE_DELETED";
                    else 
                        fallbackType = "UNKNOWN_KHOROJ_DOCUMENT_DELETED";
                }
                
                // Return empty snapshot for hard deletes
                return (fallbackType, new { Header = (InvoiceHeader)null, Items = new List<InvoiceItem>() });
            }

            var items = (await conn.QueryAsync<InvoiceItem>($@"
                SELECT ir.kcode as ItemCode, k.ucode as SKU, ir.ted as Quantity, 
                       ir.gh as Price, ir.sh as Description, ir.anbcode as WarehouseId 
                FROM {table}r ir WITH (NOLOCK)
                LEFT JOIN kala k WITH (NOLOCK) ON ir.kcode = k.code 
                WHERE ir.fcode = @Id", new { Id = docId })).ToList();
            
            string status = Normalize(header.Status ?? "");
            string type = "UNKNOWN";

            if (table == "vorod")
            {
                // ALSO use shNormalized as a backup if status is empty
                if (status.Contains("مرجوع") || status.Contains("برگشت") || shNormalized.Contains("مرجوع")) 
                    type = isDelete ? "SALE_RETURN_DELETED" : "SALE_RETURN_UPDATED";
                else if (status.Contains("سفارش") || shNormalized.Contains("سفارش")) 
                    type = isDelete ? "PURCHASE_ORDER_DELETED" : "PURCHASE_ORDER_UPDATED";
                else if (status.Contains("خريد") || status.Contains("خرید") || shNormalized.Contains("خريد")) 
                    type = isDelete ? "PURCHASE_INVOICE_DELETED" : "PURCHASE_INVOICE_UPDATED";
                else 
                    type = isDelete ? "UNKNOWN_VOROD_DOCUMENT_DELETED" : "UNKNOWN_VOROD_DOCUMENT_UPDATED";
            }
            else if (table == "khoroj")
            {
                if (status.Contains("فروش") || shNormalized.Contains("فروش")) 
                    type = isDelete ? "SALE_INVOICE_DELETED" : "SALE_INVOICE_UPDATED";
                else if (status.Contains("پيش") || status.Contains("پیش") || shNormalized.Contains("پيش")) 
                    type = isDelete ? "PROFORMA_INVOICE_DELETED" : "PROFORMA_INVOICE_UPDATED";
                else 
                    type = isDelete ? "UNKNOWN_KHOROJ_DOCUMENT_DELETED" : "UNKNOWN_KHOROJ_DOCUMENT_UPDATED";
            }

            return (type, new { Header = header, Items = items });
        }

        private void LoadLastProcessedLogId() { if (File.Exists(lastLogIdFilePath) && long.TryParse(File.ReadAllText(lastLogIdFilePath), out long id)) lastProcessedLogId = id; }
        private void SaveLastProcessedLogId(long id) => File.WriteAllText(lastLogIdFilePath, id.ToString());

        private void InitializeComponent()
        {
            this.txtLog = new System.Windows.Forms.RichTextBox();
            this.lstSimpleEvents = new System.Windows.Forms.ListBox();
            this.statusHeaderPanel = new System.Windows.Forms.Panel();
            this.lblCurrentStatus = new System.Windows.Forms.Label();
            this.lblLastCheck = new System.Windows.Forms.Label();
            this.lblNetBadge = new System.Windows.Forms.Label();
            this.lblDbBadge = new System.Windows.Forms.Label();
            this.btnToggleLogs = new System.Windows.Forms.Button();

            var bottomPanel = new System.Windows.Forms.FlowLayoutPanel();
            var btnManualSync = new System.Windows.Forms.Button();
            var btnRetryFailed = new System.Windows.Forms.Button();
            // --- دکمه‌های کنترل پرینتر ۵۷mm (تاریخ: 1404/12/08) ---
            var btnReprintLast = new System.Windows.Forms.Button();
            var btnTestPrinter = new System.Windows.Forms.Button();

            this.SuspendLayout();

            this.RightToLeft = System.Windows.Forms.RightToLeft.Yes;
            this.RightToLeftLayout = true;
            this.BackColor = System.Drawing.Color.FromArgb(248, 250, 252);

            //
            // هدر وضعیت کاربرپسند بالای صفحه
            //
            this.statusHeaderPanel.Dock = System.Windows.Forms.DockStyle.Top;
            this.statusHeaderPanel.Height = 76;
            this.statusHeaderPanel.BackColor = System.Drawing.Color.White;
            this.statusHeaderPanel.Padding = new System.Windows.Forms.Padding(14, 10, 14, 10);

            this.lblCurrentStatus.Text = "⏳ در حال راه‌اندازی سرویس پاچین...";
            this.lblCurrentStatus.Font = new System.Drawing.Font("Tahoma", 11F, System.Drawing.FontStyle.Bold);
            this.lblCurrentStatus.ForeColor = System.Drawing.Color.FromArgb(15, 118, 110);
            this.lblCurrentStatus.AutoSize = true;
            this.lblCurrentStatus.Location = new System.Drawing.Point(16, 12);

            this.lblLastCheck.Text = "آخرین بروزرسانی: --:--:--";
            this.lblLastCheck.Font = new System.Drawing.Font("Tahoma", 8.5F, System.Drawing.FontStyle.Regular);
            this.lblLastCheck.ForeColor = System.Drawing.Color.FromArgb(100, 116, 139);
            this.lblLastCheck.AutoSize = true;
            this.lblLastCheck.Location = new System.Drawing.Point(18, 44);

            this.lblNetBadge.Text = "● سرور مرکزی: متصل";
            this.lblNetBadge.Font = new System.Drawing.Font("Tahoma", 8.5F, System.Drawing.FontStyle.Bold);
            this.lblNetBadge.ForeColor = System.Drawing.Color.FromArgb(21, 128, 61);
            this.lblNetBadge.AutoSize = true;
            this.lblNetBadge.Anchor = AnchorStyles.Top | AnchorStyles.Left;
            this.lblNetBadge.Location = new System.Drawing.Point(560, 14);

            this.lblDbBadge.Text = "● حسابداری: متصل";
            this.lblDbBadge.Font = new System.Drawing.Font("Tahoma", 8.5F, System.Drawing.FontStyle.Bold);
            this.lblDbBadge.ForeColor = System.Drawing.Color.FromArgb(21, 128, 61);
            this.lblDbBadge.AutoSize = true;
            this.lblDbBadge.Anchor = AnchorStyles.Top | AnchorStyles.Left;
            this.lblDbBadge.Location = new System.Drawing.Point(560, 42);

            this.statusHeaderPanel.Controls.Add(this.lblCurrentStatus);
            this.statusHeaderPanel.Controls.Add(this.lblLastCheck);
            this.statusHeaderPanel.Controls.Add(this.lblNetBadge);
            this.statusHeaderPanel.Controls.Add(this.lblDbBadge);

            //
            // لیست رویدادهای ساده و قابل فهم برای اپراتور
            //
            this.lstSimpleEvents.Dock = System.Windows.Forms.DockStyle.Fill;
            this.lstSimpleEvents.BackColor = System.Drawing.Color.FromArgb(248, 250, 252);
            this.lstSimpleEvents.ForeColor = System.Drawing.Color.FromArgb(30, 41, 59);
            this.lstSimpleEvents.Font = new System.Drawing.Font("Tahoma", 9.5F, System.Drawing.FontStyle.Regular);
            this.lstSimpleEvents.BorderStyle = System.Windows.Forms.BorderStyle.None;
            this.lstSimpleEvents.ItemHeight = 26;
            this.lstSimpleEvents.IntegralHeight = false;

            // 
            // txtLog (مخفی به‌صورت پیش‌فرض؛ با دکمه جزئیات فنی باز می‌شود)
            // 
            this.txtLog.BackColor = System.Drawing.Color.Black;
            this.txtLog.Dock = System.Windows.Forms.DockStyle.Bottom;
            this.txtLog.Font = new System.Drawing.Font("Consolas", 9.5F, System.Drawing.FontStyle.Regular, System.Drawing.GraphicsUnit.Point);
            this.txtLog.ForeColor = System.Drawing.Color.Lime;
            this.txtLog.Height = 180;
            this.txtLog.Name = "txtLog";
            this.txtLog.ReadOnly = true;
            this.txtLog.Visible = false;
            this.txtLog.Text = "";

            // 
            // bottomPanel
            // 
            bottomPanel.Dock = System.Windows.Forms.DockStyle.Bottom;
            bottomPanel.Height = 46;
            bottomPanel.BackColor = System.Drawing.Color.White;
            bottomPanel.FlowDirection = System.Windows.Forms.FlowDirection.RightToLeft;
            bottomPanel.Padding = new System.Windows.Forms.Padding(8, 6, 8, 6);
            bottomPanel.Controls.Add(btnManualSync);
            bottomPanel.Controls.Add(btnRetryFailed);
            bottomPanel.Controls.Add(btnReprintLast);
            bottomPanel.Controls.Add(btnTestPrinter);
            bottomPanel.Controls.Add(this.btnToggleLogs);

            //
            // btnToggleLogs
            //
            this.btnToggleLogs.Text = "نمایش جزئیات فنی";
            this.btnToggleLogs.AutoSize = true;
            this.btnToggleLogs.Click += (s, e) =>
            {
                this.txtLog.Visible = !this.txtLog.Visible;
                this.btnToggleLogs.Text = this.txtLog.Visible ? "مخفی کردن جزئیات فنی" : "نمایش جزئیات فنی";
            };

            // 
            // btnManualSync
            // 
            btnManualSync.Text = "ارسال دستی صف";
            btnManualSync.AutoSize = true;
            btnManualSync.Click += async (s, e) => 
            {
                btnManualSync.Enabled = false;
                _logger.LogInformation("درخواست ارسال دستی صف...");
                await OrchestrateTasks();
                MessageBox.Show("عملیات ارسال صف انجام شد.", "پایان عملیات", MessageBoxButtons.OK, MessageBoxIcon.Information);
                btnManualSync.Enabled = true;
            };

            // 
            // btnRetryFailed
            // 
            btnRetryFailed.Text = "ارسال مجدد خطاها";
            btnRetryFailed.AutoSize = true;
            btnRetryFailed.Click += async (s, e) => 
            {
                btnRetryFailed.Enabled = false;
                try {
                    using var conn = new SqlConnection(_queueConn);
                    int count = await conn.ExecuteAsync("UPDATE CentralSyncQueue SET Status = 'Pending' WHERE Status = 'Failed'");
                    _logger.LogInformation($"تعداد {count} آیتم ناموفق برای ارسال مجدد در صف قرار گرفتند.");
                    MessageBox.Show($"{count} آیتم به وضعیت در انتظار تغییر یافتند.", "ارسال مجدد", MessageBoxButtons.OK, MessageBoxIcon.Information);
                } catch (Exception ex) {
                    _logger.LogError(ex, "خطا در ریست کردن آیتمهای ناموفق");
                    MessageBox.Show("خطا: " + ex.Message);
                } finally {
                    btnRetryFailed.Enabled = true;
                }
            };

            // 
            // btnReprintLast
            // 
            btnReprintLast.Text = "چاپ مجدد آخرین فاکتور";
            btnReprintLast.AutoSize = true;
            btnReprintLast.Click += async (s, e) =>
            {
                btnReprintLast.Enabled = false;
                try
                {
                    _logger.LogInformation("درخواست دستی چاپ مجدد آخرین فاکتور...");
                    var res = await _printSyncService.ReprintLastOrderAsync();
                    MessageBox.Show(res.Message, "چاپ مجدد فاکتور", MessageBoxButtons.OK, res.Success ? MessageBoxIcon.Information : MessageBoxIcon.Warning);
                }
                catch (Exception ex)
                {
                    _logger.LogError(ex, "خطا در چاپ مجدد آخرین فاکتور.");
                    MessageBox.Show("خطا: " + ex.Message);
                }
                finally
                {
                    btnReprintLast.Enabled = true;
                }
            };

            // 
            // btnTestPrinter
            // 
            btnTestPrinter.Text = "تست پرینتر ۵۷mm";
            btnTestPrinter.AutoSize = true;
            btnTestPrinter.Click += async (s, e) =>
            {
                btnTestPrinter.Enabled = false;
                try
                {
                    _logger.LogInformation("درخواست چاپ برگه تست پرینتر ۵۷mm...");
                    var res = await _receiptPrintService.PrintTestReceiptAsync();
                    MessageBox.Show(res.Message, "تست پرینتر ۵۷mm", MessageBoxButtons.OK, res.Success ? MessageBoxIcon.Information : MessageBoxIcon.Warning);
                }
                catch (Exception ex)
                {
                    _logger.LogError(ex, "خطا در ارسال برگه تست پرینتر.");
                    MessageBox.Show("خطا: " + ex.Message);
                }
                finally
                {
                    btnTestPrinter.Enabled = true;
                }
            };

            this.AutoScaleDimensions = new System.Drawing.SizeF(7F, 15F);
            this.AutoScaleMode = System.Windows.Forms.AutoScaleMode.Font;
            this.ClientSize = new System.Drawing.Size(760, 460);
            this.Controls.Add(this.lstSimpleEvents);
            this.Controls.Add(this.txtLog);
            this.Controls.Add(this.statusHeaderPanel);
            this.Controls.Add(bottomPanel);
            this.Name = "MainForm";
            this.Text = "Pachin Agent 3.7 (دستیار هوشمند پاچین)";
            this.ResumeLayout(false);
        }
    }

    public class InvoiceHeader 
    { 
        [JsonPropertyName("Code")] public int Code { get; set; } 
        [JsonPropertyName("CustomerCode")] public int CustomerCode { get; set; } 
        [JsonPropertyName("InvoiceNumber")] public double InvoiceNumber { get; set; } 
        [JsonPropertyName("Date")] public int Date { get; set; } 
        [JsonPropertyName("TotalAmount")] public double TotalAmount { get; set; } 
        [JsonPropertyName("WarehouseId")] public int WarehouseId { get; set; } 
        [JsonPropertyName("Status")] public string? Status { get; set; } 
        [JsonPropertyName("Comment")] public string? Comment { get; set; } 
    }
    
    public class InvoiceItem 
    { 
        [JsonPropertyName("ItemCode")] public int ItemCode { get; set; } 
        [JsonPropertyName("SKU")] public string? SKU { get; set; } 
        [JsonPropertyName("Quantity")] public double Quantity { get; set; } 
        [JsonPropertyName("Price")] public double Price { get; set; } 
        [JsonPropertyName("Description")] public string? Description { get; set; } 
        [JsonPropertyName("WarehouseId")] public int WarehouseId { get; set; } 
    }
}