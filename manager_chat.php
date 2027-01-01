<?php
require_once 'includes/app.php';
$user = workspace_user($pdo, ['CEO', 'Manager']);
$branch_id = (int)$user['branch_id'];
$business_id = (int)$user['business_id'];
$msg = '';

$other_stmt = $pdo->prepare("SELECT branch_id, branch_name, location FROM branch WHERE business_id = ? AND branch_id <> ? ORDER BY branch_id");
$other_stmt->execute([$business_id, $branch_id]);
$other_branches = $other_stmt->fetchAll();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $to_branch = (int)($_POST['recipient_branch_id'] ?? 0);
    $text = trim($_POST['message'] ?? '');
    if ($to_branch > 0 && $text !== '') {
        $pdo->prepare("INSERT INTO manager_chat (business_id, sender_branch_id, sender_id, recipient_branch_id, message)
                       VALUES (?, ?, ?, ?, ?)")
            ->execute([$business_id, $branch_id, $user['employee_id'], $to_branch, $text]);
        $msg = "Message sent to regional manager.";
    }
}

$c_stmt = $pdo->prepare("
    SELECT c.*, sb.branch_name AS from_branch, rb.branch_name AS to_branch, e.first_name, e.last_name
    FROM manager_chat c
    JOIN branch sb ON sb.branch_id = c.sender_branch_id
    JOIN branch rb ON rb.branch_id = c.recipient_branch_id
    JOIN employee e ON e.employee_id = c.sender_id
    WHERE c.business_id = ? AND (c.sender_branch_id = ? OR c.recipient_branch_id = ?)
    ORDER BY c.chat_id DESC");
$c_stmt->execute([$business_id, $branch_id, $branch_id]);
$chats = $c_stmt->fetchAll();

page_header('Inter-Branch Manager Chat', ['switch' => true]);
?>
<?php if ($msg): ?><p class="notice ok"><?php echo h($msg); ?></p><?php endif; ?>
<p>Coordinate emergency inventory transfers with other regional managers in your company.</p>
<form method="POST" class="card-form">
    <?php echo csrf_field(); ?>
    <select name="recipient_branch_id" required>
        <option value="">Select branch...</option>
        <?php foreach ($other_branches as $ob): ?>
            <option value="<?php echo (int)$ob['branch_id']; ?>"><?php echo h($ob['branch_name'] . ' (' . $ob['location'] . ')'); ?></option>
        <?php endforeach; ?>
    </select>
    <input type="text" name="message" placeholder="Ask about emergency inventory availability..." required style="min-width:280px;">
    <button type="submit">Send Message</button>
</form>

<table>
    <tr><th>From Branch</th><th>To Branch</th><th>Sender</th><th>Message</th><th>Time</th></tr>
    <?php if (!$chats): ?><tr><td colspan="5">No inter-branch messages yet.</td></tr><?php endif; ?>
    <?php foreach ($chats as $c): ?>
        <tr>
            <td><?php echo h($c['from_branch']); ?></td>
            <td><?php echo h($c['to_branch']); ?></td>
            <td><?php echo h($c['first_name'].' '.$c['last_name']); ?></td>
            <td><?php echo h($c['message']); ?></td>
            <td><?php echo h($c['created_at']); ?></td>
        </tr>
    <?php endforeach; ?>
</table>
<?php page_footer(); ?>
