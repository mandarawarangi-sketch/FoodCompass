<?php
require_once __DIR__ . '/../config/db.php';
$retailer_id = require_retailer_login(); require_retail_post();
$branch_id = (int) ($_GET['branch_id'] ?? 0);
$branch = branch_owned_by($conn, $branch_id, $retailer_id);
if (!$branch) { http_response_code(404); exit('Branch not found.'); }
$err = ''; $ok = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['dismiss_notif'])) {
        $nid = (int) $_POST['dismiss_notif'];
        $stmt = $conn->prepare('UPDATE retailer_notifications SET is_read = 1 WHERE id = ? AND branch_id = ?');
        $stmt->bind_param('ii', $nid, $branch_id);
        $stmt->execute();
        $ok = 'Notification marked as acknowledged.';
    } else {
        $stock = (string) ($_POST['stock_status'] ?? 'unknown');
        $priceText = (string) ($_POST['price'] ?? '');
        $price = $priceText === '' ? null : (float) $priceText;
        $qty = max(0, (int) ($_POST['stock_qty'] ?? 0));

        if ($qty === 0 && $stock === 'available') {
            $stock = 'out_of_stock';
        } elseif ($qty > 0 && $stock === 'out_of_stock') {
            $stock = 'available';
        }

        if ((isset($_POST['add_product']) || isset($_POST['update_id'])) &&
            (!in_array($stock, ['available','out_of_stock','unknown'], true) ||
             ($priceText !== '' && (!is_numeric($priceText) || $price < 0 || $price > 99999999.99)))) {
            $err = 'Enter a valid availability, stock quantity, and non-negative price.';
        } elseif (isset($_POST['add_product'])) {
            $product_id = (int) ($_POST['product_id'] ?? 0);
            $check = $conn->prepare("SELECT p.id FROM products p WHERE p.id = ? AND p.deleted_at IS NULL AND EXISTS
                (SELECT 1 FROM product_submissions s WHERE s.product_id = p.id AND s.review_status = 'approved')");
            $check->bind_param('i', $product_id); $check->execute();
            if (!$check->get_result()->fetch_assoc()) {
                $err = 'Choose an approved, active product.';
            } else {
                $stmt = $conn->prepare('INSERT INTO branch_products (branch_id, product_id, price, stock_status, stock_qty)
                    VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE price = VALUES(price), stock_status = VALUES(stock_status), stock_qty = VALUES(stock_qty), last_reported_at = NOW()');
                $stmt->bind_param('iidsi', $branch_id, $product_id, $price, $stock, $qty);
                $stmt->execute(); $ok = 'Product added & stock initialized for this branch.';
            }
        } elseif (isset($_POST['update_id']) && !$err) {
            $id = (int) $_POST['update_id'];
            $stmt = $conn->prepare('UPDATE branch_products SET price = ?, stock_status = ?, stock_qty = ?, last_reported_at = NOW() WHERE id = ? AND branch_id = ?');
            $stmt->bind_param('dsiii', $price, $stock, $qty, $id, $branch_id);
            $stmt->execute(); $ok = 'Stock quantity & availability manually updated by Retailer.';
        } elseif (isset($_POST['delete_id'])) {
            $id = (int) $_POST['delete_id'];
            $stmt = $conn->prepare('DELETE FROM branch_products WHERE id = ? AND branch_id = ?');
            $stmt->bind_param('ii', $id, $branch_id);
            $stmt->execute(); $ok = 'Product removed from this branch.';
        }
    }
}

// නොකියවූ POS Milestone Notifications ලබා ගැනීම
$nStmt = $conn->prepare("SELECT id, title, message, created_at FROM retailer_notifications WHERE branch_id = ? AND is_read = 0 ORDER BY id DESC LIMIT 10");
$nStmt->bind_param('i', $branch_id); $nStmt->execute();
$notifications = $nStmt->get_result();

$approvedName = "SELECT s.name FROM product_submissions s WHERE s.product_id = p.id
    AND s.review_status = 'approved' ORDER BY s.id DESC LIMIT 1";
$stmt = $conn->prepare("SELECT bp.id, bp.price, bp.stock_status, bp.stock_qty, bp.total_pos_sold, bp.last_reported_at,
    p.id AS product_id, ($approvedName) AS product_name
    FROM branch_products bp JOIN products p ON p.id = bp.product_id
    WHERE bp.branch_id = ? AND p.deleted_at IS NULL AND EXISTS
    (SELECT 1 FROM product_submissions x WHERE x.product_id = p.id AND x.review_status = 'approved')
    ORDER BY bp.last_reported_at DESC");
$stmt->bind_param('i', $branch_id); $stmt->execute(); $listed = $stmt->get_result();

$stmt = $conn->prepare("SELECT p.id, ($approvedName) AS name FROM products p
    WHERE p.deleted_at IS NULL AND EXISTS
    (SELECT 1 FROM product_submissions x WHERE x.product_id = p.id AND x.review_status = 'approved')
    AND NOT EXISTS (SELECT 1 FROM branch_products bp WHERE bp.branch_id = ? AND bp.product_id = p.id)
    ORDER BY name");
$stmt->bind_param('i', $branch_id); $stmt->execute(); $available_products = $stmt->get_result();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Manage Stock & POS Alerts | <?php echo htmlspecialchars($branch['branch_name']); ?> | FoodCompass</title>
<link rel="stylesheet" href="assets/retailer.css">
</head>
<body>
<nav>
    <div class="logo">FoodCompass</div>
    <div>
        <a href="../index.html">Home</a>
        <a href="../products.php">Products</a>
        <a href="../dummy-shop.php?branch_id=<?php echo $branch_id; ?>">Partner Store (POS)</a>
        <a class="active" href="retailer_dashboard.php">My branches</a>
        <a href="requests.php">Requests</a>
    </div>
</nav>
<div class="container">
    <div class="header">
        <div>
            <h1><?php echo htmlspecialchars($branch['branch_name']); ?></h1>
            <p><?php echo htmlspecialchars($branch['area']); ?> · <span class="status-<?php echo $branch['status']; ?>"><?php echo ucfirst($branch['status']); ?></span></p>
        </div>
        <a class="btn btn-outline" href="retailer_dashboard.php">← All branches</a>
    </div>

    <?php if ($err): ?><p class="err"><?php echo htmlspecialchars($err); ?></p><?php endif; ?>
    <?php if ($ok): ?><p class="ok"><?php echo htmlspecialchars($ok); ?></p><?php endif; ?>

    <!-- Retailer POS Milestone Notifications (Every 10 Units Sold) -->
    <?php if ($notifications->num_rows > 0): ?>
    <div class="section" style="border-left:5px solid #d97706;background:#fffbeb">
        <h2 style="color:#92400e">🔔 POS Stock Alerts (Triggered Every 10 Units Sold)</h2>
        <p class="muted" style="margin-top:-10px;margin-bottom:14px">Your store POS reached a 10-unit sales milestone. Review and update your live shelf stock below.</p>
        <?php while ($n = $notifications->fetch_assoc()): ?>
            <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;padding:12px;background:#fff;border:1px solid #fde68a;border-radius:10px;margin-bottom:10px">
                <div>
                    <strong style="color:#78350f"><?php echo htmlspecialchars($n['title']); ?></strong>
                    <div style="font-size:13px;color:#57534e;margin-top:3px"><?php echo htmlspecialchars($n['message']); ?></div>
                    <div class="muted" style="font-size:11px;margin-top:4px"><?php echo htmlspecialchars($n['created_at']); ?></div>
                </div>
                <form method="post">
                    <input type="hidden" name="retail_token" value="<?php echo retail_form_token(); ?>">
                    <input type="hidden" name="dismiss_notif" value="<?php echo (int)$n['id']; ?>">
                    <button class="btn btn-outline btn-sm" type="submit">Acknowledge</button>
                </form>
            </div>
        <?php endwhile; ?>
    </div>
    <?php endif; ?>

    <div class="section">
        <h2>List a product at this branch</h2>
        <?php if ($available_products->num_rows > 0): ?>
        <form class="inline" method="post"><input type="hidden" name="retail_token" value="<?php echo retail_form_token(); ?>">
            <div class="f"><label for="product_id">Product</label>
                <select id="product_id" name="product_id" required>
                    <option value="">Choose…</option>
                    <?php while ($p = $available_products->fetch_assoc()): ?>
                        <option value="<?php echo (int)$p['id']; ?>"><?php echo htmlspecialchars($p['name']); ?></option>
                    <?php endwhile; ?>
                </select>
            </div>
            <div class="f"><label for="price">Price (Rs.)</label><input id="price" name="price" type="number" step="0.01" min="0"></div>
            <div class="f"><label for="stock_qty">Initial Stock Qty</label><input id="stock_qty" name="stock_qty" type="number" min="0" value="25" style="width:90px"></div>
            <div class="f"><label for="stock_status">Availability</label>
                <select id="stock_status" name="stock_status">
                    <option value="available" selected>Available</option>
                    <option value="out_of_stock">Out of stock</option>
                    <option value="unknown">Unknown</option>
                </select>
            </div>
            <button class="btn" type="submit" name="add_product" value="1">Add to this branch</button>
        </form>
        <?php else: ?>
            <p class="empty">Every approved product is already listed at this branch.</p>
        <?php endif; ?>
    </div>

    <div class="section">
        <h2>Retailer Inventory Control (Edit Stock, Price & Availability)</h2>
        <p class="muted" style="margin-top:-12px;margin-bottom:16px">You have full control to override POS stock quantities, restock shelves, or change public availability status at any time.</p>
        <table>
            <thead><tr><th>Product</th><th>Price</th><th>Current Stock Qty</th><th>POS Sold</th><th>Public Status</th><th>Last updated</th><th>Actions</th></tr></thead>
            <tbody>
            <?php if ($listed->num_rows > 0): while ($row = $listed->fetch_assoc()): ?>
                <tr>
                    <td><strong><?php echo htmlspecialchars($row['product_name']); ?></strong>
                        <form id="update-<?php echo (int)$row['id']; ?>" method="post">
                          <input type="hidden" name="retail_token" value="<?php echo retail_form_token(); ?>">
                          <input type="hidden" name="update_id" value="<?php echo (int)$row['id']; ?>">
                        </form>
                    </td>
                    <td>
                        Rs. <input form="update-<?php echo (int)$row['id']; ?>" name="price" type="number" step="0.01" min="0" style="width:85px"
                            value="<?php echo $row['price'] !== null ? htmlspecialchars($row['price']) : ''; ?>">
                    </td>
                    <td>
                        <input form="update-<?php echo (int)$row['id']; ?>" name="stock_qty" type="number" min="0" style="width:80px;font-weight:700"
                            value="<?php echo (int)$row['stock_qty']; ?>">
                    </td>
                    <td class="muted"><?php echo (int)$row['total_pos_sold']; ?> units</td>
                    <td>
                        <select form="update-<?php echo (int)$row['id']; ?>" name="stock_status" class="stock">
                            <?php foreach (['available' => 'Available', 'out_of_stock' => 'Out of stock', 'unknown' => 'Unknown'] as $val => $label): ?>
                                <option value="<?php echo $val; ?>" <?php echo $row['stock_status'] === $val ? 'selected' : ''; ?>><?php echo $label; ?></option>
                            <?php endforeach; ?>
                        </select>
                    </td>
                    <td class="muted"><?php echo htmlspecialchars($row['last_reported_at']); ?></td>
                    <td>
                        <button form="update-<?php echo (int)$row['id']; ?>" class="btn btn-sm" type="submit">Save Changes</button>
                        <form method="post" onsubmit="return confirm('Remove this product from this branch?');" style="display:inline">
                            <input type="hidden" name="retail_token" value="<?php echo retail_form_token(); ?>"><input type="hidden" name="delete_id" value="<?php echo (int)$row['id']; ?>">
                            <button class="btn btn-outline btn-sm" type="submit">Remove</button>
                        </form>
                    </td>
                </tr>
            <?php endwhile; else: ?>
                <tr><td colspan="7" class="empty">No products listed at this branch yet.</td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
<footer>© 2026 FoodCompass. All rights reserved.</footer>
</body>
</html>