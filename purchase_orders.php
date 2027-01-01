<?php
require_once 'includes/app.php';

$user = workspace_user($pdo, ['CEO', 'Manager']);
$branch_id = $user['branch_id'];
$business_id = $user['business_id'];
$employee_id = $user['employee_id'];
$message = '';
$error = '';

$today       = $pdo->query("SELECT CURDATE()")->fetchColumn();
$default_eta = date('Y-m-d', strtotime($today . ' +7 days'));

// Each purchase order also opens a 'Pending Dispatch' shipment, so Staff can receive it later.
function create_po(PDO $pdo, array $item, int $supplier_id, int $branch_id, string $employee_id, int $qty, string $type, string $eta): void {
    $pdo->prepare("
        INSERT INTO purchase_order (item_id, supplier_id, issued_by, quantity, po_type)
        VALUES (?, ?, ?, ?, ?)
    ")->execute([$item['item_id'], $supplier_id, $employee_id, $qty, $type]);
    $po_id = (int)$pdo->lastInsertId();

    $pdo->prepare("
        INSERT INTO shipment (tracking_no, supplier_id, branch_id, item_id, description, quantity, eta)
        VALUES (?, ?, ?, ?, ?, ?, ?)
    ")->execute(["TRK-PO-$po_id", $supplier_id, $branch_id, $item['item_id'], "PO-$po_id: {$item['name']}", $qty, $eta]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $supplier_id = (int)($_POST['supplier_id'] ?? 0);
    $eta         = (string)($_POST['eta'] ?? '');
    $eta_date    = DateTime::createFromFormat('Y-m-d', $eta);

    // The supplier must belong to this business (form values can be edited in the browser).
    $own = $pdo->prepare("SELECT 1 FROM supplier WHERE supplier_id = ? AND business_id = ?");
    $own->execute([$supplier_id, $business_id]);

    if (!$own->fetch()) {
        $error = "Please select a valid supplier.";
    } elseif (!$eta_date || $eta_date->format('Y-m-d') !== $eta || $eta < $today) {
        $error = "Please choose an expected delivery date that is today or later.";
    } elseif ($action === 'single_po') {
        $item_id  = (int)($_POST['item_id'] ?? 0);
        $quantity = (int)($_POST['quantity'] ?? 0);

        if ($item_id <= 0 || $quantity <= 0) {
            $error = "Please select an item and enter a quantity greater than 0.";
        } else {
            $stmt = $pdo->prepare("SELECT item_id, name FROM item WHERE item_id = ? AND branch_id = ?");
            $stmt->execute([$item_id, $branch_id]);
            $item = $stmt->fetch();

            if (!$item) {
                $error = "Item not found in your branch.";
            } else {
                try {
                    $pdo->beginTransaction();
                    create_po($pdo, $item, $supplier_id, $branch_id, $employee_id, $quantity, 'single', $eta);
                    log_activity($pdo, $branch_id, $employee_id, "Issued SINGLE PO for {$item['name']} (qty: $quantity).");
                    $pdo->commit();
                    $message = "Single purchase order issued and shipment created.";
                } catch (PDOException $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    error_log('purchase_orders.php: ' . $e->getMessage());
                    $error = "Could not issue the purchase order. Nothing was saved.";
                }
            }
        }
    } elseif ($action === 'bulk_po') {
        $bulk_qty = (int)($_POST['bulk_quantity'] ?? 0);

        if ($bulk_qty <= 0) {
            $error = "Please enter a bulk reorder quantity greater than 0.";
        } else {
            try {
                $stmt = $pdo->prepare("
                    SELECT i.item_id, i.name
                    FROM item i
                    WHERE i.branch_id = ? AND i.stock_on_hand <= i.reorder_threshold
                      AND NOT EXISTS (SELECT 1 FROM shipment sh WHERE sh.item_id = i.item_id AND sh.status <> 'Received')
                ");
                $stmt->execute([$branch_id]);
                $low_items = $stmt->fetchAll();

                if (empty($low_items)) {
                    $error = "No low-stock items need ordering (any others already have a shipment on the way).";
                } else {
                    $pdo->beginTransaction();
                    foreach ($low_items as $li) {
                        create_po($pdo, $li, $supplier_id, $branch_id, $employee_id, $bulk_qty, 'bulk', $eta);
                    }
                    log_activity($pdo, $branch_id, $employee_id, "Issued BULK PO for " . count($low_items) . " low-stock item(s) (qty $bulk_qty each).");
                    $pdo->commit();
                    $message = "Bulk purchase order issued for " . count($low_items) . " low-stock item(s).";
                }
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('purchase_orders.php: ' . $e->getMessage());
                $error = "Could not issue the bulk order. Nothing was saved.";
            }
        }
    }
}

$stmt = $pdo->prepare("
    SELECT item_id, sku, name, stock_on_hand, reorder_threshold,
           (stock_on_hand <= reorder_threshold) AS is_low_stock
    FROM item
    WHERE branch_id = ?
    ORDER BY is_low_stock DESC, name ASC
");
$stmt->execute([$branch_id]);
$items = $stmt->fetchAll();

$stmt = $pdo->prepare("SELECT supplier_id, name FROM supplier WHERE business_id = ? ORDER BY name ASC");
$stmt->execute([$business_id]);
$suppliers = $stmt->fetchAll();

$stmt = $pdo->prepare("
    SELECT po.po_id, po.quantity, po.po_type, po.issued_at,
           i.sku, i.name AS item_name,
           s.name AS supplier_name,
           e.first_name, e.last_name, e.employee_id
    FROM purchase_order po
    JOIN item i ON po.item_id = i.item_id
    JOIN supplier s ON po.supplier_id = s.supplier_id
    JOIN employee e ON po.issued_by = e.employee_id
    WHERE i.branch_id = ?
    ORDER BY po.issued_at DESC, po.po_id DESC
");
$stmt->execute([$branch_id]);
$orders = $stmt->fetchAll();

$low_stock_count = 0;
foreach ($items as $it) {
    if ($it['is_low_stock']) {
        $low_stock_count++;
    }
}

page_header('Purchase orders', ['switch' => true]);
?>
    

    <?php if ($message): ?>
        <p style="color: green;"><strong><?php echo htmlspecialchars($message); ?></strong></p>
    <?php endif; ?>
    <?php if ($error): ?>
        <p style="color: red;"><strong><?php echo htmlspecialchars($error); ?></strong></p>
    <?php endif; ?>

    <h3>Issue Single Purchase Order</h3>
    <form method="POST" action="<?php echo url('purchase_orders.php'); ?>">
        <?php echo csrf_field(); ?>
        <input type="hidden" name="action" value="single_po">
        <label>Item:
            <select name="item_id" required>
                <?php foreach ($items as $it): ?>
                    <option value="<?php echo (int)$it['item_id']; ?>">
                        <?php echo htmlspecialchars($it['sku'] . ' - ' . $it['name'] . ' (Stock: ' . $it['stock_on_hand'] . ')'); ?>
                        <?php echo $it['is_low_stock'] ? ' [LOW]' : ''; ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </label>
        <label>Supplier:
            <select name="supplier_id" required>
                <?php foreach ($suppliers as $sup): ?>
                    <option value="<?php echo (int)$sup['supplier_id']; ?>">
                        <?php echo htmlspecialchars($sup['name']); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </label>
        <label>Quantity:
            <input type="number" name="quantity" min="1" placeholder="e.g. 20" required>
        </label>
        <label>Expected Delivery:
            <input type="date" name="eta" min="<?php echo $today; ?>" value="<?php echo $default_eta; ?>" required>
        </label>
        <button type="submit">Issue Single PO</button>
    </form>
    <hr>

    <h3>Issue Bulk Purchase Order (All Low-Stock Items: <?php echo $low_stock_count; ?>)</h3>
    <form method="POST" action="<?php echo url('purchase_orders.php'); ?>">
        <?php echo csrf_field(); ?>
        <input type="hidden" name="action" value="bulk_po">
        <label>Supplier:
            <select name="supplier_id" required>
                <?php foreach ($suppliers as $sup): ?>
                    <option value="<?php echo (int)$sup['supplier_id']; ?>">
                        <?php echo htmlspecialchars($sup['name']); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </label>
        <label>Quantity per Item:
            <input type="number" name="bulk_quantity" min="1" value="25" required>
        </label>
        <label>Expected Delivery:
            <input type="date" name="eta" min="<?php echo $today; ?>" value="<?php echo $default_eta; ?>" required>
        </label>
        <button type="submit" <?php echo $low_stock_count === 0 ? 'disabled' : ''; ?>>
            Order All Low-Stock Items
        </button>
    </form>
    <hr>

    <h3>Purchase Order History</h3>
    <table border="1" cellpadding="6" cellspacing="0">
        <tr>
            <th>PO ID</th>
            <th>Type</th>
            <th>Item (SKU)</th>
            <th>Supplier</th>
            <th>Quantity</th>
            <th>Issued By</th>
            <th>Issued At</th>
        </tr>
        <?php if (empty($orders)): ?>
            <tr><td colspan="7">No purchase orders issued for this branch yet.</td></tr>
        <?php else: ?>
            <?php foreach ($orders as $po): ?>
                <tr>
                    <td>PO-<?php echo (int)$po['po_id']; ?></td>
                    <td><?php echo strtoupper(htmlspecialchars($po['po_type'])); ?></td>
                    <td><?php echo htmlspecialchars($po['item_name'] . ' (' . $po['sku'] . ')'); ?></td>
                    <td><?php echo htmlspecialchars($po['supplier_name']); ?></td>
                    <td><?php echo (int)$po['quantity']; ?></td>
                    <td><?php echo htmlspecialchars($po['first_name'] . ' ' . $po['last_name'] . ' (' . $po['employee_id'] . ')'); ?></td>
                    <td><?php echo htmlspecialchars($po['issued_at']); ?></td>
                </tr>
            <?php endforeach; ?>
        <?php endif; ?>
    </table>
<?php page_footer(); ?>
