using Microsoft.Extensions.Configuration;
using Microsoft.Extensions.Logging;
using System;
using System.Collections.Generic;
using System.Drawing;
using System.Drawing.Drawing2D;
using System.Drawing.Imaging;
using System.Drawing.Printing;
using System.Drawing.Text;
using System.IO;
using System.Linq;
using System.Runtime.InteropServices;
using System.Threading.Tasks;

namespace pachin_agent.Services
{
    /// <summary>
    /// سرویس رندر و چاپ فاکتورهای ۵۷ میلی‌متری و لیبل‌های بارکد BIXOLON SLP-T400
    ///
    /// بروزرسانی گرافیکی و حرارتی (203 DPI Pure 1-bit Sharpness):
    /// ۱. حذف کامل پیکسل‌های خاکستری (Anti-Aliasing) با آستانه‌گذاری تک‌بیت خالص برای جلوگیری از کمرنگی و بریدگی خطوط
    /// ۲. رسم بارکد Code128 پس از مرحله سیاه‌وسفیدسازی جهت حفظ دقت پیکسلی ISO/IEC 15417
    /// ۳. یکپارچه‌سازی ظاهر لیبل با نسخه وب (کادر تمیز، هدر مشکی یکدست، حذف تکرار SKU، پشتیبانی از سایز و شماره سفارش)
    /// ۴. پشتیبانی کامل از برچسب سبد ایستگاه ۲ (نام مشتری، شمارنده ۱ از ۲، مدل و سایز)
    /// ۵. رفع ناسازگاری نام حالت برچسب تکی (پشتیبانی هم‌زمان از DIE_CUT و DIE_CUT_LABEL)
    /// ۶. انتخاب هوشمند فونت Vazirmatn / Vazir در صورت نصب در ویندوز با بازگشت امن به Tahoma Bold
    /// </summary>
    public class ReceiptPrintService
    {
        private readonly ILogger<ReceiptPrintService> _logger;
        private readonly IConfiguration _config;

        // عرض هد ۵۵ تا ۵۷ میلی‌متر در وضوح 203 DPI (۳۸۴ پیکسل)
        private const int ThermalWidthDots = 384;
        private const float ThermalDpi = 203f;

        private static readonly Lazy<HashSet<string>> InstalledFontNames = new Lazy<HashSet<string>>(() =>
        {
            var set = new HashSet<string>(StringComparer.OrdinalIgnoreCase);
            try
            {
                using var fc = new InstalledFontCollection();
                foreach (var fam in fc.Families)
                {
                    if (!string.IsNullOrWhiteSpace(fam.Name))
                    {
                        set.Add(fam.Name.Trim());
                    }
                }
            }
            catch { }
            return set;
        });

        private sealed class PendingBarcodeDraw
        {
            public string Value { get; set; } = string.Empty;
            public RectangleF Rect { get; set; }
            public int ForcedModulePx { get; set; }
            public bool RotateVertical { get; set; }
        }

        private static void DrawPendingBarcode(Graphics g, PendingBarcodeDraw bc)
        {
            if (bc.RotateVertical)
            {
                int mod = bc.ForcedModulePx >= 2 ? bc.ForcedModulePx : 2;
                int barThickness = Math.Min(110, Math.Max(56, (int)Math.Floor(bc.Rect.Width * 0.45f)));
                using var rawBmp = Code128BarcodeGenerator.RenderStandaloneBarcodeBitmap(bc.Value, barThickness, mod);
                rawBmp.RotateFlip(RotateFlipType.Rotate90FlipNone);

                var prevInterp = g.InterpolationMode;
                var prevOffset = g.PixelOffsetMode;
                var prevSmooth = g.SmoothingMode;
                g.InterpolationMode = InterpolationMode.NearestNeighbor;
                g.PixelOffsetMode = PixelOffsetMode.Half;
                g.SmoothingMode = SmoothingMode.None;

                int drawW = rawBmp.Width;
                int drawH = rawBmp.Height;
                int drawX = (int)Math.Round(bc.Rect.X + Math.Max(0, (bc.Rect.Width - drawW) / 2f));
                int drawY = (int)Math.Round(bc.Rect.Y + Math.Max(0, (bc.Rect.Height - drawH) / 2f));
                g.DrawImage(rawBmp, new Rectangle(drawX, drawY, drawW, drawH));

                g.InterpolationMode = prevInterp;
                g.PixelOffsetMode = prevOffset;
                g.SmoothingMode = prevSmooth;
            }
            else
            {
                Code128BarcodeGenerator.DrawBarcode(g, bc.Value, bc.Rect, bc.ForcedModulePx);
            }
        }

        public ReceiptPrintService(ILogger<ReceiptPrintService> logger, IConfiguration config)
        {
            _logger = logger;
            _config = config;
        }

        private static string ResolveThermalFontFamily(string? preferredFamily = null)
        {
            var installed = InstalledFontNames.Value;
            if (!string.IsNullOrWhiteSpace(preferredFamily) && installed.Contains(preferredFamily.Trim()))
            {
                return preferredFamily.Trim();
            }

            string[] candidates = { "Vazirmatn", "Vazirmatn UI", "Vazir", "Tahoma" };
            foreach (var c in candidates)
            {
                if (installed.Contains(c))
                {
                    return c;
                }
            }
            return "Tahoma";
        }

        /// <summary>
        /// تبدیل پیکسل‌های خاکستری لبه حروف به مشکی خالص (#000) یا سفید خالص (#FFF)
        /// تا درایور پرینتر حرارتی هیچ نقطه‌چین (Dithering) روی متن ایجاد نکند.
        /// </summary>
        private static void ApplyMonochromeThreshold(Bitmap bmp, int threshold = 185)
        {
            if (threshold <= 0) return;
            int clamped = Math.Max(80, Math.Min(235, threshold));

            var rect = new Rectangle(0, 0, bmp.Width, bmp.Height);
            BitmapData? data = null;
            try
            {
                data = bmp.LockBits(rect, ImageLockMode.ReadWrite, PixelFormat.Format32bppArgb);
                int byteCount = Math.Abs(data.Stride) * bmp.Height;
                byte[] buffer = new byte[byteCount];
                Marshal.Copy(data.Scan0, buffer, 0, byteCount);

                for (int y = 0; y < bmp.Height; y++)
                {
                    int rowOffset = y * data.Stride;
                    for (int x = 0; x < bmp.Width; x++)
                    {
                        int idx = rowOffset + (x * 4);
                        byte b = buffer[idx];
                        byte g = buffer[idx + 1];
                        byte r = buffer[idx + 2];

                        // محاسبه روشنایی استاندارد
                        int lum = (r * 299 + g * 587 + b * 114) / 1000;
                        byte val = lum < clamped ? (byte)0 : (byte)255;

                        buffer[idx] = val;
                        buffer[idx + 1] = val;
                        buffer[idx + 2] = val;
                        buffer[idx + 3] = 255;
                    }
                }

                Marshal.Copy(buffer, 0, data.Scan0, byteCount);
            }
            finally
            {
                if (data != null)
                {
                    bmp.UnlockBits(data);
                }
            }
        }

        private static GraphicsPath CreateRoundedRectPath(RectangleF bounds, float radius)
        {
            var path = new GraphicsPath();
            float r = Math.Max(0f, Math.Min(radius, Math.Min(bounds.Width, bounds.Height) / 2f));
            if (r <= 0.5f)
            {
                path.AddRectangle(bounds);
                return path;
            }

            float d = r * 2f;
            path.AddArc(bounds.X, bounds.Y, d, d, 180, 90);
            path.AddArc(bounds.Right - d, bounds.Y, d, d, 270, 90);
            path.AddArc(bounds.Right - d, bounds.Bottom - d, d, d, 0, 90);
            path.AddArc(bounds.X, bounds.Bottom - d, d, d, 90, 90);
            path.CloseFigure();
            return path;
        }

