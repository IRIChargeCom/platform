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
using System.Threading.Tasks;

namespace pachin_agent.Services
{
    /// <summary>
    /// سرویس رندر و چاپ فاکتورهای ۵۷ میلی‌متری مخصوص BIXOLON SLP-T400 و پرینترهای حرارتی
    /// 
    /// بروزرسانی‌های نهایی:
    /// ۱. درج انحصاری عبارت «( تحویل به پیک )» با فونت بزرگ داخل کادر مشکی
    /// ۲. افزایش ارتفاع کادر نام خریدار جهت کامل بودن دم حروف و عدم تلاقی با خط‌چین
    /// ۳. عنوان ساده «تلفن مقصد:» با فونت غیر بولد (فقط برای سفارشات پیک)
    /// ۴. دو خط فاصله باز برای نوشتن شماره تلفن و نام تحویل‌دهنده با خودکار
    /// ۵. فاصله خالی بعد از «اقلام سفارش:»
    /// ۶. انطباق کامل با رول ۵۵ میلی‌متری و ذخیره پیش‌نمایش گرافیکی
    /// 
    /// تاریخ بروزرسانی: 1404/12/08
    /// </summary>
    public class ReceiptPrintService
    {
        private readonly ILogger<ReceiptPrintService> _logger;
        private readonly IConfiguration _config;

        // عرض هد ۵۵ تا ۵۷ میلی‌متر در وضوح 203 DPI (۳۸۴ پیکسل)
        private const int ThermalWidthDots = 384; 
        private const float ThermalDpi = 203f;

        public ReceiptPrintService(ILogger<ReceiptPrintService> logger, IConfiguration config)
        {
            _logger = logger;
            _config = config;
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
        public async Task<(bool Success, string Message)> PrintOrderReceiptAsync(OrderPrintTask order)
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

                    // ۱. تولید تصویر فاکتور با طراحی تاییدشده
                    using var receiptBmp = RenderOrderToBitmap(order);

                    // ذخیره فایل تصویری پیش‌نمایش
                    try
                    {
                        string previewPath = Path.Combine(AppContext.BaseDirectory, "last_receipt_preview.png");
                        receiptBmp.Save(previewPath, ImageFormat.Png);
                    }
                    catch { }

                    // ۲. تنظیمات سند چاپ
                    using var printDoc = new PrintDocument();
                    printDoc.PrinterSettings.PrinterName = printerName;
                    
                    // اجبار به چاپ عمودی
                    printDoc.DefaultPageSettings.Landscape = false;
                    printDoc.OriginAtMargins = false;
                    printDoc.DefaultPageSettings.Margins = new Margins(0, 0, 0, 0);

                    // ۳. تنظیم دقیق ابعاد برگه ۵۵ میلی‌متری
                    int widthHundredths = 217;
                    int heightHundredths = (int)Math.Ceiling((receiptBmp.Height / ThermalDpi) * 100.0f) + 5;

                    printDoc.DefaultPageSettings.PaperSize = new PaperSize("Receipt55mm", widthHundredths, heightHundredths);

                    // ۴. رویداد ارسال تصویر فاکتور به هد پرینتر
                    printDoc.PrintPage += (sender, e) =>
                    {
                        if (e.Graphics == null) return;

                        e.Graphics.InterpolationMode = InterpolationMode.HighQualityBicubic;
                        e.Graphics.PixelOffsetMode = PixelOffsetMode.HighQuality;
                        
                        e.Graphics.DrawImage(receiptBmp, new RectangleF(0, 0, widthHundredths, heightHundredths));

                        e.HasMorePages = false;
                    };

                    printDoc.Print();
                    _logger.LogInformation($"فاکتور سفارش #{order.OrderId} با موفقیت به پرینتر '{printerName}' ارسال شد.");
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
                DeliveryType = "EXPRESS",
                IsExpress = 1,
                OrderDate = DateTime.Now.ToString("yyyy/MM/dd HH:mm"),
                Items = new List<OrderPrintItem>
                {
                    new OrderPrintItem { Sku = "HD-BLK-XL", ProductName = "هودی اسپرت طرح دار (مشکی - XL)", Quantity = 1 },
                    new OrderPrintItem { Sku = "SH-GRY-L", ProductName = "شلوار اسلش پاییزه (طوسی - L)", Quantity = 2 }
                }
            };

            return await PrintOrderReceiptAsync(dummyOrder);
        }

