<?php
/**
 * ToyyibPay Integration Helper
 * 
 * Provides functions to interact with ToyyibPay API
 * Documentation: https://toyyibpay.com/apireference/
 */

require_once __DIR__ . '/../config/payment.php';

class ToyyibPayHelper {
    
    private $secret_key;
    private $category_code;
    private $api_url;
    
    public function __construct() {
        if (!TOYYIBPAY_ENABLED) {
            throw new Exception('ToyyibPay is not enabled in configuration');
        }
        
        $this->secret_key = TOYYIBPAY_SECRET_KEY;
        $this->category_code = TOYYIBPAY_CATEGORY_CODE;
        $this->api_url = TOYYIBPAY_API_URL;
        
        if (empty($this->secret_key) || empty($this->category_code)) {
            throw new Exception('ToyyibPay credentials not configured');
        }
    }
    
    /**
     * Create a bill for payment
     * 
     * @param array $params {
     *     @type int $transaction_id
     *     @type string $payment_reference
     *     @type float $amount
     *     @type string $product_name
     *     @type string $buyer_name
     *     @type string $buyer_email
     *     @type string $buyer_phone
     * }
     * @return array Response with billCode and billpaymentLink
     */
    public function createBill($params) {
        // ToyyibPay constraints (see API reference):
        //  - billName: max 30 chars, alphanumeric + space + '_' only.
        //  - billAmount: in CENTS (100 = RM1.00), NOT ringgit. Sending RM here
        //    undercharges by 100x and trips the RM1.00 minimum.
        $bill_name = rtrim(substr(trim(preg_replace('/[^A-Za-z0-9 _]/', '', (string) $params['product_name'])), 0, 30));
        if ($bill_name === '') {
            $bill_name = 'TrustMart Order';
        }

        // ToyyibPay mandates billTo/billEmail/billPhone when billPayorInfo=1.
        // TrustMart does not collect phone numbers, so when none is supplied we
        // create an open bill (billPayorInfo=0) rather than fabricate contact data.
        $buyer_phone = trim((string) ($params['buyer_phone'] ?? ''));

        $bill_data = [
            'userSecretKey' => $this->secret_key,
            'categoryCode' => $this->category_code,
            'billName' => $bill_name,
            'billDescription' => 'TrustMart Order ' . $params['transaction_id'],
            'billPriceSetting' => 1, // Fixed price
            'billPayorInfo' => $buyer_phone !== '' ? 1 : 0, // require payer info only when a phone exists
            'billAmount' => (int) round($params['amount'] * 100), // RM -> cents
            'billReturnUrl' => PAYMENT_BASE_URL . '/payment/return.php?ref=' . urlencode($params['payment_reference']),
            'billCallbackUrl' => PAYMENT_BASE_URL . '/payment/callback.php',
            'billExternalReferenceNo' => $params['payment_reference'],
            'billTo' => $params['buyer_name'],
            'billEmail' => $params['buyer_email'],
            'billPhone' => $buyer_phone,
            'billSplitPayment' => 0,
            'billPaymentChannel' => '0', // FPX only (0), Credit card (1), Both (2)
            'billContentEmail' => 'Thank you for your payment!',
            'billChargeToCustomer' => 1 // Customer pays the processing fee
        ];
        
        $response = $this->makeRequest('/index.php/api/createBill', $bill_data);
        
        if (!isset($response[0]['BillCode'])) {
            throw new Exception('Failed to create ToyyibPay bill: ' . json_encode($response));
        }
        
        return [
            'billCode' => $response[0]['BillCode'],
            'billpaymentLink' => $this->api_url . '/' . $response[0]['BillCode']
        ];
    }
    
    /**
     * Get bill transactions to verify payment
     * 
     * @param string $billCode
     * @return array Transaction details
     */
    public function getBillTransactions($billCode) {
        $data = [
            'billCode' => $billCode,
            // Include our secret key so only bills owned by THIS account are
            // returned (a billcode is public; without the key anyone could read
            // status). Also unlocks full transaction details.
            'userSecretKey' => $this->secret_key
        ];
        
        return $this->makeRequest('/index.php/api/getBillTransactions', $data);
    }
    
