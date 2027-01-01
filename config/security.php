<?php
// Shared security helpers. Include after session_start().

// CSRF protection: every POST form must carry the token stored in the session.
$_SESSION['csrf'] = $_SESSION['csrf'] ?? bin2hex(random_bytes(32));

function csrf_field(): string {
    return '<input type="hidden" name="csrf" value="' . htmlspecialchars($_SESSION['csrf']) . '">';
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    && !hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) {
    http_response_code(400);
    exit('Your form expired. Go back, refresh the page and try again.');
}

// Accepts bcrypt hashes, and old plain-text values so an existing database still works.
function password_matches(string $input, string $stored): bool {
    if (password_get_info($stored)['algoName'] !== 'unknown') {
        return password_verify($input, $stored);
    }
    return hash_equals($stored, $input);
}

// Clears whatever a previous login left behind (other accounts, draft cart) and renews the session ID.
function fresh_session(): void {
    $_SESSION = [];
    session_regenerate_id(true);
}
