<?php
require_once 'includes/app.php';

$user = workspace_user($pdo, ['CEO', 'Manager']);
$role = $user['role'];
$business_id = $user['business_id'];
$can_add = in_array($role, ['CEO', 'Manager'], true);
$message = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $can_add) {
    $new_name = trim($_POST['supplier_name'] ?? '');
    $stmt = $pdo->prepare("SELECT 1 FROM supplier WHERE business_id = ? AND name = ?");
    $stmt->execute([$business_id, $new_name]);

    if ($new_name === '' || mb_strlen($new_name) > 100) {
        $error = "Enter a supplier name (up to 100 characters).";
    } elseif ($stmt->fetch()) {
        $error = "That supplier is already in your list.";
    } else {
        $pdo->prepare("INSERT INTO supplier (business_id, name) VALUES (?, ?)")->execute([$business_id, $new_name]);
        log_activity($pdo, (int)$user['branch_id'], $user['employee_id'], "Added supplier: $new_name.");
        $message = "Supplier '$new_name' added.";
    }
}

// Suggest businesses registered as suppliers, so the name is spelled exactly the same.
$stmt = $pdo->prepare("SELECT name FROM business WHERE business_role IN ('Supplier', 'Both') AND business_id <> ? ORDER BY name");
$stmt->execute([$business_id]);
$known_suppliers = $stmt->fetchAll(PDO::FETCH_COLUMN);

$stmt = $pdo->prepare("
    SELECT
        s.supplier_id,
        s.name,
        COUNT(sh.tracking_no) AS total_shipments,
        SUM(CASE WHEN sh.status = 'Received' THEN 1 ELSE 0 END) AS received_count,
        SUM(CASE WHEN sh.status IN ('Pending Dispatch', 'In-Transit') THEN 1 ELSE 0 END) AS pending_count,
        SUM(CASE WHEN sh.status = 'Received' AND sh.received_at IS NOT NULL AND sh.received_at <= sh.eta THEN 1 ELSE 0 END) AS on_time_count,
        ROUND(
            (SUM(CASE WHEN sh.status = 'Received' AND sh.received_at IS NOT NULL AND sh.received_at <= sh.eta THEN 1 ELSE 0 END)
            / NULLIF(SUM(CASE WHEN sh.status = 'Received' AND sh.received_at IS NOT NULL THEN 1 ELSE 0 END), 0)) * 100,
            1
        ) AS on_time_rate
    FROM supplier s
    LEFT JOIN shipment sh ON s.supplier_id = sh.supplier_id
    WHERE s.business_id = ?
    GROUP BY s.supplier_id, s.name
    ORDER BY s.name ASC
");
$stmt->execute([$business_id]);
$suppliers = $stmt->fetchAll();

$stmt = $pdo->prepare("
    SELECT
        sh.tracking_no,
        sh.quantity,
        sh.status,
        sh.eta,
        sh.received_at,
        s.name AS supplier_name,
        b.branch_name,
        i.name AS item_name,
        i.sku,
        sh.description
    FROM shipment sh
    JOIN supplier s ON sh.supplier_id = s.supplier_id
    JOIN branch b ON sh.branch_id = b.branch_id
    LEFT JOIN item i ON sh.item_id = i.item_id
    WHERE s.business_id = ?
    ORDER BY sh.eta DESC, sh.tracking_no DESC
");
$stmt->execute([$business_id]);
$shipments = $stmt->fetchAll();

page_header('Suppliers', ['switch' => true]);
?>
    
    <?php if ($message): ?><p style="color: green;"><strong><?php echo htmlspecialchars($message); ?></strong></p><?php endif; ?>
    <?php if ($error): ?><p style="color: red;"><strong><?php echo htmlspecialchars($error); ?></strong></p><?php endif; ?>

    <?php if ($can_add): ?>
        <h3>Add Supplier</h3>
        <form method="POST" action="<?php echo url('suppliers.php'); ?>">
            <?php echo csrf_field(); ?>
            <input type="text" name="supplier_name" list="known_suppliers" maxlength="100" placeholder="Supplier name" required>
            <datalist id="known_suppliers">
                <?php foreach ($known_suppliers as $n): ?>
                    <option value="<?php echo htmlspecialchars($n); ?>">
                <?php endforeach; ?>
            </datalist>
            <button type="submit">Add Supplier</button>
        </form>
        <hr>
    <?php endif; ?>

    <h3>Supplier Performance Summary</h3>
    <table border="1" cellpadding="6" cellspacing="0">
        <tr>
            <th>Supplier ID</th>
            <th>Supplier Name</th>
            <th>Total Shipments</th>
            <th>Received</th>
            <th>In Progress</th>
            <th>On-Time Deliveries</th>
            <th>On-Time Delivery Rate</th>
        </tr>
        <?php if (empty($suppliers)): ?>
            <tr><td colspan="7">No suppliers found for this business.</td></tr>
        <?php else: ?>
            <?php foreach ($suppliers as $sup): ?>
                <tr>
                    <td>SUP-<?php echo (int)$sup['supplier_id']; ?></td>
                    <td><?php echo htmlspecialchars($sup['name']); ?></td>
                    <td><?php echo (int)$sup['total_shipments']; ?></td>
                    <td><?php echo (int)$sup['received_count']; ?></td>
                    <td><?php echo (int)$sup['pending_count']; ?></td>
                    <td><?php echo (int)$sup['on_time_count']; ?></td>
                    <td>
                        <?php if ($sup['on_time_rate'] !== null): ?>
                            <strong><?php echo htmlspecialchars($sup['on_time_rate']); ?>%</strong>
                        <?php else: ?>
                            <em>No received deliveries yet</em>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
        <?php endif; ?>
    </table>
    <hr>

    <h3>All Shipments by Supplier</h3>
    <table border="1" cellpadding="6" cellspacing="0">
        <tr>
            <th>Tracking No.</th>
            <th>Supplier</th>
            <th>Branch</th>
            <th>Item / Description</th>
            <th>Qty</th>
            <th>Status</th>
            <th>ETA</th>
            <th>Actual Receipt</th>
            <th>Delivery Result</th>
        </tr>
        <?php if (empty($shipments)): ?>
            <tr><td colspan="9">No shipments recorded for this business's suppliers.</td></tr>
        <?php else: ?>
            <?php foreach ($shipments as $sh): ?>
                <tr>
                    <td><?php echo htmlspecialchars($sh['tracking_no']); ?></td>
                    <td><?php echo htmlspecialchars($sh['supplier_name']); ?></td>
                    <td><?php echo htmlspecialchars($sh['branch_name']); ?></td>
                    <td>
                        <?php echo $sh['item_name']
                            ? htmlspecialchars($sh['item_name'] . ' (' . $sh['sku'] . ')')
                            : htmlspecialchars($sh['description'] ?? 'Untracked delivery'); ?>
                    </td>
                    <td><?php echo (int)$sh['quantity']; ?></td>
                    <td><?php echo htmlspecialchars($sh['status']); ?></td>
                    <td><?php echo htmlspecialchars($sh['eta']); ?></td>
                    <td><?php echo $sh['received_at'] ? htmlspecialchars($sh['received_at']) : '—'; ?></td>
                    <td>
                        <?php if ($sh['status'] !== 'Received'): ?>
                            <em>Pending</em>
                        <?php elseif ($sh['received_at'] && $sh['received_at'] <= $sh['eta']): ?>
                            <strong style="color: green;">On Time</strong>
                        <?php else: ?>
                            <strong style="color: red;">Late</strong>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
        <?php endif; ?>
    </table>
<?php page_footer(); ?>