    // Validate signed status notifications, including failures with no amount.
    // A successful capture also needs the matching server-side bill amount.
    public function verifyPayment($params, $expectedAmount) {
        $status = (string)($params['status'] ?? '');
        if (!in_array($status, ['1','2','3','4'], true) || empty($params['order_id'])
            || !isset($params['refno'], $params['billcode'], $params['hash'])) return false;
        $expected = md5($this->secret_key . $status . $params['order_id'] . $params['refno'] . 'ok');
        if (!hash_equals($expected, (string)$params['hash'])) return false;
        if ($status !== '1') return true;

        $amount = $params['amount'] ?? null;
        if (!is_numeric($amount) || (float)$amount !== (float)$expectedAmount) return false;
        foreach ($this->getBillTransactions($params['billcode']) as $txn) {
            if ((string)($txn['billpaymentStatus'] ?? '') === '1'
                && is_numeric($txn['billpaymentAmount'] ?? null)
                && (float)$txn['billpaymentAmount'] === (float)$expectedAmount) return true;
        }
        return false;
    }

    /**
     * Request a refund for a paid bill
     * 
     * @param array $params {
     *     @type string $billCode ToyyibPay bill code
     *     @type string $payment_reference Our internal payment reference
     *     @type float $refund_amount Amount to refund (must match original payment)
     *     @type string $refund_reason Reason for refund
     * }
     * @return array {
     *     @type bool $success Whether refund was initiated
     *     @type string $refund_reference Gateway refund transaction ID
     *     @type string $message Response message
     *     @type string $error Error message if failed
     * }
     */
    public function refundPayment($params) {
        // Note: ToyyibPay API documentation (as of 2024) shows refund endpoint
        // but may require manual approval or specific merchant setup
        
        $refund_data = [
            'userSecretKey' => $this->secret_key,
            'billCode' => $params['billCode'],
            'refundAmount' => number_format($params['refund_amount'], 2, '.', ''),
            'refundReason' => substr($params['refund_reason'] ?? 'Order cancelled', 0, 200),
            'refundExternalReferenceNo' => $params['payment_reference']
        ];
        
        try {
            $response = $this->makeRequest('/index.php/api/refundBill', $refund_data);
            
            // Check if refund was accepted
            if (isset($response[0]['RefundStatus'])) {
                $status = $response[0]['RefundStatus'];
                
                if ($status === 'success' || $status === 'pending') {
                    return [
                        'success' => true,
                        'refund_reference' => $response[0]['RefundCode'] ?? $params['billCode'] . '_REF',
                        'message' => 'Refund initiated successfully',
                        'status' => $status
                    ];
                }
            }
            
            // If we get here, refund was not successful
            return [
                'success' => false,
                'refund_reference' => null,
                'message' => 'Refund request failed',
                'error' => json_encode($response)
            ];
            
        } catch (Exception $e) {
            return [
                'success' => false,
                'refund_reference' => null,
                'message' => 'Refund API error',
                'error' => $e->getMessage()
            ];
        }
    }
    
    /**
     * Check refund status
     * 
     * @param string $refundCode Refund reference code
     * @return array Refund status details
     */
    public function getRefundStatus($refundCode) {
        $data = [
            'userSecretKey' => $this->secret_key,
            'refundCode' => $refundCode
        ];
        
        try {
            return $this->makeRequest('/index.php/api/getRefundStatus', $data);
        } catch (Exception $e) {
            return [
                'error' => $e->getMessage()
            ];
        }
    }
    
    /**
     * Make HTTP request to ToyyibPay API
     * 
     * @param string $endpoint API endpoint path
     * @param array $data POST data
     * @return array Decoded JSON response
     */
    private function makeRequest($endpoint, $data) {
        $url = $this->api_url . $endpoint;
        
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($data));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        
        $response = curl_exec($ch);
        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        
        if ($error) {
            throw new Exception('ToyyibPay API request failed: ' . $error);
        }
        
        if ($http_code !== 200) {
            throw new Exception('ToyyibPay API returned HTTP ' . $http_code);
        }
        
        $decoded = json_decode($response, true);
        
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new Exception('Invalid JSON response from ToyyibPay: ' . $response);
        }
        
        return $decoded;
    }
}
