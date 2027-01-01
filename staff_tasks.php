<?php
require_once 'includes/app.php';
$user = require_login(['Staff']);
$msg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $tid = (int)($_POST['task_id'] ?? 0);
    $st = in_array($_POST['status'] ?? '', ['Pending','In Progress','Completed'], true) ? $_POST['status'] : 'Pending';
    $pdo->prepare("UPDATE staff_task SET status = ? WHERE task_id = ? AND assigned_to = ?")
        ->execute([$st, $tid, $user['employee_id']]);
    $msg = "Task status updated.";
}

$stmt = $pdo->prepare("SELECT t.*, e.first_name, e.last_name FROM staff_task t JOIN employee e ON e.employee_id = t.assigned_by WHERE t.assigned_to = ? ORDER BY t.task_id DESC");
$stmt->execute([$user['employee_id']]);
$tasks = $stmt->fetchAll();

page_header('Task Assigned');
?>
<?php if ($msg): ?><p class="notice ok"><?php echo h($msg); ?></p><?php endif; ?>
<table>
    <tr><th>Title</th><th>Instructions</th><th>Assigned By</th><th>Inventory Permission</th><th>Status</th><th>Update</th></tr>
    <?php if (!$tasks): ?><tr><td colspan="6">No tasks assigned to you yet.</td></tr><?php endif; ?>
    <?php foreach ($tasks as $t): ?>
        <tr>
            <td><?php echo h($t['title']); ?></td>
            <td><?php echo h($t['instructions']); ?></td>
            <td><?php echo h($t['first_name'].' '.$t['last_name']); ?></td>
            <td><?php echo $t['can_alter_inventory'] ? '<strong>Allowed to Alter Inventory</strong>' : 'Read-only'; ?></td>
            <td><?php echo h($t['status']); ?></td>
            <td>
                <form method="POST">
                    <?php echo csrf_field(); ?>
                    <input type="hidden" name="task_id" value="<?php echo (int)$t['task_id']; ?>">
                    <select name="status">
                        <?php foreach (['Pending','In Progress','Completed'] as $s): ?>
                            <option value="<?php echo $s; ?>" <?php echo $t['status'] === $s ? 'selected' : ''; ?>><?php echo $s; ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button type="submit">Save</button>
                </form>
            </td>
        </tr>
    <?php endforeach; ?>
</table>
<?php page_footer(); ?>
