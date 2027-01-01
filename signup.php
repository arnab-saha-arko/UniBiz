<?php
require_once 'includes/app.php';

if (isset($_SESSION['user'])) {
    header('Location: ' . ($_SESSION['user']['role'] === 'CEO' ? 'ceo_dashboard.php' : 'dashboard.php'));
    exit;
}

$tab = ($_GET['tab'] ?? 'main') === 'regional' ? 'regional' : 'main';
$error = '';
$done = '';
$post = fn(string $k): string => trim($_POST[$k] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $tab === 'main') {
    $has_branch = $post('has_branch') === 'no' ? 0 : 1;
    $name = $post('business_name');
    $location = $post('location');
    $branch_name = $has_branch ? $post('branch_name') : "$name - Main Office";
    $branch_location = $has_branch ? ($post('branch_location') ?: $location) : $location;
    $required = [$name, $post('bin_no'), $post('etin_no'), $post('trade_id'), $post('ceo_id'),
                 $post('ceo_first_name'), $post('ceo_last_name'), $post('ceo_password'), $post('join_code'), $branch_name];

    if (in_array('', $required, true)) {
        $error = 'Please fill in every field except NID.';
    } elseif ($post('ceo_password') === $post('join_code')) {
        $error = 'The staff join code must be different from your CEO password.';
    } else {
        try {
            $stmt = $pdo->prepare("SELECT 1 FROM business WHERE name = ?");
            $stmt->execute([$name]);
            if ($stmt->fetch()) {
                throw new PDOException('Duplicate business name');
            }
            $pdo->beginTransaction();
            $pdo->prepare("
                INSERT INTO business (name, business_type, business_role, bin_no, etin_no, trade_id, location, contact, has_branch, business_password)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ")->execute([$name, $post('business_type'), $post('business_role'), $post('bin_no'), $post('etin_no'),
                         $post('trade_id'), $location, $post('contact'), $has_branch,
                         password_hash($post('join_code'), PASSWORD_DEFAULT)]);
            $business_id = (int)$pdo->lastInsertId();

            $pdo->prepare("INSERT INTO branch (business_id, branch_name, location) VALUES (?, ?, ?)")
                ->execute([$business_id, $branch_name, $branch_location]);
            $branch_id = (int)$pdo->lastInsertId();

            $pdo->prepare("
                INSERT INTO employee (employee_id, branch_id, first_name, last_name, role, nid_no, password)
                VALUES (?, ?, ?, ?, 'CEO', ?, ?)
            ")->execute([$post('ceo_id'), $branch_id, $post('ceo_first_name'), $post('ceo_last_name'),
                         $post('ceo_nid') ?: null, password_hash($post('ceo_password'), PASSWORD_DEFAULT)]);

            if (in_array($post('business_role'), ['Supplier', 'Both'], true)) {
                $pdo->prepare("INSERT INTO supplier (business_id, name) VALUES (?, ?)")->execute([$business_id, $name]);
            }
            $pdo->commit();
            sign_in($pdo, $post('ceo_id'));
            header('Location: ceo_dashboard.php');
            exit;
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('signup.php: ' . $e->getMessage());
            $error = 'Registration failed. The business name, BIN, E-TIN, Trade ID, CEO ID or NID may already exist.';
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $tab === 'regional') {
    $role = $post('role');
    $stmt = $pdo->prepare("
        SELECT biz.business_password, b.branch_id FROM branch b
        JOIN business biz ON b.business_id = biz.business_id
        WHERE biz.bin_no = ? AND b.branch_id = ?
    ");
    $stmt->execute([$post('bin_no'), (int)$post('branch_id')]);
    $match = $stmt->fetch();

    if (!in_array($role, ['Manager', 'Staff'], true)
        || in_array('', [$post('employee_id'), $post('first_name'), $post('last_name'), $post('password')], true)) {
        $error = 'Please fill in every field except NID.';
    } elseif (!$match || !password_matches($post('join_code'), $match['business_password'])) {
        $error = 'The BIN, Branch ID or join code is wrong. Ask your CEO for these three.';
    } else {
        try {
            $pdo->prepare("
                INSERT INTO employee (employee_id, branch_id, first_name, last_name, role, nid_no, password)
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ")->execute([$post('employee_id'), $match['branch_id'], $post('first_name'), $post('last_name'), $role,
                         $post('nid_no') ?: null, password_hash($post('password'), PASSWORD_DEFAULT)]);
            $done = "$role account " . $post('employee_id') . ' created.';
        } catch (PDOException $e) {
            error_log('signup.php: ' . $e->getMessage());
            $error = 'Sign up failed. That Employee ID or NID may already exist.';
        }
    }
}

