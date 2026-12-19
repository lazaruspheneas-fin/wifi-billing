<?php
require_once 'db.php';

// Read incoming JSON payload from Safaricom
$rawPayload = file_get_contents('php://input');
file_put_contents('mpesa_callback_log.txt', date('Y-m-d H:i:s') . " " . $rawPayload . PHP_EOL, FILE_APPEND);

$data = json_decode($rawPayload, true);
$callback = $data['Body']['stkCallback'] ?? null;

if (!$callback) {
    http_response_code(400);
    echo json_encode(['ResultCode' => 1, 'ResultDesc' => 'Invalid payload']);
    exit;
}

$checkoutRequestId = $callback['CheckoutRequestID'] ?? '';
$resultCode = (int)($callback['ResultCode'] ?? -1);

// Find matching transaction
$stmt = $pdo->prepare("
    SELECT t.id, t.mac_address, t.package_id, p.duration_seconds
    FROM transactions t
    JOIN packages p ON t.package_id = p.id
    WHERE t.checkout_request_id = ?
    LIMIT 1
");
$stmt->execute([$checkoutRequestId]);
$txn = $stmt->fetch();

if (!$txn) {
    echo json_encode(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
    exit;
}

if ($resultCode === 0) {
    // Extract MpesaReceiptNumber from CallbackMetadata
    $mpesaReceipt = null;
    foreach ($callback['CallbackMetadata']['Item'] ?? [] as $item) {
        if ($item['Name'] === 'MpesaReceiptNumber') {
            $mpesaReceipt = $item['Value'];
            break;
        }
    }

    // Mark transaction COMPLETED
    $pdo->prepare("UPDATE transactions SET status = 'COMPLETED', mpesa_receipt = ? WHERE id = ?")
        ->execute([$mpesaReceipt, $txn['id']]);

    // Create active user session
    $username = 'wifi_' . $txn['id'] . '_' . substr(md5(uniqid()), 0, 4);
    $expiresAt = date('Y-m-d H:i:s', time() + (int)$txn['duration_seconds']);

    $pdo->prepare("
        INSERT INTO active_users (transaction_id, mac_address, username, password, package_id, expires_at, status)
        VALUES (?, ?, ?, ?, ?, ?, 'ACTIVE')
    ")->execute([$txn['id'], $txn['mac_address'], $username, $username, $txn['package_id'], $expiresAt]);
} else {
    // Cancelled by user (1032) or other failure
    $newStatus = ($resultCode === 1032) ? 'CANCELLED' : 'FAILED';
    $pdo->prepare("UPDATE transactions SET status = ? WHERE id = ?")
        ->execute([$newStatus, $txn['id']]);
}

// Always respond 0 so Safaricom knows we received it
header('Content-Type: application/json');
echo json_encode(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);