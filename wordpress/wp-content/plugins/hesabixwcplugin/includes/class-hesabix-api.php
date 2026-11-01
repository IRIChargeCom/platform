<?php
/**
 * Hesabix API Class - MODIFIED FOR PYTHON/FASTAPI BACKEND
 *
 * @package           Hesabix
 * @author            Mohammad Rezai
 * @author URI        https://pirouz.xyz
 * @since             1.0.0
 * @version           2.0.0 (FastAPI Compatible)
 */

include_once(dirname(__DIR__) . '/admin/services/hesabixLogService.php');

class Hesabix_Api
{
    private $api_base = '/api/v1'; // Base prefix for new FastAPI endpoints

    /**
     * Centralized API Request Handler
     *
     * @param string $endpoint The API endpoint specific to FastAPI (e.g., 'products', 'receipts/{id}').
     * @param array $data Data to send with the request.
     * @param string $http_method The HTTP method (GET, POST, PUT, DELETE).
     * @param int $timeout Request timeout.
     * @return object Result object normalized to old plugin's Success/Result/ErrorMessage format.
     */
    public function apiRequest($endpoint, $data = array(), $http_method = 'POST', $timeout = 15)
    {
        if ($endpoint == null)
            return (object) ['Success' => false, 'ErrorCode' => 'INVALID_ENDPOINT', 'ErrorMessage' => 'Endpoint cannot be null.'];

        $baseUrl = 'https://arc.hesabix.ir'; // Default to arc.hesabix.ir
        
        $apiAddress = get_option('hesabix_api_address', 0);
        if ($apiAddress == 'custom') {
            $customAddress = get_option('hesabix_custom_api_address', '');
            if (!empty($customAddress)) {
                $baseUrl = rtrim($customAddress, '/');
            }
        } elseif ($apiAddress == 1) {
             $baseUrl = 'https://next.hesabix.ir';
        } elseif ($apiAddress == 2) { // Assuming option 2 maps to new Python API at arc.hesabix.ir
             $baseUrl = 'https://arc.hesabix.ir';
        }

        // Construct the full URL with /api/v1 prefix
        $url = rtrim($baseUrl, '/') . $this->api_base . '/' . ltrim($endpoint, '/');

        // Authentication Header (JWT Bearer Token)
        $token = get_option('hesabix_account_api'); 
        $headers = array(
            'Content-Type' => 'application/json',
            'Accept'       => 'application/json',
            'Authorization' => 'Bearer ' . $token, // Standard JWT Header with the provided token
        );

        $args = array(
            'method'      => $http_method, // Use the provided HTTP method
            'headers'     => $headers,
            'timeout'     => $timeout,
            'redirection' => 5,
            'blocking'    => true,
            'data_format' => 'body',
        );

        if (!empty($data) && ($http_method === 'POST' || $http_method === 'PUT')) {
            $args['body'] = wp_json_encode($data);
        } elseif (!empty($data) && $http_method === 'GET') {
            $url = add_query_arg($data, $url); // Add data as query parameters for GET requests
        }

        if (get_option('hesabix_debug_mode') == 'yes') {
            HesabixLogService::log(array("Debug Mode V2 Request: $http_method $url", "Data: " . print_r($data, true)));
        }

        $response = wp_remote_request($url, $args); // Use wp_remote_request for all methods
        $http_code = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        $result = json_decode($body);

        if (get_option('hesabix_debug_mode') == 'yes') {
            HesabixLogService::log(array("Debug Mode V2 Result ($http_code): " . print_r($result, true)));
        }

        sleep(1); // Keep the sleep for rate limiting

        if (is_wp_error($response)) {
            return (object) ['Success' => false, 'ErrorCode' => 'WP_ERROR', 'ErrorMessage' => $response->get_error_message()];
        }

        // Hesabix V2 (FastAPI) error handling
        if ($http_code >= 200 && $http_code < 300) {
            return (object) ['Success' => true, 'Result' => $result];
        } else {
            // FastAPI errors often have a 'detail' field
            $errorMessage = isset($result->detail) ? (is_string($result->detail) ? $result->detail : json_encode($result->detail)) : 'Unknown API Error';
            return (object) ['Success' => false, 'ErrorCode' => $http_code, 'ErrorMessage' => $errorMessage];
        }
    }