        /// <summary>
        /// دریافت نام پرینتر تنظیم‌شده یا پیش‌فرض ویندوز
        /// </summary>
        public string GetConfiguredPrinterName()
        {
            var configuredName = _config.GetValue<string>("PrinterSettings:PrinterName");
            if (!string.IsNullOrWhiteSpace(configuredName))
            {
                return configuredName;
            }

            var printerSettings = new PrinterSettings();
            foreach (string pName in PrinterSettings.InstalledPrinters)
            {
                if (pName.Contains("BIXOLON", StringComparison.OrdinalIgnoreCase) || pName.Contains("SLP-T400", StringComparison.OrdinalIgnoreCase))
                {
                    return pName;
                }
            }

            return printerSettings.PrinterName;
        }

        /// <summary>
        /// بررسی آماده و در دسترس بودن پرینتر ویندوزی
        /// </summary>
        public (bool IsReady, string Message) CheckPrinterStatus(string? printerName = null)
        {
            try
            {
                string targetPrinter = printerName ?? GetConfiguredPrinterName();

                if (string.IsNullOrEmpty(targetPrinter))
                {
                    return (false, "هیچ پرینتری در سیستم یافت نشد.");
                }

                var settings = new PrinterSettings { PrinterName = targetPrinter };
                if (!settings.IsValid)
                {
                    return (false, $"پرینتر با نام '{targetPrinter}' معتبر نیست یا نصب نشده است.");
                }

                return (true, $"پرینتر '{targetPrinter}' آماده است.");
            }
            catch (Exception ex)
            {
                _logger.LogWarning(ex, "خطا در بررسی وضعیت پرینتر.");
                return (false, $"خطا در وضعیت پرینتر: {ex.Message}");
            }
        }

        /// <summary>
        /// اجرای عملیات چاپ فاکتور سفارش ۵۷ میلی‌متری
        /// </summary>
        public async Task<(bool Success, string Message)> PrintOrderReceiptAsync(OrderPrintTask order, PrintSettingsModel? printSettings = null)
        {
            return await Task.Run(() =>
            {
                try
                {
                    string printerName = GetConfiguredPrinterName();
                    var status = CheckPrinterStatus(printerName);
                    if (!status.IsReady)
                    {
                        return (false, status.Message);
                    }

                    var ps = printSettings ?? new PrintSettingsModel();
                    int copies = Math.Max(1, Math.Min(3, ps.ReceiptCopies));

                    // ۱. تولید تصویر فاکتور با وضوح سیاه‌وسفید خالص حرارتی
                    using var receiptBmp = RenderOrderToBitmap(order, ps);

                    // ذخیره فایل تصویری پیش‌نمایش
                    try
                    {
                        string previewPath = Path.Combine(AppContext.BaseDirectory, "last_receipt_preview.png");
                        receiptBmp.Save(previewPath, ImageFormat.Png);
                    }
                    catch { }

                    // ۲. تنظیمات سند چاپ
                    for (int copy = 0; copy < copies; copy++)
                    {
                        using var printDoc = new PrintDocument();
                        printDoc.PrinterSettings.PrinterName = printerName;
                        printDoc.DefaultPageSettings.Landscape = false;
                        printDoc.OriginAtMargins = false;
                        printDoc.DefaultPageSettings.Margins = new Margins(0, 0, 0, 0);

                        // ۳. تنظیم دقیق ابعاد برگه ۵۵ میلی‌متری
                        int widthHundredths = 217;
                        int heightHundredths = (int)Math.Ceiling((receiptBmp.Height / ThermalDpi) * 100.0f) + 5;

                        printDoc.DefaultPageSettings.PaperSize = new PaperSize("Receipt55mm", widthHundredths, heightHundredths);

                        // ۴. ارسال پیکسل‌به‌پیکسل بدون محوشدگی (NearestNeighbor)
                        printDoc.PrintPage += (sender, e) =>
                        {
                            if (e.Graphics == null) return;

                            e.Graphics.InterpolationMode = InterpolationMode.NearestNeighbor;
                            e.Graphics.PixelOffsetMode = PixelOffsetMode.None;
                            e.Graphics.SmoothingMode = SmoothingMode.None;

                            e.Graphics.DrawImage(receiptBmp, new RectangleF(0, 0, widthHundredths, heightHundredths));

                            e.HasMorePages = false;
                        };

                        printDoc.Print();
                    }

                    _logger.LogInformation($"فاکتور سفارش #{order.OrderId} ({copies} نسخه) با موفقیت به پرینتر '{printerName}' ارسال شد.");
                    return (true, $"فاکتور با موفقیت به پرینتر '{printerName}' ارسال شد.");
                }
                catch (Exception ex)
                {
                    _logger.LogError(ex, $"خطا در چاپ سفارش #{order.OrderId}");
                    return (false, $"خطای پرینت: {ex.Message}");
                }
            });
        }

