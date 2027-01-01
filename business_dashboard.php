<?php
session_start();
require_once 'config/db.php';

// Privacy check: ONLY accessible to the logged-in Business itself OR its own CEO
$business_id = null;
$viewer_label = '';

if (isset($_SESSION['business_auth']['business_id'])) {
    $business_id = (int)$_SESSION['business_auth']['business_id'];
    $viewer_label = 'Business Account';
} elseif (isset($_SESSION['user']) && $_SESSION['user']['role'] === 'CEO') {
    $business_id = (int)$_SESSION['user']['business_id'];
    $viewer_label = 'CEO (' . $_SESSION['user']['first_name'] . ' ' . $_SESSION['user']['last_name'] . ')';
}

if (!$business_id) {
    header('Location: business_login.php');
    exit;
}

$message = '';
$error = '';

$stmt = $pdo->prepare("SELECT * FROM business WHERE business_id = ?");
$stmt->execute([$business_id]);
$biz = $stmt->fetch();

if (!$biz) {
    header('Location: logout.php');
    exit;
}

// Fetch branches of this business
$stmt = $pdo->prepare("SELECT * FROM branch WHERE business_id = ? ORDER BY branch_id");
$stmt->execute([$business_id]);
$branches = $stmt->fetchAll();

$valid_branch_ids = array_map(fn($b) => (int)$b['branch_id'], $branches);

// Handle Business Dashboard POST actions (add_product, add_branch, update_profile)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'add_product') {
        $b_id      = (int)($_POST['branch_id'] ?? ($branches[0]['branch_id'] ?? 0));
        $sku       = trim($_POST['sku'] ?? '');
        $name      = trim($_POST['name'] ?? '');
        $item_kind = trim($_POST['item_kind'] ?? 'Retail Product');
        $price     = (float)($_POST['unit_price'] ?? 0);
        $stock     = (int)($_POST['stock_on_hand'] ?? 0);
        $threshold = (int)($_POST['reorder_threshold'] ?? 5);

        if (!in_array($b_id, $valid_branch_ids, true)) {
            $error = "Invalid branch selected for this business.";
        } elseif ($sku === '' || $name === '' || $price < 0 || $stock < 0) {
            $error = "Please provide valid product details.";
        } else {
            try {
                $stmt = $pdo->prepare("
                    INSERT INTO item (branch_id, sku, name, item_kind, unit_price, stock_on_hand, reorder_threshold)
                    VALUES (?, ?, ?, ?, ?, ?, ?)
                ");
                $stmt->execute([$b_id, $sku, $name, $item_kind, $price, $stock, $threshold]);
                $message = "Product '$name' ($sku) added to catalog.";
            } catch (PDOException $e) {
                $error = "Error adding product (SKU must be unique): " . $e->getMessage();
            }
        }
    } elseif ($action === 'add_branch') {
        $new_b_name = trim($_POST['branch_name'] ?? '');
        $new_b_loc  = trim($_POST['branch_location'] ?? '');

        if ($new_b_name === '' || $new_b_loc === '') {
            $error = "Branch name and location are required.";
        } else {
            try {
                $stmt = $pdo->prepare("INSERT INTO branch (business_id, branch_name, location) VALUES (?, ?, ?)");
                $stmt->execute([$business_id, $new_b_name, $new_b_loc]);
                $stmt = $pdo->prepare("SELECT * FROM branch WHERE business_id = ? ORDER BY branch_id");
                $stmt->execute([$business_id]);
                $branches = $stmt->fetchAll();
                $valid_branch_ids = array_map(fn($b) => (int)$b['branch_id'], $branches);
                $message = "Branch '$new_b_name' added successfully.";
            } catch (PDOException $e) {
                $error = "Error adding branch: " . $e->getMessage();
            }
        }
    } elseif ($action === 'update_profile') {
        $new_loc     = trim($_POST['location'] ?? '');
        $new_contact = trim($_POST['contact'] ?? '');

        if ($new_loc === '' || $new_contact === '') {
            $error = "Location and Contact cannot be empty.";
        } else {
            try {
                $stmt = $pdo->prepare("UPDATE business SET location = ?, contact = ? WHERE business_id = ?");
                $stmt->execute([$new_loc, $new_contact, $business_id]);
                $biz['location'] = $new_loc;
                $biz['contact']  = $new_contact;
                $message = "Business contact and location updated.";
            } catch (PDOException $e) {
                $error = "Error updating profile: " . $e->getMessage();
            }
        }
    }
}

