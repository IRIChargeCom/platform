<?php

use PHPUnit\Framework\TestCase;
use Snappbox\Api\SnappBoxWalletBalance;

final class WalletBalanceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $GLOBALS['snappbox_test_last_request'] = null;
        $GLOBALS['snappbox_test_response'] = [
            'body' => json_encode(['apiStatus' => 'SUCCESS']),
        ];
    }

    /**
     * The API key must be sent as the Authorization header and a successful
     * API response must remain available to the validation flow.
     */
    public function test_valid_api_key_returns_success_response(): void
    {
        $result = (new SnappBoxWalletBalance())->snappb_check_balance('valid-api-key');

        $this->assertTrue($result['success']);
        $this->assertSame('SUCCESS', $result['response']['apiStatus']);
        $this->assertSame('https://api.example.test/v1/wallets', $GLOBALS['snappbox_test_last_request']['url']);
        $this->assertSame('valid-api-key', $GLOBALS['snappbox_test_last_request']['args']['headers']['Authorization']);
    }

    /**
     * An invalid API key is identified by the API's FAILURE status.
     */
    public function test_invalid_api_key_returns_failure_status(): void
    {
        $GLOBALS['snappbox_test_response'] = [
            'body' => json_encode(['apiStatus' => 'FAILURE']),
        ];

        $result = (new SnappBoxWalletBalance())->snappb_check_balance('invalid-api-key');

        $this->assertTrue($result['success']);
        $this->assertSame('FAILURE', $result['response']['apiStatus']);
    }
}
