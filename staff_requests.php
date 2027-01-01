<?php
require_once 'includes/app.php';
$user = require_login(['Staff']);
$msg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $rtype = $_POST['request_type'] ?? 'Other';
    $text = trim($_POST['message'] ?? '');
    if ($text !== '' && in_array($rtype, ['Pay Rise','Emergency Leave','Sick Leave','Bonus','Other'], true)) {
        $pdo->prepare("INSERT INTO staff_request (branch_id, employee_id, request_type, message) VALUES (?, ?, ?, ?)")
            ->execute([$user['branch_id'], $user['employee_id'], $rtype, $text]);
        $msg = "Request submitted to your regional manager.";
    }
}

$stmt = $pdo->prepare("SELECT * FROM staff_request WHERE employee_id = ? ORDER BY sreq_id DESC");
$stmt->execute([$user['employee_id']]);
$rows = $stmt->fetchAll();

page_header('My Requests to Manager');
?>
<?php if ($msg): ?><p class="notice ok"><?php echo h($msg); ?></p><?php endif; ?>
<form method="POST" class="card-form">
    <?php echo csrf_field(); ?>
    <select name="request_type" required>
        <option value="Pay Rise">Pay Rise</option>
        <option value="Emergency Leave">Emergency Leave</option>
        <option value="Sick Leave">Sick Leave</option>
        <option value="Bonus">Bonus</option>
        <option value="Other">Other</option>
    </select>
    <input type="text" name="message" placeholder="Write your request message..." required style="min-width:280px;">
    <button type="submit">Submit Request</button>
</form>

<table>
    <tr><th>Type</th><th>Message</th><th>Status</th><th>Manager Reply</th><th>Submitted</th></tr>
    <?php if (!$rows): ?><tr><td colspan="5">No requests submitted yet.</td></tr><?php endif; ?>
    <?php foreach ($rows as $r): ?>
        <tr>
            <td><?php echo h($r['request_type']); ?></td>
            <td><?php echo h($r['message']); ?></td>
            <td><?php echo h($r['status']); ?></td>
            <td><?php echo h($r['manager_reply'] ?: 'Awaiting response'); ?></td>
            <td><?php echo h($r['created_at']); ?></td>
        </tr>
    <?php endforeach; ?>
</table>
<?php page_footer(); ?>
