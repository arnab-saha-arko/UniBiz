<?php
session_start();
require_once 'config/db.php';

if (isset($_SESSION['user'])) {
    header('Location: ' . ($_SESSION['user']['role'] === 'CEO' ? 'ceo_dashboard.php' : 'dashboard.php'));
    exit;
}

$allowed_roles = ['CEO', 'Manager', 'Staff'];
$role = $_GET['role'] ?? ($_POST['role'] ?? 'Staff');
if (!in_array($role, $allowed_roles, true)) {
    $role = 'Staff';
}

$message = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $emp_id     = trim($_POST['employee_id'] ?? '');
    $branch_id  = (int)($_POST['branch_id'] ?? 0);
    $first_name = trim($_POST['first_name'] ?? '');
    $last_name  = trim($_POST['last_name'] ?? '');
    $nid_no     = trim($_POST['nid_no'] ?? '') ?: null;
    $password   = trim($_POST['password'] ?? '1234');

    if ($emp_id === '' || $branch_id <= 0 || $first_name === '' || $last_name === '' || $password === '') {
        $error = "Please complete all required fields.";
    } else {
        try {
            $stmt = $pdo->prepare("
                INSERT INTO employee (employee_id, branch_id, first_name, last_name, role, nid_no, nid_verified, password)
                VALUES (?, ?, ?, ?, ?, ?, 0, ?)
            ");
            $stmt->execute([$emp_id, $branch_id, $first_name, $last_name, $role, $nid_no, $password]);
            $message = "$role account '$emp_id' created successfully! You can now sign in via Employee Login.";
        } catch (PDOException $e) {
            $error = "SignUp failed (Employee ID or NID may already exist): " . $e->getMessage();
        }
    }
}

$branches = $pdo->query("
    SELECT b.branch_id, b.branch_name, biz.name AS business_name
    FROM branch b
    JOIN business biz ON b.business_id = biz.business_id
    ORDER BY biz.name, b.branch_name
")->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>UniBiz - <?php echo htmlspecialchars($role); ?> SignUp</title>
</head>
<body>
    <h2><?php echo htmlspecialchars($role); ?> SignUp</h2>
    <p><a href="index.php">&larr; Back to Homepage</a> | <a href="employee_login.php">Employee Login</a></p>

    <?php if ($message): ?>
        <p style="color: green;"><strong><?php echo htmlspecialchars($message); ?></strong></p>
    <?php endif; ?>
    <?php if ($error): ?>
        <p style="color: red;"><strong><?php echo htmlspecialchars($error); ?></strong></p>
    <?php endif; ?>

    <form method="POST" action="employee_signup.php?role=<?php echo urlencode($role); ?>">
        <input type="hidden" name="role" value="<?php echo htmlspecialchars($role); ?>">

        <p>
            <label><strong>Select Business &amp; Branch:</strong><br>
            <select name="branch_id" required>
                <?php foreach ($branches as $b): ?>
                    <option value="<?php echo (int)$b['branch_id']; ?>">
                        <?php echo htmlspecialchars($b['business_name'] . ' — ' . $b['branch_name']); ?>
                    </option>
                <?php endforeach; ?>
            </select></label>
        </p>
        <p>
            <label><strong>Employee ID:</strong><br>
            <input type="text" name="employee_id" placeholder="e.g. EMP-501" required></label>
        </p>
        <p>
            <label><strong>First Name:</strong><br>
            <input type="text" name="first_name" required></label>
        </p>
        <p>
            <label><strong>Last Name:</strong><br>
            <input type="text" name="last_name" required></label>
        </p>
        <p>
            <label><strong>NID Number (Optional):</strong><br>
            <input type="text" name="nid_no" placeholder="Optional NID"></label>
        </p>
        <p>
            <label><strong>Password:</strong><br>
            <input type="password" name="password" required></label>
        </p>

        <button type="submit">Create <?php echo htmlspecialchars($role); ?> Account</button>
    </form>
</body>
</html>