        /// <summary>
        /// چاپ برچسب بارکد هر واحد کالا بلافاصله روی رول ۵۷ میلی‌متری (203 DPI تک‌بیت خالص با خط برش)
        /// </summary>
        public async Task<(bool Success, string Message)> PrintUnitBarcodeSlips57mmAsync(OrderPrintTask order, List<UnitBarcodeItem> unitBarcodes)
        {
            return await Task.Run(() =>
            {
                try
                {
                    var items = (unitBarcodes ?? new List<UnitBarcodeItem>())
                        .Where(u => !string.IsNullOrWhiteSpace(u.Barcode) || !string.IsNullOrWhiteSpace(u.Sku))
                        .ToList();

                    if (!items.Any())
                    {
                        return (true, "بارکدی برای چاپ وجود نداشت.");
                    }

                    string printerName = GetConfiguredPrinterName();
                    var status = CheckPrinterStatus(printerName);
                    if (!status.IsReady)
                    {
                        return (false, status.Message);
                    }

                    int bmpWidth = ThermalWidthDots; // 384 px
                    const int gapHeight = 26;
                    const float innerPad = 8f;
                    const float bcHeight = 76f;
                    const float bcQuietMargin = 10f;

                    string fontFam = ResolveThermalFontFamily();
                    using var fontHeader = new Font(fontFam, 8.5f, FontStyle.Bold);
                    using var fontTitle = new Font(fontFam, 8.5f, FontStyle.Bold);
                    using var fontCode = new Font("Consolas", 9.0f, FontStyle.Bold);
                    using var brushBlack = new SolidBrush(Color.Black);
                    using var brushWhite = new SolidBrush(Color.White);
                    using var penCut = new Pen(Color.Black, 1.8f) { DashPattern = new float[] { 6, 4 } };
                    using var penBox = new Pen(Color.Black, 2.0f);

                    using var sfCenter = new StringFormat
                    {
                        FormatFlags = StringFormatFlags.NoClip,
                        Alignment = StringAlignment.Center,
                        LineAlignment = StringAlignment.Center,
                        Trimming = StringTrimming.Word
                    };
                    using var sfRtlCenter = new StringFormat
                    {
                        FormatFlags = StringFormatFlags.DirectionRightToLeft | StringFormatFlags.NoClip,
                        Alignment = StringAlignment.Center,
                        LineAlignment = StringAlignment.Near,
                        Trimming = StringTrimming.Word
                    };

                    // پیش‌اندازه‌گیری ارتفاع دقیق هر برچسب بر اساس طول متن فارسی و جهت بارکد (افقی ۳px / ۲px یا چرخش ۹۰ درجه)
                    float boxW = bmpWidth - 12f;
                    float innerW = boxW - (innerPad * 2f);
                    var slipLayouts = new List<(UnitBarcodeItem Item, string BarcodeVal, string OrderRef, string Cust, string Counter, string ProdName, float TitleH, float BcAreaH, int ModulePx, bool RotateVert, float SlipH)>();
                    using (var measureBmp = new Bitmap(1, 1))
                    using (var mg = Graphics.FromImage(measureBmp))
                    {
                        foreach (var (u, i) in items.Select((item, idx) => (item, idx)))
                        {
                            string barcodeVal = !string.IsNullOrWhiteSpace(u.Barcode) ? u.Barcode.Trim() : u.Sku.Trim();
                            string orderRef = !string.IsNullOrWhiteSpace(u.OrderNumber) ? u.OrderNumber!.Trim() : order.OrderId;
                            string cust = !string.IsNullOrWhiteSpace(u.CustomerName) ? u.CustomerName!.Trim() : order.BuyerName;
                            string counter = !string.IsNullOrWhiteSpace(u.CounterLabel) ? u.CounterLabel!.Trim() : $"{i + 1}/{items.Count}";
                            string prodName = !string.IsNullOrWhiteSpace(u.ProductName) ? u.ProductName.Trim() : u.Sku.Trim();
                            string sizeTxt = (u.Size ?? string.Empty).Trim();

                            if (!string.IsNullOrEmpty(sizeTxt) && !prodName.Contains(sizeTxt, StringComparison.OrdinalIgnoreCase))
                            {
                                prodName = $"{prodName} | سایز {sizeTxt}";
                            }

                            var measuredTitle = mg.MeasureString(prodName, fontTitle, new SizeF(innerW, 200f), sfRtlCenter);
                            float titleH = Math.Max(28f, (float)Math.Ceiling(measuredTitle.Height) + 8f);

                            int bestMod = Code128BarcodeGenerator.ChooseBestHorizontalModuleWidth(barcodeVal, innerW, 3);
                            bool rotateVert = bestMod == 0;
                            int effMod = rotateVert ? 2 : bestMod;
                            float bcAreaH = rotateVert
                                ? Math.Max(bcHeight, Code128BarcodeGenerator.GetRequiredWidthPx(barcodeVal, 2) + 8f)
                                : bcHeight;

                            float slipH = 8f + 26f + 8f + titleH + bcQuietMargin + bcAreaH + bcQuietMargin + 22f + 10f;
                            slipLayouts.Add((u, barcodeVal, orderRef, cust, counter, prodName, titleH, bcAreaH, effMod, rotateVert, slipH));
                        }
                    }

                    int totalHeight = 20 + (int)Math.Ceiling(slipLayouts.Sum(x => x.SlipH)) + Math.Max(0, slipLayouts.Count - 1) * gapHeight + 28;
                    using var bmp = new Bitmap(bmpWidth, totalHeight, PixelFormat.Format32bppArgb);
                    bmp.SetResolution(ThermalDpi, ThermalDpi);

                    var pendingBarcodes = new List<PendingBarcodeDraw>();

                    using (var g = Graphics.FromImage(bmp))
                    {
                        g.Clear(Color.White);
                        g.SmoothingMode = SmoothingMode.AntiAlias;
                        g.TextRenderingHint = TextRenderingHint.AntiAliasGridFit;

                        float curY = 8f;
                        // خط برش ابتدای برچسب‌ها بعد از فاکتور
                        g.DrawLine(penCut, 8f, curY, bmpWidth - 8f, curY);
                        curY += 12f;

                        for (int i = 0; i < slipLayouts.Count; i++)
                        {
                            var lay = slipLayouts[i];
                            var slipRect = new RectangleF(6f, curY, boxW, lay.SlipH);
                            using var rPath = CreateRoundedRectPath(slipRect, 6f);
                            g.DrawPath(penBox, rPath);

                            float innerX = slipRect.X + innerPad;
                            float y = slipRect.Y + 8f;

                            // ردیف بالا: شماره سفارش + شمارنده مشکی
                            float badgeW = Math.Min(96f, g.MeasureString(lay.Counter, fontHeader).Width + 16f);
                            var badgeRect = new RectangleF(innerX, y, badgeW, 26f);
                            using var bPath = CreateRoundedRectPath(badgeRect, 4f);
                            g.FillPath(brushBlack, bPath);
                            g.DrawString(lay.Counter, fontHeader, brushWhite, badgeRect, sfCenter);

                            string topLabel = string.IsNullOrWhiteSpace(lay.Cust) ? $"#{lay.OrderRef}" : $"#{lay.OrderRef} · {lay.Cust}";
                            g.DrawString(topLabel, fontHeader, brushBlack, new RectangleF(innerX + badgeW + 4f, y, innerW - badgeW - 4f, 26f), sfCenter);
                            y += 26f + 8f;

                            // نام کوتاه کالا + سایز (با ارتفاع اندازه‌گیری‌شده)
                            g.DrawString(lay.ProdName, fontTitle, brushBlack, new RectangleF(innerX, y, innerW, lay.TitleH), sfRtlCenter);
                            y += lay.TitleH + bcQuietMargin;

                            // ناحیه بارکد Code128 با حاشیه آرام بالا و پایین
                            pendingBarcodes.Add(new PendingBarcodeDraw
                            {
                                Value = lay.BarcodeVal,
                                Rect = new RectangleF(innerX, y, innerW, lay.BcAreaH),
                                ForcedModulePx = lay.ModulePx,
                                RotateVertical = lay.RotateVert
                            });
                            y += lay.BcAreaH + bcQuietMargin;

                            // مقدار متنی بارکد
                            g.DrawString(lay.BarcodeVal, fontCode, brushBlack, new RectangleF(innerX, y, innerW, 22f), sfCenter);

                            curY += lay.SlipH;
                            if (i < slipLayouts.Count - 1)
                            {
                                float cutY = curY + (gapHeight / 2f);
                                g.DrawLine(penCut, 8f, cutY, bmpWidth - 8f, cutY);
                                curY += gapHeight;
                            }
                        }
                    }

                    ApplyMonochromeThreshold(bmp, 185);
                    using (var gBc = Graphics.FromImage(bmp))
                    {
                        foreach (var bc in pendingBarcodes)
                        {
                            DrawPendingBarcode(gBc, bc);
                        }
                    }

                    int widthHundredths = 217;
                    int heightHundredths = (int)Math.Ceiling((bmp.Height / ThermalDpi) * 100.0f) + 5;
                    using var printDoc = new PrintDocument();
                    printDoc.PrinterSettings.PrinterName = printerName;
                    printDoc.DefaultPageSettings.Landscape = false;
                    printDoc.OriginAtMargins = false;
                    printDoc.DefaultPageSettings.Margins = new Margins(0, 0, 0, 0);
                    printDoc.DefaultPageSettings.PaperSize = new PaperSize("UnitBarcodeSlips57mm", widthHundredths, heightHundredths);

                    printDoc.PrintPage += (sender, e) =>
                    {
                        if (e.Graphics == null) return;
                        e.Graphics.InterpolationMode = InterpolationMode.NearestNeighbor;
                        e.Graphics.PixelOffsetMode = PixelOffsetMode.None;
                        e.Graphics.SmoothingMode = SmoothingMode.None;
                        e.Graphics.DrawImage(bmp, new RectangleF(0, 0, widthHundredths, heightHundredths));
                        e.HasMorePages = false;
                    };

                    printDoc.Print();
                    _logger.LogInformation($"تعداد {items.Count} بارکد واحد سفارش #{order.OrderId} روی رول ۵۷mm چاپ شد.");
                    return (true, $"{items.Count} بارکد ۵۷mm چاپ شد.");
                }
                catch (Exception ex)
                {
                    _logger.LogError(ex, $"خطا در چاپ بارکدهای ۵۷mm سفارش #{order.OrderId}");
                    return (false, $"خطای چاپ بارکد ۵۷mm: {ex.Message}");
                }
            });
        }

