<?php
require_once 'includes/app.php';
$user = workspace_user($pdo, ['CEO', 'Manager']);
$branch_id = (int)$user['branch_id'];
$business_id = (int)$user['business_id'];
$cat = $_GET['cat'] ?? 'Goal';
if (!in_array($cat, ['Goal','Feedback','Criticism','Query'], true)) $cat = 'Goal';
$month = $_GET['month'] ?? date('Y-m');
$msg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if ($action === 'send_msg') {
        $text = trim($_POST['message'] ?? '');
        $pid = !empty($_POST['parent_id']) ? (int)$_POST['parent_id'] : null;
        if ($text !== '') {
            $pdo->prepare("INSERT INTO ceo_manager_message (business_id, branch_id, sender_id, sender_role, category, parent_id, message)
                           VALUES (?, ?, ?, 'Manager', ?, ?, ?)")
                ->execute([$business_id, $branch_id, $user['employee_id'], $cat, $pid, $text]);
            $msg = "Message sent to Main (CEO).";
        }
    }
    if ($action === 'allocate') {
        $bcat = trim($_POST['alloc_category'] ?? '');
        $amt = max(0, (float)($_POST['amount'] ?? 0));
        $notes = trim($_POST['notes'] ?? '');
        if ($bcat !== '' && $amt > 0) {
            $pdo->prepare("INSERT INTO budget_allocation (branch_id, budget_month, category, amount, notes) VALUES (?, ?, ?, ?, ?)")
                ->execute([$branch_id, $month, $bcat, $amt, $notes]);
            $msg = "Budget allocated to $bcat.";
        }
    }
    if ($action === 'request_more') {
        $amt = max(0, (float)($_POST['amount'] ?? 0));
        $reason = trim($_POST['reason'] ?? '');
        if ($amt > 0 && $reason !== '') {
            $pdo->prepare("INSERT INTO budget_request (branch_id, requested_by, budget_month, amount, reason) VALUES (?, ?, ?, ?, ?)")
                ->execute([$branch_id, $user['employee_id'], $month, $amt, $reason]);
            $msg = "Extra budget request sent to CEO Dashboard.";
        }
    }
}

$bg = $pdo->prepare("SELECT total_budget FROM branch_budget WHERE branch_id = ? AND budget_month = ?");
$bg->execute([$branch_id, $month]);
$total_budget = (float)($bg->fetchColumn() ?: 0);

$al = $pdo->prepare("SELECT * FROM budget_allocation WHERE branch_id = ? AND budget_month = ? ORDER BY alloc_id DESC");
$al->execute([$branch_id, $month]);
$allocs = $al->fetchAll();
$allocated_sum = array_sum(array_map(fn($x) => (float)$x['amount'], $allocs));

$rq = $pdo->prepare("SELECT * FROM budget_request WHERE branch_id = ? ORDER BY req_id DESC");
$rq->execute([$branch_id]);
$reqs = $rq->fetchAll();

$ms = $pdo->prepare("SELECT m.*, e.first_name, e.last_name FROM ceo_manager_message m JOIN employee e ON e.employee_id = m.sender_id WHERE m.branch_id = ? AND m.category = ? ORDER BY m.msg_id DESC");
$ms->execute([$branch_id, $cat]);
$messages = $ms->fetchAll();

page_header('Main (CEO) Communication & Monthly Budget', ['switch' => true]);
?>
<?php if ($msg): ?><p class="notice ok"><?php echo h($msg); ?></p><?php endif; ?>

<h2>Monthly Budget (<?php echo h($month); ?>)</h2>
<div class="stats">
    <a><strong><?php echo number_format($total_budget, 2); ?></strong>Assigned Total Budget</a>
    <a><strong><?php echo number_format($allocated_sum, 2); ?></strong>Allocated by Manager</a>
    <a class="<?php echo ($total_budget - $allocated_sum) < 0 ? 'warn' : ''; ?>"><strong><?php echo number_format($total_budget - $allocated_sum, 2); ?></strong>Remaining</a>
