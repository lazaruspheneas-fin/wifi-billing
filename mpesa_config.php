<?php
// Safaricom Daraja API Configuration (Sandbox)
define('MPESA_ENV', 'sandbox'); // Change to 'live' when going to production

define('MPESA_CONSUMER_KEY', 'YOUR_CONSUMER_KEY_HERE');
define('MPESA_CONSUMER_SECRET', 'YOUR_CONSUMER_SECRET_HERE');

// Default Safaricom Sandbox Till/Paybill & Passkey
define('MPESA_SHORTCODE', '174379');
define('MPESA_PASSKEY', 'bfb279f9aa9bdbcf158e97dd71a467cd2e0c893059b10f78e6b72ada1ed2c919');

// Public HTTPS URL pointing to your callback.php (replace with your ngrok URL while testing locally)
define('MPESA_CALLBACK_URL', 'https://YOUR-NGROK-SUBDOMAIN.ngrok-free.app/wifi_billing/callback.php');

// Daraja Endpoints
define('MPESA_AUTH_URL', MPESA_ENV === 'live'
    ? 'https://api.safaricom.co.ke/oauth/v1/generate?grant_type=client_credentials'
    : 'https://sandbox.safaricom.co.ke/oauth/v1/generate?grant_type=client_credentials'
);

define('MPESA_STK_URL', MPESA_ENV === 'live'
    ? 'https://api.safaricom.co.ke/mpesa/stkpush/v1/processrequest'
    : 'https://sandbox.safaricom.co.ke/mpesa/stkpush/v1/processrequest'
);

// Helper: Get OAuth Access Token
function getMpesaAccessToken() {
    $credentials = base64_encode(MPESA_CONSUMER_KEY . ':' . MPESA_CONSUMER_SECRET);
    $ch = curl_init(MPESA_AUTH_URL);
    curl_setopt_array($ch, [
        CURLOPT_HTTPHEADER => ["Authorization: Basic $credentials"],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_SSL_VERIFYPEER => false, // Useful for local XAMPP testing; set true in production
    ]);
    $response = curl_exec($ch);
    $data = json_decode($response, true);
    curl_close($ch);

    return $data['access_token'] ?? null;
}

// Helper: Trigger STK Push
function initiateStkPush($phone, $amount, $accountRef, $description) {
    $token = getMpesaAccessToken();
    if (!$token) {
        return ['success' => false, 'message' => 'Failed to authenticate with M-Pesa.'];
    }

    $timestamp = date('YmdHis');
    $password = base64_encode(MPESA_SHORTCODE . MPESA_PASSKEY . $timestamp);

    $payload = [
        'BusinessShortCode' => MPESA_SHORTCODE,
        'Password'          => $password,
        'Timestamp'         => $timestamp,
        'TransactionType'   => 'CustomerPayBillOnline',
        'Amount'            => (int)round($amount),
        'PartyA'            => $phone,
        'PartyB'            => MPESA_SHORTCODE,
        'PhoneNumber'       => $phone,
        'CallBackURL'       => MPESA_CALLBACK_URL,
        'AccountReference'  => substr($accountRef, 0, 12),
        'TransactionDesc'   => substr($description, 0, 13),
    ];

    $ch = curl_init(MPESA_STK_URL);
    curl_setopt_array($ch, [
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            "Authorization: Bearer $token"
        ],
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_SSL_VERIFYPEER => false,
    ]);

    $response = curl_exec($ch);
    $result = json_decode($response, true);
    curl_close($ch);

    if (isset($result['ResponseCode']) && $result['ResponseCode'] === '0') {
        return [
            'success' => true,
            'checkout_request_id' => $result['CheckoutRequestID'],
            'message' => 'STK Push sent successfully.'
        ];
    }

    return [
        'success' => false,
        'message' => $result['errorMessage'] ?? ($result['ResponseDescription'] ?? 'STK Push failed.')
    ];
}