        /// <summary>
        /// چاپ برگه تست جهت کالیبراسیون و بررسی فواصل خطوط
        /// </summary>
        public async Task<(bool Success, string Message)> PrintTestReceiptAsync()
        {
            var dummyOrder = new OrderPrintTask
            {
                Id = 0,
                OrderId = "TEST-999",
                ChannelName = "تست سیستم",
                SnappOrderNumber = "اسنپ: ۱۲۳۴۵۶",
                BuyerName = "علی محمدی",
                BuyerPhone = "09123456789",
                BuyerNeighborhood = "نارمک",
                DeliveryType = "EXPRESS",
                IsExpress = 1,
                OrderDate = DateTime.Now.ToString("yyyy/MM/dd HH:mm"),
                Items = new List<OrderPrintItem>
                {
                    new OrderPrintItem { Sku = "SHM-10-10-42", ProductName = "شیما استانبول مشکی", Size = "42", Quantity = 1, LocationCode = "W1" },
                    new OrderPrintItem { Sku = "HAN-05-02-40", ProductName = "هانی دماوند نسکافه‌ای", Size = "40", Quantity = 2, LocationCode = "W2" }
                }
            };

            return await PrintOrderReceiptAsync(dummyOrder);
        }

        private static bool IsSnappWarehouseOrNormalDelivery(OrderPrintTask order)
        {
            string dt = (order.DeliveryType ?? string.Empty).Trim().ToUpperInvariant();
            if (dt == "NORMAL" || dt == "WAREHOUSE" || dt == "CONSIGNMENT" || dt == "NORMAL_COMMITMENT")
            {
                return true;
            }
            string ch = (order.ChannelName ?? string.Empty).Trim();
            if (ch.Contains("انبار اسنپ", StringComparison.OrdinalIgnoreCase)
                || ch.Contains("تحویل انبار", StringComparison.OrdinalIgnoreCase)
                || ch.Contains("FBS", StringComparison.OrdinalIgnoreCase))
            {
                return true;
            }
            return false;
        }

        private static float DrawWrappedLine(Graphics g, string text, Font font, Brush brush, float x, float y, float width, StringFormat sf, float extraSpacing = 8f)
        {
            var sz = g.MeasureString(text, font, new SizeF(width, 600f), sf);
            float h = Math.Max(font.GetHeight(g) + 4f, (float)Math.Ceiling(sz.Height) + 4f);
            g.DrawString(text, font, brush, new RectangleF(x, y, width, h), sf);
            return y + h + extraSpacing;
        }

