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
    }
}
