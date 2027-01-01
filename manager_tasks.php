<?php
require_once 'includes/app.php';
$user = workspace_user($pdo, ['CEO', 'Manager']);
$branch_id = (int)$user['branch_id'];
$msg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $to = trim($_POST['assigned_to'] ?? '');
    $title = trim($_POST['title'] ?? '');
    $inst = trim($_POST['instructions'] ?? '');
    $can_inv = !empty($_POST['can_alter_inventory']) ? 1 : 0;
    if ($to !== '' && $title !== '' && $inst !== '') {
        $pdo->prepare("INSERT INTO staff_task (branch_id, assigned_to, assigned_by, title, instructions, can_alter_inventory)
                       VALUES (?, ?, ?, ?, ?, ?)")
            ->execute([$branch_id, $to, $user['employee_id'], $title, $inst, $can_inv]);
        $note = "TASK ASSIGNED to $to: $title" . ($can_inv ? " [Inventory alter permission GRANTED]" : "");
        $pdo->prepare("INSERT INTO activity_log (branch_id, employee_id, message) VALUES (?, ?, ?)")
            ->execute([$branch_id, $user['employee_id'], $note]);
        $msg = "Task assigned and staff notified.";
    }
}

$s_stmt = $pdo->prepare("SELECT employee_id, first_name, last_name FROM employee WHERE branch_id = ? AND role = 'Staff' ORDER BY first_name");
$s_stmt->execute([$branch_id]);
$staff = $s_stmt->fetchAll();

$t_stmt = $pdo->prepare("SELECT t.*, e.first_name, e.last_name FROM staff_task t JOIN employee e ON e.employee_id = t.assigned_to WHERE t.branch_id = ? ORDER BY t.task_id DESC");
$t_stmt->execute([$branch_id]);
$tasks = $t_stmt->fetchAll();

page_header('Assign Tasks to Staff', ['switch' => true]);
?>
<?php if ($msg): ?><p class="notice ok"><?php echo h($msg); ?></p><?php endif; ?>
<form method="POST" class="card-form">
    <?php echo csrf_field(); ?>
    <select name="assigned_to" required>
        <option value="">Select Staff...</option>
        <?php foreach ($staff as $s): ?>
            <option value="<?php echo h($s['employee_id']); ?>"><?php echo h($s['employee_id'] . ' - ' . $s['first_name'] . ' ' . $s['last_name']); ?></option>
        <?php endforeach; ?>
    </select>
    <input type="text" name="title" placeholder="Task title (e.g. Cashier Duty)" required>
    <textarea name="instructions" placeholder="Write task instructions for staff..." rows="3" required style="width:100%;max-width:520px;"></textarea>
    <label style="display:inline-flex;align-items:center;gap:6px;">
        <input type="checkbox" name="can_alter_inventory" value="1">
        Allow this staff member to alter inventory (e.g. Cashier today)
    </label>
    <button type="submit">Assign Task</button>
</form>

<h2>Assigned Tasks History</h2>
<table>
    <tr><th>Staff</th><th>Title</th><th>Instructions</th><th>Inventory Permission</th><th>Status</th><th>Assigned At</th></tr>
    <?php if (!$tasks): ?><tr><td colspan="6">No tasks assigned yet.</td></tr><?php endif; ?>
    <?php foreach ($tasks as $t): ?>
        <tr>
            <td><?php echo h($t['first_name'].' '.$t['last_name'].' ('.$t['assigned_to'].')'); ?></td>
            <td><?php echo h($t['title']); ?></td>
            <td><?php echo h($t['instructions']); ?></td>
            <td><?php echo $t['can_alter_inventory'] ? '<strong>Allowed</strong>' : 'Read-only'; ?></td>
            <td><?php echo h($t['status']); ?></td>
            <td><?php echo h($t['created_at']); ?></td>
        </tr>
    <?php endforeach; ?>
</table>
<?php page_footer(); ?>