        /// <summary>
        /// رندر کردن داده‌های فاکتور به تصویر عمودی تک‌بیت و پررنگ
        /// </summary>
        private Bitmap RenderOrderToBitmap(OrderPrintTask order, PrintSettingsModel? printSettings = null)
        {
            var ps = printSettings ?? new PrintSettingsModel();
            int bmpWidth = ThermalWidthDots; // 384 px
            int maxTempHeight = 4500;
            string fontFam = ResolveThermalFontFamily();

            using var tempBmp = new Bitmap(bmpWidth, maxTempHeight, PixelFormat.Format32bppArgb);
            tempBmp.SetResolution(ThermalDpi, ThermalDpi);

            float currentY = 16;
            float left = 8;
            float width = bmpWidth - (left * 2); // 368 px

            using (var g = Graphics.FromImage(tempBmp))
            {
                g.Clear(Color.White);
                g.SmoothingMode = SmoothingMode.AntiAlias;
                g.TextRenderingHint = TextRenderingHint.AntiAliasGridFit;

                using var fontTitle = new Font(fontFam, 11.5f, FontStyle.Bold);
                using var fontHeader = new Font(fontFam, 10f, FontStyle.Bold);
                using var fontBold = new Font(fontFam, 9.5f, FontStyle.Bold);
                using var fontExpress = new Font(fontFam, 13f, FontStyle.Bold);
                using var fontSmallBold = new Font(fontFam, 8.5f, FontStyle.Bold);

                using var brushBlack = new SolidBrush(Color.Black);
                using var brushWhite = new SolidBrush(Color.White);
                using var penSolid = new Pen(Color.Black, 2.4f);
                using var penThin = new Pen(Color.Black, 1.8f);
                using var penDashed = new Pen(Color.Black, 1.8f) { DashPattern = new float[] { 5, 4 } };

                using var sfRtl = new StringFormat
                {
                    FormatFlags = StringFormatFlags.DirectionRightToLeft | StringFormatFlags.NoClip,
                    Alignment = StringAlignment.Near,
                    LineAlignment = StringAlignment.Near,
                    Trimming = StringTrimming.Word
                };

                using var sfCenter = new StringFormat
                {
                    FormatFlags = StringFormatFlags.NoClip,
                    Alignment = StringAlignment.Center,
                    LineAlignment = StringAlignment.Center,
                    Trimming = StringTrimming.Word
                };

                using var sfCenterRtlWrap = new StringFormat
                {
                    FormatFlags = StringFormatFlags.DirectionRightToLeft | StringFormatFlags.NoClip,
                    Alignment = StringAlignment.Center,
                    LineAlignment = StringAlignment.Near,
                    Trimming = StringTrimming.Word
                };

                // ۱. عنوان اصلی (برای سفارش‌های Normal/انبار اسنپ هدر جمع‌آوری داخلی درج می‌شود)
                bool isNormalWarehouse = IsSnappWarehouseOrNormalDelivery(order);
                string headerTitle = isNormalWarehouse
                    ? "برگه جمع‌آوری انبار (داخلی — در بسته نگذارید)"
                    : (!string.IsNullOrWhiteSpace(ps.ReceiptHeaderTitle) ? ps.ReceiptHeaderTitle.Trim() : "برگه آماده‌سازی و تحویل");
                currentY = DrawWrappedLine(g, headerTitle, fontTitle, brushBlack, left, currentY, width, sfCenterRtlWrap, 10f);

                g.DrawLine(penSolid, left, currentY, left + width, currentY);
                currentY += 14f;

                // ۲. شماره سفارش و کانال
                currentY = DrawWrappedLine(g, $"سفارش: #{order.OrderId}", fontBold, brushBlack, left, currentY, width, sfRtl, 8f);

                if (!string.IsNullOrWhiteSpace(order.ChannelName))
                {
                    currentY = DrawWrappedLine(g, $"کانال: {order.ChannelName}", fontSmallBold, brushBlack, left, currentY, width, sfRtl, 7f);
                }

                if (!string.IsNullOrWhiteSpace(order.SnappOrderNumber) &&
                    !string.Equals(order.SnappOrderNumber.Trim(), order.OrderId?.Trim(), StringComparison.OrdinalIgnoreCase))
                {
                    currentY = DrawWrappedLine(g, order.SnappOrderNumber.Trim(), fontBold, brushBlack, left, currentY, width, sfRtl, 7f);
                }

                string dateStr = $"تاریخ: {order.OrderDate ?? DateTime.Now.ToString("yyyy/MM/dd HH:mm")}";
                currentY = DrawWrappedLine(g, dateStr, fontSmallBold, brushBlack, left, currentY, width, sfRtl, 12f);

                // ۳. کادر نوع ارسال
                bool isExpress = order.IsExpress == 1 || string.Equals(order.DeliveryType, "EXPRESS", StringComparison.OrdinalIgnoreCase);

                if (isExpress)
                {
                    float boxHeight = 52;
                    var expressRect = new RectangleF(left, currentY, width, boxHeight);
                    using var path = CreateRoundedRectPath(expressRect, 6f);
                    g.FillPath(brushBlack, path);
                    g.DrawString("( تحویل به پیک )", fontExpress, brushWhite, expressRect, sfCenter);
                    currentY += boxHeight + 16f;
                }
                else
                {
                    float boxHeight = 40;
                    var regRect = new RectangleF(left, currentY, width, boxHeight);
                    using var path = CreateRoundedRectPath(regRect, 6f);
                    g.DrawPath(penSolid, path);
                    string deliveryLabel = order.DeliveryType == "WAREHOUSE" ? "[ ارسال به انبار اسنپ (FBS) ]" : "[ ارسال عادی / پستی ]";
                    g.DrawString(deliveryLabel, fontBold, brushBlack, regRect, sfCenter);
                    currentY += boxHeight + 16f;
                }

                // ۴. نام خریدار + اطلاعات تکمیلی CRM/پیک در صورت وجود
                currentY = DrawWrappedLine(g, $"نام خریدار: {order.BuyerName}", fontBold, brushBlack, left, currentY, width, sfRtl, 8f);

                if (ps.ReceiptShowPhone && !string.IsNullOrWhiteSpace(order.BuyerPhone))
                {
                    currentY = DrawWrappedLine(g, $"موبایل: {order.BuyerPhone}", fontBold, brushBlack, left, currentY, width, sfRtl, 8f);
                }

                string? addrLine = !string.IsNullOrWhiteSpace(order.BuyerNeighborhood)
                    ? $"محله: {order.BuyerNeighborhood}"
                    : order.BuyerAddress;
                if (!string.IsNullOrWhiteSpace(addrLine))
                {
                    currentY = DrawWrappedLine(g, addrLine, fontSmallBold, brushBlack, left, currentY, width, sfRtl, 8f);
                }

                if (!string.IsNullOrWhiteSpace(order.BikerName))
                {
                    currentY = DrawWrappedLine(g, $"پیک: {order.BikerName}", fontSmallBold, brushBlack, left, currentY, width, sfRtl, 8f);
                }

                currentY += 4f;
                g.DrawLine(penDashed, left, currentY, left + width, currentY);
                currentY += 14f;

                // ۵. عنوان اقلام + فاصله خوانا
                currentY = DrawWrappedLine(g, "اقلام سفارش:", fontHeader, brushBlack, left, currentY, width, sfRtl, 10f);

                int itemIndex = 1;
                if (order.Items != null && order.Items.Any())
                {
                    foreach (var item in order.Items)
                    {
                        string baseName = !string.IsNullOrWhiteSpace(item.ProductName) ? item.ProductName.Trim() : item.Sku.Trim();
                        string itemTitle = $"{itemIndex}. {baseName}";
                        var details = new List<string>();
                        if (!string.IsNullOrEmpty(item.ColorName) && !itemTitle.Contains(item.ColorName)) details.Add($"رنگ: {item.ColorName}");
                        if (!string.IsNullOrEmpty(item.Size) && !itemTitle.Contains(item.Size)) details.Add($"سایز: {item.Size}");
                        if (details.Any())
                        {
                            itemTitle += $" ({string.Join(" - ", details)})";
                        }

                        currentY = DrawWrappedLine(g, itemTitle, fontBold, brushBlack, left, currentY, width, sfRtl, 7f);

                        string qtyLine = $"تعداد: {item.Quantity} جفت";
                        if (!string.IsNullOrWhiteSpace(item.LocationCode))
                        {
                            qtyLine += $"  |  انبار: {item.LocationCode}";
                        }
                        if (!string.IsNullOrWhiteSpace(item.Sku)
                            && !string.Equals(baseName, item.Sku.Trim(), StringComparison.OrdinalIgnoreCase)
                            && !baseName.Contains(item.Sku.Trim(), StringComparison.OrdinalIgnoreCase))
                        {
                            qtyLine += $"  ({item.Sku})";
                        }
                        currentY = DrawWrappedLine(g, qtyLine, fontSmallBold, brushBlack, left, currentY, width, sfRtl, 10f);

                        itemIndex++;
                    }
                }
                else
                {
                    currentY = DrawWrappedLine(g, "(هیچ کالایی یافت نشد)", fontSmallBold, brushBlack, left, currentY, width, sfRtl, 10f);
                }

                // ۶. خط جداکننده تحویل
                currentY += 4f;
                g.DrawLine(penSolid, left, currentY, left + width, currentY);
                currentY += 16f;

                // ۷. تلفن مقصد (برای سفارشات اکسپرس وقتی موبایل چاپ نشده باشد یا یادداشت دستی بخواهند)
                if (isExpress && string.IsNullOrWhiteSpace(order.BuyerPhone))
                {
                    currentY = DrawWrappedLine(g, "تلفن مقصد:", fontBold, brushBlack, left, currentY, width, sfRtl, 6f);
                    g.DrawLine(penDashed, left, currentY + 14, left + width, currentY + 14);
                    currentY += 36f;
                }

                // ۸. مسئول تحویل
                currentY = DrawWrappedLine(g, "تحویل‌دهنده:", fontBold, brushBlack, left, currentY, width, sfRtl, 6f);
                g.DrawLine(penDashed, left, currentY + 14, left + width, currentY + 14);
                currentY += 36f;

                // ۸.۵ جمله تبلیغاتی و شماره تماس پایین فاکتور (فقط برای غیر انبار اسنپ / Normal)
                bool hasPromoContent = !string.IsNullOrWhiteSpace(ps.ReceiptPromoText) || !string.IsNullOrWhiteSpace(ps.ReceiptPromoPhone);
                if (ps.ReceiptPromoEnabled && hasPromoContent && !IsSnappWarehouseOrNormalDelivery(order))
                {
                    currentY += 6f;
                    g.DrawLine(penDashed, left, currentY, left + width, currentY);
                    currentY += 12f;

                    if (!string.IsNullOrWhiteSpace(ps.ReceiptPromoText))
                    {
                        currentY = DrawWrappedLine(g, ps.ReceiptPromoText.Trim(), fontSmallBold, brushBlack, left, currentY, width, sfCenterRtlWrap, 8f);
                    }
                    if (!string.IsNullOrWhiteSpace(ps.ReceiptPromoPhone))
                    {
                        currentY = DrawWrappedLine(g, ps.ReceiptPromoPhone.Trim(), fontBold, brushBlack, left, currentY, width, sfCenterRtlWrap, 10f);
                    }
                }

                // ۹. فوتر
                currentY += 4f;
                g.DrawLine(penThin, left, currentY, left + width, currentY);
                currentY += 10f;
                g.DrawString("--- سامانه پاچین ---", fontSmallBold, brushBlack, new RectangleF(0, currentY, bmpWidth, 26), sfCenter);
                currentY += 40f;
            }

            // برش دقیق و تبدیل به سیاه‌وسفید خالص حرارتی
            int finalHeight = Math.Min(maxTempHeight, (int)Math.Ceiling(currentY));
            var finalBmp = new Bitmap(bmpWidth, finalHeight, PixelFormat.Format32bppArgb);
            finalBmp.SetResolution(ThermalDpi, ThermalDpi);

            using (var gFinal = Graphics.FromImage(finalBmp))
            {
                gFinal.Clear(Color.White);
                gFinal.DrawImage(tempBmp, new Rectangle(0, 0, bmpWidth, finalHeight), new Rectangle(0, 0, bmpWidth, finalHeight), GraphicsUnit.Pixel);
            }

            ApplyMonochromeThreshold(finalBmp, 185);
            return finalBmp;
        }

        private static int MmToDots(float mm) => Math.Max(1, (int)Math.Round((mm / 25.4f) * ThermalDpi));
        private static int MmToHundredths(float mm) => Math.Max(10, (int)Math.Ceiling((mm / 25.4f) * 100f));

