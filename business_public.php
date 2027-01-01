<?php
require_once 'includes/app.php';

$selected_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($selected_id > 0) {
    // Only fetch public fields — NEVER expose BIN, E-TIN, Trade ID, password, or internal staff
    $stmt = $pdo->prepare("
        SELECT business_id, name, business_type, business_role, location, contact
        FROM business
        WHERE business_id = ?
    ");
    $stmt->execute([$selected_id]);
    $biz = $stmt->fetch();

    $branches = [];
    $products = [];
    if ($biz) {
        $stmt = $pdo->prepare("SELECT branch_name, location FROM branch WHERE business_id = ? ORDER BY branch_name");
        $stmt->execute([$selected_id]);
        $branches = $stmt->fetchAll();

        $stmt = $pdo->prepare("
            SELECT i.name, i.item_kind, i.sku, i.unit_price, b.branch_name
            FROM item i
            JOIN branch b ON i.branch_id = b.branch_id
            WHERE b.business_id = ?
            ORDER BY i.name
        ");
        $stmt->execute([$selected_id]);
        $products = $stmt->fetchAll();
    }
} else {
    $all_businesses = $pdo->query("
        SELECT business_id, name, business_type, business_role, location, contact
        FROM business
        ORDER BY name
    ")->fetchAll();
}

page_header('Public view', ['quiet' => true]);
?>
    <?php if ($selected_id > 0): ?><p><a href="business_public.php">All businesses</a></p><?php endif; ?>

    <?php if ($selected_id > 0): ?>
        <?php if (!$biz): ?>
            <p>Business not found.</p>
        <?php else: ?>
            <h3><?php echo htmlspecialchars($biz['name']); ?></h3>
            <p>
                <strong>Business Type:</strong> <?php echo htmlspecialchars($biz['business_type']); ?> |
                <strong>Role:</strong> <?php echo htmlspecialchars($biz['business_role']); ?><br>
                <strong>Location:</strong> <?php echo htmlspecialchars($biz['location'] ?? 'N/A'); ?><br>
                <strong>Contact:</strong> <?php echo htmlspecialchars($biz['contact'] ?? 'N/A'); ?>
            </p>

            <h4>Branches (<?php echo count($branches); ?>)</h4>
            <ul>
                <?php foreach ($branches as $b): ?>
                    <li><strong><?php echo htmlspecialchars($b['branch_name']); ?></strong> — <?php echo htmlspecialchars($b['location'] ?? 'N/A'); ?></li>
                <?php endforeach; ?>
            </ul>

            <h4>Products They Sell (<?php echo count($products); ?>)</h4>
            <table border="1" cellpadding="6" cellspacing="0">
                <tr><th>Product Name</th><th>Category</th><th>SKU</th><th>Unit Price</th><th>Available at Branch</th></tr>
                <?php if (empty($products)): ?>
                    <tr><td colspan="5">No public products listed yet.</td></tr>
                <?php else: ?>
                    <?php foreach ($products as $p): ?>
                        <tr>
                            <td><?php echo htmlspecialchars($p['name']); ?></td>
                            <td><?php echo htmlspecialchars($p['item_kind']); ?></td>
                            <td><?php echo htmlspecialchars($p['sku']); ?></td>
                            <td><?php echo number_format((float)$p['unit_price'], 2); ?></td>
                            <td><?php echo htmlspecialchars($p['branch_name']); ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </table>
        <?php endif; ?>
    <?php else: ?>
        <h3>Registered Businesses (Public View)</h3>
        <table border="1" cellpadding="6" cellspacing="0">
            <tr><th>Business Name</th><th>Type</th><th>Role</th><th>Location</th><th>Contact</th><th>Public Profile</th></tr>
            <?php foreach ($all_businesses as $b): ?>
                <tr>
                    <td><strong><?php echo htmlspecialchars($b['name']); ?></strong></td>
                    <td><?php echo htmlspecialchars($b['business_type']); ?></td>
                    <td><?php echo htmlspecialchars($b['business_role']); ?></td>
                    <td><?php echo htmlspecialchars($b['location'] ?? 'N/A'); ?></td>
                    <td><?php echo htmlspecialchars($b['contact'] ?? 'N/A'); ?></td>
                    <td><a href="business_public.php?id=<?php echo (int)$b['business_id']; ?>">View Branches &amp; Products</a></td>
                </tr>
            <?php endforeach; ?>
        </table>
    <?php endif; ?>
<?php page_footer(); ?>
