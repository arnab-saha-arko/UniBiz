<?php
session_start();
require_once 'config/db.php';

if (isset($_SESSION['user'])) {
    header('Location: ' . ($_SESSION['user']['role'] === 'CEO' ? 'ceo_dashboard.php' : 'dashboard.php'));
    exit;
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $has_branch        = ($_POST['has_branch'] ?? 'yes') === 'yes' ? 1 : 0;
    $business_name     = trim($_POST['business_name'] ?? '');
    $business_type     = trim($_POST['business_type'] ?? 'Retail');
    $business_role     = trim($_POST['business_role'] ?? 'Receiver');
    $bin_no            = trim($_POST['bin_no'] ?? '');
    $etin_no           = trim($_POST['etin_no'] ?? '');
    $trade_id          = trim($_POST['trade_id'] ?? '');
    $location          = trim($_POST['location'] ?? '');
    $contact           = trim($_POST['contact'] ?? '');
    $business_password = trim($_POST['business_password'] ?? '1234');

    $branch_name       = $has_branch ? trim($_POST['branch_name'] ?? '') : ($business_name . ' - Main Office');
    $branch_location   = $has_branch ? trim($_POST['branch_location'] ?? $location) : $location;

    // Automatic Assign: CEO
    $ceo_id            = trim($_POST['ceo_id'] ?? '');
    $ceo_first         = trim($_POST['ceo_first_name'] ?? '');
    $ceo_last          = trim($_POST['ceo_last_name'] ?? '');
    $ceo_nid           = trim($_POST['ceo_nid'] ?? '') ?: null;
    $ceo_password      = trim($_POST['ceo_password'] ?? '1234');

    if ($business_name === '' || $bin_no === '' || $etin_no === '' || $trade_id === '' || $ceo_id === '' || $ceo_first === '' || $ceo_last === '') {
        $error = "Please fill in all required Business and CEO fields.";
    } elseif ($has_branch && $branch_name === '') {
        $error = "Please enter the initial Branch Name.";
    } else {
        try {
            $pdo->beginTransaction();

            $stmt = $pdo->prepare("
                INSERT INTO business (name, business_type, business_role, bin_no, etin_no, trade_id, location, contact, has_branch, business_password)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([
                $business_name, $business_type, $business_role,
                $bin_no, $etin_no, $trade_id,
                $location, $contact, $has_branch, $business_password
            ]);
            $business_id = (int)$pdo->lastInsertId();

            $stmt = $pdo->prepare("INSERT INTO branch (business_id, branch_name, location) VALUES (?, ?, ?)");
            $stmt->execute([$business_id, $branch_name, $branch_location]);
            $branch_id = (int)$pdo->lastInsertId();

            // Automatically assign CEO to the new business/branch
            $stmt = $pdo->prepare("
                INSERT INTO employee (employee_id, branch_id, first_name, last_name, role, nid_no, nid_verified, password)
                VALUES (?, ?, ?, ?, 'CEO', ?, 0, ?)
            ");
            $stmt->execute([$ceo_id, $branch_id, $ceo_first, $ceo_last, $ceo_nid, $ceo_password]);

            // If business also acts as a Supplier, register in supplier table
            if ($business_role === 'Supplier' || $business_role === 'Both') {
                $stmt = $pdo->prepare("INSERT INTO supplier (business_id, name) VALUES (?, ?)");
                $stmt->execute([$business_id, $business_name]);
            }

            $pdo->commit();

            // Authenticate both Business session and CEO session, then redirect to Business Dashboard
            $_SESSION['business_auth'] = [
                'business_id'   => $business_id,
                'name'          => $business_name,
                'business_role' => $business_role
            ];
            $_SESSION['user'] = [
                'employee_id'   => $ceo_id,
                'first_name'    => $ceo_first,
                'last_name'     => $ceo_last,
                'role'          => 'CEO',
                'nid_no'        => $ceo_nid,
                'nid_verified'  => 0,
                'branch_id'     => $branch_id,
                'branch_name'   => $branch_name,
                'business_id'   => $business_id,
                'business_name' => $business_name,
                'business_type' => $business_type
            ];

            header('Location: business_dashboard.php');
            exit;
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = "Registration failed (check if BIN, E-TIN, Trade ID, or CEO ID already exists): " . $e->getMessage();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>UniBiz - Business SignUp</title>
    <script>
        function toggleBranchFields() {
            var yes = document.getElementById('branch_yes').checked;
            document.getElementById('branch_fields').style.display = yes ? 'block' : 'none';
            document.getElementById('branch_name').required = yes;
        }
    </script>
</head>
<body onload="toggleBranchFields()">
    <h2>Business SignUp</h2>
    <p><a href="index.php">&larr; Back to Homepage</a></p>

    <?php if ($error): ?>
        <p style="color: red;"><strong><?php echo htmlspecialchars($error); ?></strong></p>
    <?php endif; ?>

    <form method="POST" action="business_signup.php">
        <h3>1. Branch &amp; Business Details</h3>
        <p>
            <strong>Does this business have Branches?</strong><br>
            <label><input type="radio" id="branch_yes" name="has_branch" value="yes" checked onclick="toggleBranchFields()"> Yes</label>
            <label><input type="radio" id="branch_no" name="has_branch" value="no" onclick="toggleBranchFields()"> No</label>
        </p>

        <div id="branch_fields">
            <p>
                <label><strong>Initial Branch Name:</strong><br>
                <input type="text" id="branch_name" name="branch_name" placeholder="e.g. Dhaka Main Branch"></label>
            </p>
            <p>
                <label><strong>Branch Location:</strong><br>
                <input type="text" name="branch_location" placeholder="e.g. Banani, Dhaka"></label>
            </p>
        </div>

        <p>
            <label><strong>Business Name:</strong><br>
            <input type="text" name="business_name" placeholder="e.g. Metro Logistics Ltd." required></label>
        </p>
        <p>
            <label><strong>Business Type:</strong><br>
            <select name="business_type" required>
                <option value="Retail">Retail</option>
                <option value="Hospitality">Hospitality</option>
                <option value="Factory">Factory</option>
            </select></label>
        </p>
        <p>
            <label><strong>Business Role:</strong><br>
            <select name="business_role" required>
                <option value="Receiver">Receiver (Receives from Suppliers)</option>
                <option value="Supplier">Supplier (Supplies to Businesses)</option>
                <option value="Both">Both (Receiver &amp; Supplier)</option>
            </select></label>
        </p>
        <p>
            <label><strong>BIN (Business Identification Number):</strong><br>
            <input type="text" name="bin_no" placeholder="e.g. BIN-200001" required></label>
        </p>
        <p>
            <label><strong>E-TIN:</strong><br>
            <input type="text" name="etin_no" placeholder="e.g. ETIN-200001" required></label>
        </p>
        <p>
            <label><strong>Trade ID:</strong><br>
            <input type="text" name="trade_id" placeholder="e.g. TRD-200001" required></label>
        </p>
        <p>
            <label><strong>Business Location:</strong><br>
            <input type="text" name="location" placeholder="e.g. Gulshan-1, Dhaka" required></label>
        </p>
        <p>
            <label><strong>Contact (Phone / Email):</strong><br>
            <input type="text" name="contact" placeholder="e.g. +880-1700-000000" required></label>
        </p>
        <p>
            <label><strong>Business Login Password:</strong><br>
            <input type="password" name="business_password" placeholder="Password for Business Login" required></label>
        </p>

        <hr>
        <h3>2. Automatic CEO Assignment</h3>
        <p>
            <label><strong>CEO ID:</strong><br>
            <input type="text" name="ceo_id" placeholder="e.g. EMP-401" required></label>
        </p>
        <p>
            <label><strong>CEO First Name:</strong><br>
            <input type="text" name="ceo_first_name" required></label>
        </p>
        <p>
            <label><strong>CEO Last Name:</strong><br>
            <input type="text" name="ceo_last_name" required></label>
        </p>
        <p>
            <label><strong>CEO NID (Optional):</strong><br>
            <input type="text" name="ceo_nid" placeholder="Optional NID"></label>
        </p>
        <p>
            <label><strong>CEO Login Password:</strong><br>
            <input type="password" name="ceo_password" placeholder="Password for CEO Employee Login" required></label>
        </p>

        <button type="submit"><strong>Register Business &amp; Go to Dashboard</strong></button>
    </form>
</body>
</html>