        /// <summary>
        /// رندر کردن داده‌های فاکتور به تصویر عمودی با تفکیک خطوط و شرایط پیک/انبار
        /// </summary>
        private Bitmap RenderOrderToBitmap(OrderPrintTask order)
        {
            int bmpWidth = ThermalWidthDots; // 384 px
            int maxTempHeight = 3500;

            using var tempBmp = new Bitmap(bmpWidth, maxTempHeight);
            tempBmp.SetResolution(ThermalDpi, ThermalDpi);

            float currentY = 16;
            float left = 8;
            float width = bmpWidth - (left * 2); // 368 px

            using (var g = Graphics.FromImage(tempBmp))
            {
                g.Clear(Color.White);
                g.SmoothingMode = SmoothingMode.AntiAlias;
                g.TextRenderingHint = TextRenderingHint.AntiAliasGridFit;

                // فونت‌ها
                using var fontTitle = new Font("Tahoma", 11f, FontStyle.Bold);
                using var fontHeader = new Font("Tahoma", 9.5f, FontStyle.Bold);
                using var fontBold = new Font("Tahoma", 9f, FontStyle.Bold);
                using var fontRegular = new Font("Tahoma", 8.5f, FontStyle.Regular);
                using var fontExpress = new Font("Tahoma", 13f, FontStyle.Bold);
                using var fontSmall = new Font("Tahoma", 8f, FontStyle.Regular);
                using var fontPhoneRegular = new Font("Tahoma", 9f, FontStyle.Regular);

                // براش‌ها و قلم‌ها
                using var brushBlack = new SolidBrush(Color.Black);
                using var brushWhite = new SolidBrush(Color.White);
                using var penSolid = new Pen(Color.Black, 2f);
                using var penThin = new Pen(Color.Black, 1.2f);
                using var penDashed = new Pen(Color.Black, 1.2f) { DashPattern = new float[] { 5, 4 } };

                using var sfRtl = new StringFormat
                {
                    FormatFlags = StringFormatFlags.DirectionRightToLeft,
                    Alignment = StringAlignment.Near,
                    LineAlignment = StringAlignment.Near
                };

                using var sfCenter = new StringFormat
                {
                    Alignment = StringAlignment.Center,
                    LineAlignment = StringAlignment.Center
                };

                // ۱. عنوان اصلی با فاصله بالا
                g.DrawString("برگه آماده‌سازی و تحویل", fontTitle, brushBlack, new RectangleF(0, currentY, bmpWidth, 28), sfCenter);
                currentY += 38;

                g.DrawLine(penSolid, left, currentY, left + width, currentY);
                currentY += 18;

                // ۲. شماره سفارش و اسنپ
                g.DrawString($"سفارش: #{order.OrderId}", fontBold, brushBlack, new RectangleF(left, currentY, width, 24), sfRtl);
                currentY += 32;

                if (!string.IsNullOrEmpty(order.SnappOrderNumber))
                {
                    g.DrawString(order.SnappOrderNumber, fontBold, brushBlack, new RectangleF(left, currentY, width, 24), sfRtl);
                    currentY += 30;
                }

                // تاریخ ثبت
                string dateStr = $"تاریخ: {order.OrderDate ?? DateTime.Now.ToString("yyyy/MM/dd HH:mm")}";
                g.DrawString(dateStr, fontSmall, brushBlack, new RectangleF(left, currentY, width, 22), sfRtl);
                currentY += 32;

                // ۳. کادر نوع ارسال (فقط عبارت «( تحویل به پیک )» برای سفارشات اکسپرس)
                bool isExpress = order.IsExpress == 1 || string.Equals(order.DeliveryType, "EXPRESS", StringComparison.OrdinalIgnoreCase);

                if (isExpress)
                {
                    float boxHeight = 50;
                    var expressRect = new RectangleF(left, currentY, width, boxHeight);
                    g.FillRectangle(brushBlack, expressRect);

                    g.DrawString("( تحویل به پیک )", fontExpress, brushWhite, new RectangleF(left, currentY + 10, width, 30), sfCenter);
                    currentY += boxHeight + 20;
                }
                else
                {
                    float boxHeight = 36;
                    var regRect = new RectangleF(left, currentY, width, boxHeight);
                    g.DrawRectangle(penSolid, Rectangle.Round(regRect));
                    string deliveryLabel = order.DeliveryType == "WAREHOUSE" ? "[ ارسال به انبار اسنپ (FBS) ]" : "[ ارسال عادی / پستی ]";
                    g.DrawString(deliveryLabel, fontBold, brushBlack, regRect, sfCenter);
                    currentY += boxHeight + 20;
                }

                // ۴. نام خریدار (با ارتفاع ۳۲ پیکسلی و فاصله باز قبل از خط‌چین)
                g.DrawString($"نام خریدار: {order.BuyerName}", fontBold, brushBlack, new RectangleF(left, currentY, width, 32), sfRtl);
                currentY += 38;

                g.DrawLine(penDashed, left, currentY, left + width, currentY);
                currentY += 18;

                // ۵. عنوان اقلام + یک خط خالی فاصله قبل از شروع محصولات
                g.DrawString("اقلام سفارش:", fontHeader, brushBlack, new RectangleF(left, currentY, width, 26), sfRtl);
                currentY += 42; // یک خط فاصله کامل قبل از شروع اقلام کالا

                int itemIndex = 1;
                if (order.Items != null && order.Items.Any())
                {
                    foreach (var item in order.Items)
                    {
                        string itemTitle = $"{itemIndex}. {item.ProductName}";
                        var details = new List<string>();
                        if (!string.IsNullOrEmpty(item.ColorName)) details.Add($"رنگ: {item.ColorName}");
                        if (!string.IsNullOrEmpty(item.Size)) details.Add($"سایز: {item.Size}");
                        if (details.Any() && !itemTitle.Contains("رنگ"))
                        {
                            itemTitle += $" ({string.Join(" - ", details)})";
                        }

                        var sizeNeeded = g.MeasureString(itemTitle, fontBold, (int)width, sfRtl);
                        float titleHeight = Math.Max(26, sizeNeeded.Height + 4);

                        g.DrawString(itemTitle, fontBold, brushBlack, new RectangleF(left, currentY, width, titleHeight), sfRtl);
                        currentY += titleHeight + 6;

                        // سطر تعداد کالا
                        string qtyText = $"تعداد:  {item.Quantity} عدد";
                        g.DrawString(qtyText, fontBold, brushBlack, new RectangleF(left, currentY, width, 24), sfRtl);
                        currentY += 36; // فاصله بین هر قلم کالا

                        itemIndex++;
                    }
                }
                else
                {
                    g.DrawString("(هیچ کالایی یافت نشد)", fontSmall, brushBlack, new RectangleF(left, currentY, width, 22), sfRtl);
                    currentY += 28;
                }

                // ۶. خط جداکننده تحویل
                g.DrawLine(penSolid, left, currentY, left + width, currentY);
                currentY += 24;

                // ۷. بخش تلفن مقصد (فقط برای سفارشات پیک/اکسپرس - با ارتفاع ۳۰px و خط‌چین مجزا در زیر متن)
                if (isExpress)
                {
                    g.DrawString("تلفن مقصد:", fontPhoneRegular, brushBlack, new RectangleF(left, currentY, width, 30), sfRtl);
                    currentY += 36;
                    g.DrawLine(penDashed, left, currentY + 16, left + width, currentY + 16);
                    currentY += 44; // دو خط فاصله باز دست‌نویس
                }

                // ۸. مسئول تحویل (تحویل‌دهنده با خط‌چین مجزا در زیر متن)
                g.DrawString("تحویل‌دهنده:", fontBold, brushBlack, new RectangleF(left, currentY, width, 30), sfRtl);
                currentY += 36;
                g.DrawLine(penDashed, left, currentY + 16, left + width, currentY + 16);
                currentY += 44;

                // ۹. فوتر
                g.DrawLine(penThin, left, currentY, left + width, currentY);
                currentY += 8;
                g.DrawString("--- سامانه پاچین ---", fontSmall, brushBlack, new RectangleF(0, currentY, bmpWidth, 18), sfCenter);
                currentY += 16;
            }

            // برش تصویر به اندازه دقیق
            int finalHeight = (int)Math.Ceiling(currentY);
            var finalBmp = new Bitmap(bmpWidth, finalHeight);
            finalBmp.SetResolution(ThermalDpi, ThermalDpi);

            using (var gFinal = Graphics.FromImage(finalBmp))
            {
                gFinal.Clear(Color.White);
                gFinal.DrawImage(tempBmp, new Rectangle(0, 0, bmpWidth, finalHeight), new Rectangle(0, 0, bmpWidth, finalHeight), GraphicsUnit.Pixel);
            }

            return finalBmp;
        }

