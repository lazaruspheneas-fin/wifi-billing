<?php
header('Content-Type: application/json');
require_once 'db.php';
require_once 'mpesa_config.php';

$input = json_decode(file_get_contents('php://input'), true);
$phone = trim($input['phone'] ?? '');
$package_id = (int)($input['package_id'] ?? 0);
$mac = trim($input['mac'] ?? '');

// Fetch selected package
$stmt = $pdo->prepare("SELECT id, name, price, duration_seconds FROM packages WHERE id = ? AND is_active = 1");
$stmt->execute([$package_id]);
$package = $stmt->fetch();

if (!$package) {
    echo json_encode(['success' => false, 'message' => 'Invalid package selected.']);
    exit;
}

// --- FREE TRIAL LOGIC (Price = 0) ---
if ((float)$package['price'] == 0) {
    if (empty($mac)) {
        echo json_encode(['success' => false, 'message' => 'Device MAC address not detected.']);
        exit;
    }

    $check = $pdo->prepare("SELECT id FROM free_trials WHERE mac_address = ?");
    $check->execute([$mac]);
    if ($check->fetch()) {
        echo json_encode(['success' => false, 'message' => 'Free trial already used on this device. Please select a paid package.']);
        exit;
    }

    $pdo->prepare("INSERT INTO free_trials (mac_address) VALUES (?)")->execute([$mac]);

    $username = 'trial_' . substr(md5($mac . time()), 0, 6);
    $expiresAt = date('Y-m-d H:i:s', time() + (int)$package['duration_seconds']);

    $pdo->prepare("
        INSERT INTO active_users (transaction_id, mac_address, username, password, package_id, expires_at, status)
        VALUES (NULL, ?, ?, ?, ?, ?, 'ACTIVE')
    ")->execute([$mac, $username, $username, $package['id'], $expiresAt]);

    echo json_encode([
        'success' => true,
        'is_free' => true,
        'message' => 'Free 5-minute trial activated! Connecting you now...'
    ]);
    exit;
}

// --- PAID PACKAGE LOGIC (M-Pesa STK Push) ---
$phone = preg_replace('/\D/', '', $phone);
if (str_starts_with($phone, '0')) {
    $phone = '254' . substr($phone, 1);
}
if (!preg_match('/^254(7|1)\d{8}$/', $phone)) {
    echo json_encode(['success' => false, 'message' => 'Enter a valid Safaricom phone number (e.g., 0712345678).']);
    exit;
}

// 1. Insert PENDING transaction first
$stmt = $pdo->prepare("
    INSERT INTO transactions (phone, mac_address, package_id, amount, status)
    VALUES (?, ?, ?, ?, 'PENDING')
");
$stmt->execute([$phone, $mac, $package['id'], $package['price']]);
$transactionId = $pdo->lastInsertId();

// 2. Trigger Daraja STK Push
$stk = initiateStkPush($phone, $package['price'], 'WIFI' . $transactionId, $package['name']);

if (!$stk['success']) {
    $pdo->prepare("UPDATE transactions SET status = 'FAILED' WHERE id = ?")->execute([$transactionId]);
    echo json_encode(['success' => false, 'message' => $stk['message']]);
    exit;
}

// 3. Save CheckoutRequestID so callback.php can match this transaction
$pdo->prepare("UPDATE transactions SET checkout_request_id = ? WHERE id = ?")
    ->execute([$stk['checkout_request_id'], $transactionId]);

echo json_encode([
    'success' => true,
    'is_free' => false,
    'transaction_id' => $transactionId,
    'message' => 'STK Push sent. Check your phone.'
]);