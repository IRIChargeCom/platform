<?php
// services/WooCommerceService.php

class WooCommerceService {
    private string $wooApiUrl;
    private string $consumerKey;
    private string $consumerSecret;

    public function __construct(string $wooApiUrl, string $consumerKey, string $consumerSecret) {
        $this->wooApiUrl = rtrim($wooApiUrl, '/') . '/wp-json/wc/v3';
        $this->consumerKey = $consumerKey;
        $this->consumerSecret = $consumerSecret;
    }

    /**
     * Main dispatcher to sync a product (simple or variable) to WooCommerce.
     * @param array $productData Data for the product, must include a 'type' key ('simple' or 'variable').
     * @param int|null $wooProductId Existing WooCommerce product ID if updating.
     * @return array|false WooCommerce API response or false on failure.
     */
    public function syncProduct(array $productData, ?int $wooProductId = null): array|false {
        $productType = $productData['type'] ?? 'simple';

        if ($productType === 'variable') {
            return $this->syncVariableProduct($productData, $wooProductId);
        }
        
        return $this->syncSimpleProduct($productData, $wooProductId);
    }

    /**
     * Sends a simple product to WooCommerce API to create or update it.
     * @param array $productData Data for the product.
     * @param int|null $wooProductId Existing WooCommerce product ID if updating.
     * @return array|false WooCommerce API response or false on failure.
     */
    /**
     * Sends a simple product to WooCommerce API to create or update it.
     * @param array $productData Data for the product.
     * @param int|null $wooProductId Existing WooCommerce product ID if updating.
     * @return array|false WooCommerce API response or false on failure.
     */
    private function syncSimpleProduct(array $productData, ?int $wooProductId = null): array|false {
        $endpoint = '/products';
        $method = 'POST';

        if ($wooProductId) {
            $endpoint .= '/' . $wooProductId;
            $method = 'PUT';
        }

        // Dynamic Payload Construction
        // We only add fields if they exist in $productData.
        // This ensures we don't overwrite existing WooCommerce data with defaults/blanks
        // when we only want to update specific fields (like stock or price).
        
        $wooProduct = ['type' => 'simple'];

        // Fields that might be unset by ProductService (e.g., name, categories) to preserve manual changes
        if (isset($productData['name'])) $wooProduct['name'] = $productData['name'];
        if (isset($productData['sku'])) $wooProduct['sku'] = $productData['sku'];
        if (isset($productData['description'])) $wooProduct['description'] = $productData['description'];
        if (isset($productData['short_description'])) $wooProduct['short_description'] = $productData['short_description'];
        if (isset($productData['categories'])) $wooProduct['categories'] = $productData['categories'];
        if (isset($productData['tags'])) $wooProduct['tags'] = $productData['tags'];
        if (isset($productData['attributes'])) $wooProduct['attributes'] = $productData['attributes'];
        if (isset($productData['meta_data'])) $wooProduct['meta_data'] = $productData['meta_data'];
        
        
        // Fields that are always synced (Inventory/Price)
        // Check isset just in case, but these usually come from Central
        if (isset($productData['regular_price'])) $wooProduct['regular_price'] = (string)$productData['regular_price'];
        if (isset($productData['sale_price'])) $wooProduct['sale_price'] = (string)$productData['sale_price'];
        
        if (isset($productData['stock_quantity'])) {
            $wooProduct['manage_stock'] = true;
            $wooProduct['stock_quantity'] = (int)$productData['stock_quantity'];
        }

        return $this->makeApiCall($endpoint, $method, $wooProduct);
    }

