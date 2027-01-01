<?php
// Loaded first by every page: session, database, security, access rules and notifications.
session_start();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/logger.php';
require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/layout.php';

function h($v): string { return htmlspecialchars((string)$v); }

function require_login(array $roles = ['CEO', 'Manager', 'Staff']): array {
    if (!isset($_SESSION['user'])) {
        header('Location: login.php');
        exit;
    }
    if (!in_array($_SESSION['user']['role'], $roles, true)) {
        header('Location: dashboard.php');
        exit;
    }
    return $_SESSION['user'];
}

function business_branches(PDO $pdo, int $business_id): array {
    $stmt = $pdo->prepare("SELECT * FROM branch WHERE business_id = ? ORDER BY branch_id");
    $stmt->execute([$business_id]);
    return $stmt->fetchAll();
}

// For branch pages. Managers and Staff always get their own branch.
// The CEO may open any branch of their own business with ?branch_id=.
function workspace_user(PDO $pdo, array $roles = ['CEO', 'Manager', 'Staff']): array {
    $user = require_login($roles);
    if ($user['role'] === 'CEO') {
        $wanted = (int)($_GET['branch_id'] ?? $_SESSION['active_branch'] ?? $user['branch_id']);
        foreach (business_branches($pdo, (int)$user['business_id']) as $b) {
            if ((int)$b['branch_id'] === $wanted) {
                $user['branch_id'] = $wanted;
                $user['branch_name'] = $b['branch_name'];
                $_SESSION['active_branch'] = $wanted;
            }
        }
    }
    return $user;
}

// Keeps the CEO's chosen branch in links and form actions, so two open tabs cannot mix branches up.
function url(string $page): string {
    $u = $_SESSION['user'] ?? null;
    if ($u && $u['role'] === 'CEO' && isset($_SESSION['active_branch'])) {
        return $page . '?branch_id=' . (int)$_SESSION['active_branch'];
    }
    return $page;
}

/* ---------- Notifications ----------
   CEO posts     -> Managers and Staff of that branch
   Manager posts -> Staff of that branch, and the CEO
   Staff posts   -> the branch Manager
   System alerts -> the branch Manager                                   */
function notification_rule(array $user): array {
    $me = $user['employee_id'];
    if ($user['role'] === 'CEO') {
        return ["b.business_id = ? AND a.role = 'Manager'", [(int)$user['business_id']]];
    }
    if ($user['role'] === 'Manager') {
        return ["l.branch_id = ? AND (l.employee_id IS NULL OR l.employee_id <> ?)", [(int)$user['branch_id'], $me]];
    }
    return ["l.branch_id = ? AND a.role IN ('CEO', 'Manager') AND l.employee_id <> ?", [(int)$user['branch_id'], $me]];
}

function unread_logs(PDO $pdo, array $user): array {
    [$where, $args] = notification_rule($user);
    $stmt = $pdo->prepare("
        SELECT l.log_id, l.message, b.branch_name, a.first_name, a.last_name
        FROM activity_log l
        JOIN branch b ON l.branch_id = b.branch_id
        LEFT JOIN employee a ON l.employee_id = a.employee_id
        WHERE $where AND l.log_id > (SELECT last_seen_log_id FROM employee WHERE employee_id = ?)
        ORDER BY l.log_id DESC LIMIT 100
    ");
    $stmt->execute([...$args, $user['employee_id']]);
    return $stmt->fetchAll();
}

// Writes a typed message into the activity log. $target is a branch ID, or 0 for all branches (CEO only).
function post_update(PDO $pdo, array $user, int $target, string $text): bool {
    $text = trim($text);
    if ($text === '' || mb_strlen($text) > 240) {
        return false;
    }
    if ($user['role'] !== 'CEO') {
        log_activity($pdo, (int)$user['branch_id'], $user['employee_id'], "Update: $text");
        return true;
    }
    $sent = false;
    foreach (business_branches($pdo, (int)$user['business_id']) as $b) {
        if ($target === 0 || $target === (int)$b['branch_id']) {
            log_activity($pdo, (int)$b['branch_id'], $user['employee_id'], "Instruction: $text");
            $sent = true;
        }
    }
    return $sent;
}

// Puts a logged-in employee into the session (used by login and sign-up).
function sign_in(PDO $pdo, string $employee_id): void {
    $stmt = $pdo->prepare("
        SELECT e.employee_id, e.first_name, e.last_name, e.role,
               b.branch_id, b.branch_name,
               biz.business_id, biz.name AS business_name, biz.business_type
        FROM employee e
        JOIN branch b ON e.branch_id = b.branch_id
        JOIN business biz ON b.business_id = biz.business_id
        WHERE e.employee_id = ?
    ");
    $stmt->execute([$employee_id]);
    $user = $stmt->fetch();
    fresh_session();
    $_SESSION['user'] = $user;
}
