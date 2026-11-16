<?php
/**
 * HesabixApiClient - کلاینت اختصاصی ارتباط امن و ایزوله پاچین با حسابیکس نسخه ۲
 */
require_once __DIR__ . '/../config/config.php';

class HesabixApiClient
{
    private string $baseUrl;
    private string $apiKey;
    private string $businessId;
    private int $timeout;

    public function __construct(
        string $baseUrl = 'https://hsxn.hesabix.ir',
        string $apiKey = 'hsx_-pc6pDK_P1uyKbB9btNiLrx6aIye30_fjcz3gu5MAnE',
        string $businessId = '7018',
        int $timeout = 25
    ) {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->apiKey = trim($apiKey);
        $this->businessId = trim($businessId);
        $this->timeout = $timeout;
    }

    /**
     * اجرای درخواست HTTP به سرور حسابیکس
     */
    public function request(string $method, string $endpoint, ?array $data = null): array
    {
        $url = $this->baseUrl . '/' . ltrim($endpoint, '/');
        $ch = curl_init($url);

        $headers = [
            'Accept: application/json',
            'Authorization: ApiKey ' . $this->apiKey,
            'X-Business-ID: ' . $this->businessId,
            'Accept-Language: fa'
        ];

        if ($data !== null) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data, JSON_UNESCAPED_UNICODE));
        }

        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, strtoupper($method));
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 8);
        curl_setopt($ch, CURLOPT_TIMEOUT, $this->timeout);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);

        $started = microtime(true);
        $raw = curl_exec($ch);
        $elapsedMs = (int) round((microtime(true) - $started) * 1000);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        $json = null;
        if ($raw !== false && $raw !== '') {
            $json = json_decode($raw, true);
        }

        $success = ($httpCode >= 200 && $httpCode < 300);

        return [
            'success' => $success,
            'http_status' => $httpCode,
            'data' => $json['data'] ?? null,
            'message' => $json['message'] ?? $curlError ?? null,
            'elapsed_ms' => $elapsedMs,
            'raw' => $raw,
            'json' => $json
        ];
    }

    // --- توابع کمکی اشخاص / همکاران ---

    public function createPerson(array $personData): array
    {
        return $this->request('POST', "/api/v1/persons/businesses/{$this->businessId}/persons/create", $personData);
    }

    public function getPersonBalance(string $personId): array
    {
        return $this->request('GET', "/api/v1/persons/persons/{$personId}/balances-by-currency");
    }

    // --- توابع کمکی فاکتور ---

    public function createInvoice(array $invoiceData): array
    {
        return $this->request('POST', "/api/v1/invoices/business/{$this->businessId}", $invoiceData);
    }

    public function getInvoicePdf(string $invoiceId): array
    {
        return $this->request('GET', "/api/v1/invoices/business/{$this->businessId}/{$invoiceId}/pdf");
    }
}