    public function contactGet($code)
    {
        // New: GET /api/v1/persons/{id}
        return $this->apiRequest('persons/' . $code, [], 'GET');
    }

    public function contactGetById($idList)
    {
        // New: GET /api/v1/persons?idList=...
        return $this->apiRequest('persons', ['idList' => $idList], 'GET');
    }

    public function contactGetContacts($queryInfo)
    {
        // New: GET /api/v1/persons?queryInfo=...
        return $this->apiRequest('persons', ['queryInfo' => $queryInfo], 'GET');
    }

    public function contactSave($contact)
    {
        // New: POST /api/v1/persons (create) or PUT /api/v1/persons/{id} (update)
        if (isset($contact['id']) && !empty($contact['id'])) {
            return $this->apiRequest('persons/' . $contact['id'], $contact, 'PUT');
        } elseif (isset($contact['code']) && !empty($contact['code'])) { // Fallback if 'code' is used as ID
             return $this->apiRequest('persons/' . $contact['code'], $contact, 'PUT');
        } else {
            return $this->apiRequest('persons', $contact, 'POST');
        }
    }

    public function contactBatchSave($contacts)
    {
        // New: POST /api/v1/persons/batch (assuming a batch endpoint)
        return $this->apiRequest('persons/batch', ['items' => $contacts], 'POST', 120);
    }

    public function contactDelete($code)
    {
        // New: DELETE /api/v1/persons/{id}
        return $this->apiRequest('persons/' . $code, [], 'DELETE');
    }

    public function contactGetByPhoneOrEmail($phone, $email)
    {
        // New: GET /api/v1/persons/search (assuming a search endpoint)
        return $this->apiRequest('persons/search', ['mobile' => $phone, 'email' => $email], 'GET');
    }


    public function itemGet($code)
    {
        // New: GET /api/v1/products/{id}
        return $this->apiRequest('products/' . $code, [], 'GET');
    }

    public function itemGetByBarcode($barcode)
    {
        // New: GET /api/v1/products?barcode=...
        return $this->apiRequest('products', ['barcode' => $barcode], 'GET');
    }

    public function itemGetById($idList)
    {
        // New: GET /api/v1/products?idList=...
        return $this->apiRequest('products', ['idList' => $idList], 'GET');
    }

    public function itemGetItems($queryInfo = null)
    {
        // New: GET /api/v1/products?queryInfo=...
        return $this->apiRequest('products', ['queryInfo' => $queryInfo], 'GET');
    }

    public function itemGetItemsByCodes($values = [])
    {
        // New: GET /api/v1/products?codes=...
        return $this->apiRequest('products', ['codes' => $values], 'GET');
    }

    public function itemSave($item)
    {
        // New: POST /api/v1/products (create) or PUT /api/v1/products/{id} (update)
        if (isset($item['id']) && !empty($item['id'])) { // Assuming 'id' field for product update
            return $this->apiRequest('products/' . $item['id'], $item, 'PUT');
        } elseif (isset($item['code']) && !empty($item['code'])) { // Fallback if 'code' is used as ID
            return $this->apiRequest('products/' . $item['code'], $item, 'PUT');
        } else {
            return $this->apiRequest('products', $item, 'POST');
        }
    }

    public function itemBatchSave($items)
    {
        // New: POST /api/v1/products/batch (assuming a batch endpoint)
        return $this->apiRequest('products/batch', ['items' => $items], 'POST', 120);
    }

    public function itemDelete($code)
    {
        // New: DELETE /api/v1/products/{id}
        return $this->apiRequest('products/' . $code, [], 'DELETE');
    }

    public function itemGetQuantity($warehouseCode, $codes)
    {
        // New: GET /api/v1/products/quantity (guessing endpoint)
        return $this->apiRequest('products/quantity', ['warehouseCode' => $warehouseCode, 'codes' => $codes], 'GET');
    }


    public function invoiceGet($number, $type = 0)
    {
        // New: GET /api/v1/receipts/{id}
        return $this->apiRequest('receipts/' . $number, ['type' => $type], 'GET');
    }

