using Microsoft.Extensions.Logging;
using System;
using System.IO;
using System.Linq;
using System.Windows.Forms;

namespace pachin_agent
{
    public class GuiLogger : ILogger
    {
        private readonly RichTextBox _textBox;
        private readonly string _logFilePath;
        private static readonly object _fileLock = new object();

        public GuiLogger(RichTextBox textBox) 
        { 
            _textBox = textBox;
            _logFilePath = Path.Combine(AppContext.BaseDirectory, "agent_debug.log");
        }
        
        public IDisposable? BeginScope<TState>(TState state) where TState : notnull => null;
        
        public bool IsEnabled(LogLevel logLevel) => true;
        
        public void Log<TState>(LogLevel logLevel, EventId eventId, TState state, Exception? exception, Func<TState, Exception?, string> formatter)
        {
            var msg = formatter(state, exception);
            if (exception != null)
            {
                msg += " | Ex: " + exception.Message;
            }

            var timestamp = DateTime.Now.ToString("yyyy-MM-dd HH:mm:ss");
            var fullLog = $"{timestamp} [{logLevel}] {msg}";

            // 1. نمایش در محیط گرافیکی
            if (!_textBox.IsDisposed)
            {
                try {
                    if (_textBox.InvokeRequired)
                    {
                        _textBox.Invoke((MethodInvoker)(() => {
                            AppendTextSafe(fullLog);
                        }));
                    }
                    else
                    {
                        AppendTextSafe(fullLog);
                    }
                } catch { /* نادیده گرفتن خطا در صورت بسته شدن فرم */ } 
            }

            // 2. ذخیره در فایل (با حفظ 100-200 خط آخر)
            LogToFile(fullLog);
        }

        private void AppendTextSafe(string msg)
        {
            if (_textBox.IsDisposed) return;
            _textBox.AppendText(msg + "\n");
            _textBox.ScrollToCaret();
        }

        private void LogToFile(string logLine)
        {
            lock (_fileLock)
            {
                try
                {
                    File.AppendAllText(_logFilePath, logLine + Environment.NewLine);

                    // مدیریت حجم فایل: اگر حجم از 50 کیلوبایت بیشتر شد، آن را کوتاه کن
                    var info = new FileInfo(_logFilePath);
                    if (info.Length > 50 * 1024) 
                    {
                        var lines = File.ReadAllLines(_logFilePath);
                        if (lines.Length > 200) // اگر بیش از 200 خط بود
                        {
                            // 100 خط آخر را نگه دار
                            var lastLines = lines.Skip(lines.Length - 100).ToArray();
                            File.WriteAllLines(_logFilePath, lastLines);
                        }
                    }
                }
                catch 
                {
                    // اگر فایل توسط پروسه دیگری قفل بود، خطا را نادیده بگیر تا برنامه کرش نکند
                }
            }
        }
    }
    
    public class GuiLoggerProvider : ILoggerProvider
    {
        private readonly RichTextBox _textBox;
        public GuiLoggerProvider(RichTextBox textBox) { _textBox = textBox; }
        public ILogger CreateLogger(string categoryName) => new GuiLogger(_textBox);
        public void Dispose() { }
    }
}
