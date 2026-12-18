using System;
using System.Collections.Generic;
using System.Drawing;
using System.Drawing.Drawing2D;
using System.Text;

namespace pachin_agent.Services
{
    /// <summary>
    /// تولیدکننده بدون وابستگی بارکد استاندارد Code 128 (پشتیبانی خودکار از Code 128C برای اعداد و Code 128B)
    /// خروجی به‌صورت پیکسل‌تراز (1-bit sharp) مناسب پرینترهای حرارتی 203 DPI
    /// </summary>
    public static class Code128BarcodeGenerator
    {
        // الگوهای استاندارد ISO/IEC 15417 (مقادیر 0 تا 105 با طول 11 ماژول + Stop 106 با طول 13 ماژول)
        private static readonly string[] Patterns =
        {
            "11011001100", "11001101100", "11001100110", "10010011000", "10010001100",
            "10001001100", "10011001000", "10011000100", "10001100100", "11001001000",
            "11001000100", "11000100100", "10110011100", "10011011100", "10011001110",
            "10111001100", "10011101100", "10011100110", "11001110010", "11001011100",
            "11001001110", "11011100100", "11001110100", "11101101110", "11101001100",
            "11100101100", "11100100110", "11101100100", "11100110100", "11100110010",
            "11011011000", "11011000110", "11000110110", "10100011000", "10001011000",
            "10001000110", "10110001000", "10001101000", "10001100010", "11010001000",
            "11000101000", "11000100010", "10110111000", "10110001110", "10001101110",
            "10111011000", "10111000110", "10001110110", "11101110110", "11010001110",
            "11000101110", "11011101000", "11011100010", "11011101110", "11101011000",
            "11101000110", "11100010110", "11101101000", "11101100010", "11100011010",
            "11101111010", "11001000010", "11110001010", "10100110000", "10100001100",
            "10010110000", "10010000110", "10000101100", "10000100110", "10110010000",
            "10110000100", "10011010000", "10011000010", "10000110100", "10000110010",
            "11000010010", "11001010000", "11110111010", "11000010100", "10001111010",
            "10100111100", "10010111100", "10010011110", "10111100100", "10011110100",
            "10011110010", "11110100100", "11110010100", "11110010010", "11011011110",
            "11011110110", "11110110110", "10101111000", "10100011110", "10001011110",
            "10111101000", "10111100010", "11110101000", "11110100010", "10111011110",
            "10111101110", "11101011110", "11110101110", "11010000100", "11010010000",
            "11010011100", "1100011101011"
        };

        private const int CodeC = 99;
        private const int CodeB = 100;
        private const int StartB = 104;
        private const int StartC = 105;
        private const int Stop = 106;

        /// <summary>
        /// تبدیل متن به رشته ماژول‌های باینری '1' (مشکی) و '0' (سفید)
        /// </summary>
        public static string EncodeToModules(string input)
        {
            if (string.IsNullOrEmpty(input))
                throw new ArgumentException("مقدار بارکد نمی‌تواند خالی باشد.");

            // جایگزینی کاراکترهای خارج از محدوده ASCII قابل چاپ Code128B
            var sanitized = new StringBuilder(input.Length);
            foreach (char ch in input)
            {
                if (ch >= 32 && ch <= 126)
                    sanitized.Append(ch);
            }
            string data = sanitized.ToString();
            if (string.IsNullOrEmpty(data))
                throw new ArgumentException($"کاراکتر معتبری برای بارکد Code128 در '{input}' وجود ندارد.");

            var codes = new List<int>();
            int index = 0;
            bool inSetC = CountLeadingDigits(data, 0) >= 4 || (data.Length == 2 && CountLeadingDigits(data, 0) == 2);

            codes.Add(inSetC ? StartC : StartB);

            while (index < data.Length)
            {
                if (inSetC)
                {
                    if (index + 1 < data.Length && char.IsDigit(data[index]) && char.IsDigit(data[index + 1]))
                    {
                        int pair = (data[index] - '0') * 10 + (data[index + 1] - '0');
                        codes.Add(pair);
                        index += 2;
                    }
                    else
                    {
                        codes.Add(CodeB);
                        inSetC = false;
                    }
                }
                else
                {
                    int digitRun = CountLeadingDigits(data, index);
                    if (digitRun >= 4)
                    {
                        // اگر تعداد ارقام فرد است، ابتدا یک رقم در Set B می‌زنیم تا بقیه زوج شوند
                        if (digitRun % 2 != 0)
                        {
                            codes.Add(data[index] - 32);
                            index++;
                        }
                        codes.Add(CodeC);
                        inSetC = true;
                    }
                    else
                    {
                        codes.Add(data[index] - 32);
                        index++;
                    }
                }
            }

            // محاسبه چک‌سام استاندارد Modulo 103
            int checksum = codes[0];
            for (int i = 1; i < codes.Count; i++)
            {
                checksum += codes[i] * i;
            }
            codes.Add(checksum % 103);
            codes.Add(Stop);

            var bits = new StringBuilder(codes.Count * 11 + 2);
            foreach (int c in codes)
            {
                bits.Append(Patterns[c]);
            }
            return bits.ToString();
        }