        /// <summary>
        /// چاپ لیبل‌های بارکد انبار اسنپ و برچسب‌های سبد ایستگاه ۲
        /// (پشتیبانی از هر دو حالت رول پیوسته و برچسب برش‌خورده تکی/دوتایی)
        /// </summary>
        public async Task<(bool Success, string Message)> PrintWarehouseLabelsAsync(OrderPrintTask task, WarehouseLabelPrintSettings? settings = null)
        {
            return await Task.Run(() =>
            {
                try
                {
                    var s = settings ?? new WarehouseLabelPrintSettings();
                    var items = (task.Items ?? new List<OrderPrintItem>())
                        .Where(it => !string.IsNullOrWhiteSpace(it.Barcode) || !string.IsNullOrWhiteSpace(it.Sku))
                        .ToList();

                    if (!items.Any())
                    {
                        return (false, "هیچ بارکد معتبری در تسک لیبل انبار وجود ندارد.");
                    }

                    string printerName = GetConfiguredPrinterName();
                    var status = CheckPrinterStatus(printerName);
                    if (!status.IsReady)
                    {
                        return (false, status.Message);
                    }

                    // پشتیبانی هم‌زمان از هر دو نام DIE_CUT (هاب جدید) و DIE_CUT_LABEL (تنظیمات قدیم)
                    bool isDieCut = string.Equals(s.RollMode, "DIE_CUT_LABEL", StringComparison.OrdinalIgnoreCase)
                                 || string.Equals(s.RollMode, "DIE_CUT", StringComparison.OrdinalIgnoreCase);

                    if (isDieCut)
                    {
                        return PrintDieCutLabelRows(printerName, items, s, task);
                    }
                    else
                    {
                        return PrintContinuousRollLabels(printerName, items, s, task);
                    }
                }
                catch (Exception ex)
                {
                    _logger.LogError(ex, $"خطا در چاپ لیبل‌های انبار #{task.OrderId}");
                    return (false, $"خطای چاپ لیبل: {ex.Message}");
                }
            });
        }

        private (bool Success, string Message) PrintContinuousRollLabels(string printerName, List<OrderPrintItem> items, WarehouseLabelPrintSettings s, OrderPrintTask task)
        {
            float paperMm = s.PaperWidthMm >= 30f ? s.PaperWidthMm : 55f;
            int bmpWidth = paperMm <= 58f ? ThermalWidthDots : MmToDots(paperMm);
            int widthHundredths = MmToHundredths(paperMm);
            float contHeightMm = s.ContinuousLabelHeightMm > 0 ? s.ContinuousLabelHeightMm : (s.LabelHeightMm > 0 ? s.LabelHeightMm : 30f);
            int singleLabelHeightPx = Math.Max(120, MmToDots(contHeightMm));
            int gapPx = Math.Max(8, MmToDots(s.GapYMm >= 0 ? s.GapYMm : 2f));
            int totalHeight = (items.Count * singleLabelHeightPx) + ((items.Count - 1) * gapPx) + 16;

            using var bmp = new Bitmap(bmpWidth, totalHeight, PixelFormat.Format32bppArgb);
            bmp.SetResolution(ThermalDpi, ThermalDpi);

            var pendingBarcodes = new List<PendingBarcodeDraw>();

            using (var g = Graphics.FromImage(bmp))
            {
                g.Clear(Color.White);
                g.SmoothingMode = SmoothingMode.AntiAlias;
                g.TextRenderingHint = TextRenderingHint.AntiAliasGridFit;
                using var penCut = new Pen(Color.Black, 1.6f) { DashPattern = new float[] { 6, 4 } };

                float y = 6;
                for (int i = 0; i < items.Count; i++)
                {
                    var box = new RectangleF(6, y, bmpWidth - 12, singleLabelHeightPx);
                    DrawSingleWarehouseLabel(g, box, items[i], s, task, pendingBarcodes);
                    y += singleLabelHeightPx;

                    if (i < items.Count - 1)
                    {
                        float cutY = y + (gapPx / 2f);
                        g.DrawLine(penCut, 6, cutY, bmpWidth - 6, cutY);
                        y += gapPx;
                    }
                }
            }

            // ۱. سیاه‌وسفید خالص کردن تمام متون و کادرها (بدون خاکستری و بریدگی)
            ApplyMonochromeThreshold(bmp, s.MonochromeThreshold);

            // ۲. رسم بارکدهای پیکسل‌تراز Code128 پس از آستانه‌گذاری برای حفظ دقت خطوط اسکنر
            using (var gBc = Graphics.FromImage(bmp))
            {
                foreach (var bc in pendingBarcodes)
                {
                    DrawPendingBarcode(gBc, bc);
                }
            }

            try
            {
                string previewPath = Path.Combine(AppContext.BaseDirectory, "last_warehouse_labels_preview.png");
                bmp.Save(previewPath, ImageFormat.Png);
            }
            catch { }

            int heightHundredths = (int)Math.Ceiling((bmp.Height / ThermalDpi) * 100.0f) + 5;
            using var printDoc = new PrintDocument();
            printDoc.PrinterSettings.PrinterName = printerName;
            printDoc.DefaultPageSettings.Landscape = false;
            printDoc.OriginAtMargins = false;
            printDoc.DefaultPageSettings.Margins = new Margins(0, 0, 0, 0);
            printDoc.DefaultPageSettings.PaperSize = new PaperSize("WarehouseRoll", widthHundredths, heightHundredths);

            printDoc.PrintPage += (sender, e) =>
            {
                if (e.Graphics == null) return;
                e.Graphics.InterpolationMode = InterpolationMode.NearestNeighbor;
                e.Graphics.PixelOffsetMode = PixelOffsetMode.None;
                e.Graphics.SmoothingMode = SmoothingMode.None;
                e.Graphics.DrawImage(bmp, new RectangleF(0, 0, widthHundredths, heightHundredths));
                e.HasMorePages = false;
            };

            printDoc.Print();
            _logger.LogInformation($"تعداد {items.Count} لیبل انبار ({task.OrderId}) روی رول پیوسته به '{printerName}' ارسال شد.");
            return (true, $"{items.Count} لیبل با موفقیت به پرینتر '{printerName}' ارسال شد.");
        }

        private (bool Success, string Message) PrintDieCutLabelRows(string printerName, List<OrderPrintItem> items, WarehouseLabelPrintSettings s, OrderPrintTask task)
        {
            int cols = Math.Max(1, Math.Min(3, s.Columns));
            float labelW = Math.Max(20f, s.LabelWidthMm);
            float labelH = Math.Max(15f, s.LabelHeightMm);
            float gapX = Math.Max(0f, s.GapXMm);
            float gapY = Math.Max(0f, s.GapYMm);
            float marginL = Math.Max(0f, s.MarginLeftMm);
            float marginT = Math.Max(0f, s.MarginTopMm);

            float totalRowWidthMm = s.PaperWidthMm >= 30f
                ? s.PaperWidthMm
                : ((cols * labelW) + ((cols - 1) * gapX) + (2 * marginL));

            int bmpWidth = MmToDots(totalRowWidthMm);
            int bmpHeight = MmToDots(labelH + marginT);
            int labelWpx = MmToDots(labelW);
            int labelHpx = MmToDots(labelH);
            int gapXpx = MmToDots(gapX);
            int marginLpx = MmToDots(marginL);
            int marginTpx = MmToDots(marginT);

            int widthHundredths = MmToHundredths(totalRowWidthMm);
            int heightHundredths = MmToHundredths(labelH + gapY);

            var rows = new List<List<OrderPrintItem>>();
            for (int i = 0; i < items.Count; i += cols)
            {
                rows.Add(items.Skip(i).Take(cols).ToList());
            }

            int currentRowIdx = 0;
            using var printDoc = new PrintDocument();
            printDoc.PrinterSettings.PrinterName = printerName;
            printDoc.DefaultPageSettings.Landscape = false;
            printDoc.OriginAtMargins = false;
            printDoc.DefaultPageSettings.Margins = new Margins(0, 0, 0, 0);
            printDoc.DefaultPageSettings.PaperSize = new PaperSize("WarehouseDieCutRow", widthHundredths, heightHundredths);

            printDoc.PrintPage += (sender, e) =>
            {
                if (e.Graphics == null || currentRowIdx >= rows.Count) return;

                var rowItems = rows[currentRowIdx];
                using var rowBmp = new Bitmap(bmpWidth, bmpHeight, PixelFormat.Format32bppArgb);
                rowBmp.SetResolution(ThermalDpi, ThermalDpi);

                var pendingBarcodes = new List<PendingBarcodeDraw>();

                using (var g = Graphics.FromImage(rowBmp))
                {
                    g.Clear(Color.White);
                    g.SmoothingMode = SmoothingMode.AntiAlias;
                    g.TextRenderingHint = TextRenderingHint.AntiAliasGridFit;

                    for (int c = 0; c < rowItems.Count; c++)
                    {
                        float x = marginLpx + (c * (labelWpx + gapXpx));
                        var box = new RectangleF(x, marginTpx, labelWpx, Math.Max(80, labelHpx - marginTpx));
                        DrawSingleWarehouseLabel(g, box, rowItems[c], s, task, pendingBarcodes);
                    }
                }

                // سیاه‌وسفید خالص کردن متن‌ها و کادرها + رسم دقیق بارکد بعد از آن
                ApplyMonochromeThreshold(rowBmp, s.MonochromeThreshold);
                using (var gBc = Graphics.FromImage(rowBmp))
                {
                    foreach (var bc in pendingBarcodes)
                    {
                        DrawPendingBarcode(gBc, bc);
                    }
                }

                if (currentRowIdx == 0)
                {
                    try
                    {
                        string previewPath = Path.Combine(AppContext.BaseDirectory, "last_warehouse_labels_preview.png");
                        rowBmp.Save(previewPath, ImageFormat.Png);
                    }
                    catch { }
                }

                e.Graphics.InterpolationMode = InterpolationMode.NearestNeighbor;
                e.Graphics.PixelOffsetMode = PixelOffsetMode.None;
                e.Graphics.SmoothingMode = SmoothingMode.None;
                e.Graphics.DrawImage(rowBmp, new RectangleF(0, 0, widthHundredths, MmToHundredths(labelH + marginT)));

                currentRowIdx++;
                e.HasMorePages = currentRowIdx < rows.Count;
            };

            printDoc.Print();
            _logger.LogInformation($"تعداد {items.Count} لیبل انبار ({rows.Count} ردیف {cols} ستونه - {task.OrderId}) به '{printerName}' ارسال شد.");
            return (true, $"{items.Count} لیبل ({rows.Count} ردیف) با موفقیت به پرینتر '{printerName}' ارسال شد.");
        }

