<?php
header('Content-Type: application/json');
require_once 'db.php';

$id = (int)($_GET['id'] ?? 0);
if (!$id) {
    echo json_encode(['status' => 'FAILED']);
    exit;
}

$stmt = $pdo->prepare("SELECT status FROM transactions WHERE id = ?");
$stmt->execute([$id]);
$row = $stmt->fetch();

echo json_encode(['status' => $row['status'] ?? 'FAILED']);