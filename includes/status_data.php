<?php
// Business status figures, used by the Status tab of the CEO dashboard.
// Expects $pdo and $business_id.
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

// Handle adding a product/item directly from the Business Dashboard (useful for Suppliers & Receivers)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add_product') {
    $b_id      = (int)($_POST['branch_id'] ?? ($branches[0]['branch_id'] ?? 0));
    $sku       = trim($_POST['sku'] ?? '');
    $name      = trim($_POST['name'] ?? '');
    $item_kind = trim($_POST['item_kind'] ?? 'Retail Product');
    $price     = (float)($_POST['unit_price'] ?? 0);
    $stock     = (int)($_POST['stock_on_hand'] ?? 0);
    $threshold = (int)($_POST['reorder_threshold'] ?? 5);

    if (!in_array($b_id, array_map('intval', array_column($branches, 'branch_id')), true)
        || !in_array($item_kind, ['Retail Product', 'Room Booking', 'Raw Material'], true)
        || $sku === '' || $name === '' || $price < 0 || $stock < 0 || $threshold < 0) {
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
            error_log('status tab: ' . $e->getMessage());
            $error = "Error adding product (SKU must be unique).";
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

// Supplier-specific data: what OTHER businesses ordered from this one, matched by supplier name.
// (supplier.business_id is the buyer who owns that supplier entry, so it must not be used here.)
$supplied_shipments = [];
$received_pos = [];
if ($is_supplier) {
    $stmt = $pdo->prepare("
        SELECT sh.tracking_no, biz_buyer.name AS buyer_business, b.branch_name, sh.description, sh.quantity, sh.status, sh.eta, sh.received_at
        FROM shipment sh
        JOIN supplier s ON sh.supplier_id = s.supplier_id
        JOIN branch b ON sh.branch_id = b.branch_id
        JOIN business biz_buyer ON b.business_id = biz_buyer.business_id
        WHERE s.name = ? AND b.business_id <> ?
        ORDER BY sh.eta DESC
    ");
    $stmt->execute([$biz['name'], $business_id]);
    $supplied_shipments = $stmt->fetchAll();

    $stmt = $pdo->prepare("
        SELECT po.po_id, i.name AS item_name, i.sku, po.quantity, po.po_type, po.issued_at, b.branch_name
        FROM purchase_order po
        JOIN supplier s ON po.supplier_id = s.supplier_id
        JOIN item i ON po.item_id = i.item_id
        JOIN branch b ON i.branch_id = b.branch_id
        WHERE s.name = ? AND b.business_id <> ?
        ORDER BY po.issued_at DESC
    ");
    $stmt->execute([$biz['name'], $business_id]);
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
        JOIN branch b ON sh.branch_id = b.branch_id
        WHERE s.name = ? AND b.business_id <> ?
    ");
    $stmt->execute([$biz['name'], $business_id]);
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
