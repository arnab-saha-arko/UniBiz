<?php
require_once 'includes/app.php';
$user = require_login();
$role = $user['role'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $ok = post_update($pdo, $user, (int)($_POST['target'] ?? 0), (string)($_POST['message'] ?? ''));
    $_SESSION['flash'] = $ok ? ['good', 'Update posted.'] : ['bad', 'Write a message of up to 240 characters.'];
    header('Location: activity_log.php');
    exit;
}
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

// Remember which entries are new before marking them read.
$new_ids = array_column(unread_logs($pdo, $user), 'log_id');
$latest = (int)$pdo->query("SELECT COALESCE(MAX(log_id), 0) FROM activity_log")->fetchColumn();
$pdo->prepare("UPDATE employee SET last_seen_log_id = ? WHERE employee_id = ?")->execute([$latest, $user['employee_id']]);

$where = $role === 'CEO' ? 'b.business_id = ?' : 'l.branch_id = ?';
$stmt = $pdo->prepare("
    SELECT l.log_id, l.message, l.logged_at, b.branch_name,
           e.first_name, e.last_name, e.role
    FROM activity_log l
    JOIN branch b ON l.branch_id = b.branch_id
    LEFT JOIN employee e ON l.employee_id = e.employee_id
    WHERE $where
    ORDER BY l.log_id DESC
    LIMIT 100
");
$stmt->execute([$role === 'CEO' ? $user['business_id'] : $user['branch_id']]);
$logs = $stmt->fetchAll();

page_header('Activity log', ['quiet' => true]);
?>
<?php if ($flash): ?><p class="flash <?php echo h($flash[0]); ?>"><?php echo h($flash[1]); ?></p><?php endif; ?>
<form method="POST" action="activity_log.php" class="card compose">
    <?php echo csrf_field(); ?>
    <?php if ($role === 'CEO'): ?>
        <select name="target" aria-label="Send to">
            <option value="0">All branches</option>
            <?php foreach (business_branches($pdo, (int)$user['business_id']) as $b): ?>
                <option value="<?php echo (int)$b['branch_id']; ?>"><?php echo h($b['branch_name']); ?></option>
            <?php endforeach; ?>
        </select>
    <?php endif; ?>
    <input type="text" name="message" maxlength="240" aria-label="Message" placeholder="<?php echo $role === 'Staff' ? 'Tell your branch manager something' : 'Write an update for your team'; ?>" required>
    <button type="submit">Post update</button>
</form>

<table>
    <tr><th>Time</th><th>Branch</th><th>From</th><th>Message</th></tr>
    <?php if (!$logs): ?><tr><td colspan="4">Nothing recorded yet. Post the first update above.</td></tr><?php endif; ?>
    <?php foreach ($logs as $l): $new = in_array($l['log_id'], $new_ids); ?>
        <tr class="<?php echo $new ? 'new' : ''; ?>">
            <td><?php echo h($l['logged_at']); ?></td>
            <td><?php echo h($l['branch_name']); ?></td>
            <td><?php echo $l['first_name'] ? h($l['first_name'] . ' ' . $l['last_name'] . ', ' . $l['role']) : 'System'; ?></td>
            <td><?php if ($new): ?><b class="badge">New</b> <?php endif; ?><?php echo h($l['message']); ?></td>
        </tr>
    <?php endforeach; ?>
</table>
<?php page_footer(); ?>
