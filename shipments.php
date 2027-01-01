<?php
require_once 'includes/app.php';

$user = workspace_user($pdo, ['CEO', 'Manager', 'Staff']);
$role = $user['role'];
$branch_id = $user['branch_id'];
$employee_id = $user['employee_id'];
$message = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $role === 'Staff') {
    $action = $_POST['action'] ?? '';

    if ($action === 'mark_in_transit') {
        $tracking_no = trim($_POST['tracking_no'] ?? '');
        $upd = $pdo->prepare("UPDATE shipment SET status = 'In-Transit' WHERE tracking_no = ? AND branch_id = ? AND status = 'Pending Dispatch'");
        $upd->execute([$tracking_no, $branch_id]);
        if ($upd->rowCount() > 0) {
            log_activity($pdo, $branch_id, $employee_id, "Marked shipment $tracking_no as In-Transit.");
            $message = "Shipment '$tracking_no' is now In-Transit.";
        }
    } elseif ($action === 'confirm_receipt') {
        $tracking_no = trim($_POST['tracking_no'] ?? '');

        try {
            $pdo->beginTransaction();

            $stmt = $pdo->prepare("
                SELECT tracking_no, item_id, quantity, status
                FROM shipment
                WHERE tracking_no = ? AND branch_id = ?
                FOR UPDATE
            ");
            $stmt->execute([$tracking_no, $branch_id]);
            $shipment = $stmt->fetch();

            if (!$shipment) {
                $pdo->rollBack();
                $error = "Shipment not found for your branch.";
            } elseif ($shipment['status'] === 'Received') {
                $pdo->rollBack();
                $error = "Shipment '$tracking_no' has already been confirmed.";
            } else {
                $upd = $pdo->prepare("
                    UPDATE shipment
                    SET status = 'Received', received_by = ?, received_at = CURDATE()
                    WHERE tracking_no = ?
                ");
                $upd->execute([$employee_id, $tracking_no]);

                if ($shipment['item_id'] !== null) {
                    $stockUpd = $pdo->prepare("
                        UPDATE item
                        SET stock_on_hand = stock_on_hand + ?
                        WHERE item_id = ? AND branch_id = ?
                    ");
                    $stockUpd->execute([(int)$shipment['quantity'], (int)$shipment['item_id'], $branch_id]);
                    $message = "Shipment '$tracking_no' confirmed. Added {$shipment['quantity']} unit(s) to branch stock.";
                } else {
                    $message = "Shipment '$tracking_no' confirmed (untracked item — no stock changed).";
                }

                log_activity($pdo, $branch_id, $employee_id, "Confirmed receipt of shipment $tracking_no (qty: {$shipment['quantity']}).");
                $pdo->commit();
            }
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('shipments.php: ' . $e->getMessage());
            $error = "Could not confirm the shipment. Nothing was saved.";
        }
    }
}

$stmt = $pdo->prepare("
    SELECT sh.tracking_no, sh.description, sh.quantity, sh.status, sh.eta,
           s.name AS supplier_name,
           i.sku, i.name AS item_name
    FROM shipment sh
    JOIN supplier s ON sh.supplier_id = s.supplier_id
    LEFT JOIN item i ON sh.item_id = i.item_id
    WHERE sh.branch_id = ? AND sh.status IN ('Pending Dispatch', 'In-Transit')
    ORDER BY sh.eta ASC, sh.tracking_no ASC
");
$stmt->execute([$branch_id]);
$waiting_shipments = $stmt->fetchAll();

$stmt = $pdo->prepare("
    SELECT sh.tracking_no, sh.description, sh.quantity, sh.status, sh.eta, sh.received_at,
           s.name AS supplier_name,
           i.sku, i.name AS item_name,
           e.first_name, e.last_name, e.employee_id
    FROM shipment sh
    JOIN supplier s ON sh.supplier_id = s.supplier_id
    LEFT JOIN item i ON sh.item_id = i.item_id
    LEFT JOIN employee e ON sh.received_by = e.employee_id
    WHERE sh.branch_id = ? AND sh.status = 'Received'
    ORDER BY sh.received_at DESC, sh.tracking_no DESC
");
$stmt->execute([$branch_id]);
$received_shipments = $stmt->fetchAll();
$today = $pdo->query("SELECT CURDATE()")->fetchColumn();

page_header('Incoming shipments', ['switch' => true]);
?>
    

    <?php if ($message): ?>
        <p style="color: green;"><strong><?php echo htmlspecialchars($message); ?></strong></p>
    <?php endif; ?>
    <?php if ($error): ?>
        <p style="color: red;"><strong><?php echo htmlspecialchars($error); ?></strong></p>
    <?php endif; ?>

    <h3>Incoming Shipments (Waiting List: <?php echo count($waiting_shipments); ?>)</h3>
    <table border="1" cellpadding="6" cellspacing="0">
        <tr>
            <th>Tracking No.</th>
            <th>Supplier</th>
            <th>Item / Description</th>
            <th>Quantity</th>
            <th>Status</th>
            <th>ETA</th>
<?php if ($role === 'Staff'): ?>
                <th>Action</th>
            <?php endif; ?>
        </tr>
        <?php if (empty($waiting_shipments)): ?>
            <tr><td colspan="<?php echo $role === 'Staff' ? '7' : '6'; ?>">No incoming shipments waiting for this branch.</td></tr>
        <?php else: ?>
            <?php foreach ($waiting_shipments as $sh): ?>
                <tr>
                    <td><?php echo htmlspecialchars($sh['tracking_no']); ?></td>
                    <td><?php echo htmlspecialchars($sh['supplier_name']); ?></td>
                    <td>
                        <?php if ($sh['item_name']): ?>
                            <?php echo htmlspecialchars($sh['item_name'] . ' (' . $sh['sku'] . ')'); ?>
                        <?php else: ?>
                            <?php echo htmlspecialchars($sh['description'] ?? 'Untracked delivery'); ?>
                            <small>(No stock item)</small>
                        <?php endif; ?>
                    </td>
                    <td><?php echo (int)$sh['quantity']; ?></td>
                    <td><?php echo htmlspecialchars($sh['status']); ?></td>
                    <td>
                        <?php echo htmlspecialchars($sh['eta']); ?>
                        <?php if ($sh['eta'] < $today): ?><strong style="color: red;">OVERDUE</strong><?php endif; ?>
                    </td>
                    <?php if ($role === 'Staff'): ?>
                        <td>
                            <?php if ($sh['status'] === 'Pending Dispatch'): ?>
                                <form method="POST" action="<?php echo url('shipments.php'); ?>" style="display:inline;margin-right:4px;">
                                    <?php echo csrf_field(); ?>
                                    <input type="hidden" name="action" value="mark_in_transit">
                                    <input type="hidden" name="tracking_no" value="<?php echo htmlspecialchars($sh['tracking_no']); ?>">
                                    <button type="submit">Mark In-Transit</button>
                                </form>
                            <?php endif; ?>
                            <form method="POST" action="<?php echo url('shipments.php'); ?>" style="display:inline;margin:0;">
                                <?php echo csrf_field(); ?>
                                <input type="hidden" name="action" value="confirm_receipt">
                                <input type="hidden" name="tracking_no" value="<?php echo htmlspecialchars($sh['tracking_no']); ?>">
                                <button type="submit">Confirm Receipt</button>
                            </form>
                        </td>
                    <?php endif; ?>
                </tr>
            <?php endforeach; ?>
        <?php endif; ?>
    </table>
    <hr>

    <h3>Received Shipments History</h3>
    <table border="1" cellpadding="6" cellspacing="0">
        <tr>
            <th>Tracking No.</th>
            <th>Supplier</th>
            <th>Item / Description</th>
            <th>Quantity</th>
            <th>ETA</th>
            <th>Received At</th>
            <th>Received By</th>
        </tr>
        <?php if (empty($received_shipments)): ?>
            <tr><td colspan="7">No shipments received yet for this branch.</td></tr>
        <?php else: ?>
            <?php foreach ($received_shipments as $sh): ?>
                <tr>
                    <td><?php echo htmlspecialchars($sh['tracking_no']); ?></td>
                    <td><?php echo htmlspecialchars($sh['supplier_name']); ?></td>
                    <td>
                        <?php if ($sh['item_name']): ?>
                            <?php echo htmlspecialchars($sh['item_name'] . ' (' . $sh['sku'] . ')'); ?>
                        <?php else: ?>
                            <?php echo htmlspecialchars($sh['description'] ?? 'Untracked delivery'); ?>
                        <?php endif; ?>
                    </td>
                    <td><?php echo (int)$sh['quantity']; ?></td>
                    <td><?php echo htmlspecialchars($sh['eta']); ?></td>
                    <td><?php echo htmlspecialchars($sh['received_at'] ?? '—'); ?></td>
                    <td><?php echo htmlspecialchars(($sh['first_name'] ?? '') . ' ' . ($sh['last_name'] ?? '') . ' (' . ($sh['employee_id'] ?? '') . ')'); ?></td>
                </tr>
            <?php endforeach; ?>
        <?php endif; ?>
    </table>
<?php page_footer(); ?>
