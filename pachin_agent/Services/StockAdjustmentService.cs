using Dapper;
using Microsoft.Data.SqlClient;
using Microsoft.Extensions.Configuration;
using Microsoft.Extensions.Logging;
using System;
using System.Collections.Generic;
using System.Globalization;
using System.Linq;
using System.Threading.Tasks;

namespace pachin_agent.Services
{
    public class StockAdjustmentService
    {
        private readonly IConfiguration _config;
        private readonly ILogger<StockAdjustmentService> _logger;
        private readonly CentralApiService _centralApiService;
        private readonly int _nodeId;
        private const int PurchaseOrderTCode = 33;
        private const int ProformaInvoiceTCode = 13;

        public StockAdjustmentService(IConfiguration config, ILogger<StockAdjustmentService> logger, CentralApiService centralApiService)
        {
            _config = config;
            _logger = logger;
            _centralApiService = centralApiService;
            _nodeId = _config.GetValue<int>("ApiSettings:DefaultNodeId");
            if (_nodeId == 0) _nodeId = 100;
        }

        /// <summary>
        /// Creates or reuses exactly one Brilian proforma for a finalized Pachin order.
        /// The deterministic marker is stored in khoroj.sh so retries after a lost HTTP
        /// response can find the already committed document instead of creating a duplicate.
        /// </summary>
        public async Task<OrderProformaResult> CreateOrderProformaAsync(StockAdjustmentServiceRequest request, string orderId)
        {
            if (request == null) throw new ArgumentNullException(nameof(request));
            orderId = (orderId ?? string.Empty).Trim();
            if (string.IsNullOrWhiteSpace(orderId)) throw new ArgumentException("Pachin order ID is required.", nameof(orderId));
            if (request.Items == null || !request.Items.Any())
                throw new InvalidOperationException("The aggregated order proforma has no items.");

            string marker = BuildOrderDocumentMarker(orderId);
            var normalizedItems = new List<StockAdjustmentItem>();
            foreach (var item in request.Items)
            {
                if (item == null || string.IsNullOrWhiteSpace(item.Sku) || item.Quantity == 0)
                    throw new InvalidOperationException("An aggregated proforma line has an empty SKU or zero quantity.");

                decimal unitPrice = item.UnitPrice ?? item.PurchasePrice;
                if (unitPrice < 0) throw new InvalidOperationException($"Negative unit price for SKU {item.Sku}.");

                normalizedItems.Add(new StockAdjustmentItem
                {
                    Sku = item.Sku.Trim(),
                    Quantity = -Math.Abs(item.Quantity),
                    PurchasePrice = unitPrice,
                    UnitPrice = unitPrice,
                    ItemCode = item.ItemCode,
                    WarehouseId = item.WarehouseId ?? (request.PrimaryWarehouseId > 0 ? request.PrimaryWarehouseId : _nodeId)
                });
            }

            request.Items = normalizedItems;
            request.IsDelta = true;
            request.AdjustmentType = "order_proforma";
            request.Comment = marker;
            request.Sku = normalizedItems[0].Sku;

            int targetTCode = (request.TCode.HasValue && request.TCode.Value > 0) ? request.TCode.Value : ProformaInvoiceTCode;

            var existingDocument = await FindOrderProformaDocumentAsync(marker, targetTCode);
            if (existingDocument != null)
            {
                existingDocument.AlreadyExisted = true;
                _logger.LogWarning("Reusing existing Brilian proforma {DocumentNumber} for Pachin order {OrderId}.", existingDocument.DocumentNumber, orderId);
                return existingDocument;
            }

            await AdjustStockAsync(request);

            var createdDocument = await FindOrderProformaDocumentAsync(marker, targetTCode);
            if (createdDocument == null)
                throw new InvalidOperationException($"Brilian did not return a proforma for Pachin order {orderId}; no document with marker {marker} was found.");

            createdDocument.AlreadyExisted = false;
            return createdDocument;
        }

        private static string BuildOrderDocumentMarker(string orderId)
        {
            using var sha = System.Security.Cryptography.SHA256.Create();
            var hash = sha.ComputeHash(System.Text.Encoding.UTF8.GetBytes(orderId.Trim()));
            return "PCHORD-" + BitConverter.ToString(hash).Replace("-", "").Substring(0, 16);
        }

