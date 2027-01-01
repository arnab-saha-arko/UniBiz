<?php
require_once 'includes/app.php';

if (isset($_SESSION['user'])) {
    header('Location: ' . ($_SESSION['user']['role'] === 'CEO' ? 'ceo_dashboard.php' : 'dashboard.php'));
    exit;
}

$error = '';
$bin = trim($_POST['bin_no'] ?? '');
$type = ($_POST['login_type'] ?? 'main') === 'regional' ? 'regional' : 'main';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $password = trim($_POST['password'] ?? '');

    // Main = the business's CEO. Regional = a Manager or Staff member of one branch.
    $sql = "SELECT e.employee_id, e.password FROM employee e
            JOIN branch b ON e.branch_id = b.branch_id
            JOIN business biz ON b.business_id = biz.business_id
            WHERE biz.bin_no = ?";
    $args = [$bin];
    if ($type === 'main') {
        $sql .= " AND e.role = 'CEO'";
    } else {
        $sql .= " AND e.role IN ('Manager', 'Staff') AND b.branch_id = ? AND e.employee_id = ?";
        array_push($args, (int)($_POST['branch_id'] ?? 0), trim($_POST['employee_id'] ?? ''));
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($args);

    foreach ($stmt->fetchAll() as $row) {
        if (password_matches($password, $row['password'])) {
            if (password_get_info($row['password'])['algoName'] === 'unknown') {
                $pdo->prepare("UPDATE employee SET password = ? WHERE employee_id = ?")
                    ->execute([password_hash($password, PASSWORD_DEFAULT), $row['employee_id']]);
            }
            sign_in($pdo, $row['employee_id']);
            header('Location: ' . ($type === 'main' ? 'ceo_dashboard.php' : 'dashboard.php'));
            exit;
        }
    }
    $error = $type === 'main'
        ? 'No main account matches that BIN and password.'
        : 'No regional account matches those details. Check the BIN, Branch ID, Employee ID and password.';
}

page_header('Log in', ['quiet' => true]);
?>
<?php if ($error): ?><p class="flash bad"><?php echo h($error); ?></p><?php endif; ?>
<form method="POST" action="login.php" class="card form">
    <?php echo csrf_field(); ?>
    <label>BIN (Business Identification Number)
        <input type="text" name="bin_no" value="<?php echo h($bin); ?>" placeholder="BIN-100001" required>
    </label>
    <fieldset class="choice">
        <legend>Account</legend>
        <label><input type="radio" name="login_type" value="main" <?php echo $type === 'main' ? 'checked' : ''; ?>> Main (CEO)</label>
        <label><input type="radio" name="login_type" value="regional" <?php echo $type === 'regional' ? 'checked' : ''; ?>> Regional (Manager or Staff)</label>
    </fieldset>
    <div id="regional">
        <label>Branch ID <input type="number" name="branch_id" min="1" value="<?php echo h($_POST['branch_id'] ?? ''); ?>"></label>
        <label>Employee ID <input type="text" name="employee_id" value="<?php echo h($_POST['employee_id'] ?? ''); ?>" placeholder="EMP-102"></label>
    </div>
    <label>Password <input type="password" name="password" required></label>
    <button type="submit">Log in</button>
</form>
<p class="hint">Demo, password 1234 for all. Main: BIN-100001. Regional: BIN-100001, Branch ID 1, EMP-102 (Manager) or EMP-103 (Staff).</p>
<script>
    function showRegional() {
        const on = document.querySelector('[name=login_type][value=regional]').checked;
        document.getElementById('regional').hidden = !on;
        document.querySelectorAll('#regional input').forEach(i => i.required = on);
    }
    document.querySelectorAll('[name=login_type]').forEach(r => r.addEventListener('change', showRegional));
    showRegional();
</script>
<?php page_footer(); ?>
