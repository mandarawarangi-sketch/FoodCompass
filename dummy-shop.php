<?php
declare(strict_types=1);

require __DIR__ . '/db.php';
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
$_SESSION['pos_token'] ??= bin2hex(random_bytes(32));

function posText(mixed $val): string
{
    return htmlspecialchars((string) $val, ENT_QUOTES, 'UTF-8');
}

$error = '';
$receipt = null;

$branches = $db->query("SELECT id, branch_name, area, address FROM branches WHERE status = 'active' ORDER BY branch_name")->fetchAll();
$selectedBranchId = filter_var($_POST['branch_id'] ?? $_GET['branch_id'] ?? ($branches[0]['id'] ?? 0), FILTER_VALIDATE_INT) ?: 0;
$selectedBranch = null;
foreach ($branches as $b) {
    if ((int) $b['id'] === $selectedBranchId) {
        $selectedBranch = $b;
        break;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['complete_sale'])) {
    if (!hash_equals($_SESSION['pos_token'], (string) ($_POST['token'] ?? ''))) {
        http_response_code(403);
        exit('Invalid session token. Please refresh and try again.');
    }

    $cartJson = (string) ($_POST['cart_payload'] ?? '[]');
    $cartItems = json_decode($cartJson, true);
    $toBuy = [];
    if (is_array($cartItems)) {
        foreach ($cartItems as $item) {
            $bpId = (int) ($item['bp_id'] ?? 0);
            $qty = (int) ($item['qty'] ?? 0);
            if ($bpId > 0 && $qty > 0) {
                $toBuy[$bpId] = ($toBuy[$bpId] ?? 0) + $qty;
            }
        }
    }

    if (!$selectedBranch) {
        $error = 'Please select an active retail store branch.';
    } elseif (!$toBuy) {
        $error = 'Your basket is empty. Add at least one product before checking out.';
    } else {
        try {
            $db->beginTransaction();

            $receiptLines = [];
            $grandTotal = 0.0;
            $triggeredAlerts = [];

            foreach ($toBuy as $bpId => $buyQty) {
                $stmt = $db->prepare("
                    SELECT bp.id, bp.product_id, bp.price, bp.stock_qty, bp.total_pos_sold, bp.stock_status,
                           (SELECT s.name FROM product_submissions s 
                            WHERE s.product_id = bp.product_id AND s.review_status = 'approved' 
                            ORDER BY s.id DESC LIMIT 1) AS product_name
                    FROM branch_products bp
                    WHERE bp.id = ? AND bp.branch_id = ?
                    FOR UPDATE
                ");
                $stmt->execute([$bpId, $selectedBranchId]);
                $item = $stmt->fetch();

                if (!$item) {
                    throw new RuntimeException('Selected product is no longer listed at this branch.');
                }
                if ((int) $item['stock_qty'] < $buyQty) {
                    throw new RuntimeException("Insufficient stock for '{$item['product_name']}'. Only {$item['stock_qty']} unit(s) left.");
                }

                $unitPrice = (float) ($item['price'] ?? 0);
                $lineTotal = $unitPrice * $buyQty;
                $grandTotal += $lineTotal;

                $oldSold = (int) $item['total_pos_sold'];
                $newSold = $oldSold + $buyQty;
                $newQty = (int) $item['stock_qty'] - $buyQty;
                $newStatus = ($newQty === 0) ? 'out_of_stock' : 'available';

                // 1. තොග ප්‍රමාණය සහ විකුණුම් එකතුව යාවත්කාලීන කිරීම
                $upd = $db->prepare("
                    UPDATE branch_products 
                    SET stock_qty = ?, total_pos_sold = ?, stock_status = ?, last_reported_at = NOW() 
                    WHERE id = ?
                ");
                $upd->execute([$newQty, $newSold, $newStatus, $bpId]);

                // 2. POS Sales Log සටහන් කිරීම
                $log = $db->prepare("
                    INSERT INTO pos_sales_log (branch_id, product_id, product_name, qty_sold, remaining_qty)
                    VALUES (?, ?, ?, ?, ?)
                ");
                $log->execute([
                    $selectedBranchId,
                    (int) $item['product_id'],
                    $item['product_name'] ?? 'Product #' . $item['product_id'],
                    $buyQty,
                    $newQty
                ]);

                // 3. සෑම ඒකක 10කට වරක් (Batch-10 Milestone) හෝ Stock 0 වූ විට Retailer ට Notification යැවීම
                $oldBatch = intdiv($oldSold, 10);
                $newBatch = intdiv($newSold, 10);
                $alertSent = false;

                if ($newBatch > $oldBatch || $newQty === 0) {
                    $milestoneCount = $newBatch * 10;
                    $title = ($newQty === 0)
                        ? "Out of Stock Alert: {$item['product_name']}"
                        : "10-Unit POS Milestone: {$item['product_name']} ({$milestoneCount} sold)";
                    $msg = ($newQty === 0)
                        ? "All shelf stock for '{$item['product_name']}' has been sold via POS. Please restock or update availability in your Retailer Portal."
                        : "POS sales reached {$milestoneCount} cumulative units for '{$item['product_name']}'. Current remaining shelf stock: {$newQty} units. Review or adjust stock in Retailer Portal.";

                    $notif = $db->prepare("
                        INSERT INTO retailer_notifications (branch_id, product_id, title, message)
                        VALUES (?, ?, ?, ?)
                    ");
                    $notif->execute([$selectedBranchId, (int) $item['product_id'], $title, $msg]);
                    $alertSent = true;
                    $triggeredAlerts[] = $title;
                }

                $receiptLines[] = [
                    'name' => $item['product_name'],
                    'qty' => $buyQty,
                    'price' => $unitPrice,
                    'subtotal' => $lineTotal,
                    'remaining' => $newQty,
                    'total_sold' => $newSold,
                    'alert_sent' => $alertSent,
                ];
            }

            $db->commit();
            $receipt = [
                'invoice_no' => 'POS-' . date('Ymd-His'),
                'branch_name' => $selectedBranch['branch_name'],
                'area' => $selectedBranch['area'],
                'time' => date('Y-m-d H:i:s'),
                'lines' => $receiptLines,
                'total' => $grandTotal,
                'alerts' => $triggeredAlerts,
            ];
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            $error = $e instanceof RuntimeException ? $e->getMessage() : 'Checkout failed. Stock was not changed.';
        }
    }
}

$branchProducts = [];
$categories = [];
if ($selectedBranchId) {
    $stmt = $db->prepare("
        SELECT bp.id AS bp_id, bp.product_id, bp.price, bp.stock_status, bp.stock_qty, bp.total_pos_sold,
               s.id AS submission_id, s.name AS product_name, s.product_photo,
               c.name AS category_name
        FROM branch_products bp
        JOIN products p ON p.id = bp.product_id AND p.deleted_at IS NULL
        JOIN product_submissions s ON s.id = (
            SELECT MAX(s2.id) FROM product_submissions s2 
            WHERE s2.product_id = p.id AND s2.review_status = 'approved'
        )
        LEFT JOIN categories c ON c.id = s.category_id
        WHERE bp.branch_id = ?
        ORDER BY (bp.stock_qty > 0) DESC, s.name ASC
    ");
    $stmt->execute([$selectedBranchId]);
    $branchProducts = $stmt->fetchAll();

    $categories = array_unique(array_map(static fn($r) => (string) ($r['category_name'] ?? 'General'), $branchProducts));
    natcasesort($categories);
}

$recentLogs = $db->query("
    SELECT l.*, b.branch_name 
    FROM pos_sales_log l
    JOIN branches b ON b.id = l.branch_id
    ORDER BY l.sold_at DESC, l.id DESC
    LIMIT 8
")->fetchAll();
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Partner Store & POS Checkout | FoodCompass</title>
<style>
:root{
  --green:#2f7d4a; --green2:#3fa66a; --mint:#eaf7ef; --dark:#183225;
  --text:#26352d; --muted:#6d7b73; --white:#fff; --border:#dce8df;
  --shadow:0 10px 30px rgba(24,50,37,.08);
}
*{box-sizing:border-box}
body{margin:0;font-family:Inter,system-ui,-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;background:#f4f8f5;color:var(--text)}
a{text-decoration:none;color:inherit}
.container{max-width:1260px;margin:auto;padding:0 24px}
.nav{height:72px;background:#fff;border-bottom:1px solid var(--border);display:flex;align-items:center;position:sticky;top:0;z-index:30}
.nav-inner{display:flex;align-items:center;justify-content:space-between;width:100%}
.logo{font-weight:800;font-size:22px;color:var(--green);display:flex;align-items:center;gap:9px}
.logo span{display:grid;place-items:center;width:34px;height:34px;border-radius:10px;background:var(--mint)}
.navlinks{display:flex;gap:8px;align-items:center}
.navlinks a{padding:10px 13px;border-radius:9px;font-size:14px;color:#506057}
.navlinks a:hover,.navlinks a.active{background:var(--mint);color:var(--green);font-weight:600}
.btn{border:0;border-radius:10px;padding:10px 16px;font-weight:700;cursor:pointer;display:inline-flex;align-items:center;justify-content:center;gap:8px;font-size:14px;transition:.15s}
.btn-primary{background:var(--green);color:#fff}.btn-primary:hover{background:#24633a}
.btn-secondary{background:#fff;border:1px solid var(--border);color:var(--text)}.btn-secondary:hover{background:#f7faf8}
.btn-disabled{background:#e9efeb;color:#8a9990;cursor:not-allowed}

.store-banner{background:linear-gradient(135deg,#183225,#26543c);color:#fff;padding:26px 0}
.store-top{display:flex;justify-content:space-between;align-items:center;gap:20px;flex-wrap:wrap}
.store-title h1{margin:6px 0 4px;font-size:28px;color:#fff}
.store-title p{margin:0;color:#cde3d5;font-size:14px}
.branch-switcher{background:rgba(255,255,255,.1);padding:12px 16px;border-radius:14px;border:1px solid rgba(255,255,255,.18);display:flex;align-items:center;gap:12px}
.branch-switcher select{border:0;border-radius:9px;padding:10px 14px;font-weight:700;color:var(--dark);min-width:240px;font-size:14px}

.pos-layout{display:grid;grid-template-columns:1fr 370px;gap:24px;padding:28px 0;align-items:start}
.toolbar{display:flex;gap:12px;margin-bottom:18px;flex-wrap:wrap}
.toolbar input,.toolbar select{border:1px solid var(--border);border-radius:11px;padding:11px 14px;background:#fff;font:inherit;font-size:14px}
.toolbar input{flex:1;min-width:220px}

.shelf-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(230px,1fr));gap:16px}
.item-card{background:#fff;border:1px solid var(--border);border-radius:16px;overflow:hidden;display:flex;flex-direction:column;transition:.15s;box-shadow:0 4px 14px rgba(24,50,37,.04)}
.item-card:hover{transform:translateY(-2px);box-shadow:0 10px 24px rgba(24,50,37,.08)}
.item-card.sold-out{opacity:.68}
.item-img{height:140px;background:#f1f8f4;display:grid;place-items:center;position:relative;overflow:hidden}
.item-img img{width:100%;height:100%;object-fit:contain;padding:10px}
.item-img .no-img{font-size:38px;color:#8bb59b}
.stock-pill{position:absolute;top:10px;right:10px;padding:4px 10px;border-radius:999px;font-size:11px;font-weight:800}
.pill-in{background:#e6f6ec;color:#1f6e3d;border:1px solid #bce4ca}
.pill-low{background:#fff5db;color:#9c6514;border:1px solid #f2d896}
.pill-out{background:#ffeaea;color:#b83232;border:1px solid #f5bcbc}
.item-body{padding:15px;flex:1;display:flex;flex-direction:column}
.item-cat{font-size:11px;font-weight:700;text-transform:uppercase;color:#62786c}
.item-name{font-size:16px;font-weight:700;color:var(--dark);margin:4px 0 4px}
.milestone-bar{font-size:12px;color:#5a6e63;background:#f5faf7;padding:5px 8px;border-radius:7px;margin:4px 0 8px}
.item-price{font-size:18px;font-weight:800;color:var(--green);margin-top:auto}
.item-actions{margin-top:12px}
.item-actions button{width:100%}

.cart-panel{background:#fff;border:1px solid var(--border);border-radius:18px;padding:20px;box-shadow:var(--shadow);position:sticky;top:92px}
.cart-header{display:flex;justify-content:space-between;align-items:center;border-bottom:1px solid var(--border);padding-bottom:12px;margin-bottom:14px}
.cart-header h2{margin:0;font-size:18px;color:var(--dark)}
.cart-items{max-height:330px;overflow-y:auto;display:flex;flex-direction:column;gap:10px}
.cart-row{display:flex;justify-content:space-between;align-items:center;gap:8px;padding:10px;background:#f8fbf9;border:1px solid #e4efe8;border-radius:11px}
.cart-row-info{flex:1;min-width:0}
.cart-row-title{font-weight:700;font-size:13px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.cart-row-sub{font-size:12px;color:var(--muted)}
.qty-ctrl{display:flex;align-items:center;gap:6px}
.qty-btn{width:26px;height:26px;border-radius:7px;border:1px solid var(--border);background:#fff;font-weight:800;cursor:pointer;display:grid;place-items:center}
.cart-summary{border-top:2px dashed var(--border);margin-top:14px;padding-top:14px}
.total-line{display:flex;justify-content:space-between;font-size:18px;font-weight:800;color:var(--dark);margin-bottom:14px}

.receipt-card{background:#fff;border:2px solid #3fa66a;border-radius:18px;padding:24px;margin-bottom:24px;box-shadow:0 12px 30px rgba(47,125,74,.12)}
.alert-banner{background:#fff8e6;border:1px solid #f0d078;color:#7a5209;padding:12px 16px;border-radius:11px;margin-top:14px;font-size:14px}
.receipt-table{width:100%;border-collapse:collapse;font-size:14px;margin-top:12px}
.receipt-table th,.receipt-table td{padding:8px 6px;text-align:left;border-bottom:1px solid #eef5f0}
.error-box{background:#fff0f0;border:1px solid #f5c2c2;color:#b33c3c;padding:14px 18px;border-radius:12px;margin-bottom:20px;font-weight:600}
.audit-section{background:#fff;border:1px solid var(--border);border-radius:18px;padding:22px;margin-bottom:40px}
.table{width:100%;border-collapse:collapse;font-size:14px}
.table th,.table td{padding:12px;text-align:left;border-bottom:1px solid var(--border)}
.table th{background:#f3f8f4;color:#506057}
.footer{background:#183225;color:#d8e7dd;padding:30px 0;font-size:13px}
@media(max-width:920px){.pos-layout{grid-template-columns:1fr}.cart-panel{position:static}}
</style>
</head>
<body>

<header class="nav">
  <div class="container nav-inner">
    <a class="logo" href="index.html"><span>🧭</span> FoodCompass</a>
    <nav class="navlinks">
      <a href="index.html">Home</a>
      <a href="products.php">Products</a>
      <a href="lists.php">Lists</a>
      <a href="branch-search.php">Find a branch</a>
      <a class="active" href="dummy-shop.php">Partner Store (POS)</a>
      <a href="retailer-login.php" class="btn btn-secondary">Retailer Portal</a>
    </nav>
  </div>
</header>

<section class="store-banner">
  <div class="container store-top">
    <div class="store-title">
      <span style="background:rgba(255,255,255,.15);padding:4px 10px;border-radius:999px;font-size:12px;font-weight:700">● Batch-10 POS Sync Active</span>
      <h1><?= $selectedBranch ? posText($selectedBranch['branch_name']) : 'Partner Retail Store' ?></h1>
      <p><?= $selectedBranch ? posText($selectedBranch['area'] . ' — ' . $selectedBranch['address']) : 'Select an active branch' ?> · Sends Retailer notification every 10 units sold</p>
    </div>
    <form method="get" class="branch-switcher">
      <label for="branch_id" style="font-size:13px;font-weight:700;color:#eaf7ef">Store Branch:</label>
      <select id="branch_id" name="branch_id" onchange="this.form.submit()">
        <?php foreach ($branches as $b): ?>
          <option value="<?= (int) $b['id'] ?>" <?= (int) $b['id'] === $selectedBranchId ? 'selected' : '' ?>>
            <?= posText($b['branch_name']) ?> (<?= posText($b['area']) ?>)
          </option>
        <?php endforeach; ?>
      </select>
    </form>
  </div>
</section>

<main class="container">
  <div style="margin-top:24px">
    <?php if ($error): ?>
      <div class="error-box" role="alert">⚠️ <?= posText($error) ?></div>
    <?php endif; ?>

    <?php if ($receipt): ?>
      <div class="receipt-card" role="status">
        <div style="display:flex;justify-content:space-between;align-items:start;flex-wrap:wrap;gap:12px">
          <div>
            <span style="color:#2f7d4a;font-weight:800;font-size:13px">✓ POS CHECKOUT COMPLETED</span>
            <h2 style="margin:4px 0;font-size:22px"><?= posText($receipt['branch_name']) ?> — Receipt #<?= posText($receipt['invoice_no']) ?></h2>
          </div>
          <a href="retailer-login.php" class="btn btn-primary" style="font-size:13px">Open Retailer Portal to Manage Stock →</a>
        </div>

        <?php if (!empty($receipt['alerts'])): ?>
          <div class="alert-banner">
            <strong>🔔 Retailer Notification Triggered (10-Unit Milestone / Out of Stock):</strong><br>
            <?= posText(implode(' | ', $receipt['alerts'])) ?> — Retailer can now adjust or restock this item in their portal.
          </div>
        <?php else: ?>
          <div style="background:#f1f8f4;padding:10px 14px;border-radius:10px;margin-top:12px;font-size:13px;color:#2c5e41">
            ℹ️ Internal shelf counter updated silently. Retailer notification is sent automatically every 10 units sold (no spam on single-item sales).
          </div>
        <?php endif; ?>

        <table class="receipt-table">
          <thead>
            <tr>
              <th>Item</th>
              <th>Purchased</th>
              <th>Remaining Shelf Stock</th>
              <th>Cumulative POS Sold</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($receipt['lines'] as $line):
              $toNext = 10 - ($line['total_sold'] % 10);
            ?>
              <tr>
                <td><strong><?= posText($line['name']) ?></strong></td>
                <td>× <?= (int) $line['qty'] ?></td>
                <td><strong><?= (int) $line['remaining'] ?></strong> units</td>
                <td><?= (int) $line['total_sold'] ?> sold (<?= $line['alert_sent'] ? '🔔 Alert Sent!' : "{$toNext} more until next Retailer alert" ?>)</td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>

  <div class="pos-layout">
    <div>
      <div class="toolbar">
        <input type="search" id="shelf-search" placeholder="Search items on this store's shelf...">
        <select id="shelf-cat">
          <option value="">All Categories</option>
          <?php foreach ($categories as $cat): ?>
            <option value="<?= posText($cat) ?>"><?= posText($cat) ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="shelf-grid" id="shelf-grid">
        <?php foreach ($branchProducts as $item):
          $qty = (int) $item['stock_qty'];
          $sold = (int) $item['total_pos_sold'];
          $toNext = 10 - ($sold % 10);
          $price = (float) ($item['price'] ?? 0);
          $cat = (string) ($item['category_name'] ?? 'General');
          $isOut = $qty <= 0;
          $isLow = $qty > 0 && $qty <= 5;
        ?>
          <article class="item-card <?= $isOut ? 'sold-out' : '' ?>"
                   data-name="<?= posText(strtolower($item['product_name'])) ?>"
                   data-cat="<?= posText($cat) ?>">
            <div class="item-img">
              <?php if (!empty($item['product_photo'])): ?>
                <img src="label-photo.php?submission_id=<?= (int) $item['submission_id'] ?>&amp;type=product_photo" alt="<?= posText($item['product_name']) ?>">
              <?php else: ?>
                <span class="no-img">🛒</span>
              <?php endif; ?>

              <?php if ($isOut): ?>
                <span class="stock-pill pill-out">Out of Stock (0)</span>
              <?php elseif ($isLow): ?>
                <span class="stock-pill pill-low">Low Stock: <?= $qty ?></span>
              <?php else: ?>
                <span class="stock-pill pill-in">In Stock: <?= $qty ?></span>
              <?php endif; ?>
            </div>

            <div class="item-body">
              <span class="item-cat"><?= posText($cat) ?></span>
              <div class="item-name"><?= posText($item['product_name']) ?></div>
              <div class="milestone-bar">
                POS Sold: <strong><?= $sold ?></strong> · Next alert in <strong><?= $toNext ?></strong> unit(s)
              </div>
              <div class="item-price"><?= $item['price'] !== null ? 'Rs. ' . number_format($price, 2) : 'Price N/A' ?></div>
              <div class="item-actions">
                <?php if (!$isOut): ?>
                  <button type="button" class="btn btn-primary"
                          onclick="addToCart(<?= (int) $item['bp_id'] ?>, <?= htmlspecialchars(json_encode($item['product_name']), ENT_QUOTES, 'UTF-8') ?>, <?= $price ?>, <?= $qty ?>)">
                    + Add to Cart
                  </button>
                <?php else: ?>
                  <button type="button" class="btn btn-disabled" disabled>Out of Stock</button>
                <?php endif; ?>
              </div>
            </div>
          </article>
        <?php endforeach; ?>
      </div>
    </div>

    <aside class="cart-panel">
      <div class="cart-header">
        <h2>🧾 Checkout Basket</h2>
        <button type="button" onclick="clearCart()" style="background:none;border:0;color:#b33c3c;font-size:12px;font-weight:700;cursor:pointer">Clear</button>
      </div>
      <div id="cart-items" class="cart-items">
        <p style="color:var(--muted);font-size:14px;text-align:center;padding:24px 0">Your basket is empty.<br>Click <strong>+ Add to Cart</strong> on any item.</p>
      </div>
      <form method="post" id="checkout-form" class="cart-summary">
        <input type="hidden" name="token" value="<?= posText($_SESSION['pos_token']) ?>">
        <input type="hidden" name="branch_id" value="<?= (int) $selectedBranchId ?>">
        <input type="hidden" name="cart_payload" id="cart-payload" value="[]">
        <div class="total-line">
          <span>Total</span>
          <span id="cart-total">Rs. 0.00</span>
        </div>
        <button type="submit" name="complete_sale" value="1" id="checkout-btn" class="btn btn-primary" style="width:100%;padding:13px" disabled>
          Complete POS Checkout
        </button>
      </form>
    </aside>
  </div>

  <section class="audit-section">
    <h2 style="margin:0 0 6px;font-size:20px">POS Sales Audit Log</h2>
    <table class="table">
      <thead>
        <tr><th>Timestamp</th><th>Branch</th><th>Product</th><th>Sold</th><th>Remaining Stock</th></tr>
      </thead>
      <tbody>
        <?php foreach ($recentLogs as $log): ?>
          <tr>
            <td style="color:var(--muted)"><?= posText($log['sold_at']) ?></td>
            <td><?= posText($log['branch_name']) ?></td>
            <td><strong><?= posText($log['product_name']) ?></strong></td>
            <td style="color:#b33c3c;font-weight:700">-<?= (int) $log['qty_sold'] ?></td>
            <td style="color:#2f7d4a;font-weight:700"><?= (int) $log['remaining_qty'] ?> units</td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </section>
</main>

<script>
const cart = new Map();
function addToCart(bpId, name, price, maxStock) {
  const existing = cart.get(bpId);
  if (existing) {
    if (existing.qty >= maxStock) { alert('Maximum available shelf stock (' + maxStock + ') reached.'); return; }
    existing.qty++;
  } else {
    cart.set(bpId, { bp_id: bpId, name, price, qty: 1, max: maxStock });
  }
  renderCart();
}
function changeQty(bpId, delta) {
  const item = cart.get(bpId);
  if (!item) return;
  const next = item.qty + delta;
  if (next <= 0) cart.delete(bpId);
  else if (next <= item.max) item.qty = next;
  renderCart();
}
function clearCart() { cart.clear(); renderCart(); }
function renderCart() {
  const container = document.getElementById('cart-items');
  const totalEl = document.getElementById('cart-total');
  const btn = document.getElementById('checkout-btn');
  const payload = document.getElementById('cart-payload');
  if (cart.size === 0) {
    container.innerHTML = '<p style="color:var(--muted);font-size:14px;text-align:center;padding:24px 0">Your basket is empty.<br>Click <strong>+ Add to Cart</strong> on any item.</p>';
    totalEl.textContent = 'Rs. 0.00'; btn.disabled = true; payload.value = '[]'; return;
  }
  let html = '', total = 0; const list = [];
  cart.forEach(item => {
    const sub = item.price * item.qty; total += sub;
    list.push({ bp_id: item.bp_id, qty: item.qty });
    html += `<div class="cart-row"><div class="cart-row-info"><div class="cart-row-title">${item.name}</div><div class="cart-row-sub">Rs. ${item.price.toFixed(2)} × ${item.qty}</div></div><div class="qty-ctrl"><button type="button" class="qty-btn" onclick="changeQty(${item.bp_id}, -1)">−</button><span style="font-weight:700;font-size:13px">${item.qty}</span><button type="button" class="qty-btn" onclick="changeQty(${item.bp_id}, 1)">+</button></div></div>`;
  });
  container.innerHTML = html; totalEl.textContent = 'Rs. ' + total.toFixed(2); btn.disabled = false; payload.value = JSON.stringify(list);
}
const searchInput = document.getElementById('shelf-search'), catSelect = document.getElementById('shelf-cat');
function filterShelf() {
  const q = (searchInput?.value || '').trim().toLowerCase(), c = catSelect?.value || '';
  document.querySelectorAll('#shelf-grid .item-card').forEach(card => {
    card.style.display = (card.dataset.name.includes(q) && (!c || card.dataset.cat === c)) ? '' : 'none';
  });
}
searchInput?.addEventListener('input', filterShelf); catSelect?.addEventListener('change', filterShelf);
</script>
</body>
</html>