        private async Task<OrderProformaResult?> FindOrderProformaDocumentAsync(string marker, int? tcode = null)
        {
            int effectiveTCode = (tcode.HasValue && tcode.Value > 0) ? tcode.Value : ProformaInvoiceTCode;
            var connectionString = _config.GetConnectionString("DefaultConnection");
            using var connection = new SqlConnection(connectionString);
            await connection.OpenAsync();
            return await connection.QuerySingleOrDefaultAsync<OrderProformaResult>(
                @"SELECT TOP 1 code AS DocumentCode, fshom AS DocumentNumber
                  FROM khoroj
                  WHERE CHARINDEX(@Marker, ISNULL(sh, '')) > 0 AND tcode = @TCode
                  ORDER BY code DESC",
                new { Marker = marker, TCode = effectiveTCode });
        }

        public async Task<int> AdjustStockAsync(StockAdjustmentServiceRequest request)
        {
            var items = request.Items ?? new List<StockAdjustmentItem>();
            if (!items.Any() && !string.IsNullOrEmpty(request.Sku))
            {
                items.Add(new StockAdjustmentItem { Sku = request.Sku, Quantity = request.Quantity, PurchasePrice = request.PurchasePrice, ItemCode = request.ItemCode });
            }

            if (!items.Any()) return 0;

            var connectionString = _config.GetConnectionString("DefaultConnection");
            using var connection = new SqlConnection(connectionString);
            await connection.OpenAsync();

            var operations = new List<dynamic>();
            bool success = false;

            // --- Phase 1: Database Transaction ---
            using (var transaction = connection.BeginTransaction())
            {
                try
                {
                    // Serialize duplicate deliveries of the same order in SQL Server and
                    // re-check the marker under the transaction before inserting a document.
                    if (request.AdjustmentType == "order_proforma")
                    {
                        string marker = Truncate(request.Comment ?? "", 30);
                        await connection.ExecuteAsync(
                            @"DECLARE @lockResult int;
                              EXEC @lockResult = sp_getapplock
                                  @Resource = @Resource,
                                  @LockMode = 'Exclusive',
                                  @LockOwner = 'Transaction',
                                  @LockTimeout = 15000;
                              IF @lockResult < 0 RAISERROR('Could not acquire Pachin order proforma lock.', 16, 1);",
                            new { Resource = "PachinOrderProforma:" + marker },
                            transaction);

                        int lookupTCode = (request.TCode.HasValue && request.TCode.Value > 0) ? request.TCode.Value : ProformaInvoiceTCode;
                        var existingNumber = await connection.QuerySingleOrDefaultAsync<int?>(
                            @"SELECT TOP 1 fshom FROM khoroj
                              WHERE CHARINDEX(@Marker, ISNULL(sh, '')) > 0 AND tcode = @TCode",
                            new { Marker = marker, TCode = lookupTCode }, transaction);
                        if (existingNumber.HasValue)
                        {
                            await transaction.CommitAsync();
                            _logger.LogInformation("Order proforma {Marker} already exists in Brilian as document {DocumentNumber}.", marker, existingNumber.Value);
                            return 0;
                        }
                    }

                    foreach (var item in items)
                    {
                        int? itemCode = item.ItemCode ?? request.ItemCode;
                        
                        if (itemCode == null)
                        {
                            // Fallback lookup if central server didn't provide it
                            itemCode = await connection.QuerySingleOrDefaultAsync<int?>("SELECT code FROM kala WHERE ucode = @Sku", new { item.Sku }, transaction);
                        }

                        if (itemCode == null)
                        {
                            if (request.AdjustmentType == "order_proforma")
                                throw new InvalidOperationException($"SKU {item.Sku} is not mapped to a Brilian item code; refusing to create an incomplete order proforma.");
                            continue;
                        }

                        var targetWarehouseId = item.WarehouseId ?? request.PrimaryWarehouseId;
                        var primaryWarehouseStock = await connection.QuerySingleOrDefaultAsync<decimal>(
                            "SELECT ISNULL(mojodi, 0) FROM anbar1 WHERE kalcode = @KalaCode AND anbcode = @WarehouseId",
                            new { KalaCode = itemCode.Value, WarehouseId = targetWarehouseId }, transaction);

                        decimal difference;
                        if (request.IsDelta)
                            difference = item.Quantity;
                        else
                            difference = item.Quantity - primaryWarehouseStock;

                        _logger.LogInformation("Stock Check: SKU={Sku}, Target={Target}, CurrentStock={Current}, Difference={Diff}, IsDelta={IsDelta}",
                            item.Sku, item.Quantity, primaryWarehouseStock, difference, request.IsDelta);

                        if (difference == 0 && !request.AllowSecondaryWarehouseConsumption) continue;

                        operations.Add(new { Item = item, ItemCode = itemCode.Value, Difference = difference, CurrentStock = primaryWarehouseStock, TargetWarehouseId = targetWarehouseId });
                    }

                    if (!operations.Any())
                    {
                         // No DB changes needed, report success immediately outside transaction
                         // But since we are inside try, we can just commit (do nothing) and handle reporting below.
                    }
                    else
                    {
                        var inputs = operations.Where(o => o.Difference > 0).ToList();
                        var outputs = operations.Where(o => o.Difference < 0).ToList();

                        int? purchaseFshom = null;
                        int? proformaFshom = null;

                        if (inputs.Any()) purchaseFshom = await CreateBulkPurchaseOrderAsync(connection, transaction, inputs, request);
                        if (outputs.Any()) proformaFshom = await CreateBulkProformaInvoiceAsync(connection, transaction, outputs, request);

                        // Store doc numbers in operations by adding a new property via a new list wrapper
                        var finalizedOperations = new List<dynamic>();
                        foreach (var op in operations)
                        {
                            finalizedOperations.Add(new {
                                op.Item,
                                op.ItemCode,
                                op.Difference,
                                DocumentNumber = op.Difference > 0 ? purchaseFshom : proformaFshom
                            });
                        }
                        
                        operations = finalizedOperations;
                    }

                    await transaction.CommitAsync();
                    success = true;
                }
                catch (Exception ex)
                {
                    await transaction.RollbackAsync();
                    _logger.LogError(ex, "Error processing bulk stock adjustment.");
                    if (request.AdjustmentType == "order_proforma")
                        throw;
                    foreach (var item in items)
                        await _centralApiService.SendSyncStatusToCentral(item.Sku, "FAILED", ex.Message);
                    return 0;
                }
            }

            // --- Phase 2: Notify Central Server (Outside Transaction) ---
            if (success && request.AdjustmentType != "order_proforma")
            {
                if (!operations.Any())
                {
                    foreach(var i in items) await _centralApiService.SendSyncStatusToCentral(i.Sku, "SYNCED", "No change needed.");
                }
                else
                {
                    foreach(var op in operations)
                    {
                        string msg = $"شماره سند: {op.DocumentNumber}";
                        // We swallow errors here so the local DB remains consistent
                        try {
                            await _centralApiService.SendSyncStatusToCentral(op.Item.Sku, "SYNCED", msg);
                        } catch (Exception ex) {
                             _logger.LogWarning(ex, "Failed to report success for {Sku}", (string)op.Item.Sku);
                        }
                    }
                }
            }
            
            return operations.Count;
        }