    public function invoiceGetById($id)
    {
        // New: GET /api/v1/receipts/{id}
        return $this->apiRequest('receipts/' . $id, [], 'GET');
    }

    public function invoiceGetByIdList($idList)
    {
        // New: GET /api/v1/receipts?idList=...
        return $this->apiRequest('receipts', ['idList' => $idList], 'GET');
    }

    public function invoiceGetInvoices($queryinfo, $type = 0)
    {
        // New: GET /api/v1/receipts?queryInfo=...
        return $this->apiRequest('receipts', ['queryInfo' => $queryinfo, 'type' => $type], 'GET');
    }

    public function invoiceSave($invoice)
    {
        // New: POST /api/v1/receipts (create) or PUT /api/v1/receipts/{id} (update)
        if (isset($invoice['id']) && !empty($invoice['id'])) {
            return $this->apiRequest('receipts/' . $invoice['id'], $invoice, 'PUT');
        } else {
            return $this->apiRequest('receipts', $invoice, 'POST');
        }
    }

    public function invoiceDelete($number, $type = 0)
    {
        // New: DELETE /api/v1/receipts/{id}
        return $this->apiRequest('receipts/' . $number, ['type' => $type], 'DELETE');
    }

    public function invoiceSavePayment($number, $financialData, $accountPath, $date, $amount, $transactionNumber = null, $description = null, $transactionFee = 0)
    {
        // Old: invoice/savepayment -> New: POST /api/v1/receipts/{id}/payments (guessing endpoint)
        return $this->apiRequest('receipts/' . $number . '/payments', [
            'financialData' => $financialData, 'accountPath' => $accountPath, 'date' => $date,
            'amount' => $amount, 'transactionNumber' => $transactionNumber, 'description' => $description, 'transactionFee' => $transactionFee
        ], 'POST');
    }

    public function invoiceGetOnlineInvoiceURL($number, $type = 0)
    {
        // Old: invoice/getonlineinvoiceurl -> New: GET /api/v1/receipts/{id}/online-url (guessing endpoint)
        return $this->apiRequest('receipts/' . $number . '/online-url', ['type' => $type], 'GET');
    }

    public function itemUpdateOpeningQuantity($items)
    {
        // Old: item/UpdateOpeningQuantity -> New: POST /api/v1/products/update-opening-quantity (guessing endpoint)
        return $this->apiRequest('products/update-opening-quantity', ['items' => $items], 'POST');
    }

    public function saveWarehouseReceipt($receipt)
    {
        // Old: invoice/SaveWarehouseReceipt -> New: POST /api/v1/warehousereceipts (guessing endpoint)
        return $this->apiRequest('warehousereceipts', ['receipt' => $receipt], 'POST');
    }

    public function warehouseReceiptGetByIdList($idList)
    {
        // Old: invoice/getWarehouseReceipt -> New: GET /api/v1/warehousereceipts?idList=... (guessing endpoint)
        return $this->apiRequest('warehousereceipts', ['idList' => $idList], 'GET');
    }

    public function getWarehouseReceipt($objectId)
    {
        // Old: warehouse/GetById -> New: GET /api/v1/warehouses/{id} (guessing endpoint)
        return $this->apiRequest('warehouses/' . $objectId, [], 'GET');
    }


    public function settingSetChangeHook($url, $hookPassword)
    {
        // Old: hooks/setting/SetChangeHook -> New: POST /api/v1/settings/hooks (guessing endpoint)
        return $this->apiRequest('settings/hooks', ['url' => $url, 'hookPassword' => $hookPassword], 'POST');
    }

    public function settingGetChanges($start = 0)
    {
        // Old: hooks/setting/GetChanges -> New: GET /api/v1/settings/changes?start=... (guessing endpoint)
        return $this->apiRequest('settings/changes', ['start' => $start], 'GET');
    }

    public function settingGetAccounts()
    {
        // Old: hooks/setting/GetAccounts -> New: GET /api/v1/accounts (guessing endpoint)
        return $this->apiRequest('accounts', [], 'GET');
    }

    public function settingGetBanks()
    {
        // Old: hooks/setting/getBanks -> New: GET /api/v1/banks (guessing endpoint)
        return $this->apiRequest('banks', [], 'GET');
    }

