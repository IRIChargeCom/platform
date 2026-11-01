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
                    foreach (var item in items)
                    {
                        int? itemCode = item.ItemCode ?? request.ItemCode;
                        
                        if (itemCode == null)
                        {
                            // Fallback lookup if central server didn't provide it
                            itemCode = await connection.QuerySingleOrDefaultAsync<int?>("SELECT code FROM kala WHERE ucode = @Sku", new { item.Sku }, transaction);
                        }

                        if (itemCode == null) continue;

                        var targetWarehouseId = item.WarehouseId ?? request.PrimaryWarehouseId;
                        var primaryWarehouseStock = await connection.QuerySingleOrDefaultAsync<decimal>(
                            "SELECT ISNULL(mojodi, 0) FROM anbar1 WHERE kalcode = @KalaCode AND anbcode = @WarehouseId",
                            new { KalaCode = itemCode.Value, WarehouseId = targetWarehouseId }, transaction);

                        decimal difference;
                        if (request.IsDelta)
                            difference = item.Quantity;
                        else
                            difference = item.Quantity - primaryWarehouseStock;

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
                    foreach(var item in items) await _centralApiService.SendSyncStatusToCentral(item.Sku, "FAILED", ex.Message);
                    return 0;
                }
            }

            // --- Phase 2: Notify Central Server (Outside Transaction) ---
            if (success)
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

        private async Task<int> CreateBulkPurchaseOrderAsync(SqlConnection connection, SqlTransaction transaction, List<dynamic> operations, StockAdjustmentServiceRequest request)
        {
            decimal totalAmount = operations.Sum(o => (decimal)o.Item.PurchasePrice * (decimal)o.Difference);
            // Inputs increase stock. Defaults to PurchaseOrderTCode (33)
            int tcodeToUse = PurchaseOrderTCode;
            
            var sUnique = (await connection.QuerySingleAsync<double>("SELECT ISNULL(MAX(s_unique), 0) FROM counter", transaction: transaction)) + 1;
            var newFshom = (await connection.QuerySingleAsync<int>("SELECT ISNULL(MAX(fshom), 0) FROM vorod", transaction: transaction)) + 1;
            var newCode = (await connection.QuerySingleAsync<int>("SELECT ISNULL(MAX(code), 0) FROM vorod", transaction: transaction)) + 1;

            var pc = new PersianCalendar();
            var now = DateTime.Now;
            var date = int.Parse($"{pc.GetYear(now):D4}{pc.GetMonth(now):D2}{pc.GetDayOfMonth(now):D2}");

            await connection.ExecuteAsync("INSERT INTO vorod (code, fshom, tcode, roz, mah, sal, tarikh, nfacsh, node, s_unique, m_kol, albagi, nesieh, sh) VALUES (@code, @fshom, @tcode, @roz, @mah, @sal, @tarikh, 'سفارش خريد', @node, @s_unique, @m_kol, 0, 0, @sh)", 
                new { code = newCode, fshom = newFshom, tcode = tcodeToUse, roz = pc.GetDayOfMonth(now), mah = pc.GetMonth(now), sal = pc.GetYear(now), tarikh = date, node = _nodeId, s_unique = sUnique, m_kol = totalAmount, sh = request.Comment ?? "" }, transaction);

            int sIndex = 1;
            foreach (var op in operations)
            {
                decimal quantity = op.Difference;
                
                var vorodrDetail = new {
                    fcode = newCode, kcode = op.ItemCode, gh = op.Item.PurchasePrice, ted = quantity, ted2 = quantity, 
                    s_index = sIndex, anbcode = op.TargetWarehouseId, tarikh = date, nfacsh = (short)1, node = _nodeId,
                    s_unique = sUnique, tcode = tcodeToUse, gindex = (long)newCode * 10000 + sIndex, fshom = newFshom,
                    sh = "", 
                    Ticked = false, Checked = false, 
                    Takhdar = 0, Maliat = 0, tam4 = 0, takh = 0, tam5 = 0, tam6 = 0, nodechecked = 0,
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

                // Update Kala/Kalasa Stock (Optimistic Lock)
                var zarib = await connection.QuerySingleOrDefaultAsync<float?>("SELECT zarib FROM kala WHERE code = @KalaCode", new { KalaCode = op.ItemCode }, transaction) ?? 0;
                decimal mojpish2_increase = (zarib > 1) ? (quantity / (decimal)zarib) : 0;
                
                // Get current values for optimistic locking
                var kala = await connection.QuerySingleAsync<dynamic>("SELECT ISNULL(mojpish, 0) as Mojpish, ISNULL(mojpish2, 0) as Mojpish2 FROM kala WHERE code = @KalaCode", new { KalaCode = op.ItemCode }, transaction);
                var rowsKala = await connection.ExecuteAsync("UPDATE kala SET mojpish = @NewMojpish, mojpish2 = @NewMojpish2 WHERE code = @KalaCode AND ISNULL(mojpish, 0) = @OldMojpish", 
                    new { NewMojpish = (decimal)kala.Mojpish + quantity, NewMojpish2 = (decimal)kala.Mojpish2 + mojpish2_increase, KalaCode = op.ItemCode, OldMojpish = (decimal)kala.Mojpish }, transaction);
                
                if (rowsKala == 0) throw new InvalidOperationException($"Kala update failed (optimistic lock) for SKU {op.Item.Sku}");

                var kalasa = await connection.QuerySingleAsync<dynamic>("SELECT ISNULL(mojpish, 0) as Mojpish, ISNULL(mojpish2, 0) as Mojpish2 FROM kalasa WHERE code = @KalaCode", new { KalaCode = op.ItemCode }, transaction);
                var rowsKalasa = await connection.ExecuteAsync("UPDATE kalasa SET mojpish = @NewMojpish, mojpish2 = @NewMojpish2 WHERE code = @KalaCode AND ISNULL(mojpish, 0) = @OldMojpish", 
                    new { NewMojpish = (decimal)kalasa.Mojpish + quantity, NewMojpish2 = (decimal)kalasa.Mojpish2 + mojpish2_increase, KalaCode = op.ItemCode, OldMojpish = (decimal)kalasa.Mojpish }, transaction);

                if (rowsKalasa == 0) throw new InvalidOperationException($"Kalasa update failed (optimistic lock) for SKU {op.Item.Sku}");

                sIndex++;
            }
            
            // Generate a manual Log entry (so the Scanner detects this headless insertion)
            string logDate = $"{pc.GetYear(now):D4}/{pc.GetMonth(now):D2}/{pc.GetDayOfMonth(now):D2}-{now.Hour:D2}:{now.Minute:D2}:{now.Second:D2}";
            await connection.ExecuteAsync(@"INSERT INTO log (Datetime, Ind, Type, Stationno, Userno, Code, Sh) 
                VALUES (@Datetime, 1, 1, 1, 99, @Code, @Sh)", 
                new { Datetime = logDate, Code = (float)newCode, Sh = "ثبت سفارش خرید سیستمی" }, transaction);

            await connection.ExecuteAsync("UPDATE counter SET s_unique = @s_unique", new { s_unique = sUnique }, transaction);
            
            return newFshom;
        }

        private async Task<int> CreateBulkProformaInvoiceAsync(SqlConnection connection, SqlTransaction transaction, List<dynamic> operations, StockAdjustmentServiceRequest request)
        {
            decimal totalAmount = operations.Sum(o => (decimal)o.Item.PurchasePrice * Math.Abs((decimal)o.Difference));
            // Outputs decrease stock. Defaults to ProformaInvoiceTCode (13)
            int tcodeToUse = ProformaInvoiceTCode;

            var sUnique = (await connection.QuerySingleAsync<double>("SELECT ISNULL(MAX(s_unique), 0) FROM counter", transaction: transaction)) + 1;
            var newFshom = (await connection.QuerySingleAsync<int>("SELECT ISNULL(MAX(fshom), 0) FROM khoroj", transaction: transaction)) + 1;
            var newCode = (await connection.QuerySingleAsync<int>("SELECT ISNULL(MAX(code), 0) FROM khoroj", transaction: transaction)) + 1;

            var pc = new PersianCalendar();
            var now = DateTime.Now;
            var date = int.Parse($"{pc.GetYear(now):D4}{pc.GetMonth(now):D2}{pc.GetDayOfMonth(now):D2}");

            await connection.ExecuteAsync("INSERT INTO khoroj (code, fshom, tcode, roz, mah, sal, tarikh, nfacsh, node, s_unique, m_kol, albagi, nesieh, sh) VALUES (@code, @fshom, @tcode, @roz, @mah, @sal, @tarikh, 'پيش فاكتور', @node, @s_unique, @m_kol, 0, 0, @sh)", 
                new { 
                    code = newCode, 
                    fshom = newFshom, 
                    tcode = tcodeToUse, 
                    roz = pc.GetDayOfMonth(now), 
                    mah = pc.GetMonth(now), 
                    sal = pc.GetYear(now), 
                    tarikh = date, 
                    node = request.PrimaryWarehouseId > 0 ? request.PrimaryWarehouseId : _nodeId, // Use PrimaryWarehouseId for Header
                    s_unique = sUnique, 
                    m_kol = totalAmount, 
                    sh = request.Comment ?? "" 
                }, transaction);

            int sIndex = 1;
            foreach (var op in operations)
            {
                decimal qty = Math.Abs((decimal)op.Difference);
                
                var khorojrDetail = new {
                    fcode = newCode, kcode = op.ItemCode, gh = op.Item.PurchasePrice, ted = qty, ted2 = qty,
                    s_index = sIndex, anbcode = op.TargetWarehouseId, tarikh = date, nfacsh = (short)5, node = _nodeId,
                    s_unique = sUnique, tcode = tcodeToUse, gindex = (long)newCode * 10000 + sIndex, fshom = newFshom, sh = request.Comment ?? "",
                    Ticked = false, Checked = false, 
                    Takhdar = 0, Maliat = 0, takh = 0, nodechecked = 0,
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
                var kalaMojpish = await connection.QuerySingleAsync<decimal>("SELECT ISNULL(mojpish, 0) FROM kala WHERE code = @KalaCode", new { KalaCode = op.ItemCode }, transaction);
                var rowsKala = await connection.ExecuteAsync("UPDATE kala SET mojpish = @NewMojpish WHERE code = @KalaCode AND ISNULL(mojpish, 0) = @OldMojpish", 
                    new { NewMojpish = kalaMojpish - qty, KalaCode = op.ItemCode, OldMojpish = kalaMojpish }, transaction);
                if (rowsKala == 0) throw new InvalidOperationException($"Kala update failed (optimistic lock) for SKU {op.Item.Sku}");

                var kalasaMojpish = await connection.QuerySingleAsync<decimal>("SELECT ISNULL(mojpish, 0) FROM kalasa WHERE code = @KalaCode", new { KalaCode = op.ItemCode }, transaction);
                var rowsKalasa = await connection.ExecuteAsync("UPDATE kalasa SET mojpish = @NewMojpish WHERE code = @KalaCode AND ISNULL(mojpish, 0) = @OldMojpish", 
                    new { NewMojpish = kalasaMojpish - qty, KalaCode = op.ItemCode, OldMojpish = kalasaMojpish }, transaction);
                if (rowsKalasa == 0) throw new InvalidOperationException($"Kalasa update failed (optimistic lock) for SKU {op.Item.Sku}");
                
                sIndex++;
            }
            
            // Generate a manual Log entry (so the Scanner detects this headless insertion)
            string logDate = $"{pc.GetYear(now):D4}/{pc.GetMonth(now):D2}/{pc.GetDayOfMonth(now):D2}-{now.Hour:D2}:{now.Minute:D2}:{now.Second:D2}";
            await connection.ExecuteAsync(@"INSERT INTO log (Datetime, Ind, Type, Stationno, Userno, Code, Sh) 
                VALUES (@Datetime, 1, 1, 1, 99, @Code, @Sh)", 
                new { Datetime = logDate, Code = (float)newCode, Sh = "ثبت پیش فاکتور فروش سیستمی" }, transaction);

            await connection.ExecuteAsync("UPDATE counter SET s_unique = @s_unique", new { s_unique = sUnique }, transaction);
            
            return newFshom;
        }
    }
}