// Keeps what the user typed when the form comes back with an error (never passwords).
function field(string $label, string $name, bool $required = true, string $type = 'text', string $hint = ''): void {
    $value = ($type === 'password' || !isset($_POST[$name])) ? '' : $_POST[$name];
    echo '<label>' . h($label) . ' <input type="' . $type . '" name="' . $name . '" value="' . h($value) . '" placeholder="' . h($hint) . '"' . ($required ? ' required' : '') . '></label>';
}
function options(string $label, string $name, array $values): void {
    echo '<label>' . h($label) . ' <select name="' . $name . '">';
    foreach ($values as $v => $text) {
        echo '<option value="' . h($v) . '"' . (($_POST[$name] ?? '') === $v ? ' selected' : '') . '>' . h($text) . '</option>';
    }
    echo '</select></label>';
}

page_header('Sign up', ['quiet' => true]);
?>
<div class="tabs">
    <a href="signup.php" class="<?php echo $tab === 'main' ? 'on' : ''; ?>">Main sign up (CEO)</a>
    <a href="signup.php?tab=regional" class="<?php echo $tab === 'regional' ? 'on' : ''; ?>">Regional sign up (Manager, Staff)</a>
</div>
<?php if ($error): ?><p class="flash bad"><?php echo h($error); ?></p><?php endif; ?>
<?php if ($done): ?><p class="flash good"><?php echo h($done); ?> <a href="login.php">Log in as Regional</a></p><?php endif; ?>

<?php if ($tab === 'main'): ?>
<form method="POST" action="signup.php" class="card form wide">
    <?php echo csrf_field(); ?>
    <h2>Business</h2>
    <div class="grid">
        <?php
        field('Business name', 'business_name');
        options('Business type', 'business_type', ['Retail' => 'Retail', 'Hospitality' => 'Hospitality', 'Factory' => 'Factory']);
        options('Business role', 'business_role', ['Receiver' => 'Receiver', 'Supplier' => 'Supplier', 'Both' => 'Both']);
        field('BIN', 'bin_no', true, 'text', 'BIN-200001');
        field('E-TIN', 'etin_no');
        field('Trade ID', 'trade_id');
        field('Location', 'location');
        field('Contact (phone or email)', 'contact');
        options('Does the business have branches?', 'has_branch', ['yes' => 'Yes', 'no' => 'No']);
        field('First branch name', 'branch_name', false);
        field('Branch location', 'branch_location', false);
        ?>
    </div>
    <h2>CEO</h2>
    <div class="grid">
        <?php
        field('CEO employee ID', 'ceo_id', true, 'text', 'EMP-401');
        field('First name', 'ceo_first_name');
        field('Last name', 'ceo_last_name');
        field('NID (optional)', 'ceo_nid', false);
        field('CEO password (for main log in)', 'ceo_password', true, 'password');
        field('Staff join code (share with your team)', 'join_code', true, 'password');
        ?>
    </div>
    <button type="submit">Register business</button>
</form>
<?php else: ?>
<form method="POST" action="signup.php?tab=regional" class="card form wide">
    <?php echo csrf_field(); ?>
    <div class="grid">
        <?php
        field('Business BIN', 'bin_no');
        field('Branch ID', 'branch_id', true, 'number');
        field('Join code from your CEO', 'join_code', true, 'password');
        options('Role', 'role', ['Manager' => 'Branch Manager', 'Staff' => 'Staff']);
        field('Employee ID', 'employee_id', true, 'text', 'EMP-501');
        field('First name', 'first_name');
        field('Last name', 'last_name');
        field('NID (optional)', 'nid_no', false);
        field('Password', 'password', true, 'password');
        ?>
    </div>
    <button type="submit">Create account</button>
</form>
<?php endif; ?>
<?php page_footer(); ?>
