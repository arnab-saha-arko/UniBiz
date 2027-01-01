<p><a href="business_public.php?id=<?php echo $business_id; ?>">View public profile</a></p>
    <?php if ($message): ?><p style="color: green;"><strong><?php echo htmlspecialchars($message); ?></strong></p><?php endif; ?>
    <?php if ($error): ?><p style="color: red;"><strong><?php echo htmlspecialchars($error); ?></strong></p><?php endif; ?>

    <h3>Private Registration &amp; Business Profile</h3>
    <table border="1" cellpadding="6" cellspacing="0">
        <tr><th>Business Name</th><td><?php echo htmlspecialchars($biz['name']); ?></td><th>Type</th><td><?php echo htmlspecialchars($biz['business_type']); ?></td></tr>
        <tr><th>BIN</th><td><?php echo htmlspecialchars($biz['bin_no'] ?? 'N/A'); ?></td><th>E-TIN</th><td><?php echo htmlspecialchars($biz['etin_no'] ?? 'N/A'); ?></td></tr>
        <tr><th>Trade ID</th><td><?php echo htmlspecialchars($biz['trade_id'] ?? 'N/A'); ?></td><th>Business Role</th><td><strong><?php echo htmlspecialchars($biz['business_role']); ?></strong></td></tr>
        <tr><th>Location</th><td><?php echo htmlspecialchars($biz['location'] ?? 'N/A'); ?></td><th>Contact</th><td><?php echo htmlspecialchars($biz['contact'] ?? 'N/A'); ?></td></tr>
    </table>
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
    <form method="POST" action="ceo_dashboard.php?tab=status">
        <?php echo csrf_field(); ?>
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
        <input type="number" min="0" name="reorder_threshold" placeholder="Reorder Threshold" value="5" required>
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