// Fetch employees
$stmt = $pdo->prepare("
    SELECT e.employee_id, e.first_name, e.last_name, e.role, b.branch_name
    FROM employee e
    JOIN branch b ON e.branch_id = b.branch_id
    WHERE b.business_id = ?
    ORDER BY e.role, b.branch_id
");
$stmt->execute([$business_id]);
$employees = $stmt->fetchAll();

// Fetch products/items sold by this business
$stmt = $pdo->prepare("
    SELECT i.sku, i.name, i.item_kind, i.unit_price, i.stock_on_hand, i.reorder_threshold, b.branch_name
    FROM item i
    JOIN branch b ON i.branch_id = b.branch_id
    WHERE b.business_id = ?
    ORDER BY b.branch_id, i.name
");
$stmt->execute([$business_id]);
$items = $stmt->fetchAll();

$is_receiver = in_array($biz['business_role'], ['Receiver', 'Both'], true);
$is_supplier = in_array($biz['business_role'], ['Supplier', 'Both'], true);

// Receiver-specific data: incoming shipments & POs issued
$incoming_shipments = [];
if ($is_receiver) {
    $stmt = $pdo->prepare("
        SELECT sh.tracking_no, s.name AS supplier_name, b.branch_name, sh.description, sh.quantity, sh.status, sh.eta
        FROM shipment sh
        JOIN supplier s ON sh.supplier_id = s.supplier_id
        JOIN branch b ON sh.branch_id = b.branch_id
        WHERE b.business_id = ?
        ORDER BY sh.eta DESC
    ");
    $stmt->execute([$business_id]);
    $incoming_shipments = $stmt->fetchAll();
}

// Supplier-specific data: shipments supplied by this business (matched by supplier name or business_id)
$supplied_shipments = [];
$received_pos = [];
if ($is_supplier) {
    $stmt = $pdo->prepare("
        SELECT sh.tracking_no, biz_buyer.name AS buyer_business, b.branch_name, sh.description, sh.quantity, sh.status, sh.eta, sh.received_at
        FROM shipment sh
        JOIN supplier s ON sh.supplier_id = s.supplier_id
        JOIN branch b ON sh.branch_id = b.branch_id
        JOIN business biz_buyer ON b.business_id = biz_buyer.business_id
        WHERE s.name = ?
        ORDER BY sh.eta DESC
    ");
    $stmt->execute([$biz['name']]);
    $supplied_shipments = $stmt->fetchAll();

    $stmt = $pdo->prepare("
        SELECT po.po_id, i.name AS item_name, i.sku, po.quantity, po.po_type, po.issued_at, b.branch_name
        FROM purchase_order po
        JOIN supplier s ON po.supplier_id = s.supplier_id
        JOIN item i ON po.item_id = i.item_id
        JOIN branch b ON i.branch_id = b.branch_id
        WHERE s.name = ?
        ORDER BY po.issued_at DESC
    ");
    $stmt->execute([$biz['name']]);
    $received_pos = $stmt->fetchAll();
}

// =====================================================================
// BUSINESS ANALYTICS DASHBOARD (Derived SQL Metrics)
// =====================================================================

// 1. Inventory & Low-Stock KPIs + Branch Breakdown
$stmt = $pdo->prepare("
    SELECT
        b.branch_id,
        b.branch_name,
        COUNT(i.item_id) AS item_count,
        COALESCE(SUM(i.stock_on_hand), 0) AS total_units,
        COALESCE(SUM(i.unit_price * i.stock_on_hand), 0) AS stock_value,
        COALESCE(SUM(CASE WHEN i.stock_on_hand <= i.reorder_threshold THEN 1 ELSE 0 END), 0) AS low_stock_count
    FROM branch b
    LEFT JOIN item i ON b.branch_id = i.branch_id
    WHERE b.business_id = ?
    GROUP BY b.branch_id, b.branch_name
    ORDER BY stock_value DESC, b.branch_name ASC
");
$stmt->execute([$business_id]);
$branch_analytics = $stmt->fetchAll();

$total_inventory_value = 0.0;
$total_stock_units = 0;
$total_low_stock = 0;
foreach ($branch_analytics as $ba) {
    $total_inventory_value += (float)$ba['stock_value'];
    $total_stock_units     += (int)$ba['total_units'];
    $total_low_stock       += (int)$ba['low_stock_count'];
}

// 2. Order Dispatch & Revenue Analytics
$stmt = $pdo->prepare("
    SELECT
        COUNT(DISTINCT d.dispatch_id) AS total_dispatches,
        COALESCE(SUM(ol.quantity), 0) AS total_dispatched_units,
        COALESCE(SUM(ol.quantity * ol.unit_price_at_sale), 0) AS total_dispatch_revenue
    FROM order_dispatch d
    JOIN employee e ON d.employee_id = e.employee_id
    JOIN branch b ON e.branch_id = b.branch_id
    JOIN order_line ol ON d.dispatch_id = ol.dispatch_id
    WHERE b.business_id = ?
");
$stmt->execute([$business_id]);
$dispatch_analytics = $stmt->fetch() ?: ['total_dispatches' => 0, 'total_dispatched_units' => 0, 'total_dispatch_revenue' => 0];

// 3. Top Products by Stock Value
$stmt = $pdo->prepare("
    SELECT i.sku, i.name, b.branch_name, i.stock_on_hand, i.unit_price,
           (i.unit_price * i.stock_on_hand) AS stock_value
    FROM item i
    JOIN branch b ON i.branch_id = b.branch_id
    WHERE b.business_id = ?
    ORDER BY stock_value DESC
    LIMIT 5
");
$stmt->execute([$business_id]);
$top_stock_items = $stmt->fetchAll();

// 4. Shipment Performance Analytics (Receiver & Supplier)
$receiver_ship_stats = ['total' => 0, 'received' => 0, 'in_transit' => 0, 'pending' => 0, 'on_time' => 0, 'on_time_rate' => null];
if ($is_receiver) {
    $stmt = $pdo->prepare("
        SELECT
            COUNT(*) AS total,
            COALESCE(SUM(CASE WHEN sh.status = 'Received' THEN 1 ELSE 0 END), 0) AS received,
            COALESCE(SUM(CASE WHEN sh.status = 'In-Transit' THEN 1 ELSE 0 END), 0) AS in_transit,
            COALESCE(SUM(CASE WHEN sh.status = 'Pending Dispatch' THEN 1 ELSE 0 END), 0) AS pending,
            COALESCE(SUM(CASE WHEN sh.status = 'Received' AND sh.received_at IS NOT NULL AND sh.received_at <= sh.eta THEN 1 ELSE 0 END), 0) AS on_time
        FROM shipment sh
        JOIN branch b ON sh.branch_id = b.branch_id
        WHERE b.business_id = ?
    ");
    $stmt->execute([$business_id]);
    $row = $stmt->fetch();
    if ($row) {
        $receiver_ship_stats = $row;
        $receiver_ship_stats['on_time_rate'] = ((int)$row['received'] > 0)
            ? round(((int)$row['on_time'] / (int)$row['received']) * 100, 1)
            : null;
    }
}

$supplier_ship_stats = ['total' => 0, 'received' => 0, 'in_transit' => 0, 'pending' => 0, 'on_time' => 0, 'total_units' => 0, 'on_time_rate' => null];
if ($is_supplier) {
    $stmt = $pdo->prepare("
        SELECT
            COUNT(*) AS total,
            COALESCE(SUM(sh.quantity), 0) AS total_units,
            COALESCE(SUM(CASE WHEN sh.status = 'Received' THEN 1 ELSE 0 END), 0) AS received,
            COALESCE(SUM(CASE WHEN sh.status = 'In-Transit' THEN 1 ELSE 0 END), 0) AS in_transit,
            COALESCE(SUM(CASE WHEN sh.status = 'Pending Dispatch' THEN 1 ELSE 0 END), 0) AS pending,
            COALESCE(SUM(CASE WHEN sh.status = 'Received' AND sh.received_at IS NOT NULL AND sh.received_at <= sh.eta THEN 1 ELSE 0 END), 0) AS on_time
        FROM shipment sh
        JOIN supplier s ON sh.supplier_id = s.supplier_id
        WHERE s.name = ?
    ");
    $stmt->execute([$biz['name']]);
    $row = $stmt->fetch();
    if ($row) {
        $supplier_ship_stats = $row;
        $supplier_ship_stats['on_time_rate'] = ((int)$row['received'] > 0)
            ? round(((int)$row['on_time'] / (int)$row['received']) * 100, 1)
            : null;
    }
}

// 5. Optional Billing & Payments Analytics (if transactions_setup.sql is installed)
$billing_analytics = null;
try {
    $stmt = $pdo->prepare("
        SELECT
            COUNT(db.dispatch_id) AS billed_count,
            COALESCE(SUM(db.total_payable), 0) AS total_billed,
            COALESCE(SUM(db.paid_total), 0) AS total_collected,
            COALESCE(SUM(db.total_payable - db.paid_total), 0) AS total_outstanding
        FROM dispatch_bill db
        JOIN order_dispatch d ON db.dispatch_id = d.dispatch_id
        JOIN employee e ON d.employee_id = e.employee_id
        JOIN branch b ON e.branch_id = b.branch_id
        WHERE b.business_id = ?
    ");
    $stmt->execute([$business_id]);
    $billing_analytics = $stmt->fetch();
} catch (PDOException $e) {
    $billing_analytics = null;
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>UniBiz - Private Business Dashboard</title>
    <style>
        .kpi-grid { display: flex; flex-wrap: wrap; gap: 12px; margin: 12px 0; }
        .kpi-card { border: 1px solid #ccc; padding: 10px 14px; min-width: 170px; background: #fafafa; }
        .kpi-label { font-size: 12px; color: #555; text-transform: uppercase; }
        .kpi-value { font-size: 20px; font-weight: bold; margin-top: 4px; }
        .bar-wrap { width: 140px; background: #eee; height: 12px; display: inline-block; vertical-align: middle; }
        .bar-fill { background: #2b6cb0; height: 12px; }
    </style>
</head>
<body>
    <h2>Private Business Dashboard — <?php echo htmlspecialchars($biz['name']); ?></h2>
    <p>
        Viewing as: <strong><?php echo htmlspecialchars($viewer_label); ?></strong>
        | Role: <strong><?php echo htmlspecialchars($biz['business_role']); ?></strong>
        | <a href="business_public.php?id=<?php echo $business_id; ?>">View Public Profile</a>
        <?php if (isset($_SESSION['user']) && $_SESSION['user']['role'] === 'CEO'): ?>
            | <a href="ceo_dashboard.php">CEO Operations Dashboard</a>
            | <a href="transactions.php">Transactions &amp; Billing</a>
        <?php endif; ?>
        | <a href="logout.php">Sign Out</a>
    </p>
    <p><small><em>Privacy Notice: This dashboard is private and visible only to this business and its own CEO.</em></small></p>

    <?php if ($message): ?><p style="color: green;"><strong><?php echo htmlspecialchars($message); ?></strong></p><?php endif; ?>
    <?php if ($error): ?><p style="color: red;"><strong><?php echo htmlspecialchars($error); ?></strong></p><?php endif; ?>
    <hr>

    <h3>Private Registration &amp; Business Profile</h3>
    <table border="1" cellpadding="6" cellspacing="0">
        <tr><th>Business Name</th><td><?php echo htmlspecialchars($biz['name']); ?></td><th>Type</th><td><?php echo htmlspecialchars($biz['business_type']); ?></td></tr>
        <tr><th>BIN</th><td><?php echo htmlspecialchars($biz['bin_no'] ?? 'N/A'); ?></td><th>E-TIN</th><td><?php echo htmlspecialchars($biz['etin_no'] ?? 'N/A'); ?></td></tr>
        <tr><th>Trade ID</th><td><?php echo htmlspecialchars($biz['trade_id'] ?? 'N/A'); ?></td><th>Business Role</th><td><strong><?php echo htmlspecialchars($biz['business_role']); ?></strong></td></tr>
        <tr><th>Location</th><td><?php echo htmlspecialchars($biz['location'] ?? 'N/A'); ?></td><th>Contact</th><td><?php echo htmlspecialchars($biz['contact'] ?? 'N/A'); ?></td></tr>
    </table>
    <form method="POST" action="business_dashboard.php" style="margin-top:8px;">
        <input type="hidden" name="action" value="update_profile">
        <input type="text" name="location" value="<?php echo htmlspecialchars($biz['location'] ?? ''); ?>" placeholder="Location" required>
        <input type="text" name="contact" value="<?php echo htmlspecialchars($biz['contact'] ?? ''); ?>" placeholder="Contact" required>
        <button type="submit">Update Location &amp; Contact</button>
    </form>
    <hr>

    <h3>Business Analytics Dashboard</h3>
    <div class="kpi-grid">
        <div class="kpi-card">
            <div class="kpi-label">Total Inventory Value</div>
            <div class="kpi-value"><?php echo number_format($total_inventory_value, 2); ?></div>
            <small><?php echo $total_stock_units; ?> total unit(s)</small>
        </div>
        <div class="kpi-card">
            <div class="kpi-label">Low-Stock Alerts</div>
            <div class="kpi-value" style="color: <?php echo $total_low_stock > 0 ? 'red' : 'green'; ?>;">
                <?php echo $total_low_stock; ?>
            </div>
            <small>Across <?php echo count($branches); ?> branch(es)</small>
        </div>
        <div class="kpi-card">
            <div class="kpi-label">Dispatched Revenue</div>
            <div class="kpi-value"><?php echo number_format((float)$dispatch_analytics['total_dispatch_revenue'], 2); ?></div>
            <small><?php echo (int)$dispatch_analytics['total_dispatches']; ?> dispatch(es) / <?php echo (int)$dispatch_analytics['total_dispatched_units']; ?> units</small>
        </div>
        <?php if ($is_receiver): ?>
            <div class="kpi-card">
                <div class="kpi-label">Incoming On-Time Rate</div>
                <div class="kpi-value">
                    <?php echo $receiver_ship_stats['on_time_rate'] !== null ? $receiver_ship_stats['on_time_rate'] . '%' : 'N/A'; ?>
                </div>
                <small>
                    Received: <?php echo (int)$receiver_ship_stats['received']; ?> |
                    In-Transit: <?php echo (int)$receiver_ship_stats['in_transit']; ?> |
                    Pending: <?php echo (int)$receiver_ship_stats['pending']; ?>
                </small>
            </div>
        <?php endif; ?>
        <?php if ($is_supplier): ?>
            <div class="kpi-card">
                <div class="kpi-label">Supplier On-Time Rate</div>
                <div class="kpi-value">
                    <?php echo $supplier_ship_stats['on_time_rate'] !== null ? $supplier_ship_stats['on_time_rate'] . '%' : 'N/A'; ?>
                </div>
                <small>
                    Supplied: <?php echo (int)$supplier_ship_stats['total_units']; ?> unit(s) across <?php echo (int)$supplier_ship_stats['total']; ?> shipment(s)
                </small>
            </div>
        <?php endif; ?>
        <?php if ($billing_analytics !== null): ?>
            <div class="kpi-card">
                <div class="kpi-label">Billing &amp; Collections</div>
                <div class="kpi-value"><?php echo number_format((float)$billing_analytics['total_collected'], 2); ?></div>
                <small>
                    Billed: <?php echo number_format((float)$billing_analytics['total_billed'], 2); ?> |
                    Due: <?php echo number_format((float)$billing_analytics['total_outstanding'], 2); ?>
                </small>
            </div>
        <?php endif; ?>
    </div>

    <h4>Branch-Wise Inventory Value &amp; Stock Health</h4>
    <table border="1" cellpadding="6" cellspacing="0">
        <tr>
            <th>Branch</th>
            <th>Items</th>
            <th>Total Units</th>
            <th>Low-Stock Items</th>
            <th>Stock Value</th>
            <th>Share of Inventory</th>
        </tr>
        <?php foreach ($branch_analytics as $ba): ?>
            <?php
                $pct = ($total_inventory_value > 0)
                    ? round(((float)$ba['stock_value'] / $total_inventory_value) * 100, 1)
                    : 0;
            ?>
            <tr>
                <td><?php echo htmlspecialchars($ba['branch_name']); ?></td>
                <td><?php echo (int)$ba['item_count']; ?></td>
                <td><?php echo (int)$ba['total_units']; ?></td>
                <td style="color: <?php echo ((int)$ba['low_stock_count'] > 0) ? 'red' : 'green'; ?>;">
                    <strong><?php echo (int)$ba['low_stock_count']; ?></strong>
                </td>
                <td><?php echo number_format((float)$ba['stock_value'], 2); ?></td>
                <td>
                    <div class="bar-wrap"><div class="bar-fill" style="width: <?php echo $pct; ?>%;"></div></div>
                    <?php echo $pct; ?>%
                </td>
            </tr>
        <?php endforeach; ?>
    </table>

    <h4>Top Products by Stock Value</h4>
    <table border="1" cellpadding="6" cellspacing="0">
        <tr><th>SKU</th><th>Product</th><th>Branch</th><th>Unit Price</th><th>Stock</th><th>Stock Value</th></tr>
        <?php if (empty($top_stock_items)): ?>
            <tr><td colspan="6">No inventory data available yet.</td></tr>
        <?php else: ?>
            <?php foreach ($top_stock_items as $ti): ?>
                <tr>
                    <td><?php echo htmlspecialchars($ti['sku']); ?></td>
                    <td><?php echo htmlspecialchars($ti['name']); ?></td>
                    <td><?php echo htmlspecialchars($ti['branch_name']); ?></td>
                    <td><?php echo number_format((float)$ti['unit_price'], 2); ?></td>
                    <td><?php echo (int)$ti['stock_on_hand']; ?></td>
                    <td><strong><?php echo number_format((float)$ti['stock_value'], 2); ?></strong></td>
                </tr>
            <?php endforeach; ?>
        <?php endif; ?>
    </table>
    <hr>

    <?php if ($is_supplier): ?>
        <h3>Supplier Dashboard — Outgoing Shipments &amp; Buyer Orders</h3>
        <h4>Purchase Orders Received from Buyers (<?php echo count($received_pos); ?>)</h4>
        <table border="1" cellpadding="6" cellspacing="0">
            <tr><th>PO ID</th><th>Buyer Branch</th><th>Item (SKU)</th><th>Quantity</th><th>Type</th><th>Issued At</th></tr>
            <?php if (empty($received_pos)): ?>
                <tr><td colspan="6">No purchase orders received yet.</td></tr>
            <?php else: ?>
                <?php foreach ($received_pos as $po): ?>
                    <tr>
                        <td>PO-<?php echo (int)$po['po_id']; ?></td>
                        <td><?php echo htmlspecialchars($po['branch_name']); ?></td>
                        <td><?php echo htmlspecialchars($po['item_name'] . ' (' . $po['sku'] . ')'); ?></td>
                        <td><?php echo (int)$po['quantity']; ?></td>
                        <td><?php echo strtoupper(htmlspecialchars($po['po_type'])); ?></td>
                        <td><?php echo htmlspecialchars($po['issued_at']); ?></td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
        </table>

        <h4>Shipments Supplied (<?php echo count($supplied_shipments); ?>)</h4>
        <table border="1" cellpadding="6" cellspacing="0">
            <tr><th>Tracking #</th><th>Buyer Business</th><th>Destination Branch</th><th>Description</th><th>Qty</th><th>Status</th><th>ETA</th><th>Received At</th></tr>
            <?php if (empty($supplied_shipments)): ?>
                <tr><td colspan="8">No shipments supplied yet.</td></tr>
            <?php else: ?>
                <?php foreach ($supplied_shipments as $sh): ?>
                    <tr>
                        <td><?php echo htmlspecialchars($sh['tracking_no']); ?></td>
                        <td><?php echo htmlspecialchars($sh['buyer_business']); ?></td>
                        <td><?php echo htmlspecialchars($sh['branch_name']); ?></td>
                        <td><?php echo htmlspecialchars($sh['description'] ?? '—'); ?></td>
                        <td><?php echo (int)$sh['quantity']; ?></td>
                        <td><?php echo htmlspecialchars($sh['status']); ?></td>
                        <td><?php echo htmlspecialchars($sh['eta']); ?></td>
                        <td><?php echo htmlspecialchars($sh['received_at'] ?? 'Pending'); ?></td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
        </table>
        <hr>
    <?php endif; ?>

    <?php if ($is_receiver): ?>
        <h3>Receiver Dashboard — Incoming Shipments from Suppliers (<?php echo count($incoming_shipments); ?>)</h3>
        <table border="1" cellpadding="6" cellspacing="0">
            <tr><th>Tracking #</th><th>Supplier</th><th>Branch</th><th>Description</th><th>Qty</th><th>Status</th><th>ETA</th></tr>
            <?php if (empty($incoming_shipments)): ?>
                <tr><td colspan="7">No incoming shipments yet.</td></tr>
            <?php else: ?>
                <?php foreach ($incoming_shipments as $sh): ?>
                    <tr>
                        <td><?php echo htmlspecialchars($sh['tracking_no']); ?></td>
                        <td><?php echo htmlspecialchars($sh['supplier_name']); ?></td>
                        <td><?php echo htmlspecialchars($sh['branch_name']); ?></td>
                        <td><?php echo htmlspecialchars($sh['description'] ?? '—'); ?></td>
                        <td><?php echo (int)$sh['quantity']; ?></td>
                        <td><?php echo htmlspecialchars($sh['status']); ?></td>
                        <td><?php echo htmlspecialchars($sh['eta']); ?></td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
        </table>
        <hr>
    <?php endif; ?>

    <h3>Products / Catalog (<?php echo count($items); ?>)</h3>
    <form method="POST" action="business_dashboard.php">
        <input type="hidden" name="action" value="add_product">
        <select name="branch_id" required>
            <?php foreach ($branches as $b): ?>
                <option value="<?php echo (int)$b['branch_id']; ?>"><?php echo htmlspecialchars($b['branch_name']); ?></option>
            <?php endforeach; ?>
        </select>
        <input type="text" name="sku" placeholder="SKU (e.g. SKU-901)" required>
        <input type="text" name="name" placeholder="Product Name" required>
        <select name="item_kind">
            <option value="Retail Product">Retail Product</option>
            <option value="Room Booking">Room Booking</option>
            <option value="Raw Material">Raw Material</option>
        </select>
        <input type="number" step="0.01" min="0" name="unit_price" placeholder="Unit Price" required>
        <input type="number" min="0" name="stock_on_hand" placeholder="Stock" required>
        <button type="submit">Add Product</button>
    </form>
    <br>
    <table border="1" cellpadding="6" cellspacing="0">
        <tr><th>Branch</th><th>SKU</th><th>Product Name</th><th>Kind</th><th>Unit Price</th><th>Stock</th></tr>
        <?php if (empty($items)): ?>
            <tr><td colspan="6">No products listed yet.</td></tr>
        <?php else: ?>
            <?php foreach ($items as $it): ?>
                <tr>
                    <td><?php echo htmlspecialchars($it['branch_name']); ?></td>
                    <td><?php echo htmlspecialchars($it['sku']); ?></td>
                    <td><?php echo htmlspecialchars($it['name']); ?></td>
                    <td><?php echo htmlspecialchars($it['item_kind']); ?></td>
                    <td><?php echo number_format((float)$it['unit_price'], 2); ?></td>
                    <td><?php echo (int)$it['stock_on_hand']; ?></td>
                </tr>
            <?php endforeach; ?>
        <?php endif; ?>
    </table>
    <hr>

    <h3>Branches (<?php echo count($branches); ?>) &amp; Team (<?php echo count($employees); ?>)</h3>
    <form method="POST" action="business_dashboard.php" style="margin-bottom:8px;">
        <input type="hidden" name="action" value="add_branch">
        <input type="text" name="branch_name" placeholder="New Branch Name" required>
        <input type="text" name="branch_location" placeholder="Branch Location" required>
        <button type="submit">Add Branch</button>
    </form>
    <table border="1" cellpadding="6" cellspacing="0">
        <tr><th>Branch ID</th><th>Branch Name</th><th>Location</th></tr>
        <?php foreach ($branches as $b): ?>
            <tr>
                <td><?php echo (int)$b['branch_id']; ?></td>
                <td><?php echo htmlspecialchars($b['branch_name']); ?></td>
                <td><?php echo htmlspecialchars($b['location'] ?? 'N/A'); ?></td>
            </tr>
        <?php endforeach; ?>
    </table>
    <br>
    <table border="1" cellpadding="6" cellspacing="0">
        <tr><th>Employee ID</th><th>Name</th><th>Role</th><th>Branch</th></tr>
        <?php foreach ($employees as $emp): ?>
            <tr>
                <td><?php echo htmlspecialchars($emp['employee_id']); ?></td>
                <td><?php echo htmlspecialchars($emp['first_name'] . ' ' . $emp['last_name']); ?></td>
                <td><?php echo htmlspecialchars($emp['role']); ?></td>
                <td><?php echo htmlspecialchars($emp['branch_name']); ?></td>
            </tr>
        <?php endforeach; ?>
    </table>
</body>
</html>