        private static int MmToDots(float mm) => Math.Max(1, (int)Math.Round((mm / 25.4f) * ThermalDpi));
        private static int MmToHundredths(float mm) => Math.Max(10, (int)Math.Ceiling((mm / 25.4f) * 100f));

        /// <summary>
        /// چاپ لیبل‌های بارکد انبار اسنپ (پشتیبانی از هر دو حالت رول پیوسته و برچسب برش‌خورده تکی/دوتایی)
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

                    bool isDieCut = string.Equals(s.RollMode, "DIE_CUT_LABEL", StringComparison.OrdinalIgnoreCase);

                    if (isDieCut)
                    {
                        return PrintDieCutLabelRows(printerName, items, s, task.OrderId);
                    }
                    else
                    {
                        return PrintContinuousRollLabels(printerName, items, s, task.OrderId);
                    }
                }
                catch (Exception ex)
                {
                    _logger.LogError(ex, $"خطا در چاپ لیبل‌های انبار #{task.OrderId}");
                    return (false, $"خطای چاپ لیبل: {ex.Message}");
                }
            });
        }

        private (bool Success, string Message) PrintContinuousRollLabels(string printerName, List<OrderPrintItem> items, WarehouseLabelPrintSettings s, string taskRef)
        {
            float paperMm = s.PaperWidthMm >= 30f ? s.PaperWidthMm : 55f;
            int bmpWidth = paperMm <= 58f ? ThermalWidthDots : MmToDots(paperMm);
            int widthHundredths = MmToHundredths(paperMm);
            int singleLabelHeightPx = Math.Max(140, MmToDots(s.LabelHeightMm > 0 ? s.LabelHeightMm : 30f));
            int gapPx = Math.Max(10, MmToDots(s.GapYMm > 0 ? s.GapYMm : 2f));
            int totalHeight = (items.Count * singleLabelHeightPx) + ((items.Count - 1) * gapPx) + 20;

            using var bmp = new Bitmap(bmpWidth, totalHeight);
            bmp.SetResolution(ThermalDpi, ThermalDpi);

            using (var g = Graphics.FromImage(bmp))
            {
                g.Clear(Color.White);
                g.TextRenderingHint = TextRenderingHint.AntiAliasGridFit;
                using var penCut = new Pen(Color.Black, 1.2f) { DashPattern = new float[] { 6, 4 } };

                float y = 6;
                for (int i = 0; i < items.Count; i++)
                {
                    var box = new RectangleF(6, y, bmpWidth - 12, singleLabelHeightPx);
                    DrawSingleWarehouseLabel(g, box, items[i], s);
                    y += singleLabelHeightPx;

                    if (i < items.Count - 1)
                    {
                        float cutY = y + (gapPx / 2f);
                        g.DrawLine(penCut, 6, cutY, bmpWidth - 6, cutY);
                        y += gapPx;
                    }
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
                e.Graphics.DrawImage(bmp, new RectangleF(0, 0, widthHundredths, heightHundredths));
                e.HasMorePages = false;
            };

            printDoc.Print();
            _logger.LogInformation($"تعداد {items.Count} لیبل انبار ({taskRef}) روی رول پیوسته به '{printerName}' ارسال شد.");
            return (true, $"{items.Count} لیبل با موفقیت به پرینتر '{printerName}' ارسال شد.");
        }

        private (bool Success, string Message) PrintDieCutLabelRows(string printerName, List<OrderPrintItem> items, WarehouseLabelPrintSettings s, string taskRef)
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
                using var rowBmp = new Bitmap(bmpWidth, bmpHeight);
                rowBmp.SetResolution(ThermalDpi, ThermalDpi);

                using (var g = Graphics.FromImage(rowBmp))
                {
                    g.Clear(Color.White);
                    g.TextRenderingHint = TextRenderingHint.AntiAliasGridFit;

                    for (int c = 0; c < rowItems.Count; c++)
                    {
                        float x = marginLpx + (c * (labelWpx + gapXpx));
                        var box = new RectangleF(x, marginTpx, labelWpx, labelHpx - marginTpx);
                        DrawSingleWarehouseLabel(g, box, rowItems[c], s);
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
                e.Graphics.DrawImage(rowBmp, new RectangleF(0, 0, widthHundredths, MmToHundredths(labelH + marginT)));

                currentRowIdx++;
                e.HasMorePages = currentRowIdx < rows.Count;
            };

            printDoc.Print();
            _logger.LogInformation($"تعداد {items.Count} لیبل انبار ({rows.Count} ردیف {cols} ستونه - {taskRef}) به '{printerName}' ارسال شد.");
            return (true, $"{items.Count} لیبل ({rows.Count} ردیف) با موفقیت به پرینتر '{printerName}' ارسال شد.");
        }

        private void DrawSingleWarehouseLabel(Graphics g, RectangleF box, OrderPrintItem item, WarehouseLabelPrintSettings s)
        {
            string barcodeValue = !string.IsNullOrWhiteSpace(item.Barcode) ? item.Barcode!.Trim() : item.Sku.Trim();
            string productName = !string.IsNullOrWhiteSpace(item.ProductName) ? item.ProductName : (item.SnappTitle ?? "کالای انبار");

            float fontPt = Math.Max(5.5f, Math.Min(12f, s.FontSizePt));
            using var fontTitle = new Font("Tahoma", fontPt, FontStyle.Bold);
            using var fontCode = new Font("Consolas", Math.Max(7f, fontPt), FontStyle.Bold);
            using var fontMeta = new Font("Tahoma", Math.Max(5.5f, fontPt - 1f), FontStyle.Regular);
            using var brushBlack = new SolidBrush(Color.Black);

            using var sfCenter = new StringFormat
            {
                Alignment = StringAlignment.Center,
                LineAlignment = StringAlignment.Near,
                Trimming = StringTrimming.EllipsisCharacter
            };
            using var sfRtlCenter = new StringFormat
            {
                FormatFlags = StringFormatFlags.DirectionRightToLeft,
                Alignment = StringAlignment.Center,
                LineAlignment = StringAlignment.Near,
                Trimming = StringTrimming.EllipsisCharacter
            };

            float curY = box.Y + 2;
            float innerW = box.Width - 6;
            float innerX = box.X + 3;

            // ۱. نام محصول (حداکثر ۲ سطر)
            if (s.ShowProductName && !string.IsNullOrWhiteSpace(productName))
            {
                float maxTitleH = Math.Min(box.Height * 0.28f, fontTitle.GetHeight(g) * 2.1f);
                var measured = g.MeasureString(productName, fontTitle, (int)innerW, sfRtlCenter);
                float titleH = Math.Min(maxTitleH, Math.Max(fontTitle.GetHeight(g), measured.Height + 2));
                g.DrawString(productName, fontTitle, brushBlack, new RectangleF(innerX, curY, innerW, titleH), sfRtlCenter);
                curY += titleH + 3;
            }

            // ۲. محاسبه ارتفاع پایین (متن کد بارکد + SKU/پنل)
            float codeTextH = fontCode.GetHeight(g) + 2;
            string metaLine = string.Empty;
            if (s.ShowSku && !string.IsNullOrWhiteSpace(item.Sku))
                metaLine = $"SKU: {item.Sku}";
            if (s.ShowPanelLabel && !string.IsNullOrWhiteSpace(item.PanelLabel))
                metaLine = string.IsNullOrEmpty(metaLine) ? item.PanelLabel! : $"{metaLine} | {item.PanelLabel}";

            float metaH = !string.IsNullOrEmpty(metaLine) ? (fontMeta.GetHeight(g) + 2) : 0;
            float bottomReserved = codeTextH + metaH + 4;
            float availBarcodeH = Math.Max(26, (box.Bottom - curY) - bottomReserved);
            float targetBarcodeH = Math.Min(availBarcodeH, Math.Max(28, s.BarcodeHeightPx));

            // ۳. رسم بارکد Code128 شارپ
            var bcRect = new RectangleF(innerX, curY, innerW, targetBarcodeH);
            Code128BarcodeGenerator.DrawBarcode(g, barcodeValue, bcRect);
            curY += targetBarcodeH + 2;

            // ۴. متن کد زیر بارکد
            g.DrawString(barcodeValue, fontCode, brushBlack, new RectangleF(innerX, curY, innerW, codeTextH), sfCenter);
            curY += codeTextH;

            // ۵. اطلاعات SKU / پنل
            if (!string.IsNullOrEmpty(metaLine))
            {
                g.DrawString(metaLine, fontMeta, brushBlack, new RectangleF(innerX, curY, innerW, metaH), sfCenter);
            }
        }
    }
}
