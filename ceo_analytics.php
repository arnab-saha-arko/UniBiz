<?php
require_once 'includes/app.php';
$user = require_login(['CEO']);
$business_id = (int)$user['business_id'];
$branches = business_branches($pdo, $business_id);

$sel_branch = isset($_GET['branch_id']) ? (int)$_GET['branch_id'] : (int)($branches[0]['branch_id'] ?? 0);
$confirmed = isset($_GET['confirm']) || isset($_GET['branch_id']);
$year_now = (int)($_GET['year'] ?? date('Y'));
$year_prev = $year_now - 1;
$sel_product = isset($_GET['item_id']) ? (int)$_GET['item_id'] : 0;

// Fetch inventory for selected branch
$items = [];
if ($confirmed && $sel_branch > 0) {
    $st = $pdo->prepare("SELECT * FROM item WHERE branch_id = ? ORDER BY name");
    $st->execute([$sel_branch]);
    $items = $st->fetchAll();
}

// Fetch all products of this business for graph selector
$p_st = $pdo->prepare("SELECT i.item_id, i.sku, i.name, b.branch_name FROM item i JOIN branch b ON b.branch_id = i.branch_id WHERE b.business_id = ? ORDER BY i.name");
$p_st->execute([$business_id]);
$all_products = $p_st->fetchAll();

// Monthly Sales comparison (Last year vs This year)
$sales_now = array_fill(1, 12, 0.0);
$sales_prev = array_fill(1, 12, 0.0);
$sql_sales = "SELECT YEAR(d.dispatched_at) AS yr, MONTH(d.dispatched_at) AS mo, SUM(ol.quantity * ol.unit_price_at_sale) AS total
              FROM order_dispatch d
              JOIN order_line ol ON ol.dispatch_id = d.dispatch_id
              JOIN employee e ON e.employee_id = d.employee_id
              JOIN branch b ON b.branch_id = e.branch_id
              WHERE b.business_id = ? AND YEAR(d.dispatched_at) IN (?, ?)";
$args = [$business_id, $year_now, $year_prev];
if ($sel_product > 0) {
    $sql_sales .= " AND ol.item_id = ?";
    $args[] = $sel_product;
}
$sql_sales .= " GROUP BY yr, mo";
$sst = $pdo->prepare($sql_sales);
$sst->execute($args);
foreach ($sst->fetchAll() as $row) {
    if ((int)$row['yr'] === $year_now) $sales_now[(int)$row['mo']] = (float)$row['total'];
    if ((int)$row['yr'] === $year_prev) $sales_prev[(int)$row['mo']] = (float)$row['total'];
}

$annual_rev = array_sum($sales_now);
$monthly_rev = $sales_now[(int)date('n')] ?? 0.0;

