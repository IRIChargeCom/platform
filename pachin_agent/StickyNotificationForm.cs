using System;
using System.Collections.Generic;
using System.Drawing;
using System.Media;
using System.Windows.Forms;

namespace pachin_agent
{
    /// <summary>
    /// پنجره اعلان پایدار کنار ساعت ویندوز که بدون مسدود کردن برنامه، تا زمان کلیک روی دکمه بستن روی صفحه باقی می‌ماند.
    /// </summary>
    public class StickyNotificationForm : Form
    {
        private static readonly List<StickyNotificationForm> _activePopups = new();

        protected override bool ShowWithoutActivation => true;

        public StickyNotificationForm(string title, string message, bool isWarning = false)
        {
            FormBorderStyle = FormBorderStyle.None;
            StartPosition = FormStartPosition.Manual;
            ShowInTaskbar = false;
            TopMost = true;
            RightToLeft = RightToLeft.Yes;
            RightToLeftLayout = true;
            BackColor = Color.White;
            Width = 370;
            MinimumSize = new Size(370, 145);
            Padding = new Padding(1);

            Color accentColor = isWarning
                ? Color.FromArgb(180, 83, 9)
                : Color.FromArgb(15, 118, 110);

            // کادر بیرونی ظریف
            var container = new Panel
            {
                Dock = DockStyle.Fill,
                BackColor = Color.White,
                BorderStyle = BorderStyle.FixedSingle
            };

            // هدر رنگی بالا
            var headerPanel = new Panel
            {
                Dock = DockStyle.Top,
                Height = 38,
                BackColor = accentColor,
                Padding = new Padding(10, 0, 10, 0)
            };

            var btnCloseX = new Button
            {
                Text = "×",
                Dock = DockStyle.Left,
                Width = 32,
                FlatStyle = FlatStyle.Flat,
                ForeColor = Color.White,
                BackColor = accentColor,
                Font = new Font("Tahoma", 12F, FontStyle.Bold),
                Cursor = Cursors.Hand,
                TabStop = false
            };
            btnCloseX.FlatAppearance.BorderSize = 0;
            btnCloseX.Click += (_, _) => Close();

            var lblTitle = new Label
            {
                Text = $"🔔 {title}",
                Dock = DockStyle.Fill,
                ForeColor = Color.White,
                Font = new Font("Tahoma", 9.5F, FontStyle.Bold),
                TextAlign = ContentAlignment.MiddleRight
            };

            headerPanel.Controls.Add(lblTitle);
            headerPanel.Controls.Add(btnCloseX);

            // فوتر پایین با ساعت و دکمه بستن
            var footerPanel = new Panel
            {
                Dock = DockStyle.Bottom,
                Height = 44,
                BackColor = Color.FromArgb(248, 250, 252),
                Padding = new Padding(10, 6, 10, 6)
            };

            var btnDismiss = new Button
            {
                Text = "متوجه شدم / بستن",
                Dock = DockStyle.Left,
                Width = 140,
                FlatStyle = FlatStyle.Flat,
                BackColor = accentColor,
                ForeColor = Color.White,
                Font = new Font("Tahoma", 8.75F, FontStyle.Bold),
                Cursor = Cursors.Hand
            };
            btnDismiss.FlatAppearance.BorderSize = 0;
            btnDismiss.Click += (_, _) => Close();

            var lblTime = new Label
            {
                Text = $"ساعت {DateTime.Now:HH:mm:ss}",
                Dock = DockStyle.Fill,
                ForeColor = Color.FromArgb(100, 116, 139),
                Font = new Font("Tahoma", 8F, FontStyle.Regular),
                TextAlign = ContentAlignment.MiddleRight
            };

            footerPanel.Controls.Add(lblTime);
            footerPanel.Controls.Add(btnDismiss);

            // متن پیام
            var bodyPanel = new Panel
            {
                Dock = DockStyle.Fill,
                Padding = new Padding(12, 10, 12, 10),
                BackColor = Color.White
            };

            var lblMessage = new Label
            {
                Text = message,
                Dock = DockStyle.Fill,
                ForeColor = Color.FromArgb(30, 41, 59),
                Font = new Font("Tahoma", 9.25F, FontStyle.Regular),
                TextAlign = ContentAlignment.MiddleRight
            };

            // محاسبه ارتفاع متناسب با طول متن
            using (var g = CreateGraphics())
            {
                var measured = g.MeasureString(message, lblMessage.Font, Width - 28);
                int neededBodyH = Math.Max(62, (int)Math.Ceiling(measured.Height) + 22);
                Height = Math.Min(300, 38 + 44 + neededBodyH + 4);
            }

            bodyPanel.Controls.Add(lblMessage);
            container.Controls.Add(bodyPanel);
            container.Controls.Add(footerPanel);
            container.Controls.Add(headerPanel);
            Controls.Add(container);

            FormClosed += (_, _) =>
            {
                _activePopups.Remove(this);
                RepositionAll();
            };
        }

        public static void ShowSticky(string title, string message, bool isWarning = false)
        {
            var popup = new StickyNotificationForm(title, message, isWarning);
            _activePopups.Add(popup);
            RepositionAll();
            popup.Show();
            try { SystemSounds.Exclamation.Play(); } catch { }
        }

        private static void RepositionAll()
        {
            var area = Screen.PrimaryScreen?.WorkingArea ?? new Rectangle(0, 0, 1280, 720);
            int currentBottom = area.Bottom - 12;

            for (int i = 0; i < _activePopups.Count; i++)
            {
                var p = _activePopups[i];
                if (p.IsDisposed) continue;
                int x = area.Right - p.Width - 12;
                int y = currentBottom - p.Height;
                if (y < area.Top + 12) y = area.Top + 12;
                p.Location = new Point(x, y);
                currentBottom = y - 10;
            }
        }
    }
}