    /**
     * Sends a variable product and its variations to WooCommerce API.
     * @param array $productData Data for the parent product and its variations.
     * @param int|null $wooProductId Existing WooCommerce product ID if updating.
     * @return array|false WooCommerce API response or false on failure.
     */
    private function syncVariableProduct(array $productData, ?int $wooProductId = null): array|false {
        $endpoint = '/products';
        $method = 'POST';

        if ($wooProductId) {
            $endpoint .= '/' . $wooProductId;
            $method = 'PUT';
        }

        // 1. Create/Update the parent product with type 'variable'
        $wooParentProduct = ['type' => 'variable'];
        
        // Dynamic fields
        if (isset($productData['name'])) $wooParentProduct['name'] = $productData['name'];
        if (isset($productData['sku'])) $wooParentProduct['sku'] = $productData['sku']; // Parent SKU
        if (isset($productData['description'])) $wooParentProduct['description'] = $productData['description'];
        if (isset($productData['short_description'])) $wooParentProduct['short_description'] = $productData['short_description'];
        if (isset($productData['categories'])) $wooParentProduct['categories'] = $productData['categories'];
        if (isset($productData['tags'])) $wooParentProduct['tags'] = $productData['tags'];
        if (isset($productData['attributes'])) $wooParentProduct['attributes'] = $productData['attributes'];

        // If creating new, Name is mandatory.
        if (!$wooProductId && !isset($wooParentProduct['name'])) {
             $wooParentProduct['name'] = 'New Variable Product'; // Fallback only on creation
        }

        $parentResponse = $this->makeApiCall($endpoint, $method, $wooParentProduct);

        if (!$parentResponse || empty($parentResponse['id'])) {
            error_log("Failed to create or update parent variable product.");
            return false;
        }

        // 2. Create/Update the variations via the /products/<parent_id>/variations/batch endpoint.
        $parentId = $parentResponse['id'];
        
        $variationsPayload = $productData['variations_payload'] ?? [];

        if (!empty($variationsPayload)) {
            $batchEndpoint = "/products/{$parentId}/variations/batch";
            $batchResponse = $this->makeApiCall($batchEndpoint, 'POST', $variationsPayload);

            if ($batchResponse === false) {
                error_log("Failed to create/update variations in batch for parent product ID: {$parentId}.");
            } else {
                $parentResponse['batch_result'] = $batchResponse;
            }
        }
        
        return $parentResponse;
    }

    /**
     * Gets a product by ID.
     * @param int $id
     * @return array|false Product data or false if not found.
     */
    public function getProductById(int $id): array|false {
        return $this->makeApiCall('/products/' . $id, 'GET');
    }

    /**
     * Searches for a product by SKU.
     * @param string $sku
     * @return array|false Product data or false if not found.
     */
    public function getProductBySku(string $sku): array|false {
        $response = $this->makeApiCall('/products?sku=' . urlencode($sku), 'GET');
        if ($response && !empty($response)) {
            // WooCommerce returns an array of products matching the SKU.
            // Usually only one should match if SKU is unique.
            return $response[0];
        }
        return false;
    }

    /**
     * Fetch orders from WooCommerce API.
     * @param array $params Query parameters (e.g., ['per_page' => 15]).
     * @return array|false Orders list or false on failure.
     */
    public function getOrders(array $params = []): array|false {
        $queryString = !empty($params) ? '?' . http_build_query($params) : '';
        return $this->makeApiCall('/orders' . $queryString, 'GET');
    }

    /**
     * Fetch a single order by ID.
     * @param int $id The WooCommerce Order ID.
     * @return array|false Order data or false on failure.
     */
    public function getOrder(int $id): array|false {
        return $this->makeApiCall('/orders/' . $id, 'GET');
    }

    /**
     * Create a new Order in WooCommerce
     */
    public function createOrder(array $orderData): array|false {
        return $this->makeApiCall('/orders', 'POST', $orderData);
    }

    /**
     * Update an existing Order in WooCommerce
     */
    public function updateOrder(int $id, array $orderData): array|false {
        return $this->makeApiCall('/orders/' . $id, 'PUT', $orderData);
    }

    /**
     * Add a Note to an Order in WooCommerce
     */
    public function addOrderNote(int $id, string $note, bool $customerNote = false): array|false {
        return $this->makeApiCall('/orders/' . $id . '/notes', 'POST', [
            'note'          => $note,
            'customer_note' => $customerNote,
        ]);
    }

    /**
     * Create a new Customer in WooCommerce
     */
    public function createCustomer(array $customerData): array|false {
        return $this->makeApiCall('/customers', 'POST', $customerData);
    }

    /**
     * Get list of Customers
     */
    public function getCustomers(array $params = []): array|false {
        $queryString = !empty($params) ? '?' . http_build_query($params) : '';
        return $this->makeApiCall('/customers' . $queryString, 'GET');
    }

    /**
     * Makes the actual API call to WooCommerce.
     * @param string $endpoint API endpoint (e.g., /products).
     * @param string $method HTTP method (GET, POST, PUT, DELETE).
     * @param array $data Data to send for POST/PUT requests.
     * @return array|false API response or false on failure.
     */
    private int $lastHttpCode = 0;
    private string $lastCurlError = '';
    private int $lastCurlErrno = 0;
    private array $lastCurlInfo = [];
    private int $lastResponseBytes = 0;
    private string $lastResponsePreview = '';