    public function settingGetCashes()
    {
        // Old: setting/GetCashes -> New: GET /api/v1/cashes (guessing endpoint)
        return $this->apiRequest('cashes', [], 'GET');
    }

    public function settingGetProjects()
    {
        // Old: api/projects/list -> New: GET /api/v1/projects
        return $this->apiRequest('projects', [], 'GET');
    }

    public function settingGetSalesmen()
    {
        // Old: api/person/list/salesmen -> New: GET /api/v1/persons?role=salesman (guessing filter)
        return $this->apiRequest('persons', ['role' => 'salesman'], 'GET');
    }

    public function settingGetCurrency()
    {
        // Old: hooks/setting/getCurrency -> New: GET /api/v1/health (for basic connectivity test in plugin settings)
        return $this->apiRequest('health', [], 'GET');
    }

    public function settingGetFiscalYear()
    {
        // Old: hooks/setting/GetFiscalYear -> New: GET /api/v1/settings/fiscal-year (guessing endpoint)
        return $this->apiRequest('settings/fiscal-year', [], 'GET');
    }

    public function settingGetWarehouses()
    {
        // Old: api/storeroom/list -> New: GET /api/v1/storerooms
        return $this->apiRequest('storerooms', [], 'GET');
    }

    public function fixClearTags()
    {
        // Old: fix/clearTag -> New: POST /api/v1/admin/fix/cleartags (guessing endpoint)
        return $this->apiRequest('admin/fix/cleartags', [], 'POST');
    }

    public function settingGetSubscriptionInfo()
    {
        // Old: hooks/setting/getBusinessInfo -> New: GET /api/v1/settings/subscription (guessing endpoint)
        return $this->apiRequest('settings/subscription', [], 'GET');
    }

    public function getLastChangeId($start = 1000000000)
    {
        // Old: setting/GetChanges -> New: GET /api/v1/settings/changes/last-id (guessing endpoint)
        return $this->apiRequest('settings/changes/last-id', ['start' => $start], 'GET');
    }

    public function saveStatistics()
    {
        $plugin_version = constant('HESABIX_VERSION');

        // This endpoint specific to statistics does not use /api/v1 prefix, but its base URL should be consistent.
        $endpoint_path = "statistics/save"; 
        $endpoint_url = 'https://arc.hesabix.ir/' . $endpoint_path; // Default to arc.hesabix.ir for statistics as well

        $apiAddress = get_option('hesabix_api_address', 0);

        if ($apiAddress == 1)
            $endpoint_url = 'https://next.hesabix.ir/' . $endpoint_path;
        if ($apiAddress == 2)
            $endpoint_url = 'https://arc.hesabix.ir/' . $endpoint_path;
        if ($apiAddress == 'custom') {
            $customAddress = get_option('hesabix_custom_api_address', '');
            if (!empty($customAddress)) {
                $customAddress = rtrim($customAddress, '/');
                $endpoint_url = $customAddress . '/' . $endpoint_path;
            }
        }

        $body = array(
            "Platform" => "Woocommerce/" . $plugin_version,
            "Website" => get_site_url(),
            'APIKEY' => get_option('hesabix_account_api'), // Keep old APIKEY here for compatibility with stats endpoint
            "IP" => $_SERVER['REMOTE_ADDR']
        );

        $options = array(
            'body' => wp_json_encode($body),
            'headers' => array(
                'Content-Type' => 'application/json',
            ),
            'timeout' => 60,
            'redirection' => 5,
            'blocking' => true,
            'httpversion' => '1.0',
            'sslverify' => false,
            'data_format' => 'body',
        );

        $wp_remote_post = wp_remote_post($endpoint_url, $options);
        $result = json_decode(wp_remote_retrieve_body($wp_remote_post));
    }

    public function checkMobileAndNationalCode($nationalCode, $billingPhone)
    {
        // Old: inquiry/checkMobileAndNationalCode -> New: GET /api/v1/inquiry/check-national-code (guessing endpoint)
        return $this->apiRequest('inquiry/check-national-code', ['nationalCode' => $nationalCode, 'mobile' => $billingPhone], 'GET');
    }
}
