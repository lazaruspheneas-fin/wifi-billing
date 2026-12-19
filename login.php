<?php
require_once 'db.php';

// Capture MikroTik variables from URL (with fallback values for local testing)
$mac = $_GET['mac'] ?? 'AA:BB:CC:DD:EE:FF';
$ip  = $_GET['ip']  ?? '192.168.88.100';

// Fetch active packages
$stmt = $pdo->query("SELECT id, name, price, speed_limit FROM packages WHERE is_active = 1 ORDER BY price ASC");
$packages = $stmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Wi-Fi Hotspot Login</title>
  <style>
    * { box-sizing: border-box; margin: 0; padding: 0; font-family: system-ui, -apple-system, sans-serif; }
    body { background: #0f172a; color: #f8fafc; min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 16px; }
    .card { background: #1e293b; width: 100%; max-width: 400px; border-radius: 16px; padding: 24px; box-shadow: 0 10px 25px rgba(0,0,0,0.4); }
    h1 { font-size: 1.4rem; margin-bottom: 6px; text-align: center; }
    .subtitle { font-size: 0.85rem; color: #94a3b8; text-align: center; margin-bottom: 20px; }
    .packages { display: grid; gap: 10px; margin-bottom: 18px; }
    .pkg {
      border: 2px solid #334155; border-radius: 12px; padding: 14px; cursor: pointer;
      display: flex; justify-content: space-between; align-items: center; transition: 0.2s;
    }
    .pkg.selected { border-color: #22c55e; background: rgba(34, 197, 94, 0.1); }
    .pkg-name { font-weight: 600; font-size: 1rem; }
    .pkg-speed { font-size: 0.75rem; color: #94a3b8; }
    .pkg-price { font-weight: 700; color: #22c55e; font-size: 1.1rem; }
    label { font-size: 0.85rem; color: #cbd5e1; display: block; margin-bottom: 6px; }
    input[type="tel"] {
      width: 100%; padding: 12px 14px; border-radius: 10px; border: 1px solid #475569;
      background: #0f172a; color: #fff; font-size: 1rem; margin-bottom: 16px; outline: none;
    }
    input[type="tel"]:focus { border-color: #22c55e; }
    button {
      width: 100%; padding: 14px; border: none; border-radius: 10px;
      background: #22c55e; color: #052e16; font-weight: 700; font-size: 1rem; cursor: pointer;
    }
    button:disabled { opacity: 0.6; cursor: not-allowed; }
    .status-box { margin-top: 16px; padding: 12px; border-radius: 10px; text-align: center; font-size: 0.9rem; display: none; }
    .status-pending { background: rgba(234, 179, 8, 0.15); color: #fde047; border: 1px solid #ca8a04; }
    .status-success { background: rgba(34, 197, 94, 0.15); color: #86efac; border: 1px solid #16a34a; }
    .status-error   { background: rgba(239, 68, 68, 0.15); color: #fca5a5; border: 1px solid #dc2626; }
  </style>
</head>
<body>

<div class="card">
  <h1>Connect to Wi-Fi</h1>
  <p class="subtitle">Select a package and pay via M-Pesa</p>

  <form id="payForm">
    <input type="hidden" id="mac" value="<?= htmlspecialchars($mac) ?>">
    <input type="hidden" id="package_id" value="<?= $packages[0]['id'] ?? '' ?>">

    <div class="packages" id="packageList">
      <?php foreach ($packages as $index => $pkg): ?>
        <div class="pkg <?= $index === 0 ? 'selected' : '' ?>" data-id="<?= $pkg['id'] ?>" data-price="<?= $pkg['price'] ?>">
          <div>
            <div class="pkg-name"><?= htmlspecialchars($pkg['name']) ?></div>
            <div class="pkg-speed">Speed up to <?= htmlspecialchars($pkg['speed_limit']) ?></div>
          </div>
          <div class="pkg-price"><?= $pkg['price'] == 0 ? 'FREE' : 'KES ' . number_format($pkg['price'], 0) ?></div>
        </div>
      <?php endforeach; ?>
    </div>

    <div id="phoneGroup">
      <label for="phone">M-Pesa Phone Number</label>
      <input type="tel" id="phone" placeholder="0712345678" maxlength="12">
    </div>

    <button type="submit" id="payBtn">Pay with M-Pesa</button>
  </form>

  <div id="statusBox" class="status-box"></div>
</div>

<script>
  const pkgs = document.querySelectorAll('.pkg');
  const pkgInput = document.getElementById('package_id');
  const phoneGroup = document.getElementById('phoneGroup');
  const phoneInput = document.getElementById('phone');
  const form = document.getElementById('payForm');
  const btn = document.getElementById('payBtn');
  const statusBox = document.getElementById('statusBox');
  let pollTimer = null;

  function updateUIForPackage(pkg) {
    const isFree = parseFloat(pkg.dataset.price) === 0;
    phoneGroup.style.display = isFree ? 'none' : 'block';
    phoneInput.required = !isFree;
    btn.textContent = isFree ? 'Start 5-Min Free Trial' : 'Pay with M-Pesa';
    statusBox.style.display = 'none';
  }

  // Initialize UI for the default selected package
  if (pkgs.length > 0) {
    updateUIForPackage(pkgs[0]);
  }

  // Handle package selection
  pkgs.forEach(pkg => {
    pkg.addEventListener('click', () => {
      pkgs.forEach(p => p.classList.remove('selected'));
      pkg.classList.add('selected');
      pkgInput.value = pkg.dataset.id;
      updateUIForPackage(pkg);
    });
  });

  function showStatus(msg, type) {
    statusBox.className = `status-box status-${type}`;
    statusBox.textContent = msg;
    statusBox.style.display = 'block';
  }

  // Handle form submit
  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const phone = phoneInput.value.trim();
    const package_id = pkgInput.value;
    const mac = document.getElementById('mac').value;
    const selectedPkg = document.querySelector('.pkg.selected');
    const isFree = selectedPkg && parseFloat(selectedPkg.dataset.price) === 0;

    btn.disabled = true;
    showStatus(isFree ? 'Activating your free trial...' : 'Sending M-Pesa prompt to your phone...', 'pending');

    try {
      const res = await fetch('initiate_payment.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ phone, package_id, mac })
      });
      const data = await res.json();

      if (!data.success) {
        showStatus(data.message || 'Failed to initiate request.', 'error');
        btn.disabled = false;
        return;
      }

      if (data.is_free) {
        showStatus(data.message, 'success');
        btn.disabled = false;
        return;
      }

      showStatus('Check your phone and enter your M-Pesa PIN...', 'pending');
      startPolling(data.transaction_id);
    } catch (err) {
      showStatus('Network error. Please try again.', 'error');
      btn.disabled = false;
    }
  });

  // Poll backend every 3 seconds for payment completion
  function startPolling(transactionId) {
    let attempts = 0;
    clearInterval(pollTimer);

    pollTimer = setInterval(async () => {
      attempts++;
      try {
        const res = await fetch(`check_status.php?id=${transactionId}`);
        const data = await res.json();

        if (data.status === 'COMPLETED') {
          clearInterval(pollTimer);
          showStatus('Payment received! Connecting you now...', 'success');
          btn.disabled = false;
          // In production, this will submit credentials to MikroTik login URL
        } else if (data.status === 'FAILED' || data.status === 'CANCELLED') {
          clearInterval(pollTimer);
          showStatus('Payment was cancelled or failed. Try again.', 'error');
          btn.disabled = false;
        } else if (attempts >= 20) { // Stop after ~60 seconds
          clearInterval(pollTimer);
          showStatus('Timed out waiting for payment. Try again.', 'error');
          btn.disabled = false;
        }
      } catch (err) {
        // Keep polling on transient network hiccups
      }
    }, 3000);
  }
</script>

</body>
</html>