<?php
require_once 'includes/app.php';

$user = require_login(['CEO']);
$business_id = $user['business_id'];
$message = '';
$error = '';
$tab = ($_GET['tab'] ?? '') === 'status' ? 'status' : 'instruct';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $tab === 'instruct') {
    $action = $_POST['action'] ?? '';

    if ($action === 'instruct') {
        if (post_update($pdo, $user, (int)($_POST['target'] ?? 0), (string)($_POST['message'] ?? ''))) {
            $message = 'Instruction sent.';
        } else {
            $error = 'Write a message of up to 240 characters.';
        }
    }

    if ($action === 'join_code') {
        $code = trim($_POST['join_code'] ?? '');
        $stmt = $pdo->prepare("SELECT password FROM employee WHERE employee_id = ?");
        $stmt->execute([$user['employee_id']]);
        if (strlen($code) < 4 || password_matches($code, $stmt->fetchColumn())) {
            $error = 'Use at least 4 characters, different from your CEO password.';
        } else {
            $pdo->prepare("UPDATE business SET business_password = ? WHERE business_id = ?")
                ->execute([password_hash($code, PASSWORD_DEFAULT), $business_id]);
            $message = 'Staff join code changed.';
        }
    }

    if ($action === 'add_branch') {
        $branch_name = trim($_POST['branch_name'] ?? '');
        $location    = trim($_POST['location'] ?? '');

        try {
            $stmt = $pdo->prepare("INSERT INTO branch (business_id, branch_name, location) VALUES (?, ?, ?)");
            $stmt->execute([$business_id, $branch_name, $location]);
            $message = "Branch '$branch_name' created successfully.";
        } catch (PDOException $e) {
            error_log('ceo_dashboard.php: ' . $e->getMessage());
            $error = "Error creating branch.";
        }
    }

    if ($action === 'add_employee') {
        $emp_id     = trim($_POST['employee_id'] ?? '');
        $branch_id  = (int)($_POST['branch_id'] ?? 0);
        $first_name = trim($_POST['first_name'] ?? '');
        $last_name  = trim($_POST['last_name'] ?? '');
        $emp_role   = trim($_POST['role'] ?? '');
        $nid_no     = trim($_POST['nid_no'] ?? '') ?: null;
        $emp_pass   = trim($_POST['password'] ?? '1234');

        $own = $pdo->prepare("SELECT 1 FROM branch WHERE branch_id = ? AND business_id = ?");
        $own->execute([$branch_id, $business_id]);

        if (!$own->fetch() || !in_array($emp_role, ['Manager', 'Staff'], true)
            || $emp_id === '' || $first_name === '' || $last_name === '' || $emp_pass === '') {
            $error = "Please provide valid employee details for one of your own branches.";
        } else try {
            $stmt = $pdo->prepare("
                INSERT INTO employee (employee_id, branch_id, first_name, last_name, role, nid_no, password)
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([$emp_id, $branch_id, $first_name, $last_name, $emp_role, $nid_no, password_hash($emp_pass, PASSWORD_DEFAULT)]);
            $message = "$emp_role '$first_name $last_name' added successfully.";
        } catch (PDOException $e) {
            error_log('ceo_dashboard.php: ' . $e->getMessage());
            $error = "Error adding employee (Employee ID or NID may already exist).";
        }
    }
}

$stmt = $pdo->prepare("SELECT * FROM branch WHERE business_id = ? ORDER BY branch_id");
$stmt->execute([$business_id]);
$branches = $stmt->fetchAll();

$stmt = $pdo->prepare("
    SELECT e.employee_id, e.first_name, e.last_name, e.role, e.nid_no, b.branch_id, b.branch_name
    FROM employee e
    JOIN branch b ON e.branch_id = b.branch_id
    WHERE b.business_id = ?
    ORDER BY b.branch_id, e.role
");
$stmt->execute([$business_id]);
$employees = $stmt->fetchAll();

// Feature 3: Supplier count & stock value per item (derived)
$stmt = $pdo->prepare("SELECT COUNT(*) AS cnt FROM supplier WHERE business_id = ?");
$stmt->execute([$business_id]);
$supplier_count = (int)$stmt->fetch()['cnt'];

$stmt = $pdo->prepare("
    SELECT i.sku, i.name, b.branch_name, i.unit_price, i.stock_on_hand,
           (i.unit_price * i.stock_on_hand) AS stock_value
    FROM item i
    JOIN branch b ON i.branch_id = b.branch_id
    WHERE b.business_id = ?
    ORDER BY b.branch_id, i.name
");
$stmt->execute([$business_id]);
$stock_rows = $stmt->fetchAll();

if ($tab === 'status') {
    require 'includes/status_data.php';
}

page_header($user['business_name']);
?>
<div class="tabs">
    <a href="ceo_dashboard.php" class="<?php echo $tab === 'instruct' ? 'on' : ''; ?>">CEO instruct</a>
    <a href="ceo_dashboard.php?tab=status" class="<?php echo $tab === 'status' ? 'on' : ''; ?>">Status</a>
</div>
<?php if ($tab === 'status'): ?>
    <?php require 'includes/status_view.php'; ?>
<?php else: ?>
    <?php if ($message): ?><p class="flash good"><?php echo h($message); ?></p><?php endif; ?>
    <?php if ($error): ?><p class="flash bad"><?php echo h($error); ?></p><?php endif; ?>
    <h3>Send an instruction</h3>
    <form method="POST" action="ceo_dashboard.php" class="card compose">
        <?php echo csrf_field(); ?>
        <input type="hidden" name="action" value="instruct">
        <select name="target" aria-label="Send to">
            <option value="0">All branches</option>
            <?php foreach ($branches as $b): ?>
                <option value="<?php echo (int)$b['branch_id']; ?>"><?php echo h($b['branch_name']); ?></option>
            <?php endforeach; ?>
        </select>
        <input type="text" name="message" maxlength="240" aria-label="Instruction" placeholder="What should the team do?" required>
        <button type="submit">Send instruction</button>
    </form>

    <h3>Company Summary</h3>
    <p>
        Total Branches: <strong><?php echo count($branches); ?></strong> |
        Total Employees: <strong><?php echo count($employees); ?></strong> |
        Suppliers: <strong><?php echo $supplier_count; ?></strong>
    </p>

    <h3>Stock Value per Item (All Branches)</h3>
    <table border="1" cellpadding="6" cellspacing="0">
        <tr>
            <th>Branch</th>
            <th>SKU</th>
            <th>Item</th>
            <th>Unit Price</th>
            <th>Stock</th>
            <th>Stock Value</th>
        </tr>
        <?php foreach ($stock_rows as $sr): ?>
            <tr>
                <td><?php echo htmlspecialchars($sr['branch_name']); ?></td>
                <td><?php echo htmlspecialchars($sr['sku']); ?></td>
                <td><?php echo htmlspecialchars($sr['name']); ?></td>
                <td><?php echo number_format((float)$sr['unit_price'], 2); ?></td>
                <td><?php echo (int)$sr['stock_on_hand']; ?></td>
                <td><?php echo number_format((float)$sr['stock_value'], 2); ?></td>
            </tr>
        <?php endforeach; ?>
    </table>
    <hr>

    <h3>Create New Branch</h3>
    <form method="POST" action="ceo_dashboard.php">
        <?php echo csrf_field(); ?>
        <input type="hidden" name="action" value="add_branch">
        <input type="text" name="branch_name" placeholder="Branch Name" required>
        <input type="text" name="location" placeholder="Location" required>
        <button type="submit">Add Branch</button>
    </form>

    <h4>All Branches</h4>
    <table border="1" cellpadding="6" cellspacing="0">
        <tr><th>Branch ID</th><th>Branch Name</th><th>Location</th><th>Dashboard</th></tr>
        <?php foreach ($branches as $b): ?>
            <tr>
                <td><?php echo htmlspecialchars($b['branch_id']); ?></td>
                <td><?php echo htmlspecialchars($b['branch_name']); ?></td>
                <td><?php echo htmlspecialchars($b['location'] ?? 'N/A'); ?></td>
                <td><a href="dashboard.php?branch_id=<?php echo (int)$b['branch_id']; ?>">Open branch</a></td>
            </tr>
        <?php endforeach; ?>
    </table>
    <hr>

    <h3>Hire / Assign Employee</h3>
    <form method="POST" action="ceo_dashboard.php">
        <?php echo csrf_field(); ?>
        <input type="hidden" name="action" value="add_employee">
        <input type="text" name="employee_id" placeholder="Employee ID (e.g. EMP-104)" required>
        <input type="text" name="first_name" placeholder="First Name" required>
        <input type="text" name="last_name" placeholder="Last Name" required>
        <select name="role" required>
            <option value="Manager">Manager</option>
            <option value="Staff">Staff</option>
        </select>
        <select name="branch_id" required>
            <?php foreach ($branches as $b): ?>
                <option value="<?php echo (int)$b['branch_id']; ?>">
                    <?php echo htmlspecialchars($b['branch_id'] . ' - ' . $b['branch_name']); ?>
                </option>
            <?php endforeach; ?>
        </select>
        <input type="text" name="nid_no" placeholder="NID Number (Optional)">
        <input type="password" name="password" placeholder="Initial Password" required>
        <button type="submit">Add Employee</button>
    </form>

    <h4>All Employees</h4>
    <table border="1" cellpadding="6" cellspacing="0">
        <tr><th>Employee ID</th><th>Name</th><th>Role</th><th>NID</th><th>Branch</th></tr>
        <?php foreach ($employees as $emp): ?>
            <tr>
                <td><?php echo htmlspecialchars($emp['employee_id']); ?></td>
                <td><?php echo htmlspecialchars($emp['first_name'] . ' ' . $emp['last_name']); ?></td>
                <td><?php echo htmlspecialchars($emp['role']); ?></td>
                <td><?php echo htmlspecialchars($emp['nid_no'] ?? '—'); ?></td>
                <td><?php echo htmlspecialchars($emp['branch_name']); ?></td>
            </tr>
        <?php endforeach; ?>
    </table>

    <h3>Staff join code</h3>
    <p class="hint">Managers and Staff need your BIN, their Branch ID and this code to sign up.</p>
    <form method="POST" action="ceo_dashboard.php">
        <?php echo csrf_field(); ?>
        <input type="hidden" name="action" value="join_code">
        <input type="password" name="join_code" aria-label="New join code" placeholder="New join code" required>
        <button type="submit">Change join code</button>
    </form>
<?php endif; ?>
<?php page_footer(); ?>