// Budget expenditure by branch
$bud_st = $pdo->prepare("
    SELECT b.branch_name,
           COALESCE((SELECT SUM(total_budget) FROM branch_budget bb WHERE bb.branch_id = b.branch_id), 0) AS assigned,
           COALESCE((SELECT SUM(amount) FROM budget_allocation ba WHERE ba.branch_id = b.branch_id), 0) AS spent
    FROM branch b WHERE b.business_id = ? ORDER BY b.branch_id");
$bud_st->execute([$business_id]);
$branch_budgets = $bud_st->fetchAll();
$afs_cost_st = $pdo->prepare("SELECT COALESCE(SUM(total_cost), 0) FROM annual_financial_summary WHERE business_id = ? AND summary_year = ?");
$afs_cost_st->execute([$business_id, $year_now]);
$annual_cost = (float)$afs_cost_st->fetchColumn();
$monthly_cost = $annual_cost / 12;


// 10-Year Annual Comparison (2017-2026 + 2027 YTD) from annual_financial_summary
$yr_st = $pdo->prepare("
    SELECT summary_year,
           SUM(total_sales) AS sales,
           SUM(total_cost) AS cost
    FROM annual_financial_summary
    WHERE business_id = ? AND summary_year BETWEEN 2017 AND 2027
    GROUP BY summary_year
    ORDER BY summary_year
");
$yr_st->execute([$business_id]);
$ten_year_data = $yr_st->fetchAll();

page_header('CEO Business Status, Catalog & Financials');
?>
<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>

<div class="stats">
    <a><strong><?php echo number_format($annual_rev, 2); ?></strong>Annual Revenue (<?php echo $year_now; ?>)</a>
    <a><strong><?php echo number_format($monthly_rev, 2); ?></strong>Monthly Revenue</a>
    <a><strong><?php echo number_format($annual_cost, 2); ?></strong>Annual Budget Spent</a>
    <a><strong><?php echo number_format($monthly_cost, 2); ?></strong>Avg Monthly Cost</a>
</div>

<h2>Monthly Sales Comparison (<?php echo $year_prev; ?> vs <?php echo $year_now; ?>)</h2>
<form method="GET" class="card-form">
    <label>Year: <input type="number" name="year" value="<?php echo $year_now; ?>" style="width:90px;"></label>
    <label>Product Graph Filter:
        <select name="item_id">
            <option value="0">All Products (Default)</option>
            <?php foreach ($all_products as $ap): ?>
                <option value="<?php echo (int)$ap['item_id']; ?>" <?php echo $sel_product === (int)$ap['item_id'] ? 'selected' : ''; ?>>
                    <?php echo h($ap['sku'].' - '.$ap['name'].' ('.$ap['branch_name'].')'); ?>
                </option>
            <?php endforeach; ?>
        </select>
    </label>
    <input type="hidden" name="branch_id" value="<?php echo $sel_branch; ?>">
    <button type="submit">Update Graph</button>
</form>
<canvas id="salesChart" height="90"></canvas>


<h2>10-Year Business Comparison (2017–2027)</h2>
<canvas id="tenYearChart" height="80"></canvas>

<h2>Branch Comparison & Budget Expenditure</h2>
<table>
    <tr><th>Branch</th><th>Total Budget Assigned</th><th>Allocated / Spent</th><th>Remaining</th></tr>
    <?php foreach ($branch_budgets as $bb): ?>
        <tr>
            <td><?php echo h($bb['branch_name']); ?></td>
            <td><?php echo number_format((float)$bb['assigned'], 2); ?></td>
            <td><?php echo number_format((float)$bb['spent'], 2); ?></td>
            <td><?php echo number_format((float)$bb['assigned'] - (float)$bb['spent'], 2); ?></td>
        </tr>
    <?php endforeach; ?>
</table>
<canvas id="branchChart" height="75"></canvas>

<h2>Product / Catalog (Select Branch & Confirm)</h2>
<form method="GET" class="card-form">
    <select name="branch_id" required>
        <?php foreach ($branches as $b): ?>
            <option value="<?php echo (int)$b['branch_id']; ?>" <?php echo $sel_branch === (int)$b['branch_id'] ? 'selected' : ''; ?>>
                <?php echo h($b['branch_name']); ?>
            </option>
        <?php endforeach; ?>
    </select>
    <input type="hidden" name="confirm" value="1">
    <input type="hidden" name="year" value="<?php echo $year_now; ?>">
    <button type="submit">Confirm Branch</button>
</form>

<div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin:10px 0;">
    <input type="text" id="invSearch" placeholder="Search by SKU, Name, or Price..." oninput="filterInv()" style="min-width:260px;">
    <button type="button" onclick="setFilter('all')">All</button>
    <button type="button" onclick="setFilter('low')">Low Stock</button>
    <button type="button" onclick="setFilter('sku')">By SKU</button>
    <button type="button" onclick="setFilter('name')">By Name</button>
    <button type="button" onclick="setFilter('price')">By Price</button>
</div>

<table id="invTable">
    <tr><th>SKU</th><th>Name</th><th>Kind</th><th>Unit Price</th><th>Stock</th><th>Reorder Threshold</th><th>Status</th></tr>
    <?php if (!$items): ?><tr><td colspan="7">No inventory items for this branch.</td></tr><?php endif; ?>
    <?php foreach ($items as $it): $is_low = (int)$it['stock_on_hand'] <= (int)$it['reorder_threshold']; ?>
        <tr data-sku="<?php echo h(strtolower($it['sku'])); ?>"
            data-name="<?php echo h(strtolower($it['name'])); ?>"
            data-price="<?php echo h($it['unit_price']); ?>"
            data-low="<?php echo $is_low ? '1' : '0'; ?>">
            <td><?php echo h($it['sku']); ?></td>
            <td><?php echo h($it['name']); ?></td>
            <td><?php echo h($it['item_kind']); ?></td>
            <td><?php echo number_format((float)$it['unit_price'], 2); ?></td>
            <td><?php echo (int)$it['stock_on_hand']; ?></td>
            <td><?php echo (int)$it['reorder_threshold']; ?></td>
            <td><?php echo $is_low ? '<strong style="color:#c0392b;">Low Stock</strong>' : 'OK'; ?></td>
        </tr>
    <?php endforeach; ?>
</table>

<script>
let mode = 'all';
function setFilter(m){ mode = m; filterInv(); }
function filterInv(){
    const q = document.getElementById('invSearch').value.toLowerCase().trim();
    document.querySelectorAll('#invTable tr[data-sku]').forEach(tr => {
        if (mode === 'low') { tr.style.display = tr.dataset.low === '1' ? '' : 'none'; return; }
        if (!q) { tr.style.display = ''; return; }
        if (mode === 'sku') tr.style.display = tr.dataset.sku.includes(q) ? '' : 'none';
        else if (mode === 'name') tr.style.display = tr.dataset.name.includes(q) ? '' : 'none';
        else if (mode === 'price') tr.style.display = tr.dataset.price.includes(q) ? '' : 'none';
        else tr.style.display = (tr.dataset.sku+tr.dataset.name+tr.dataset.price).includes(q) ? '' : 'none';
    });
}
const months = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
new Chart(document.getElementById('salesChart'), {
    type: 'line',
    data: {
        labels: months,
        datasets: [
            { label: '<?php echo $year_now; ?> Sales', data: <?php echo json_encode(array_values($sales_now)); ?>, borderColor: '#2563eb', backgroundColor: 'rgba(37,99,235,0.1)', tension: 0.25 },
            { label: '<?php echo $year_prev; ?> Sales', data: <?php echo json_encode(array_values($sales_prev)); ?>, borderColor: '#94a3b8', borderDash: [5,5], tension: 0.25 }
        ]
    },
    options: { scales: { y: { beginAtZero: true, title: { display: true, text: 'Total Sales in a Month' } } } }
});
new Chart(document.getElementById('branchChart'), {
    type: 'bar',
    data: {
        labels: <?php echo json_encode(array_column($branch_budgets, 'branch_name')); ?>,
        datasets: [
            { label: 'Assigned Budget', data: <?php echo json_encode(array_map('floatval', array_column($branch_budgets, 'assigned'))); ?>, backgroundColor: '#1e3a8a' },
            { label: 'Spent / Allocated', data: <?php echo json_encode(array_map('floatval', array_column($branch_budgets, 'spent'))); ?>, backgroundColor: '#0f766e' }
        ]
    },
    options: { scales: { y: { beginAtZero: true } } }
});

new Chart(document.getElementById('tenYearChart'), {
    type: 'bar',
    data: {
        labels: <?php echo json_encode(array_column($ten_year_data, 'summary_year')); ?>,
        datasets: [
            { label: 'Annual Sales', data: <?php echo json_encode(array_map('floatval', array_column($ten_year_data, 'sales'))); ?>, backgroundColor: '#2563eb' },
            { label: 'Annual Cost', data: <?php echo json_encode(array_map('floatval', array_column($ten_year_data, 'cost'))); ?>, backgroundColor: '#f59e0b' }
        ]
    },
    options: { scales: { y: { beginAtZero: true, title: { display: true, text: 'Amount' } } } }
});
</script>
<?php page_footer(); ?>
