<?php
require_once 'includes/app.php';
$user = workspace_user($pdo, ['CEO', 'Manager']);
$branch_id = (int)$user['branch_id'];
$msg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $id = (int)($_POST['sreq_id'] ?? 0);
    $status = in_array($_POST['status'] ?? '', ['Approved','Rejected','Open'], true) ? $_POST['status'] : 'Open';
    $reply = trim($_POST['manager_reply'] ?? '');
    $pdo->prepare("UPDATE staff_request SET status = ?, manager_reply = ? WHERE sreq_id = ? AND branch_id = ?")
        ->execute([$status, $reply, $id, $branch_id]);
    $msg = "Staff request updated.";
}

$stmt = $pdo->prepare("SELECT r.*, e.first_name, e.last_name FROM staff_request r JOIN employee e ON e.employee_id = r.employee_id WHERE r.branch_id = ? ORDER BY r.sreq_id DESC");
$stmt->execute([$branch_id]);
$rows = $stmt->fetchAll();

page_header('Staff Requests', ['switch' => true]);
?>
<?php if ($msg): ?><p class="notice ok"><?php echo h($msg); ?></p><?php endif; ?>
<table>
    <tr><th>Staff</th><th>Type</th><th>Message</th><th>Status</th><th>Manager Response</th></tr>
    <?php if (!$rows): ?><tr><td colspan="5">No staff requests yet.</td></tr><?php endif; ?>
    <?php foreach ($rows as $r): ?>
        <tr>
            <td><?php echo h($r['first_name'].' '.$r['last_name'].' ('.$r['employee_id'].')'); ?></td>
            <td><?php echo h($r['request_type']); ?></td>
            <td><?php echo h($r['message']); ?></td>
            <td><?php echo h($r['status']); ?></td>
            <td>
                <form method="POST">
                    <?php echo csrf_field(); ?>
                    <input type="hidden" name="sreq_id" value="<?php echo (int)$r['sreq_id']; ?>">
                    <input type="text" name="manager_reply" value="<?php echo h($r['manager_reply'] ?? ''); ?>" placeholder="Write reply..." required>
                    <button type="submit" name="status" value="Approved">Approve</button>
                    <button type="submit" name="status" value="Rejected">Reject</button>
                </form>
            </td>
        </tr>
    <?php endforeach; ?>
</table>
<?php page_footer(); ?>