        private void DrawSingleWarehouseLabel(
            Graphics g,
            RectangleF box,
            OrderPrintItem item,
            WarehouseLabelPrintSettings s,
            OrderPrintTask task,
            List<PendingBarcodeDraw> pendingBarcodes)
        {
            string fontFam = ResolveThermalFontFamily(s.FontFamily);
            string barcodeValue = !string.IsNullOrWhiteSpace(item.Barcode) ? item.Barcode!.Trim() : item.Sku.Trim();
            string skuText = (item.Sku ?? string.Empty).Trim();
            string sizeText = (item.Size ?? string.Empty).Trim();
            string orderRef = !string.IsNullOrWhiteSpace(item.OrderNumber)
                ? item.OrderNumber!.Trim()
                : (!string.IsNullOrWhiteSpace(task.SnappOrderNumber) ? task.SnappOrderNumber!.Trim() : (task.OrderId ?? string.Empty).Trim());
            if (orderRef == "-") orderRef = string.Empty;

            bool isStation2BasketLabel = !string.IsNullOrWhiteSpace(item.CounterFa)
                || !string.IsNullOrWhiteSpace(item.CounterLabel)
                || !string.IsNullOrWhiteSpace(item.CustomerName);

            string rawProductName = !string.IsNullOrWhiteSpace(item.ModelColorSize)
                ? item.ModelColorSize!.Trim()
                : (!string.IsNullOrWhiteSpace(item.ProductName)
                    ? item.ProductName.Trim()
                    : (!string.IsNullOrWhiteSpace(item.SnappTitle) ? item.SnappTitle!.Trim() : skuText));

            string panelName = isStation2BasketLabel
                ? (!string.IsNullOrWhiteSpace(item.CustomerName) ? item.CustomerName!.Trim() : (!string.IsNullOrWhiteSpace(item.PanelLabel) ? item.PanelLabel!.Trim() : (task.BuyerName ?? "مشتری")))
                : (!string.IsNullOrWhiteSpace(item.PanelLabel) ? item.PanelLabel!.Trim() : string.Empty);

            bool isDuplicateSku = !string.IsNullOrEmpty(skuText)
                && (string.Equals(rawProductName, skuText, StringComparison.OrdinalIgnoreCase)
                    || rawProductName.Contains(skuText, StringComparison.OrdinalIgnoreCase));

            float fontPt = Math.Max(6.5f, Math.Min(12f, s.FontSizePt > 0 ? s.FontSizePt : 8.5f));
            float panelPt = Math.Max(7f, Math.Min(15f, s.PanelFontSizePt > 0 ? s.PanelFontSizePt : 9f));
            int gapPx = Math.Max(2, Math.Min(16, s.SectionGapPx));

            using var fontTitle = new Font(fontFam, fontPt, FontStyle.Bold);
            using var fontPanel = new Font(fontFam, panelPt, FontStyle.Bold);
            using var fontCode = new Font("Consolas", Math.Max(8f, fontPt + 0.5f), FontStyle.Bold);
            using var fontMeta = new Font(fontFam, Math.Max(7f, fontPt - 0.5f), FontStyle.Bold);
            using var brushBlack = new SolidBrush(Color.Black);
            using var brushWhite = new SolidBrush(Color.White);
            using var penBorder = new Pen(Color.Black, 2.0f);
            using var penDashed = new Pen(Color.Black, 1.5f) { DashPattern = new float[] { 4, 3 } };

            using var sfCenter = new StringFormat
            {
                FormatFlags = StringFormatFlags.NoClip,
                Alignment = StringAlignment.Center,
                LineAlignment = StringAlignment.Center,
                Trimming = StringTrimming.Word
            };
            using var sfRtlCenter = new StringFormat
            {
                FormatFlags = StringFormatFlags.DirectionRightToLeft | StringFormatFlags.NoClip,
                Alignment = StringAlignment.Center,
                LineAlignment = StringAlignment.Near,
                Trimming = StringTrimming.Word
            };

            // کادر بیرونی گرد و تمیز دقیقاً مشابه نسخه وب
            if (s.ShowBorder)
            {
                var borderRect = new RectangleF(box.X + 2, box.Y + 2, Math.Max(10, box.Width - 4), Math.Max(10, box.Height - 4));
                using var borderPath = CreateRoundedRectPath(borderRect, 6f);
                g.DrawPath(penBorder, borderPath);
            }

            float pad = s.ShowBorder ? 7f : 4f;
            float curY = box.Y + pad;
            float innerX = box.X + pad;
            float innerW = Math.Max(20f, box.Width - (pad * 2));
            float innerBottom = box.Bottom - pad;

            bool showPanel = (isStation2BasketLabel || s.ShowPanelLabel) && !string.IsNullOrEmpty(panelName);
            bool panelOnTop = isStation2BasketLabel || !string.Equals(s.PanelPosition, "bottom", StringComparison.OrdinalIgnoreCase);

            float panelTextH = fontPanel.GetHeight(g) + 6f;
            float metaTextH = fontMeta.GetHeight(g) + 3f;
            float codeTextH = fontCode.GetHeight(g) + 2f;
            const float minBarcodeH = 26f;

            // ۱. هدر بالای لیبل (نام فروشگاه یا نام مشتری در برچسب سبد)
            if (showPanel && panelOnTop)
            {
                float reqPanelH = s.PanelHeightPx > 0 ? Math.Max(panelTextH, Math.Min(48f, s.PanelHeightPx)) : panelTextH;
                DrawPanelBadge(g, new RectangleF(innerX, curY, innerW, reqPanelH), panelName, s.PanelStyle, s.HeaderFullWidth, fontPanel, brushBlack, brushWhite, penBorder, sfCenter);
                curY += reqPanelH + gapPx;
            }

            // ۱.۵ سطر شماره سفارش + شمارنده سبد (۱ از ۲) برای برچسب‌های ایستگاه ۲
            string counterBadge = !string.IsNullOrWhiteSpace(item.CounterFa) ? item.CounterFa!.Trim() : (item.CounterLabel ?? string.Empty).Trim();
            if (isStation2BasketLabel && (!string.IsNullOrEmpty(orderRef) || !string.IsNullOrEmpty(counterBadge)))
            {
                float subH = metaTextH + 4f;
                if (!string.IsNullOrEmpty(counterBadge))
                {
                    float badgeW = Math.Min(innerW * 0.45f, g.MeasureString(counterBadge, fontMeta).Width + 14f);
                    var badgeRect = new RectangleF(innerX, curY, badgeW, subH - 2f);
                    using var bPath = CreateRoundedRectPath(badgeRect, 4f);
                    g.FillPath(brushBlack, bPath);
                    g.DrawString(counterBadge, fontMeta, brushWhite, badgeRect, sfCenter);

                    if (!string.IsNullOrEmpty(orderRef))
                    {
                        var ordRect = new RectangleF(innerX + badgeW + 4f, curY, innerW - badgeW - 4f, subH - 2f);
                        g.DrawString($"#{orderRef}", fontMeta, brushBlack, ordRect, sfCenter);
                    }
                }
                else
                {
                    g.DrawString($"#{orderRef}", fontMeta, brushBlack, new RectangleF(innerX, curY, innerW, subH - 2f), sfCenter);
                }

                curY += subH;
                g.DrawLine(penDashed, innerX, curY, innerX + innerW, curY);
                curY += gapPx;
            }

            // ۲. آماده‌سازی سطر متادیتای پایین (بدون تکرار SKU و با رنگ مشکی بولد)
            var bottomMetaParts = new List<string>();
            if (!isStation2BasketLabel)
            {
                if (s.ShowSku && !string.IsNullOrEmpty(skuText) && !isDuplicateSku)
                {
                    bottomMetaParts.Add(skuText);
                }
                if (s.ShowSize && !string.IsNullOrEmpty(sizeText) && !rawProductName.Contains(sizeText))
                {
                    bottomMetaParts.Add($"سایز {sizeText}");
                }
                if (s.ShowOrderNumber && !string.IsNullOrEmpty(orderRef) && !string.Equals(orderRef, barcodeValue, StringComparison.OrdinalIgnoreCase))
                {
                    bottomMetaParts.Add($"سفارش: {orderRef}");
                }
            }

            string bottomMetaLine = string.Join(" | ", bottomMetaParts);
            bool showBottomPanel = showPanel && !panelOnTop;
            bool hasBottomMeta = !string.IsNullOrEmpty(bottomMetaLine);
            float bottomMetaH = (hasBottomMeta || showBottomPanel)
                ? Math.Max(showBottomPanel ? panelTextH : 0f, hasBottomMeta ? metaTextH : 0f)
                : 0f;

            float bottomReserved = codeTextH + 10f + (bottomMetaH > 0 ? bottomMetaH + 4f : 0f) + 2f;

            // ۳. نام کالا / عنوان اصلی
            if (s.ShowProductName && !string.IsNullOrWhiteSpace(rawProductName))
            {
                var measured = g.MeasureString(rawProductName, fontTitle, new SizeF(innerW, 300f), sfRtlCenter);
                float minOneLineH = fontTitle.GetHeight(g) + 4f;
                float desiredTitleH = Math.Max(minOneLineH, Math.Min((float)Math.Ceiling(measured.Height) + 6f, minOneLineH * 2.3f));
                if (s.TitleHeightPx > 0 && s.TitleHeightPx < desiredTitleH)
                {
                    desiredTitleH = Math.Max(minOneLineH, s.TitleHeightPx);
                }
                float titleGap = Math.Max(10f, gapPx);
                float maxAllowedTitleH = Math.Max(minOneLineH, (innerBottom - curY) - bottomReserved - minBarcodeH - titleGap);
                float titleH = Math.Min(desiredTitleH, maxAllowedTitleH);
                g.DrawString(rawProductName, fontTitle, brushBlack, new RectangleF(innerX, curY, innerW, titleH), sfRtlCenter);
                curY += titleH + titleGap;
            }

            // ۴. رزرو فضای بارکد (رسم نهایی پس از آستانه‌گذاری تک‌بیت انجام می‌شود)
            float availBarcodeH = Math.Max(minBarcodeH, (innerBottom - curY) - bottomReserved);
            float targetBarcodeH = s.BarcodeHeightPx > 0
                ? Math.Min(availBarcodeH, Math.Max(minBarcodeH, s.BarcodeHeightPx))
                : availBarcodeH;

            int chosenModule = s.BarcodeModulePx >= 2
                ? s.BarcodeModulePx
                : Code128BarcodeGenerator.ChooseBestHorizontalModuleWidth(barcodeValue, innerW, 3);
            bool rotateVert = (chosenModule == 0);
            pendingBarcodes.Add(new PendingBarcodeDraw
            {
                Value = barcodeValue,
                Rect = new RectangleF(innerX, curY, innerW, targetBarcodeH),
                ForcedModulePx = rotateVert ? 2 : chosenModule,
                RotateVertical = rotateVert
            });
            curY += targetBarcodeH + 10f;

            // ۵. متن بارکد (بولد و مشکی خالص)
            g.DrawString(barcodeValue, fontCode, brushBlack, new RectangleF(innerX, curY, innerW, codeTextH), sfCenter);
            curY += codeTextH + (bottomMetaH > 0 ? 2f : 0f);

            // ۶. سطر پایین: متادیتا (SKU غیرتکراری / سایز / سفارش) و/یا نام فروشگاه در حالت bottom
            if (bottomMetaH > 0)
            {
                if (showBottomPanel && hasBottomMeta)
                {
                    float panelBoxW = Math.Min(innerW * 0.48f, g.MeasureString(panelName, fontPanel).Width + 16f);
                    var panelRect = new RectangleF(innerX + innerW - panelBoxW, curY, panelBoxW, bottomMetaH);
                    var metaRect = new RectangleF(innerX, curY, innerW - panelBoxW - 4f, bottomMetaH);
                    DrawPanelBadge(g, panelRect, panelName, s.PanelStyle, false, fontPanel, brushBlack, brushWhite, penBorder, sfCenter);
                    g.DrawString(bottomMetaLine, fontMeta, brushBlack, metaRect, sfCenter);
                }
                else if (showBottomPanel)
                {
                    DrawPanelBadge(g, new RectangleF(innerX, curY, innerW, bottomMetaH), panelName, s.PanelStyle, s.HeaderFullWidth, fontPanel, brushBlack, brushWhite, penBorder, sfCenter);
                }
                else if (hasBottomMeta)
                {
                    g.DrawString(bottomMetaLine, fontMeta, brushBlack, new RectangleF(innerX, curY, innerW, bottomMetaH), sfCenter);
                }
            }
        }

        private static void DrawPanelBadge(
            Graphics g,
            RectangleF rect,
            string panelName,
            string? style,
            bool fullWidth,
            Font font,
            Brush brushBlack,
            Brush brushWhite,
            Pen penOutline,
            StringFormat sf)
        {
            string mode = (style ?? "pill-dark").Trim().ToLowerInvariant();
            float boxW = fullWidth
                ? rect.Width
                : Math.Min(rect.Width, g.MeasureString(panelName, font).Width + 20f);
            float boxX = rect.X + (rect.Width - boxW) / 2f;
            var pill = new RectangleF(boxX, rect.Y, boxW, Math.Max(12f, rect.Height - 1f));

            if (mode == "pill-dark")
            {
                using var path = CreateRoundedRectPath(pill, 4f);
                g.FillPath(brushBlack, path);
                g.DrawString(panelName, font, brushWhite, pill, sf);
            }
            else if (mode == "pill-outline")
            {
                using var path = CreateRoundedRectPath(pill, 4f);
                g.DrawPath(penOutline, path);
                g.DrawString(panelName, font, brushBlack, pill, sf);
            }
            else
            {
                g.DrawString(panelName, font, brushBlack, rect, sf);
            }
        }
    }
}