        private static decimal ProformaUnitPrice(StockAdjustmentItem item, string adjustmentType)
        {
            return adjustmentType == "order_proforma" && item.UnitPrice.HasValue
                ? item.UnitPrice.Value
                : item.PurchasePrice;
        }

        private static string Truncate(string? value, int maxLength)
        {
            if (string.IsNullOrEmpty(value)) return "";
            return value.Length <= maxLength ? value : value.Substring(0, maxLength);
        }

        private async Task<int> CreateBulkPurchaseOrderAsync(SqlConnection connection, SqlTransaction transaction, List<dynamic> operations, StockAdjustmentServiceRequest request)
        {
            decimal totalAmount = operations.Sum(o =>
            {
                var item = (StockAdjustmentItem)o.Item;
                decimal itemMaliat = item.MaliatPercent ?? request.MaliatPercent ?? 0m;
                return item.PurchasePrice * (decimal)o.Difference * (1m + (itemMaliat / 100m));
            });
            // Inputs increase stock. Respect request.TCode when provided; fallback to PurchaseOrderTCode (33)
            int tcodeToUse = (request.TCode.HasValue && request.TCode.Value > 0) ? request.TCode.Value : PurchaseOrderTCode;
            
            var sUnique = (await connection.QuerySingleAsync<double>("SELECT ISNULL(MAX(s_unique), 0) FROM counter", transaction: transaction)) + 1;
            var newFshom = (await connection.QuerySingleAsync<int>("SELECT ISNULL(MAX(fshom), 0) FROM vorod", transaction: transaction)) + 1;
            var newCode = (await connection.QuerySingleAsync<int>("SELECT ISNULL(MAX(code), 0) FROM vorod", transaction: transaction)) + 1;

            var pc = new PersianCalendar();
            var now = DateTime.Now;
            var date = int.Parse($"{pc.GetYear(now):D4}{pc.GetMonth(now):D2}{pc.GetDayOfMonth(now):D2}");

            await connection.ExecuteAsync("INSERT INTO vorod (code, fshom, tcode, roz, mah, sal, tarikh, nfacsh, node, s_unique, m_kol, albagi, nesieh, sh, desaf1, sesaf1, mtakh, nagdi, s_check, ntas, ticked, checked, dtakh, tozcode, unicode , project, seri, fshom2, tozcode2, tozcode3, fshom3, nodechecked , lastok, bid, sig , centerok, taxid, taxidok, scode,tozcode4, tozcode5) VALUES (@code, @fshom, @tcode, @roz, @mah, @sal, @tarikh, 'سفارش خريد', @node, @s_unique, @m_kol, 0, 0, @sh, 0, '', 0, 0, 0, 2, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, '', 0, '', 0, 0, 0, 0 )",
                new { code = newCode, fshom = newFshom, tcode = tcodeToUse, roz = pc.GetDayOfMonth(now), mah = pc.GetMonth(now), sal = pc.GetYear(now), tarikh = date, node = _nodeId, s_unique = sUnique, m_kol = totalAmount, sh = Truncate(request.Comment ?? "", 30) }, transaction);

            int sIndex = 1;
            foreach (var op in operations)
            {
                decimal quantity = op.Difference;
                var lineItem = (StockAdjustmentItem)op.Item;
                decimal lineMaliatPercent = lineItem.MaliatPercent ?? request.MaliatPercent ?? 0m;
                string lineComment = !string.IsNullOrWhiteSpace(lineItem.Comment)
                    ? lineItem.Comment
                    : (request.AdjustmentType == "stock_adjustment" ? "[STOCK_ADJ] اصلاح انبارگردانی سیستمی" : (request.Comment ?? ""));

                var vorodrDetail = new {
                    fcode = newCode, kcode = op.ItemCode, gh = lineItem.PurchasePrice, ted = quantity, ted2 = quantity, 
                    s_index = sIndex, anbcode = op.TargetWarehouseId, tarikh = date, nfacsh = (short)1, node = _nodeId,
                    s_unique = sUnique, tcode = tcodeToUse, gindex = (long)newCode * 10000 + sIndex, fshom = newFshom,
                    sh = Truncate(lineComment, 50), 
                    Ticked = false, Checked = false, 
                    Takhdar = 0, Maliat = (double)lineMaliatPercent, tam4 = 0, takh = 0, tam5 = 0, tam6 = 0, nodechecked = 0,
                    seri = 0, fshom2 = 0, bid = 0, Project = 0, Arz = (short)1, Arzzarib = 1.0
                };

                string insertSql = @"INSERT INTO vorodr (
                    fcode, kcode, gh, ted, ted2, s_index, anbcode, tarikh, nfacsh, node, s_unique, tcode, gindex, fshom, 
                    sh, Ticked, Checked, Takhdar, Maliat, tam4, takh, tam5, tam6, nodechecked,
                    seri, fshom2, bid, Project, Arz, Arzzarib
                ) VALUES (
                    @fcode, @kcode, @gh, @ted, @ted2, @s_index, @anbcode, @tarikh, @nfacsh, @node, @s_unique, @tcode, @gindex, @fshom,
                    @sh, @Ticked, @Checked, @Takhdar, @Maliat, @tam4, @takh, @tam5, @tam6, @nodechecked,
                    @seri, @fshom2, @bid, @Project, @Arz, @Arzzarib
                )";
                
                await connection.ExecuteAsync(insertSql, vorodrDetail, transaction);

                // ---------------------------------------------------------------
                // آپدیت موجودی حسابداری (kala.mojpish / kalasa.mojpish)
                //
                // ⚠️ شرط مهم: فقط برای عملیات‌هایی که حسابداری خودش mojpish آپدیت نمی‌کند.
                //    برای رسید خرید خرده‌فروشی (retail_purchase_invoice) → حسابداری خودش انجام می‌دهد
                //    برای انبارگردانی (stock_adjustment) → حسابداری خودش هنگام تبدیل سفارش خرید/فاکتور انجام می‌دهد
                //
                // مرجع: CoVe Analysis — باگ ۱ (Double-Entry Prevention)
                // ---------------------------------------------------------------
                bool shouldSkipMojpish = request.AdjustmentType == "retail_purchase_invoice"
                    || request.AdjustmentType == "stock_adjustment"
                    || request.AdjustmentType == "online_return";

                if (!shouldSkipMojpish)
                {
                    // انبارگردانی: موجودی حسابداری را مستقیماً آپدیت می‌کنیم (Optimistic Lock)
                    var zarib = await connection.QuerySingleOrDefaultAsync<float?>("SELECT zarib FROM kala WHERE code = @KalaCode", new { KalaCode = op.ItemCode }, transaction) ?? 0;
                    decimal mojpish2_increase = (zarib > 1) ? (quantity / (decimal)zarib) : 0;
                    
                    var kala = await connection.QuerySingleAsync<dynamic>("SELECT ISNULL(mojpish, 0) as Mojpish, ISNULL(mojpish2, 0) as Mojpish2 FROM kala WHERE code = @KalaCode", new { KalaCode = op.ItemCode }, transaction);
                    var rowsKala = await connection.ExecuteAsync("UPDATE kala SET mojpish = @NewMojpish, mojpish2 = @NewMojpish2 WHERE code = @KalaCode AND ISNULL(mojpish, 0) = @OldMojpish", 
                        new { NewMojpish = (decimal)kala.Mojpish + quantity, NewMojpish2 = (decimal)kala.Mojpish2 + mojpish2_increase, KalaCode = op.ItemCode, OldMojpish = (decimal)kala.Mojpish }, transaction);
                    
                    if (rowsKala == 0) throw new InvalidOperationException($"Kala update failed (optimistic lock) for SKU {op.Item.Sku}");

                    var kalasa = await connection.QuerySingleAsync<dynamic>("SELECT ISNULL(mojpish, 0) as Mojpish, ISNULL(mojpish2, 0) as Mojpish2 FROM kalasa WHERE code = @KalaCode", new { KalaCode = op.ItemCode }, transaction);
                    var rowsKalasa = await connection.ExecuteAsync("UPDATE kalasa SET mojpish = @NewMojpish, mojpish2 = @NewMojpish2 WHERE code = @KalaCode AND ISNULL(mojpish, 0) = @OldMojpish", 
                        new { NewMojpish = (decimal)kalasa.Mojpish + quantity, NewMojpish2 = (decimal)kalasa.Mojpish2 + mojpish2_increase, KalaCode = op.ItemCode, OldMojpish = (decimal)kalasa.Mojpish }, transaction);

                    if (rowsKalasa == 0) throw new InvalidOperationException($"Kalasa update failed (optimistic lock) for SKU {op.Item.Sku}");
                }
                else
                {
                    _logger.LogInformation("آپدیت mojpish skip شد برای SKU {Sku} (نوع: {Type}) — حسابداری خودش هنگام تبدیل به فاکتور انجام می‌دهد.", (string)op.Item.Sku, request.AdjustmentType);
                }

                sIndex++;
            }
            
