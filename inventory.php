<?php
require_once 'includes/app.php';

$user = workspace_user($pdo, ['CEO', 'Manager', 'Staff']);
$role = $user['role'];
$branch_id = $user['branch_id'];
$message = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $role !== 'Staff') {
    $action = $_POST['action'] ?? '';

    if ($action === 'add_item') {
        $sku       = trim($_POST['sku'] ?? '');
        $name      = trim($_POST['name'] ?? '');
        $item_kind = trim($_POST['item_kind'] ?? 'Retail Product');
        $price     = (float)($_POST['unit_price'] ?? 0);
        $stock     = (int)($_POST['stock_on_hand'] ?? 0);
        $threshold = (int)($_POST['reorder_threshold'] ?? 0);

        if ($sku === '' || $name === '' || !in_array($item_kind, ['Retail Product', 'Room Booking', 'Raw Material'], true)) {
            $error = "Please enter a SKU, a name and a valid item kind.";
        } elseif ($stock < 0 || $threshold < 0 || $price < 0) {
            $error = "Price, stock, and reorder threshold cannot be negative.";
        } else {
            try {
                $stmt = $pdo->prepare("
                    INSERT INTO item (branch_id, sku, name, item_kind, unit_price, stock_on_hand, reorder_threshold)
                    VALUES (?, ?, ?, ?, ?, ?, ?)
                ");
                $stmt->execute([$branch_id, $sku, $name, $item_kind, $price, $stock, $threshold]);

                if ($stock <= $threshold) {
                    log_activity($pdo, $branch_id, $user['employee_id'], "LOW-STOCK ALERT: $name ($sku) added with stock $stock (threshold: $threshold).");
                }

                $message = "Item '$name' ($sku) added successfully.";
            } catch (PDOException $e) {
                error_log('inventory.php: ' . $e->getMessage());
                $error = "Error adding item (check if SKU is unique).";
            }
        }
    }
}

$stmt = $pdo->prepare("
    SELECT
        item_id,
        sku,
        name,
        item_kind,
        unit_price,
        stock_on_hand,
        reorder_threshold,
        (stock_on_hand <= reorder_threshold) AS is_low_stock
    FROM item
    WHERE branch_id = ?
    ORDER BY is_low_stock DESC, name ASC
");
$stmt->execute([$branch_id]);
$items = $stmt->fetchAll();

$low_stock_count = 0;
foreach ($items as $it) {
    if ($it['is_low_stock']) {
        $low_stock_count++;
    }
}

page_header('Inventory and low stock', ['switch' => true]);
?>
    

    <?php if ($message): ?>
        <p style="color: green;"><strong><?php echo htmlspecialchars($message); ?></strong></p>
    <?php endif; ?>
    <?php if ($error): ?>
        <p style="color: red;"><strong><?php echo htmlspecialchars($error); ?></strong></p>
    <?php endif; ?>

    <h3>Branch Inventory Summary</h3>
    <p>
        Total Items: <strong><?php echo count($items); ?></strong> |
        Low-Stock Alerts: <strong style="color: <?php echo $low_stock_count > 0 ? 'red' : 'green'; ?>;">
            <?php echo $low_stock_count; ?>
        </strong>
    </p>

    <?php if ($role !== 'Staff'): ?>
        <h3>Add New Item to Branch</h3>
        <form method="POST" action="<?php echo url('inventory.php'); ?>">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action" value="add_item">
            <input type="text" name="sku" placeholder="SKU (e.g. SKU-RET-104)" required>
            <input type="text" name="name" placeholder="Item Name" required>
            <select name="item_kind" required>
                <option value="Retail Product">Retail Product</option>
                <option value="Room Booking">Room Booking</option>
                <option value="Raw Material">Raw Material</option>
            </select>
            <input type="number" step="0.01" min="0" name="unit_price" placeholder="Unit Price" required>
            <input type="number" min="0" name="stock_on_hand" placeholder="Stock on Hand" required>
            <input type="number" min="0" name="reorder_threshold" placeholder="Reorder Threshold" required>
            <button type="submit">Add Item</button>
        </form>
        <hr>
    <?php endif; ?>

    <h3>All Branch Items</h3>
    <table border="1" cellpadding="6" cellspacing="0">
        <tr>
            <th>SKU</th>
            <th>Item Name</th>
            <th>Kind</th>
            <th>Unit Price</th>
            <th>Stock on Hand</th>
            <th>Reorder Threshold</th>
            <th>Status</th>
        </tr>
        <?php if (empty($items)): ?>
            <tr><td colspan="7">No items found for this branch.</td></tr>
        <?php else: ?>
            <?php foreach ($items as $it): ?>
                <tr>
                    <td><?php echo htmlspecialchars($it['sku']); ?></td>
                    <td><?php echo htmlspecialchars($it['name']); ?></td>
                    <td><?php echo htmlspecialchars($it['item_kind']); ?></td>
                    <td><?php echo number_format((float)$it['unit_price'], 2); ?></td>
                    <td><?php echo (int)$it['stock_on_hand']; ?></td>
                    <td><?php echo (int)$it['reorder_threshold']; ?></td>
                    <td>
                        <?php if ($it['is_low_stock']): ?>
                            <strong style="color: red;">LOW STOCK</strong>
                        <?php else: ?>
                            <span style="color: green;">OK</span>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
        <?php endif; ?>
    </table>
<?php page_footer(); ?>
