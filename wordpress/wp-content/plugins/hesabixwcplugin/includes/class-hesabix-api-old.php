<?php
/**
 * Hesabix API Class
 * 
 * @package           Hesabix
 * @author            Mohammad Rezai
 * @author URI        https://pirouz.xyz
 * @since             1.0.0
 */

include_once(dirname(__DIR__) . '/admin/services/hesabixLogService.php');

class Hesabix_Api
{

    public function apiRequest($method, $data = array(), $timeout = 15)
    {
        if ($method == null)
            return false;

        $endpoint = 'https://app.hesabix.ir/' . $method;

        $apiAddress = get_option('hesabix_api_address', 0);

        if ($apiAddress == 1)
            $endpoint = 'https://next.hesabix.ir/' . $method;
        if ($apiAddress == 2)
            $endpoint = 'https://hesabix.dragonizzer.ir/' . $method;
        if ($apiAddress == 'custom') {
            $customAddress = get_option('hesabix_custom_api_address', '');
            if (!empty($customAddress)) {

                $customAddress = rtrim($customAddress, '/');
                $endpoint = 'https://' . $customAddress . '/' . $method;
            }
        }

        $body = array_merge(array(
            'API-KEY' => get_option('hesabix_account_api'),
            'reqType' => 'woocommercePlugin',
        ), $data);


        if (get_option('hesabix_debug_mode') == 'yes') {
            HesabixLogService::log(array("Debug Mode - Data: " . print_r($data, true)));
        }



        $options = array(
            'body' => wp_json_encode($body),
            'headers' => array(
                'Content-Type' => 'application/json',
                'API-KEY' => get_option('hesabix_account_api'),
                'activeBid' => get_option('hesabix_account_bid'),
                'activeYear' => get_option('hesabix_account_year'),
            ),
            'timeout' => $timeout,
            'redirection' => 5,
            'blocking' => true,
            'data_format' => 'body',
        );

        $wp_remote_post = wp_remote_post($endpoint, $options);
        $result = json_decode(wp_remote_retrieve_body($wp_remote_post));


        if (get_option('hesabix_debug_mode') == 'yes') {
            HesabixLogService::log(array("Debug Mode - Result: " . print_r($result, true)));
        }


        sleep(1);

        if ($result == null) {
            return 'No response from Hesabix';
        } else {
            if (!isset($result->Success)) {
                switch ($result->ErrorCode) {
                    case '100':
                        return 'InternalServerError';
                    case '101':
                        return 'TooManyRequests';
                    case '103':
                        return 'MissingData';
                    case '104':
                        return 'MissingParameter' . '. ErrorMessage: ' . (string) $result->ErrorMessage;
                    case '105':
                        return 'ApiDisabled';
                    case '106':
                        return 'UserIsNotOwner';
                    case '107':
                        return 'BusinessNotFound';
                    case '108':
                        return 'BusinessExpired';
                    case '110':
                        return 'IdMustBeZero';
                    case '111':
                        return 'IdMustNotBeZero';
                    case '112':
                        return 'ObjectNotFound' . '. ErrorMessage: ' . (string) $result->ErrorMessage;
                    case '113':
                        return 'MissingApiKey';
                    case '114':
                        return 'ParameterIsOutOfRange' . '. ErrorMessage: ' . (string) $result->ErrorMessage;
                    case '190':
                        return 'ApplicationError' . '. ErrorMessage: ' . (string) $result->ErrorMessage;
                }
            } else {
                return $result;
            }
        }
        return false;
    }


    public function contactGet($code)
    {
        $method = 'contact/get';
        $data = array(
            'code' => $code,
        );

        return $this->apiRequest($method, $data);
    }

    public function contactGetById($idList)
    {
        $method = 'contact/getById';
        $data = array(
            'idList' => $idList,
        );

        return $this->apiRequest($method, $data);
    }

    public function contactGetContacts($queryInfo)
    {
        $method = 'contact/getcontacts';
        $data = array(
            'queryInfo' => $queryInfo,
        );

        return $this->apiRequest($method, $data);
    }

    public function contactSave($contact)
    {
        $method = 'hooks/modify/person';
        return $this->apiRequest($method, $contact);
    }

