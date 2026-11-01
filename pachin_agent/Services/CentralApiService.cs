using Microsoft.Extensions.Configuration;
using Microsoft.Extensions.Logging;
using Newtonsoft.Json;
using System;
using System.Net.Http;
using System.Text;
using System.Threading.Tasks;
using System.Collections.Generic;

namespace pachin_agent.Services
{
    public class CentralApiService
    {
        private readonly IConfiguration _config;
        private readonly ILogger<CentralApiService> _logger;
        private readonly HttpClient _client;

        public CentralApiService(IConfiguration config, ILogger<CentralApiService> logger)
        {
            _config = config;
            _logger = logger;
            _client = new HttpClient();
            var apiKey = _config.GetValue<string>("ApiSettings:ApiKeyForCentral") ?? _config.GetValue<string>("ApiSettings:ApiKey");
            if (!string.IsNullOrEmpty(apiKey))
            {
                _client.DefaultRequestHeaders.Add("X-API-KEY", apiKey);
            }
        }

        // --- Single (Legacy) ---
        public async Task SendSyncStatusToCentral(string sku, int? itemCode, string status, string? errorMessage = null)
        {
            await SendSyncStatus(sku, itemCode, status, errorMessage);
        }

        public async Task SendSyncStatusToCentral(string sku, string status, string? errorMessage = null)
        {
            await SendSyncStatus(sku, null, status, errorMessage);
        }

        private async Task SendSyncStatus(string sku, int? itemCode, string status, string? errorMessage = null)
        {
            var centralApiUrl = _config.GetValue<string>("ApiSettings:CentralApiUrl");
            var syncStatusEndpoint = "/sync_product_status.php";

            if (string.IsNullOrEmpty(centralApiUrl)) return;

            var payload = new { sku, item_code = itemCode, TaskType = status, error_message = errorMessage };
            var content = new StringContent(JsonConvert.SerializeObject(payload), Encoding.UTF8, "application/json");

            try
            {
                var response = await _client.PostAsync(centralApiUrl.TrimEnd('/') + syncStatusEndpoint, content);
                response.EnsureSuccessStatusCode();
                _logger.LogInformation($"Sync status for {sku} sent to central API successfully.");
            }
            catch (Exception ex)
            {
                _logger.LogError(ex, $"Error sending sync status for {sku}.");
            }
        }

        // --- Batch (New) ---
        public async Task SendBatchSyncStatus(List<SyncStatusReport> reports)
        {
            if (reports == null || reports.Count == 0) return;

            var centralApiUrl = _config.GetValue<string>("ApiSettings:CentralApiUrl");
            var syncStatusEndpoint = "/sync_product_status.php";

            if (string.IsNullOrEmpty(centralApiUrl)) return;

            // Use Newtonsoft to respect [JsonProperty("item_code")] attributes
            var content = new StringContent(JsonConvert.SerializeObject(reports), Encoding.UTF8, "application/json");

            try
            {
                var response = await _client.PostAsync(centralApiUrl.TrimEnd('/') + syncStatusEndpoint, content);
                response.EnsureSuccessStatusCode();
                _logger.LogInformation($"Batch sync status sent successfully ({reports.Count} items).");
            }
            catch (Exception ex)
            {
                _logger.LogError(ex, "Error sending batch sync status.");
                throw; // Rethrow to handle connection issues in Orchestrator
            }
        }

        public async Task<ProductDetail?> GetProductFromCentralApiAsync(string sku)
        {
            var centralApiUrl = _config.GetValue<string>("ApiSettings:CentralApiUrl");
            if (string.IsNullOrEmpty(centralApiUrl)) return null;

            var requestUri = $"{centralApiUrl.TrimEnd('/')}/products.php?sku={Uri.EscapeDataString(sku)}";

            try
            {
                var response = await _client.GetAsync(requestUri);
                response.EnsureSuccessStatusCode();
                var jsonResponse = await response.Content.ReadAsStringAsync();
                var products = JsonConvert.DeserializeObject<List<ProductDetail>>(jsonResponse);

                return (products != null && products.Count > 0) ? products[0] : null;
            }
            catch (Exception ex)
            {
                _logger.LogError(ex, $"Error fetching product details for {sku}.");
                return null;
            }
        }
    }
}