</div>

<form method="POST" class="card-form">
    <?php echo csrf_field(); ?>
    <input type="hidden" name="action" value="allocate">
    <select name="alloc_category" required>
        <option value="Inventory Update">Inventory Update</option>
        <option value="Staff Salary & Bonuses">Staff Salary & Bonuses</option>
        <option value="Operations & Utilities">Operations & Utilities</option>
        <option value="Other">Other</option>
    </select>
    <input type="number" step="0.01" min="0.01" name="amount" placeholder="Amount" required>
    <input type="text" name="notes" placeholder="Notes">
    <button type="submit">Allocate</button>
</form>

<table>
    <tr><th>Category</th><th>Amount</th><th>Notes</th><th>Updated</th></tr>
    <?php if (!$allocs): ?><tr><td colspan="4">No budget allocations yet for <?php echo h($month); ?>.</td></tr><?php endif; ?>
    <?php foreach ($allocs as $a): ?>
        <tr><td><?php echo h($a['category']); ?></td><td><?php echo number_format((float)$a['amount'], 2); ?></td><td><?php echo h($a['notes']); ?></td><td><?php echo h($a['updated_at']); ?></td></tr>
    <?php endforeach; ?>
</table>

<h2>Request Extra Budget from CEO</h2>
<form method="POST" class="card-form">
    <?php echo csrf_field(); ?>
    <input type="hidden" name="action" value="request_more">
    <input type="number" step="0.01" min="0.01" name="amount" placeholder="Extra amount needed" required>
    <input type="text" name="reason" placeholder="Explain reason to CEO..." required style="min-width:260px;">
    <button type="submit">Send Request</button>
</form>

<table>
    <tr><th>Month</th><th>Amount</th><th>Reason</th><th>Status</th><th>CEO Reply</th></tr>
    <?php if (!$reqs): ?><tr><td colspan="5">No extra budget requests sent.</td></tr><?php endif; ?>
    <?php foreach ($reqs as $r): ?>
        <tr><td><?php echo h($r['budget_month']); ?></td><td><?php echo number_format((float)$r['amount'], 2); ?></td><td><?php echo h($r['reason']); ?></td><td><?php echo h($r['status']); ?></td><td><?php echo h($r['ceo_reply'] ?: '—'); ?></td></tr>
    <?php endforeach; ?>
</table>

<h2>Direct Messages with Main (CEO)</h2>
<p class="tabs">
    <?php foreach (['Goal','Feedback','Criticism','Query'] as $c): ?>
        <a href="manager_ceo.php?cat=<?php echo h($c); ?>" class="<?php echo $cat === $c ? 'on' : ''; ?>"><?php echo h($c); ?></a>
    <?php endforeach; ?>
</p>
<form method="POST" class="card-form">
    <?php echo csrf_field(); ?>
    <input type="hidden" name="action" value="send_msg">
    <input type="text" name="message" placeholder="Post <?php echo h($cat); ?> message or query to CEO..." required style="min-width:260px;">
    <button type="submit">Send</button>
</form>
<table>
    <tr><th>From</th><th>Message</th><th>Date</th><th>Reply</th></tr>
    <?php if (!$messages): ?><tr><td colspan="4">No messages in <?php echo h($cat); ?> yet.</td></tr><?php endif; ?>
    <?php foreach ($messages as $m): ?>
        <tr>
            <td><?php echo h($m['sender_role'] . ': ' . $m['first_name']); ?></td>
            <td><?php echo h($m['message']); ?></td>
            <td><?php echo h($m['created_at']); ?></td>
            <td>
                <form method="POST">
                    <?php echo csrf_field(); ?>
                    <input type="hidden" name="action" value="send_msg">
                    <input type="hidden" name="parent_id" value="<?php echo (int)$m['msg_id']; ?>">
                    <input type="text" name="message" placeholder="Reply..." required>
                    <button type="submit">Reply</button>
                </form>
            </td>
        </tr>
    <?php endforeach; ?>
</table>
<?php page_footer(); ?>