            // Generate a manual Log entry (so the Scanner detects this headless insertion)
            string logDate = $"{pc.GetYear(now):D4}/{pc.GetMonth(now):D2}/{pc.GetDayOfMonth(now):D2}-{now.Hour:D2}:{now.Minute:D2}:{now.Second:D2}";
            await connection.ExecuteAsync(@"INSERT INTO log (Datetime, Ind, Type, Stationno, Userno, Code, Sh) 
                VALUES (@Datetime, 1, 1, 1, 99, @Code, @Sh)", 
                new { Datetime = logDate, Code = (float)newCode, Sh = Truncate("[AUTO] ثبت سفارش خرید سیستمی", 50) }, transaction);

            await connection.ExecuteAsync("UPDATE counter SET s_unique = @s_unique", new { s_unique = sUnique }, transaction);
            
            return newFshom;
        }

        private async Task<int> CreateBulkProformaInvoiceAsync(SqlConnection connection, SqlTransaction transaction, List<dynamic> operations, StockAdjustmentServiceRequest request)
        {
            decimal totalAmount = operations.Sum(o =>
            {
                var item = (StockAdjustmentItem)o.Item;
                decimal itemMaliat = item.MaliatPercent ?? request.MaliatPercent ?? 0m;
                decimal unitPrice = ProformaUnitPrice(item, request.AdjustmentType);
                return unitPrice * Math.Abs((decimal)o.Difference) * (1m + (itemMaliat / 100m));
            });
            // Outputs decrease stock. Respect request.TCode when provided; fallback to ProformaInvoiceTCode (13)
            int tcodeToUse = (request.TCode.HasValue && request.TCode.Value > 0) ? request.TCode.Value : ProformaInvoiceTCode;

            var sUnique = (await connection.QuerySingleAsync<double>("SELECT ISNULL(MAX(s_unique), 0) FROM counter", transaction: transaction)) + 1;
            var newFshom = (await connection.QuerySingleAsync<int>("SELECT ISNULL(MAX(fshom), 0) FROM khoroj", transaction: transaction)) + 1;
            var newCode = (await connection.QuerySingleAsync<int>("SELECT ISNULL(MAX(code), 0) FROM khoroj", transaction: transaction)) + 1;

            var pc = new PersianCalendar();
            var now = DateTime.Now;
            int reqYear = pc.GetYear(now);
            int reqMonth = pc.GetMonth(now);
            int reqDay = pc.GetDayOfMonth(now);
            
            if (!string.IsNullOrWhiteSpace(request.InvoiceDate))
            {
                var trimmed = request.InvoiceDate.Trim();
                var parts = trimmed.Split(new[] { '/', '-', ' ', 'T' }, StringSplitOptions.RemoveEmptyEntries);
                if (parts.Length >= 3 && int.TryParse(parts[0], out int y) && int.TryParse(parts[1], out int m) && int.TryParse(parts[2], out int d))
                {
                    if (y >= 1300 && y < 1500)
                    {
                        // تاریخ مستقیماً شمسی است
                        reqYear = y;
                        reqMonth = m;
                        reqDay = d;
                    }
                    else if (y >= 1900 && y < 2200)
                    {
                        // تاریخ میلادی است، با InvariantCulture تبدیل دقیق به شمسی می‌شود
                        if (DateTime.TryParse(trimmed, CultureInfo.InvariantCulture, DateTimeStyles.None, out var parsedGregorian))
                        {
                            reqYear = pc.GetYear(parsedGregorian);
                            reqMonth = pc.GetMonth(parsedGregorian);
                            reqDay = pc.GetDayOfMonth(parsedGregorian);
                            now = parsedGregorian;
                        }
                    }
                }
            }

            var date = int.Parse($"{reqYear:D4}{reqMonth:D2}{reqDay:D2}");

            await connection.ExecuteAsync("INSERT INTO khoroj (code, fshom, tcode, roz, mah, sal, tarikh, nfacsh, node, s_unique, m_kol, albagi, nesieh, sh) VALUES (@code, @fshom, @tcode, @roz, @mah, @sal, @tarikh, 'پيش فاكتور', @node, @s_unique, @m_kol, 0, 0, @sh)", 
                new { 
                    code = newCode, 
                    fshom = newFshom, 
                    tcode = tcodeToUse, 
                    roz = reqDay, 
                    mah = reqMonth, 
                    sal = reqYear, 
                    tarikh = date, 
                    node = request.PrimaryWarehouseId > 0 ? request.PrimaryWarehouseId : _nodeId, // Use PrimaryWarehouseId for Header
                    s_unique = sUnique, 
                    m_kol = totalAmount, 
                    sh = Truncate(request.Comment ?? "", 30) 
                }, transaction);

            int sIndex = 1;
            foreach (var op in operations)
            {
                decimal qty = Math.Abs((decimal)op.Difference);
                var lineItem = (StockAdjustmentItem)op.Item;
                decimal lineMaliatPercent = lineItem.MaliatPercent ?? request.MaliatPercent ?? 0m;
                string lineComment = !string.IsNullOrWhiteSpace(lineItem.Comment)
                    ? lineItem.Comment
                    : (request.AdjustmentType == "stock_adjustment" ? "[STOCK_ADJ] " + (request.Comment ?? "اصلاح انبارگردانی سیستمی") : (request.Comment ?? ""));

                var khorojrDetail = new {
                    fcode = newCode, kcode = op.ItemCode, gh = ProformaUnitPrice(lineItem, request.AdjustmentType), ted = qty, ted2 = qty,
                    s_index = sIndex, anbcode = op.TargetWarehouseId, tarikh = date, nfacsh = (short)5, node = _nodeId,
                    s_unique = sUnique, tcode = tcodeToUse, gindex = (long)newCode * 10000 + sIndex, fshom = newFshom, sh = Truncate(lineComment, 50),
                    Ticked = false, Checked = false, 
                    Takhdar = 0, Maliat = (double)lineMaliatPercent, takh = 0, nodechecked = 0,
                    seri = 0, fshom2 = 0, bid = 0, Project = 0, Arz = (short)1, Arzzarib = 1.0
                };

                try 
                {
                    await connection.ExecuteAsync(@"INSERT INTO khorojr (
                        fcode, kcode, gh, ted, ted2, s_index, anbcode, tarikh, nfacsh, node, s_unique, tcode, gindex, fshom, 
                        sh, Ticked, Checked, Takhdar, Maliat, takh, nodechecked,
                        seri, fshom2, bid, Project, Arz, Arzzarib
                    ) VALUES (
                        @fcode, @kcode, @gh, @ted, @ted2, @s_index, @anbcode, @tarikh, @nfacsh, @node, @s_unique, @tcode, @gindex, @fshom, 
                        @sh, @Ticked, @Checked, @Takhdar, @Maliat, @takh, @nodechecked,
                        @seri, @fshom2, @bid, @Project, @Arz, @Arzzarib
                    )", khorojrDetail, transaction);
                }
                catch (Exception ex) when (ex.Message.Contains("Invalid column name"))
                {
                    var cols = await connection.QueryAsync<string>("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_NAME = 'khorojr'", transaction: transaction);
                    _logger.LogError("SQL Columns in khorojr table are actually: " + string.Join(", ", cols));
                    throw;
                }

                // Update Kala/Kalasa Stock (Optimistic Lock)
                // Skip for stock_adjustment — accounting handles mojpish during document conversion
                if (request.AdjustmentType == "stock_adjustment")
                {
                    _logger.LogInformation("پیش فاکتور: آپدیت mojpish skip شد برای SKU {Sku} (stock_adjustment) — حسابداری خودش انجام می‌دهد.", (string)op.Item.Sku);
                }
                else
                {
                var kalaMojpish = await connection.QuerySingleAsync<decimal>("SELECT ISNULL(mojpish, 0) FROM kala WHERE code = @KalaCode", new { KalaCode = op.ItemCode }, transaction);
                var rowsKala = await connection.ExecuteAsync("UPDATE kala SET mojpish = @NewMojpish WHERE code = @KalaCode AND ISNULL(mojpish, 0) = @OldMojpish", 
                    new { NewMojpish = kalaMojpish - qty, KalaCode = op.ItemCode, OldMojpish = kalaMojpish }, transaction);
                if (rowsKala == 0) throw new InvalidOperationException($"Kala update failed (optimistic lock) for SKU {op.Item.Sku}");

                var kalasaMojpish = await connection.QuerySingleAsync<decimal>("SELECT ISNULL(mojpish, 0) FROM kalasa WHERE code = @KalaCode", new { KalaCode = op.ItemCode }, transaction);
                var rowsKalasa = await connection.ExecuteAsync("UPDATE kalasa SET mojpish = @NewMojpish WHERE code = @KalaCode AND ISNULL(mojpish, 0) = @OldMojpish", 
                    new { NewMojpish = kalasaMojpish - qty, KalaCode = op.ItemCode, OldMojpish = kalasaMojpish }, transaction);
                if (rowsKalasa == 0) throw new InvalidOperationException($"Kalasa update failed (optimistic lock) for SKU {op.Item.Sku}");
                } // end if (!stock_adjustment)
                
                sIndex++;
            }
            
            // Generate a manual Log entry (so the Scanner detects this headless insertion)
            string logDate = $"{reqYear:D4}/{reqMonth:D2}/{reqDay:D2}-{now.Hour:D2}:{now.Minute:D2}:{now.Second:D2}";
            await connection.ExecuteAsync(@"INSERT INTO log (Datetime, Ind, Type, Stationno, Userno, Code, Sh) 
                VALUES (@Datetime, 1, 1, 1, 99, @Code, @Sh)", 
                new { Datetime = logDate, Code = (float)newCode, Sh = Truncate("[PACHIN_PROFORMA] ثبت پیش فاکتور فروش سیستمی", 50) }, transaction);

            await connection.ExecuteAsync("UPDATE counter SET s_unique = @s_unique", new { s_unique = sUnique }, transaction);
            
            return newFshom;
        }
    }
}