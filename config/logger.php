<?php
function log_activity(PDO $pdo, int $branch_id, ?string $employee_id, string $message): void {
    $stmt = $pdo->prepare("
        INSERT INTO activity_log (branch_id, employee_id, message)
        VALUES (?, ?, ?)
    ");
    $stmt->execute([$branch_id, $employee_id, $message]);
}