        private static int CountLeadingDigits(string s, int start)
        {
            int count = 0;
            while (start + count < s.Length && char.IsDigit(s[start + count]))
                count++;
            return count;
        }

        public static int GetModuleCount(string value)
        {
            return EncodeToModules(value).Length;
        }

        public static int GetRequiredWidthPx(string value, int moduleWidth)
        {
            int mod = Math.Max(2, moduleWidth);
            int quietPx = 10 * mod;
            return (GetModuleCount(value) * mod) + (2 * quietPx);
        }

        /// <summary>
        /// انتخاب بهترین عرض ماژول صحیح (حداقل ۲ پیکسل) همراه با Quiet Zone کامل ۱۰ ماژولی در چپ و راست.
        /// در صورت جا نشدن با عرض ۲ پیکسل، مقدار ۰ برمی‌گردد تا رندر عمودی (چرخش ۹۰ درجه) انجام شود.
        /// </summary>
        public static int ChooseBestHorizontalModuleWidth(string value, float availableWidthPx, int maxPreferred = 3)
        {
            int avail = (int)Math.Floor(availableWidthPx);
            int top = Math.Max(2, maxPreferred);
            for (int m = top; m >= 2; m--)
            {
                if (GetRequiredWidthPx(value, m) <= avail)
                {
                    return m;
                }
            }
            return 0;
        }

        /// <summary>
        /// تولید بیت‌مپ اختصاصی تک‌بیت با عرض ماژول صحیح (حداقل ۲ پیکسل) و حاشیه آرام ۱۰×moduleWidth در دو طرف.
        /// </summary>
        public static System.Drawing.Bitmap RenderStandaloneBarcodeBitmap(string value, int heightPx, int moduleWidth = 2)
        {
            string modules = EncodeToModules(value);
            int mod = Math.Max(2, moduleWidth);
            int quietPx = 10 * mod;
            int bmpW = (modules.Length * mod) + (2 * quietPx);
            int bmpH = Math.Max(24, heightPx);

            var bmp = new System.Drawing.Bitmap(bmpW, bmpH, System.Drawing.Imaging.PixelFormat.Format32bppArgb);
            bmp.SetResolution(203f, 203f);

            using (var g = Graphics.FromImage(bmp))
            {
                g.Clear(Color.White);
                g.SmoothingMode = SmoothingMode.None;
                g.PixelOffsetMode = PixelOffsetMode.None;

                using var barBrush = new SolidBrush(Color.Black);
                int i = 0;
                while (i < modules.Length)
                {
                    if (modules[i] == '1')
                    {
                        int run = 1;
                        while (i + run < modules.Length && modules[i + run] == '1')
                            run++;

                        g.FillRectangle(barBrush, quietPx + (i * mod), 0, run * mod, bmpH);
                        i += run;
                    }
                    else
                    {
                        i++;
                    }
                }
            }

            return bmp;
        }

        /// <summary>
        /// رسم بارکد شارپ و پیکسل‌تراز داخل مستطیل هدف با حفظ Quiet Zone (>= 10 * moduleWidth) و moduleWidth >= 2
        /// </summary>
        public static void DrawBarcode(Graphics g, string value, RectangleF targetRect, int forcedModulePx = 0)
        {
            string modules = EncodeToModules(value);
            int totalModules = modules.Length;
            int availWidth = Math.Max(1, (int)Math.Floor(targetRect.Width));

            int modulePx = forcedModulePx >= 2
                ? forcedModulePx
                : ChooseBestHorizontalModuleWidth(value, availWidth, 3);

            if (modulePx < 2)
            {
                modulePx = 2; // هرگز به ۱ پیکسل کاهش نیابد
            }

            int totalBarPx = totalModules * modulePx;
            int startX = (int)Math.Round(targetRect.X + Math.Max(0, (availWidth - totalBarPx) / 2f));
            int topY = (int)Math.Round(targetRect.Y);
            int heightPx = Math.Max(16, (int)Math.Round(targetRect.Height));

            var prevSmoothing = g.SmoothingMode;
            var prevPixelOffset = g.PixelOffsetMode;
            g.SmoothingMode = SmoothingMode.None;
            g.PixelOffsetMode = PixelOffsetMode.None;

            using var bgBrush = new SolidBrush(Color.White);
            using var barBrush = new SolidBrush(Color.Black);

            g.FillRectangle(bgBrush, targetRect.X, targetRect.Y, targetRect.Width, targetRect.Height);

            int i = 0;
            while (i < totalModules)
            {
                if (modules[i] == '1')
                {
                    int run = 1;
                    while (i + run < totalModules && modules[i + run] == '1')
                        run++;

                    g.FillRectangle(barBrush, startX + (i * modulePx), topY, run * modulePx, heightPx);
                    i += run;
                }
                else
                {
                    i++;
                }
            }

            g.SmoothingMode = prevSmoothing;
            g.PixelOffsetMode = prevPixelOffset;
        }
    }
}
