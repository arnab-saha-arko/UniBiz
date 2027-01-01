<?php
// Page frame shared by all screens.
// $opts: 'switch' => show the CEO branch switcher, 'quiet' => hide the unread notice.
function page_header(string $title, array $opts = []): void {
    global $pdo;
    $user = $_SESSION['user'] ?? null;
    $here = basename($_SERVER['SCRIPT_NAME']);
    $public_pages = ['index.php', 'login.php', 'Login.php', 'signup.php', 'business_signup.php', 'employee_signup.php', 'business_public.php'];
    $show_sidebar = $user && !in_array($here, $public_pages, true);
    $unread = $show_sidebar ? unread_logs($pdo, $user) : [];
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?php echo h($title); ?> | UniBiz</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@600;700&family=IBM+Plex+Sans:wght@400;500;600&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="assets/style.css">
</head>
<body class="<?php echo $show_sidebar ? 'app' : 'public'; ?>">
<?php if ($show_sidebar):
    $role = $user['role'];
    $link = function (string $page, string $label, bool $active, string $extra = '') {
        echo '<a href="' . h($page) . '"' . ($active ? ' class="on" aria-current="page"' : '') . '>' . h($label) . $extra . '</a>';
    };
    $tab = $_GET['tab'] ?? 'instruct';
    ?>
    <aside class="dock">
        <a class="brand" href="dashboard.php">UniBiz</a>
        <div class="who">
            <strong><?php echo h($user['first_name'] . ' ' . $user['last_name']); ?></strong>
            <span><?php echo h($role === 'Manager' ? 'Branch Manager' : $role); ?>, <?php echo h($user['business_name']); ?></span>
        </div>
        <nav>
            <?php if ($role === 'CEO') {
                $link('ceo_dashboard.php', 'CEO instruct', $here === 'ceo_dashboard.php' && $tab !== 'status');
                $link('ceo_analytics.php', 'Status & Financials', $here === 'ceo_analytics.php');
                $link('ceo_comms.php', 'Comms & Budgets', $here === 'ceo_comms.php');
                echo '<p>Branch workspace</p>';
            }
            $link(url('dashboard.php'), 'Branch dashboard', $here === 'dashboard.php');
            $link(url('inventory.php'), 'Inventory and low stock', $here === 'inventory.php');
            if ($role !== 'Staff') {
                $link(url('purchase_orders.php'), 'Purchase orders', $here === 'purchase_orders.php');
                $link(url('b2b_orders.php'), 'B2B orders', $here === 'b2b_orders.php');
            }
            $link(url('shipments.php'), 'Incoming shipments', $here === 'shipments.php');
            if ($role === 'Staff') {
                $link('order_dispatch.php', 'Order dispatch', $here === 'order_dispatch.php');
            } else {
                $link(url('suppliers.php'), 'Suppliers', $here === 'suppliers.php');
                $link(url('transactions.php'), 'Transactions and billing', $here === 'transactions.php');
            }
            if ($role === 'Manager' || $role === 'CEO') {
                $link(url('manager_tasks.php'), 'Assign tasks', $here === 'manager_tasks.php');
                $link(url('manager_ceo.php'), 'Main (CEO) & Budget', $here === 'manager_ceo.php');
                $link(url('manager_requests.php'), 'Staff requests', $here === 'manager_requests.php');
                $link(url('manager_chat.php'), 'Manager chat', $here === 'manager_chat.php');
            }
            if ($role === 'Staff') {
                $link('staff_tasks.php', 'Task Assigned', $here === 'staff_tasks.php');
                $link('staff_requests.php', 'Requests', $here === 'staff_requests.php');
            }
            $link('activity_log.php', 'Activity log', $here === 'activity_log.php',
                ' <b id="badge" class="badge"' . ($unread ? '' : ' hidden') . '>' . count($unread) . '</b>');
            ?>
        </nav>
        <a class="signout" href="logout.php">Sign out</a>
    </aside>
<?php else: ?>
    <header class="topbar">
        <a class="brand" href="index.php">UniBiz</a>
        <nav>
            <a href="signup.php">Sign up</a>
            <a href="login.php">Log in</a>
            <a href="business_public.php">Public view</a>
        </nav>
    </header>
<?php endif; ?>
    <main>
        <div class="titlebar">
            <h1><?php echo h($title); ?></h1>
            <?php if ($user && $user['role'] === 'CEO' && !empty($opts['switch'])): ?>
                <form method="GET" action="<?php echo h($here); ?>" class="switcher">
                    <label>Branch
                        <select name="branch_id" onchange="this.form.submit()">
                            <?php foreach (business_branches($pdo, (int)$user['business_id']) as $b): ?>
                                <option value="<?php echo (int)$b['branch_id']; ?>" <?php echo (int)$b['branch_id'] === (int)($_SESSION['active_branch'] ?? $user['branch_id']) ? 'selected' : ''; ?>><?php echo h($b['branch_name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <noscript><button type="submit">Open</button></noscript>
                </form>
            <?php endif; ?>
        </div>
        <?php if ($unread && empty($opts['quiet'])): $n = $unread[0]; ?>
            <p class="notice">
                <strong><?php echo count($unread); ?> new <?php echo count($unread) === 1 ? 'notification' : 'notifications'; ?>.</strong>
                <?php echo h(($n['first_name'] ? $n['first_name'] . ' ' . $n['last_name'] : 'System') . ' (' . $n['branch_name'] . '): ' . $n['message']); ?>
                <a href="activity_log.php">Read in activity log</a>
            </p>
        <?php endif; ?>
<?php
}

function page_footer(): void {
    $user = $_SESSION['user'] ?? null;
    ?>
    </main>
<?php if ($user): ?>
    <div id="toast" class="toast" role="status" hidden><a href="activity_log.php">New activity. Open the log</a></div>
    <script>
        // Check for new notifications every 20 seconds.
        setInterval(async () => {
            const badge = document.getElementById('badge');
            const res = await fetch('notifications.php');
            if (!res.ok) return;
            const { unread } = await res.json();
            if (unread > Number(badge.textContent)) document.getElementById('toast').hidden = false;
            badge.textContent = unread;
            badge.hidden = unread === 0;
        }, 20000);
    </script>
<?php endif; ?>
</body>
</html>
<?php
}
