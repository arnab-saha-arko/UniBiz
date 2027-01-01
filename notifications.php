<?php
require_once 'includes/app.php';
header('Content-Type: application/json');
if (!isset($_SESSION['user'])) {
    http_response_code(401);
    exit('{}');
}
echo json_encode(['unread' => count(unread_logs($pdo, $_SESSION['user']))]);