    public function makeApiCall(string $endpoint, string $method = 'GET', array $data = []): array|false {

        // --- Auth از طریق query string ---
        $baseUrl = $this->wooApiUrl . $endpoint;
        $authStr = 'consumer_key=' . urlencode($this->consumerKey)
                 . '&consumer_secret=' . urlencode($this->consumerSecret);
        $url = $baseUrl . (strpos($baseUrl, '?') === false ? '?' : '&') . $authStr;

        $payload = ($method === 'POST' || $method === 'PUT' || $method === 'DELETE')
                    ? json_encode($data) : null;

        // --- Logging Setup ---
        $logDir = __DIR__ . '/../logs';
        if (!is_dir($logDir)) mkdir($logDir, 0755, true);
        $logFile = $logDir . '/woocommerce_requests.log';

        // ─────────────────────────────────────────────────────────────────────
        // FIX: central_api و WordPress روی یک سرور هستند.
        // سرور نمی‌تواند domain خودش را از طریق DNS resolve کند (مشکل رایج هاست ایرانی).
        // راه‌حل: مستقیماً به 127.0.0.1 وصل می‌شویم + Host header می‌فرستیم.
        // ─────────────────────────────────────────────────────────────────────
        $wooHost    = parse_url($this->wooApiUrl, PHP_URL_HOST); // مثلاً: 1dafe.ir
        $wooPort    = (parse_url($this->wooApiUrl, PHP_URL_SCHEME) === 'https') ? 443 : 80;
        $resolveMap = [
            "{$wooHost}:{$wooPort}:127.0.0.1",   // HTTPS
            "{$wooHost}:80:127.0.0.1",            // HTTP (fallback)
        ];

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL,            $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST,  $method);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);  // برای localhost ضروری است
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        curl_setopt($ch, CURLOPT_TIMEOUT,        60);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_MAXREDIRS,      5);
        curl_setopt($ch, CURLOPT_RESOLVE,        $resolveMap); // ← bypass DNS
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json',
            'Accept: application/json',
            'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/124.0.0.0 Safari/537.36',
            "Host: {$wooHost}",  // ضروری برای loopback
        ]);

        if ($payload !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        }

        $response  = curl_exec($ch);
        $httpCode  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        $curlErrno = curl_errno($ch);
        $curlInfo  = curl_getinfo($ch);
        $finalUrl  = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        curl_close($ch);

        // Store safe request diagnostics for callers; never store the auth query string in logs.
        $this->lastHttpCode        = $httpCode;
        $this->lastCurlError       = $curlError;
        $this->lastCurlErrno       = $curlErrno;
        $this->lastCurlInfo        = is_array($curlInfo) ? $curlInfo : [];
        $this->lastResponseBytes   = is_string($response) ? strlen($response) : 0;
        $responsePreview           = is_string($response) ? substr($response, 0, 500) : '';
        $this->lastResponsePreview = preg_replace(
            '/(consumer_key|consumer_secret)=([^&\\s]+)/i',
            '$1=[REDACTED]',
            $responsePreview
        ) ?? '';

        // --- Logging ---
        $logEntry  = "--------------------------------------------------\n";
        $logEntry .= "Date: " . date('Y-m-d H:i:s') . "\n";
        $logEntry .= "Endpoint: {$method} " . $this->wooApiUrl . $endpoint . "\n";
        if ($finalUrl && $finalUrl !== $url) {
            $finalParts = parse_url((string)$finalUrl);
            $safeFinalUrl = '';
            if (is_array($finalParts)) {
                $safeFinalUrl = (string)($finalParts['scheme'] ?? '') . '://' . (string)($finalParts['host'] ?? '');
                if (isset($finalParts['port'])) {
                    $safeFinalUrl .= ':' . (int)$finalParts['port'];
                }
                $safeFinalUrl .= (string)($finalParts['path'] ?? '/');
            }
            $logEntry .= "Final URL: {$safeFinalUrl}\n";
        }
        if (!empty($data)) {
            $logEntry .= "Payload keys: " . implode(', ', array_keys($data)) . "\n";
        }
        $logEntry .= "HTTP Code: {$httpCode}\n";
        if ($curlError) {
            $logEntry .= "cURL Error: {$curlError}\n";
        } else {
            $preview = strlen($response) > 400 ? substr($response, 0, 400) . '...' : $response;
            $logEntry .= "Response: {$preview}\n";
        }
        if ($curlError || $httpCode < 200 || $httpCode >= 300) {
            file_put_contents($logFile, $logEntry, FILE_APPEND);
        }

        if ($curlError) {
            error_log("WooCommerce cURL Error [{$method} {$this->wooApiUrl}{$endpoint}]: " . $curlError);
            return false;
        }

        if ($httpCode >= 200 && $httpCode < 300) {
            return json_decode($response, true);
        }

        error_log("WooCommerce API Error (HTTP {$httpCode}) [{$method} {$this->wooApiUrl}{$endpoint}]: " . substr($response, 0, 500));
        return false;
    }

    /**
     * Returns the HTTP status code from the last makeApiCall.
     */
    public function getLastHttpCode(): int {
        return $this->lastHttpCode;
    }

    /**
     * Return diagnostics for the last WooCommerce API request.
     * The effective URL omits its query string because authentication is currently passed there.
     */
    public function getLastRequestDiagnostics(): array {
        $rawUrl = (string)($this->lastCurlInfo['url'] ?? '');
        $parts = $rawUrl !== '' ? parse_url($rawUrl) : false;
        $safeUrl = '';

        if (is_array($parts)) {
            $safeUrl = (string)($parts['scheme'] ?? '') . '://' . (string)($parts['host'] ?? '');
            if (isset($parts['port'])) {
                $safeUrl .= ':' . (int)$parts['port'];
            }
            $safeUrl .= (string)($parts['path'] ?? '/');
        }

        return [
            'http_code' => $this->lastHttpCode,
            'curl_errno' => $this->lastCurlErrno,
            'curl_error' => $this->lastCurlError,
            'effective_url_without_query' => $safeUrl,
            'total_time_seconds' => round((float)($this->lastCurlInfo['total_time'] ?? 0), 3),
            'dns_lookup_time_seconds' => round((float)($this->lastCurlInfo['namelookup_time'] ?? 0), 3),
            'connect_time_seconds' => round((float)($this->lastCurlInfo['connect_time'] ?? 0), 3),
            'start_transfer_time_seconds' => round((float)($this->lastCurlInfo['starttransfer_time'] ?? 0), 3),
            'redirect_count' => (int)($this->lastCurlInfo['redirect_count'] ?? 0),
            'response_bytes' => $this->lastResponseBytes,
            'response_preview' => $this->lastResponsePreview,
        ];
    }

    /**
     * Deletes a product from WooCommerce.
     * Uses makeApiCall internally so redirect handling is consistent.
     * @param int $wooProductId WooCommerce Product ID.
     * @return bool True if deleted or not found, False if error.
     */
    public function deleteProduct(int $wooProductId): bool {
        // Force delete to bypass trash; makeApiCall will add auth params
        $result = $this->makeApiCall("/products/{$wooProductId}?force=true", 'DELETE');

        // makeApiCall returns false on HTTP error, but 404/410 = "already gone" = success
        $code = $this->lastHttpCode;
        if ($result !== false) {
            return true; // 200 OK
        }
        if ($code === 404 || $code === 410) {
            return true; // already deleted
        }

        error_log("WooCommerce Delete Error (HTTP {$code}) for product #{$wooProductId}");
        return false;
    }

    /**
     * Update a single variation's data (price, stock, etc.) in WooCommerce.
     * 
     * Unlike makeApiCall (which returns false), this method throws exceptions
     * with specific error info so the caller can distinguish permanent vs transient failures.
     * 
     * @param  int   $parentProductId  WooCommerce parent product ID
     * @param  int   $variationId      WooCommerce variation ID
     * @param  array $data             Fields to update (e.g. regular_price, stock_quantity)
     * @return array                   WooCommerce API response
     * @throws WooCommerceNotFoundException  If variation/product doesn't exist (HTTP 404)
     * @throws RuntimeException              On other API failures
     */
    public function updateVariation(int $parentProductId, int $variationId, array $data): array
    {
        $endpoint = "/products/{$parentProductId}/variations/{$variationId}";
        $result = $this->makeApiCall($endpoint, 'PUT', $data);

        if ($result === false) {
            $httpCode = $this->lastHttpCode;

            // If PUT got a 404, the variation no longer exists — permanent failure
            if ($httpCode === 404 || $httpCode === 410) {
                throw new WooCommerceNotFoundException(
                    "Product/variation not found in WooCommerce (parent={$parentProductId}, variation={$variationId}, HTTP={$httpCode})"
                );
            }

            // Any other failure (401, 500, 0 = network error) is transient
            throw new \RuntimeException(
                "WooCommerce API failed for variation update (parent={$parentProductId}, variation={$variationId}, HTTP={$httpCode})"
            );
        }

        return $result;
    }

    /**
     * Creates a coupon in WooCommerce.
     * @param array $couponData Data for the coupon.
     * @return array|false WooCommerce API response or false on failure.
     */
    public function createCoupon(array $couponData): array|false {
        return $this->makeApiCall('/coupons', 'POST', $couponData);
    }
}

/**
 * Thrown when a WooCommerce product/variation no longer exists (HTTP 404).
 * Signals that the queue item should NOT be retried.
 */
class WooCommerceNotFoundException extends \RuntimeException {}