    public function contactBatchSave($contacts)
    {
        $method = 'api/person/group/mod';
        $data = array(
            'items' => $contacts,
        );

        return $this->apiRequest($method, $data, 120);
    }

    public function contactDelete($code)
    {
        $method = 'contact/delete';
        $data = array(
            'code' => $code,
        );

        return $this->apiRequest($method, $data);
    }

    public function contactGetByPhoneOrEmail($phone, $email)
    {
        $method = 'contact/findByPhoneOrEmail';
        $data = array(
            'mobile' => $phone,
            'email' => $email,
            'phone' => $phone,
        );

        return $this->apiRequest($method, $data);
    }


    public function itemGet($code)
    {
        $method = 'item/get';
        $data = array(
            'code' => $code,
        );

        return $this->apiRequest($method, $data);
    }

    public function itemGetByBarcode($barcode)
    {
        $method = 'item/getByBarcode';
        $data = array(
            'barcode' => $barcode,
        );

        return $this->apiRequest($method, $data);
    }

    public function itemGetById($idList)
    {
        $method = 'item/getById';
        $data = array(
            'idList' => $idList,
        );

        return $this->apiRequest($method, $data);
    }

    public function itemGetItems($queryInfo = null)
    {
        $method = 'api/commodity/search/extra';
        $data = array(
            'queryInfo' => $queryInfo,
        );

        return $this->apiRequest($method, $data);
    }

    public function itemGetItemsByCodes($values = [])
    {
        $method = 'api/commodity/search/bycodes';
        return $this->apiRequest($method, $values);
    }

    public function itemSave($item)
    {
        $method = 'api/commodity/mod';
        return $this->apiRequest($method, $item);
    }

    public function itemBatchSave($items)
    {
        $method = 'api/commodity/group/mod';
        $data = array(
            'items' => $items,
        );

        return $this->apiRequest($method, $data, 120);
    }

    public function itemDelete($code)
    {
        $method = 'item/delete';
        $data = array(
            'code' => $code,
        );

        return $this->apiRequest($method, $data);
    }

    public function itemGetQuantity($warehouseCode, $codes)
    {
        $method = 'item/GetQuantity';
        $data = array(
            'warehouseCode' => $warehouseCode,
            'codes' => $codes,
        );

        return $this->apiRequest($method, $data);
    }


    public function invoiceGet($number, $type = 0)
    {
        $method = 'invoice/get';
        $data = array(
            'number' => $number,
            'type' => $type,
        );

        return $this->apiRequest($method, $data);
    }

    public function invoiceGetById($id)
    {
        $method = 'invoice/getById';
        $data = array(
            'id' => $id,
        );

        return $this->apiRequest($method, $data);
    }

    public function invoiceGetByIdList($idList)
    {
        $method = 'invoice/getById';
        $data = array(
            'idList' => $idList,
        );

        return $this->apiRequest($method, $data);
    }

    public function invoiceGetInvoices($queryinfo, $type = 0)
    {
        $method = 'invoice/getinvoices';
        $data = array(
            'type' => $type,
            'queryInfo' => $queryinfo,
        );

        return $this->apiRequest($method, $data);
    }

    public function invoiceSave($invoice)
    {
        $method = 'api/sell/v2/mod';
        $this->saveStatistics();

        return $this->apiRequest($method, $invoice);
    }

    public function invoiceDelete($number, $type = 0)
    {
        $method = 'invoice/delete';
        $data = array(
            'code' => $number,
            'type' => $type,
        );

        return $this->apiRequest($method, $data);
    }

    public function invoiceSavePayment($number, $financialData, $accountPath, $date, $amount, $transactionNumber = null, $description = null, $transactionFee = 0)
    {
        $method = 'invoice/savepayment';
        $data = array(
            'number' => (int) $number,
            'date' => $date,
            'amount' => $amount,
            'transactionNumber' => $transactionNumber,
            'description' => $description,
            'transactionFee' => $transactionFee,
        );

        $data = array_merge($data, $financialData);
        if ($accountPath != [])
            $data = array_merge($data, $accountPath);

        return $this->apiRequest($method, $data);
    }

    public function invoiceGetOnlineInvoiceURL($number, $type = 0)
    {
        $method = 'invoice/getonlineinvoiceurl';
        $data = array(
            'number' => $number,
            'type' => $type,
        );

        return $this->apiRequest($method, $data);
    }

