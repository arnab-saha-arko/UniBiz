<?php
require_once 'includes/app.php';
$user = require_login(['CEO']);
$business_id = (int)$user['business_id'];
$msg = ''; $err = '';
$month = $_GET['month'] ?? date('Y-m');
$cat = $_GET['cat'] ?? 'Goal';
if (!in_array($cat, ['Goal','Feedback','Criticism','Query'], true)) $cat = 'Goal';
$branches = business_branches($pdo, $business_id);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if ($action === 'set_budget') {
        $bid = (int)($_POST['branch_id'] ?? 0);
        $bmonth = trim($_POST['budget_month'] ?? $month);
        $amt = max(0, (float)($_POST['total_budget'] ?? 0));
        $stmt = $pdo->prepare("INSERT INTO branch_budget (branch_id, budget_month, total_budget, assigned_by)
                               VALUES (?, ?, ?, ?)
                               ON DUPLICATE KEY UPDATE total_budget = VALUES(total_budget), assigned_by = VALUES(assigned_by)");
        $stmt->execute([$bid, $bmonth, $amt, $user['employee_id']]);
        $msg = "Monthly budget updated for $bmonth.";
    }
    if ($action === 'reply_budget_req') {
        $rid = (int)($_POST['req_id'] ?? 0);
        $status = ($_POST['status'] ?? '') === 'Approved' ? 'Approved' : 'Rejected';
        $reply = trim($_POST['ceo_reply'] ?? '');
        $pdo->prepare("UPDATE budget_request SET status = ?, ceo_reply = ? WHERE req_id = ?")
            ->execute([$status, $reply, $rid]);
        if ($status === 'Approved') {
            $rq = $pdo->prepare("SELECT branch_id, budget_month, amount FROM budget_request WHERE req_id = ?");
            $rq->execute([$rid]);
            if ($row = $rq->fetch()) {
                $pdo->prepare("INSERT INTO branch_budget (branch_id, budget_month, total_budget, assigned_by)
                               VALUES (?, ?, ?, ?)
                               ON DUPLICATE KEY UPDATE total_budget = total_budget + VALUES(total_budget)")
                    ->execute([$row['branch_id'], $row['budget_month'], $row['amount'], $user['employee_id']]);
            }
        }
        $msg = "Budget request marked as $status.";
    }
    if ($action === 'send_msg') {
        $bid = (int)($_POST['branch_id'] ?? 0);
        $mcat = $_POST['category'] ?? 'Goal';
        $text = trim($_POST['message'] ?? '');
        $pid = !empty($_POST['parent_id']) ? (int)$_POST['parent_id'] : null;
        if ($text !== '' && in_array($mcat, ['Goal','Feedback','Criticism','Query'], true)) {
            $pdo->prepare("INSERT INTO ceo_manager_message (business_id, branch_id, sender_id, sender_role, category, parent_id, message)
                           VALUES (?, ?, ?, 'CEO', ?, ?, ?)")
                ->execute([$business_id, $bid, $user['employee_id'], $mcat, $pid, $text]);
            $msg = "Message sent to branch manager.";
        }
    }
}

$b_stmt = $pdo->prepare("SELECT bb.*, b.branch_name FROM branch_budget bb JOIN branch b ON b.branch_id = bb.branch_id WHERE b.business_id = ? ORDER BY bb.budget_month DESC, b.branch_name");
$b_stmt->execute([$business_id]);
$budgets = $b_stmt->fetchAll();

$r_stmt = $pdo->prepare("SELECT br.*, b.branch_name, e.first_name, e.last_name FROM budget_request br JOIN branch b ON b.branch_id = br.branch_id JOIN employee e ON e.employee_id = br.requested_by WHERE b.business_id = ? ORDER BY br.req_id DESC");
$r_stmt->execute([$business_id]);
$breqs = $r_stmt->fetchAll();

$m_stmt = $pdo->prepare("SELECT m.*, b.branch_name, e.first_name, e.last_name FROM ceo_manager_message m JOIN branch b ON b.branch_id = m.branch_id JOIN employee e ON e.employee_id = m.sender_id WHERE m.business_id = ? AND m.category = ? ORDER BY m.msg_id DESC");
$m_stmt->execute([$business_id, $cat]);
$messages = $m_stmt->fetchAll();

page_header('CEO Comms & Branch Budgets');
?>
<?php if ($msg): ?><p class="notice ok"><?php echo h($msg); ?></p><?php endif; ?>
<?php if ($err): ?><p class="notice err"><?php echo h($err); ?></p><?php endif; ?>

<h2>Assign Monthly Branch Budget (Single Total)</h2>
<form method="POST" class="card-form">
    <?php echo csrf_field(); ?>
    <input type="hidden" name="action" value="set_budget">
    <select name="branch_id" required>
        <?php foreach ($branches as $b): ?><option value="<?php echo (int)$b['branch_id']; ?>"><?php echo h($b['branch_name']); ?></option><?php endforeach; ?>
    </select>
    <input type="month" name="budget_month" value="<?php echo h($month); ?>" required>
    <input type="number" step="0.01" min="0" name="total_budget" placeholder="Total Monthly Budget" required>
    <button type="submit">Assign Budget</button>
</form>

<table>
    <tr><th>Month</th><th>Branch</th><th>Total Assigned</th><th>Updated</th></tr>
    <?php if (!$budgets): ?><tr><td colspan="4">No budgets assigned yet.</td></tr><?php endif; ?>
    <?php foreach ($budgets as $bg): ?>
        <tr><td><?php echo h($bg['budget_month']); ?></td><td><?php echo h($bg['branch_name']); ?></td><td><?php echo number_format((float)$bg['total_budget'], 2); ?></td><td><?php echo h($bg['updated_at']); ?></td></tr>
    <?php endforeach; ?>
</table>

<h2>Manager Budget Requests</h2>
<table>
    <tr><th>Branch</th><th>Requested By</th><th>Month</th><th>Amount</th><th>Reason</th><th>Status</th><th>Action</th></tr>
    <?php if (!$breqs): ?><tr><td colspan="7">No budget requests.</td></tr><?php endif; ?>
    <?php foreach ($breqs as $r): ?>
        <tr>
            <td><?php echo h($r['branch_name']); ?></td>
            <td><?php echo h($r['first_name'].' '.$r['last_name']); ?></td>
            <td><?php echo h($r['budget_month']); ?></td>
            <td><?php echo number_format((float)$r['amount'], 2); ?></td>
            <td><?php echo h($r['reason']); ?></td>
            <td><?php echo h($r['status']); ?><?php if ($r['ceo_reply']): ?><br><small><?php echo h($r['ceo_reply']); ?></small><?php endif; ?></td>
            <td>
                <?php if ($r['status'] === 'Pending'): ?>
                <form method="POST">
                    <?php echo csrf_field(); ?>
                    <input type="hidden" name="action" value="reply_budget_req">
                    <input type="hidden" name="req_id" value="<?php echo (int)$r['req_id']; ?>">
                    <input type="text" name="ceo_reply" placeholder="Reply note" required>
                    <button type="submit" name="status" value="Approved">Approve</button>
                    <button type="submit" name="status" value="Rejected">Reject</button>
                </form>
                <?php else: ?>—<?php endif; ?>
            </td>
        </tr>
    <?php endforeach; ?>
</table>

<h2>Direct Messaging with Managers</h2>
<p class="tabs">
    <?php foreach (['Goal','Feedback','Criticism','Query'] as $c): ?>
        <a href="ceo_comms.php?cat=<?php echo h($c); ?>" class="<?php echo $cat === $c ? 'on' : ''; ?>"><?php echo h($c); ?></a>
    <?php endforeach; ?>
</p>
<form method="POST" class="card-form">
    <?php echo csrf_field(); ?>
    <input type="hidden" name="action" value="send_msg">
    <input type="hidden" name="category" value="<?php echo h($cat); ?>">
    <select name="branch_id" required>
        <?php foreach ($branches as $b): ?><option value="<?php echo (int)$b['branch_id']; ?>"><?php echo h($b['branch_name']); ?></option><?php endforeach; ?>
    </select>
    <input type="text" name="message" placeholder="Write <?php echo h($cat); ?> message..." required style="min-width:260px;">
    <button type="submit">Send <?php echo h($cat); ?></button>
</form>

<table>
    <tr><th>Branch</th><th>From</th><th>Message</th><th>Date</th><th>Reply</th></tr>
    <?php if (!$messages): ?><tr><td colspan="5">No <?php echo h($cat); ?> messages yet.</td></tr><?php endif; ?>
    <?php foreach ($messages as $m): ?>
        <tr>
            <td><?php echo h($m['branch_name']); ?></td>
            <td><?php echo h($m['sender_role'] . ': ' . $m['first_name']); ?></td>
            <td><?php echo h($m['message']); ?></td>
            <td><?php echo h($m['created_at']); ?></td>
            <td>
                <form method="POST">
                    <?php echo csrf_field(); ?>
                    <input type="hidden" name="action" value="send_msg">
                    <input type="hidden" name="branch_id" value="<?php echo (int)$m['branch_id']; ?>">
                    <input type="hidden" name="category" value="<?php echo h($cat); ?>">
                    <input type="hidden" name="parent_id" value="<?php echo (int)$m['msg_id']; ?>">
                    <input type="text" name="message" placeholder="Reply..." required>
                    <button type="submit">Reply</button>
                </form>
            </td>
        </tr>
    <?php endforeach; ?>
</table>
<?php page_footer(); ?>
