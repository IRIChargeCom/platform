using Microsoft.Extensions.DependencyInjection;
using Microsoft.Extensions.Hosting;
using Microsoft.Extensions.Configuration;
using Microsoft.Extensions.Logging;
using System;
using System.Windows.Forms;
using pachin_agent.Services;

namespace pachin_agent
{
    static class Program
    {
        // Fixed: Use null! to tell compiler this will be initialized
        public static IServiceProvider ServiceProvider { get; private set; } = null!;

        [STAThread]
        static void Main()
        {
            Application.SetHighDpiMode(HighDpiMode.SystemAware);
            Application.EnableVisualStyles();
            Application.SetCompatibleTextRenderingDefault(false);

            var host = Host.CreateDefaultBuilder()
                .ConfigureAppConfiguration((context, builder) =>
                {
                    builder.AddJsonFile("appsettings.json", optional: false, reloadOnChange: true);
                })
                .ConfigureServices((context, services) =>
                {
                    services.AddSingleton<MainForm>();
                    services.AddSingleton<CentralApiService>();
                    services.AddSingleton<ProductSyncService>();
                    services.AddSingleton<StockAdjustmentService>();
                    services.AddSingleton<ProductPullService>();
                    // --- ثبت سرویس‌های چاپ فاکتور ۵۷ میلی‌متری (تاریخ: 1404/12/08) ---
                    services.AddSingleton<ReceiptPrintService>();
                    services.AddSingleton<PrintSyncService>();
                })
                .ConfigureLogging((context, logging) => {
                    logging.ClearProviders(); 
                })
                .Build();

            ServiceProvider = host.Services;
            
            using (var scope = ServiceProvider.CreateScope())
            {
                var mainForm = scope.ServiceProvider.GetRequiredService<MainForm>();
                Application.Run(mainForm);
            }
        }
    }
}