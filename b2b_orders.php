<?php
require_once 'includes/app.php';
$user = workspace_user($pdo, ['CEO', 'Manager']);
$business_id = (int)$user['business_id'];
$branch_id = (int)$user['branch_id'];
$employee_id = $user['employee_id'];
$msg = ''; $err = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'place_b2b_order') {
        $item_id = (int)($_POST['item_id'] ?? 0);
        $supplier_biz_id = (int)($_POST['supplier_business_id'] ?? 0);
        $qty = (int)($_POST['quantity'] ?? 0);
        $eta = trim($_POST['eta'] ?? date('Y-m-d', strtotime('+7 days')));
        $notes = trim($_POST['notes'] ?? '');

        $it_st = $pdo->prepare("SELECT item_id, sku, name FROM item WHERE item_id = ? AND branch_id = ?");
        $it_st->execute([$item_id, $branch_id]);
        $item = $it_st->fetch();

        if (!$item || $supplier_biz_id <= 0 || $supplier_biz_id === $business_id || $qty <= 0) {
            $err = 'Select a valid product, another supplier business, and quantity > 0.';
        } else {
            $pdo->prepare("INSERT INTO b2b_order (buyer_business_id, buyer_branch_id, item_id, sku, item_name, supplier_business_id, quantity, eta, issued_by, notes)
                           VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute([$business_id, $branch_id, $item['item_id'], $item['sku'], $item['name'], $supplier_biz_id, $qty, $eta, $employee_id, $notes]);
            log_activity($pdo, $branch_id, $employee_id, "Placed B2B order for {$item['name']} ({$item['sku']}) qty $qty to Supplier Business #$supplier_biz_id.");
            $msg = "Order placed! Awaiting confirmation from Supplier Business #$supplier_biz_id.";
        }
    }

    if ($action === 'supplier_respond') {
        $oid = (int)($_POST['b2b_order_id'] ?? 0);
        $decision = ($_POST['decision'] ?? '') === 'confirm' ? 'confirm' : 'reject';

        try {
            $pdo->beginTransaction();
            $st = $pdo->prepare("SELECT * FROM b2b_order WHERE b2b_order_id = ? AND supplier_business_id = ? FOR UPDATE");
            $st->execute([$oid, $business_id]);
            $order = $st->fetch();

            if (!$order || $order['status'] !== 'Pending Supplier Confirmation') {
                $pdo->rollBack();
                $err = 'Order not found or already processed.';
            } elseif ($decision === 'reject') {
                $pdo->prepare("UPDATE b2b_order SET status = 'Rejected', confirmed_by = ? WHERE b2b_order_id = ?")
                    ->execute([$employee_id, $oid]);
                $pdo->commit();
                $msg = "Order #$oid rejected.";
            } else {
                // Ensure buyer has a supplier record pointing to this supplier_business_id
                $sup_st = $pdo->prepare("SELECT supplier_id FROM supplier WHERE business_id = ? AND supplier_business_id = ? LIMIT 1");
                $sup_st->execute([$order['buyer_business_id'], $business_id]);
                $sup_id = $sup_st->fetchColumn();
                if (!$sup_id) {
                    $binfo = $pdo->prepare("SELECT name, contact, location FROM business WHERE business_id = ?");
                    $binfo->execute([$business_id]);
                    $bi = $binfo->fetch();
                    $pdo->prepare("INSERT IGNORE INTO supplier (business_id, supplier_business_id, name, contact, address) VALUES (?, ?, ?, ?, ?)")
                        ->execute([$order['buyer_business_id'], $business_id, $bi['name'], $bi['contact'], $bi['location']]);
                    $sup_id = (int)$pdo->lastInsertId();
                    if (!$sup_id) {
                        $sup_st = $pdo->prepare("SELECT supplier_id FROM supplier WHERE business_id = ? AND name = ? LIMIT 1");
                        $sup_st->execute([$order['buyer_business_id'], $bi['name']]);
                        $sup_id = (int)$sup_st->fetchColumn();
                    }
                }
                $trk = "TRK-B2B-$oid";
                $pdo->prepare("INSERT INTO shipment (tracking_no, supplier_id, branch_id, item_id, description, quantity, status, eta)
                               VALUES (?, ?, ?, ?, ?, ?, 'Pending Dispatch', ?)")
                    ->execute([$trk, $sup_id, $order['buyer_branch_id'], $order['item_id'], "B2B-$oid: {$order['item_name']}", $order['quantity'], $order['eta']]);
                $pdo->prepare("UPDATE b2b_order SET status = 'Confirmed by Supplier', tracking_no = ?, confirmed_by = ? WHERE b2b_order_id = ?")
                    ->execute([$trk, $employee_id, $oid]);
                log_activity($pdo, (int)$order['buyer_branch_id'], $employee_id, "Supplier confirmed B2B order #$oid. Shipment $trk created (Pending Dispatch).");
                $pdo->commit();
                $msg = "Order #$oid confirmed! Shipment $trk created for the buyer's branch.";
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $err = 'Could not process order confirmation: ' . $e->getMessage();
        }
    }

    if ($action === 'mark_b2b_transit') {
        $oid = (int)($_POST['b2b_order_id'] ?? 0);
        $pdo->beginTransaction();
        $st = $pdo->prepare("SELECT tracking_no, buyer_branch_id FROM b2b_order WHERE b2b_order_id = ? AND supplier_business_id = ? AND status = 'Confirmed by Supplier' FOR UPDATE");
        $st->execute([$oid, $business_id]);
        if ($row = $st->fetch()) {
            $pdo->prepare("UPDATE b2b_order SET status = 'In-Transit' WHERE b2b_order_id = ?")->execute([$oid]);
            if ($row['tracking_no']) {
                $pdo->prepare("UPDATE shipment SET status = 'In-Transit' WHERE tracking_no = ?")->execute([$row['tracking_no']]);
            }
            $pdo->commit();
            $msg = "Order #$oid marked In-Transit.";
        } else {
            $pdo->rollBack();
            $err = 'Order not ready to mark In-Transit.';
        }
    }
}

// Products in this branch (select first by Name or SKU)
$items_st = $pdo->prepare("SELECT item_id, sku, name, stock_on_hand, reorder_threshold FROM item WHERE branch_id = ? ORDER BY name");
$items_st->execute([$branch_id]);
$branch_items = $items_st->fetchAll();

// Supplier businesses (excluding self)
$sup_biz_st = $pdo->prepare("SELECT business_id, name, business_type, contact, location FROM business WHERE business_role IN ('Supplier', 'Both') AND business_id <> ? ORDER BY name");
$sup_biz_st->execute([$business_id]);
$supplier_businesses = $sup_biz_st->fetchAll();

// Outgoing orders placed by this business
$out_st = $pdo->prepare("SELECT o.*, b.name AS supplier_name, br.branch_name FROM b2b_order o JOIN business b ON b.business_id = o.supplier_business_id JOIN branch br ON br.branch_id = o.buyer_branch_id WHERE o.buyer_business_id = ? ORDER BY o.b2b_order_id DESC");
$out_st->execute([$business_id]);
$outgoing = $out_st->fetchAll();

// Incoming orders received by this business as a supplier
$in_st = $pdo->prepare("SELECT o.*, b.name AS buyer_name, br.branch_name FROM b2b_order o JOIN business b ON b.business_id = o.buyer_business_id JOIN branch br ON br.branch_id = o.buyer_branch_id WHERE o.supplier_business_id = ? ORDER BY o.b2b_order_id DESC");
$in_st->execute([$business_id]);
$incoming = $in_st->fetchAll();

page_header('B2B Inventory Orders & Supplier Confirmation', ['switch' => true]);
?>
<?php if ($msg): ?><p class="notice ok"><?php echo h($msg); ?></p><?php endif; ?>
<?php if ($err): ?><p class="notice err"><?php echo h($err); ?></p><?php endif; ?>

<h2>1. Order Inventory (Choose Product by Name or SKU → Select Possible Supplier)</h2>
<form method="POST" class="card-form">
    <?php echo csrf_field(); ?>
    <input type="hidden" name="action" value="place_b2b_order">
    <input type="text" id="prodFilter" placeholder="Filter product by Name or SKU..." oninput="filterProducts()" style="min-width:220px;">
    <select name="item_id" id="itemSelect" required>
        <option value="">Select Product (Name / SKU)...</option>
        <?php foreach ($branch_items as $it): ?>
            <option value="<?php echo (int)$it['item_id']; ?>" data-search="<?php echo h(strtolower($it['sku'].' '.$it['name'])); ?>">
                <?php echo h($it['sku'].' — '.$it['name'].' (Stock: '.$it['stock_on_hand'].')'); ?>
            </option>
        <?php endforeach; ?>
    </select>
    <select name="supplier_business_id" required>
        <option value="">Select Possible Supplier (Business ID)...</option>
        <?php foreach ($supplier_businesses as $sb): ?>
            <option value="<?php echo (int)$sb['business_id']; ?>">
                <?php echo h('#'.$sb['business_id'].' — '.$sb['name'].' ('.$sb['business_type'].' | '.$sb['contact'].')'); ?>
            </option>
        <?php endforeach; ?>
    </select>
    <input type="number" name="quantity" min="1" placeholder="Quantity" required style="width:110px;">
    <input type="date" name="eta" value="<?php echo date('Y-m-d', strtotime('+7 days')); ?>" required>
    <input type="text" name="notes" placeholder="Optional note">
    <button type="submit">Confirm & Send Order to Supplier</button>
</form>

<script>
function filterProducts() {
    const q = document.getElementById('prodFilter').value.toLowerCase().trim();
    const sel = document.getElementById('itemSelect');
    for (const opt of sel.options) {
        if (!opt.value) continue;
        opt.hidden = q !== '' && !opt.dataset.search.includes(q);
    }
}
</script>

<h2>2. Incoming Orders (As Supplier — Confirm to Dispatch)</h2>
<table>
    <tr><th>Order</th><th>Buyer Business</th><th>Product (SKU)</th><th>Qty</th><th>ETA</th><th>Status</th><th>Action</th></tr>
    <?php if (!$incoming): ?><tr><td colspan="7">No incoming B2B orders for your business.</td></tr><?php endif; ?>
    <?php foreach ($incoming as $o): ?>
        <tr>
            <td>B2B-<?php echo (int)$o['b2b_order_id']; ?></td>
            <td><?php echo h($o['buyer_name'].' / '.$o['branch_name']); ?></td>
            <td><?php echo h($o['item_name'].' ('.$o['sku'].')'); ?></td>
            <td><?php echo (int)$o['quantity']; ?></td>
            <td><?php echo h($o['eta']); ?></td>
            <td><?php echo h($o['status']); ?><?php if ($o['tracking_no']): ?><br><small><?php echo h($o['tracking_no']); ?></small><?php endif; ?></td>
            <td>
                <?php if ($o['status'] === 'Pending Supplier Confirmation'): ?>
                    <form method="POST" style="display:inline;">
                        <?php echo csrf_field(); ?>
                        <input type="hidden" name="action" value="supplier_respond">
                        <input type="hidden" name="b2b_order_id" value="<?php echo (int)$o['b2b_order_id']; ?>">
                        <button type="submit" name="decision" value="confirm">Confirm Order</button>
                        <button type="submit" name="decision" value="reject">Reject</button>
                    </form>
                <?php elseif ($o['status'] === 'Confirmed by Supplier'): ?>
                    <form method="POST" style="display:inline;">
                        <?php echo csrf_field(); ?>
                        <input type="hidden" name="action" value="mark_b2b_transit">
                        <input type="hidden" name="b2b_order_id" value="<?php echo (int)$o['b2b_order_id']; ?>">
                        <button type="submit">Mark In-Transit</button>
                    </form>
                <?php else: ?>—<?php endif; ?>
            </td>
        </tr>
    <?php endforeach; ?>
</table>

<h2>3. Outgoing Orders (Placed by Your Business)</h2>
<table>
    <tr><th>Order</th><th>Branch</th><th>Supplier</th><th>Product (SKU)</th><th>Qty</th><th>ETA</th><th>Status</th><th>Tracking</th></tr>
    <?php if (!$outgoing): ?><tr><td colspan="8">No outgoing B2B orders yet.</td></tr><?php endif; ?>
    <?php foreach ($outgoing as $o): ?>
        <tr>
            <td>B2B-<?php echo (int)$o['b2b_order_id']; ?></td>
            <td><?php echo h($o['branch_name']); ?></td>
            <td><?php echo h('#'.$o['supplier_business_id'].' '.$o['supplier_name']); ?></td>
            <td><?php echo h($o['item_name'].' ('.$o['sku'].')'); ?></td>
            <td><?php echo (int)$o['quantity']; ?></td>
            <td><?php echo h($o['eta']); ?></td>
            <td><?php echo h($o['status']); ?></td>
            <td><?php echo h($o['tracking_no'] ?: 'Pending Supplier'); ?></td>
        </tr>
    <?php endforeach; ?>
</table>
<?php page_footer(); ?>