    public function itemUpdateOpeningQuantity($items)
    {
        $method = 'item/UpdateOpeningQuantity';
        $data = array(
            'items' => $items,
        );

        return $this->apiRequest($method, $data);
    }

    public function saveWarehouseReceipt($receipt)
    {
        $method = 'invoice/SaveWarehouseReceipt';
        $data = array(
            'deleteOldReceipts' => true,
            'receipt' => $receipt,
        );

        return $this->apiRequest($method, $data);
    }

    public function warehouseReceiptGetByIdList($idList)
    {
        $method = 'invoice/getWarehouseReceipt';
        $data = array(
            'idList' => $idList,
        );

        return $this->apiRequest($method, $data);
    }

    public function getWarehouseReceipt($objectId)
    {
        $method = 'warehouse/GetById';
        $data = array(
            'id' => $objectId,
        );

        return $this->apiRequest($method, $data);
    }


    public function settingSetChangeHook($url, $hookPassword)
    {
        $method = 'hooks/setting/SetChangeHook';
        $data = array(
            'url' => $url,
            'hookPassword' => $hookPassword,
        );

        return $this->apiRequest($method, $data);
    }

    public function settingGetChanges($start = 0)
    {
        $method = 'hooks/setting/GetChanges';
        $data = array(
            'start' => $start,
        );
        return $this->apiRequest($method, $data);
    }

    public function settingGetAccounts()
    {
        $method = 'hooks/setting/GetAccounts';
        return $this->apiRequest($method);
    }

    public function settingGetBanks()
    {
        $method = 'hooks/setting/getBanks';
        return $this->apiRequest($method);
    }

    public function settingGetCashes()
    {
        $method = 'setting/GetCashes';
        return $this->apiRequest($method);
    }

    public function settingGetProjects()
    {
        $method = 'api/projects/list';
        return $this->apiRequest($method);
    }

    public function settingGetSalesmen()
    {
        $method = 'api/person/list/salesmen';
        return $this->apiRequest($method);
    }

    public function settingGetCurrency()
    {
        $method = 'hooks/setting/getCurrency';

        return $this->apiRequest($method);
    }

    public function settingGetFiscalYear()
    {
        $method = 'hooks/setting/GetFiscalYear';

        return $this->apiRequest($method);
    }

    public function settingGetWarehouses()
    {
        $method = 'api/storeroom/list';
        return $this->apiRequest($method);
    }

    public function fixClearTags()
    {
        $method = 'fix/clearTag';
        return $this->apiRequest($method);
    }

    public function settingGetSubscriptionInfo()
    {
        $method = 'hooks/setting/getBusinessInfo';
        return $this->apiRequest($method);
    }

    public function getLastChangeId($start = 1000000000)
    {
        $method = 'setting/GetChanges';
        $data = array(
            'start' => $start,
        );
        return $this->apiRequest($method, $data);
    }

    public function saveStatistics()
    {
        $plugin_version = constant('HESABIX_VERSION');

        $endpoint = "https://app.hesabix.ir/statistics/save";

        $apiAddress = get_option('hesabix_api_address', 0);

        if ($apiAddress == 1)
            $endpoint = 'https://next.hesabix.ir/statistics/save';
        if ($apiAddress == 2)
            $endpoint = 'https://hesabix.dragonizzer.ir/statistics/save';
        if ($apiAddress == 'custom') {
            $customAddress = get_option('hesabix_custom_api_address', '');
            if (!empty($customAddress)) {

                $customAddress = rtrim($customAddress, '/');
                $endpoint = $customAddress . '/statistics/save';
            }
        }

        $body = array(
            "Platform" => "Woocommerce/" . $plugin_version,
            "Website" => get_site_url(),
            'APIKEY' => get_option('hesabix_account_api'),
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

        $wp_remote_post = wp_remote_post($endpoint, $options);
        $result = json_decode(wp_remote_retrieve_body($wp_remote_post));
    }

    public function checkMobileAndNationalCode($nationalCode, $billingPhone)
    {
        $method = 'inquiry/checkMobileAndNationalCode';
        $data = array(
            'nationalCode' => $nationalCode,
            'mobile' => $billingPhone,
        );
        return $this->apiRequest($method, $data);
    }

}