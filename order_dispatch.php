<?php
require_once 'includes/app.php';

$user = workspace_user($pdo, ['Staff']);
$branch_id = $user['branch_id'];
$employee_id = $user['employee_id'];
$message = '';
$error = '';

if (!isset($_SESSION['dispatch_cart'])) {
    $_SESSION['dispatch_cart'] = [];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'add_line') {
        $item_id  = (int)($_POST['item_id'] ?? 0);
        $quantity = (int)($_POST['quantity'] ?? 0);

        if ($item_id <= 0 || $quantity <= 0) {
            $error = "Please select an item and enter a quantity greater than 0.";
        } else {
            $stmt = $pdo->prepare("
                SELECT item_id, sku, name, unit_price, stock_on_hand
                FROM item
                WHERE item_id = ? AND branch_id = ?
            ");
            $stmt->execute([$item_id, $branch_id]);
            $item = $stmt->fetch();

            if (!$item) {
                $error = "Item not found in your branch.";
            } else {
                $already_in_cart = $_SESSION['dispatch_cart'][$item_id]['quantity'] ?? 0;
                $new_qty = $already_in_cart + $quantity;

                if ($new_qty > (int)$item['stock_on_hand']) {
                    $error = "Cannot add $quantity unit(s) of '{$item['name']}'. Only {$item['stock_on_hand']} in stock (already in draft: $already_in_cart).";
                } else {
                    $_SESSION['dispatch_cart'][$item_id] = [
                        'item_id'    => (int)$item['item_id'],
                        'sku'        => $item['sku'],
                        'name'       => $item['name'],
                        'unit_price' => (float)$item['unit_price'],
                        'quantity'   => $new_qty
                    ];
                    $message = "Added {$item['name']} (Total qty in draft: $new_qty).";
                }
            }
        }
    } elseif ($action === 'remove_line') {
        $item_id = (int)($_POST['item_id'] ?? 0);
        unset($_SESSION['dispatch_cart'][$item_id]);
        $message = "Item removed from draft order.";
    } elseif ($action === 'clear_cart') {
        $_SESSION['dispatch_cart'] = [];
        $message = "Draft order cleared.";
    } elseif ($action === 'confirm_dispatch') {
        $cart = $_SESSION['dispatch_cart'];

        if (empty($cart)) {
            $error = "Cannot confirm an empty dispatch order.";
        } else {
            for ($tx_attempt = 1; ; $tx_attempt++) {
            try {
                $pdo->beginTransaction();

                $checkStmt = $pdo->prepare("
                    SELECT item_id, name, unit_price, stock_on_hand
                    FROM item
                    WHERE item_id = ? AND branch_id = ?
                    FOR UPDATE
                ");

                $verified_lines = [];
                ksort($cart);
                foreach ($cart as $line) {
                    $checkStmt->execute([$line['item_id'], $branch_id]);
                    $dbItem = $checkStmt->fetch();

                    if (!$dbItem) {
                        throw new Exception("Item ID {$line['item_id']} not found in your branch.");
                    }
                    if ($line['quantity'] > (int)$dbItem['stock_on_hand']) {
                        throw new Exception("Insufficient stock for '{$dbItem['name']}'. Available: {$dbItem['stock_on_hand']}, Requested: {$line['quantity']}.");
                    }

                    $verified_lines[] = [
                        'item_id'            => (int)$dbItem['item_id'],
                        'quantity'           => (int)$line['quantity'],
                        'unit_price_at_sale' => (float)$dbItem['unit_price']
                    ];
                }

                $insDispatch = $pdo->prepare("INSERT INTO order_dispatch (employee_id) VALUES (?)");
                $insDispatch->execute([$employee_id]);
                $dispatch_id = (int)$pdo->lastInsertId();

                $insLine = $pdo->prepare("
                    INSERT INTO order_line (dispatch_id, line_no, item_id, quantity, unit_price_at_sale)
                    VALUES (?, ?, ?, ?, ?)
                ");
                $updStock = $pdo->prepare("
                    UPDATE item
                    SET stock_on_hand = stock_on_hand - ?
                    WHERE item_id = ? AND branch_id = ?
                ");
                $lowChk = $pdo->prepare("
                    SELECT sku, name, stock_on_hand, reorder_threshold
                    FROM item
                    WHERE item_id = ?
                ");

                $line_no = 1;
                foreach ($verified_lines as $vl) {
                    $insLine->execute([
                        $dispatch_id,
                        $line_no,
                        $vl['item_id'],
                        $vl['quantity'],
                        $vl['unit_price_at_sale']
                    ]);
                    $updStock->execute([
                        $vl['quantity'],
                        $vl['item_id'],
                        $branch_id
                    ]);

                    $lowChk->execute([$vl['item_id']]);
                    $afterItem = $lowChk->fetch();
                    if ($afterItem && (int)$afterItem['stock_on_hand'] <= (int)$afterItem['reorder_threshold']) {
                        log_activity($pdo, $branch_id, null, "LOW-STOCK ALERT: {$afterItem['name']} ({$afterItem['sku']}) dropped to {$afterItem['stock_on_hand']} (threshold: {$afterItem['reorder_threshold']}).");
                    }

                    $line_no++;
                }

                log_activity($pdo, $branch_id, $employee_id, "Confirmed Order Dispatch DSP-$dispatch_id (" . count($verified_lines) . " line(s)).");

                $pdo->commit();
                $_SESSION['dispatch_cart'] = [];
                $message = "Order Dispatch DSP-$dispatch_id confirmed! Stock updated.";
                break;
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $err_code = (int)($e->errorInfo[1] ?? 0);
                if (($err_code === 1213 || $err_code === 1205) && $tx_attempt < 3) { usleep(random_int(50000, 150000)); continue; }
                error_log('order_dispatch.php: ' . $e->getMessage());
                $error = "Dispatch failed because of a system error. Nothing was saved.";
                break;
            } catch (Exception $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $error = "Dispatch failed: " . $e->getMessage();
                break;
            }
        }
        }
    }
}

$stmt = $pdo->prepare("
    SELECT item_id, sku, name, unit_price, stock_on_hand
    FROM item
    WHERE branch_id = ? AND stock_on_hand > 0
    ORDER BY name ASC
");
$stmt->execute([$branch_id]);
$available_items = $stmt->fetchAll();

$stmt = $pdo->prepare("
    SELECT d.dispatch_id, d.dispatched_at,
           e.first_name, e.last_name, e.employee_id,
           COUNT(ol.line_no) AS item_count,
           SUM(ol.quantity) AS total_units,
           SUM(ol.quantity * ol.unit_price_at_sale) AS total_amount
    FROM order_dispatch d
    JOIN employee e ON d.employee_id = e.employee_id
    JOIN order_line ol ON d.dispatch_id = ol.dispatch_id
    WHERE e.branch_id = ?
    GROUP BY d.dispatch_id, d.dispatched_at, e.first_name, e.last_name, e.employee_id
    ORDER BY d.dispatched_at DESC, d.dispatch_id DESC
");
$stmt->execute([$branch_id]);
$dispatches = $stmt->fetchAll();

$draft_total = 0.0;
foreach ($_SESSION['dispatch_cart'] as $line) {
    $draft_total += $line['quantity'] * $line['unit_price'];
}

page_header('Order dispatch', ['switch' => false]);
?>
    

    <?php if ($message): ?>
        <p style="color: green;"><strong><?php echo htmlspecialchars($message); ?></strong></p>
    <?php endif; ?>
    <?php if ($error): ?>
        <p style="color: red;"><strong><?php echo htmlspecialchars($error); ?></strong></p>
    <?php endif; ?>

    <h3>Add Item to Dispatch Order</h3>
    <?php if (empty($available_items)): ?>
        <p>No items with available stock in this branch.</p>
    <?php else: ?>
        <form method="POST" action="<?php echo url('order_dispatch.php'); ?>">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action" value="add_line">
            <label>Item:
                <select name="item_id" required>
                    <?php foreach ($available_items as $it): ?>
                        <option value="<?php echo (int)$it['item_id']; ?>">
                            <?php echo htmlspecialchars($it['sku'] . ' - ' . $it['name'] . ' (Price: ' . number_format((float)$it['unit_price'], 2) . ' | In Stock: ' . $it['stock_on_hand'] . ')'); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>Quantity:
                <input type="number" name="quantity" min="1" placeholder="e.g. 2" required>
            </label>
            <button type="submit">Add to Order</button>
        </form>
    <?php endif; ?>
    <hr>

    <h3>Current Draft Order</h3>
    <?php if (empty($_SESSION['dispatch_cart'])): ?>
        <p>No items added to the draft order yet.</p>
    <?php else: ?>
        <table border="1" cellpadding="6" cellspacing="0">
            <tr>
                <th>SKU</th>
                <th>Item Name</th>
                <th>Unit Price</th>
                <th>Quantity</th>
                <th>Line Total</th>
                <th>Action</th>
            </tr>
            <?php foreach ($_SESSION['dispatch_cart'] as $line): ?>
                <tr>
                    <td><?php echo htmlspecialchars($line['sku']); ?></td>
                    <td><?php echo htmlspecialchars($line['name']); ?></td>
                    <td><?php echo number_format((float)$line['unit_price'], 2); ?></td>
                    <td><?php echo (int)$line['quantity']; ?></td>
                    <td><?php echo number_format($line['quantity'] * $line['unit_price'], 2); ?></td>
                    <td>
                        <form method="POST" action="<?php echo url('order_dispatch.php'); ?>" style="margin:0;">
                            <?php echo csrf_field(); ?>
                            <input type="hidden" name="action" value="remove_line">
                            <input type="hidden" name="item_id" value="<?php echo (int)$line['item_id']; ?>">
                            <button type="submit">Remove</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            <tr>
                <td colspan="4" align="right"><strong>Total Amount (Derived):</strong></td>
                <td colspan="2"><strong><?php echo number_format($draft_total, 2); ?></strong></td>
            </tr>
        </table>

        <p>
            <form method="POST" action="<?php echo url('order_dispatch.php'); ?>" style="display:inline;">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="confirm_dispatch">
                <button type="submit"><strong>Confirm Dispatch &amp; Deduct Stock</strong></button>
            </form>
            &nbsp;
            <form method="POST" action="<?php echo url('order_dispatch.php'); ?>" style="display:inline;">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="clear_cart">
                <button type="submit">Clear Draft</button>
            </form>
        </p>
    <?php endif; ?>
    <hr>

    <h3>Branch Dispatch History</h3>
    <table border="1" cellpadding="6" cellspacing="0">
        <tr>
            <th>Dispatch ID</th>
            <th>Registered By</th>
            <th>Items (Lines)</th>
            <th>Total Units</th>
            <th>Total Amount</th>
            <th>Dispatched At</th>
        </tr>
        <?php if (empty($dispatches)): ?>
            <tr><td colspan="6">No dispatches recorded for this branch yet.</td></tr>
        <?php else: ?>
            <?php foreach ($dispatches as $d): ?>
                <tr>
                    <td>DSP-<?php echo (int)$d['dispatch_id']; ?></td>
                    <td><?php echo htmlspecialchars($d['first_name'] . ' ' . $d['last_name'] . ' (' . $d['employee_id'] . ')'); ?></td>
                    <td><?php echo (int)$d['item_count']; ?></td>
                    <td><?php echo (int)$d['total_units']; ?></td>
                    <td><?php echo number_format((float)$d['total_amount'], 2); ?></td>
                    <td><?php echo htmlspecialchars($d['dispatched_at']); ?></td>
                </tr>
            <?php endforeach; ?>
        <?php endif; ?>
    </table>
<?php page_footer(); ?>
