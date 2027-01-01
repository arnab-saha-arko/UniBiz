<?php
require_once 'includes/app.php';
$user = workspace_user($pdo);
$role = $user['role'];
$branch_id = (int)$user['branch_id'];

$one = function (string $sql) use ($pdo, $branch_id) {
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$branch_id]);
    return $stmt;
};
$stock = $one("SELECT COUNT(*) AS items, COALESCE(SUM(unit_price * stock_on_hand), 0) AS value,
                      COALESCE(SUM(stock_on_hand <= reorder_threshold), 0) AS low
               FROM item WHERE branch_id = ?")->fetch();
$open = (int)$one("SELECT COUNT(*) FROM shipment WHERE branch_id = ? AND status <> 'Received'")->fetchColumn();
$team = $one("SELECT employee_id, first_name, last_name, role FROM employee WHERE branch_id = ? ORDER BY role")->fetchAll();
$dispatches = $one("
    SELECT d.dispatch_id, d.dispatched_at, e.first_name, e.last_name, SUM(ol.quantity * ol.unit_price_at_sale) AS total
    FROM order_dispatch d
    JOIN employee e ON d.employee_id = e.employee_id
    JOIN order_line ol ON ol.dispatch_id = d.dispatch_id
    WHERE e.branch_id = ?
    GROUP BY d.dispatch_id, d.dispatched_at, e.first_name, e.last_name
    ORDER BY d.dispatch_id DESC LIMIT 5")->fetchAll();
$recent = $one("SELECT message, logged_at FROM activity_log WHERE branch_id = ? ORDER BY log_id DESC LIMIT 5")->fetchAll();

page_header($user['branch_name'], ['switch' => true]);
?>
<p class="plate">Branch ID <strong><?php echo $branch_id; ?></strong></p>
<div class="stats">
    <a href="<?php echo url('inventory.php'); ?>"><strong><?php echo (int)$stock['items']; ?></strong>Items in stock list</a>
    <a href="<?php echo url('inventory.php'); ?>" class="<?php echo $stock['low'] ? 'warn' : ''; ?>"><strong><?php echo (int)$stock['low']; ?></strong>Low on stock</a>
    <a href="<?php echo url('inventory.php'); ?>"><strong><?php echo number_format((float)$stock['value'], 2); ?></strong>Stock value</a>
    <a href="<?php echo url('shipments.php'); ?>"><strong><?php echo $open; ?></strong>Shipments on the way</a>
</div>

<?php if ($role !== 'Staff'): ?>
    <h2>Team</h2>
    <table>
        <tr><th>Employee ID</th><th>Name</th><th>Role</th></tr>
        <?php foreach ($team as $e): ?>
            <tr><td><?php echo h($e['employee_id']); ?></td><td><?php echo h($e['first_name'] . ' ' . $e['last_name']); ?></td><td><?php echo h($e['role']); ?></td></tr>
        <?php endforeach; ?>
    </table>
<?php endif; ?>

<h2>Recent dispatches</h2>
<table>
    <tr><th>Order</th><th>By</th><th>Amount</th><th>Dispatched at</th></tr>
    <?php if (!$dispatches): ?><tr><td colspan="4">No dispatches from this branch yet.</td></tr><?php endif; ?>
    <?php foreach ($dispatches as $d): ?>
        <tr><td>DSP-<?php echo (int)$d['dispatch_id']; ?></td><td><?php echo h($d['first_name'] . ' ' . $d['last_name']); ?></td><td><?php echo number_format((float)$d['total'], 2); ?></td><td><?php echo h($d['dispatched_at']); ?></td></tr>
    <?php endforeach; ?>
</table>

<h2>Latest activity</h2>
<table>
    <tr><th>Time</th><th>Message</th></tr>
    <?php if (!$recent): ?><tr><td colspan="2">Nothing recorded yet.</td></tr><?php endif; ?>
    <?php foreach ($recent as $l): ?>
        <tr><td><?php echo h($l['logged_at']); ?></td><td><?php echo h($l['message']); ?></td></tr>
    <?php endforeach; ?>
</table>
<?php page_footer(); ?>
