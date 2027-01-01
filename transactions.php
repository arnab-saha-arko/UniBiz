<?php
require_once 'includes/app.php';

$user = workspace_user($pdo, ['CEO', 'Manager']);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$role        = $user['role'];
$business_id = (int)$user['business_id'];
$branch_id   = (int)$user['branch_id'];
$employee_id = $user['employee_id'];

/* Money is handled as integer paisa to avoid floating-point rounding errors. */
function to_cents(string $v): int {
    if (!preg_match('/^(\d{1,11})(?:\.(\d{1,2}))?$/', trim($v), $m)) {
        throw new DomainException('Enter a non-negative number with at most 2 decimals.');
    }
    return (int)$m[1] * 100 + (int)str_pad($m[2] ?? '', 2, '0');
}
function from_cents(int $c): string {
    return sprintf('%d.%02d', intdiv($c, 100), $c % 100);
}
function fetch_all(PDO $pdo, string $sql, array $args = []): array {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($args);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
function fetch_one(PDO $pdo, string $sql, array $args = []): ?array {
    return fetch_all($pdo, $sql, $args)[0] ?? null;
}

/* All-or-nothing DB transaction; retried if MySQL reports a deadlock or lock timeout. */
function run_tx(PDO $pdo, callable $work) {
    for ($attempt = 1; ; $attempt++) {
        try {
            $pdo->beginTransaction();
            $result = $work();
            $pdo->commit();
            return $result;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $code = $e instanceof PDOException ? (int)($e->errorInfo[1] ?? 0) : 0;
            if (($code !== 1213 && $code !== 1205) || $attempt >= 3) {
                throw $e;
            }
            usleep(random_int(50000, 200000));
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $action      = $_POST['action'] ?? '';
        $dispatch_id = (int)($_POST['dispatch_id'] ?? 0);

        if ($action === 'create_bill') {
            $buyer    = (int)($_POST['buyer_business_id'] ?? 0);
            $discount = to_cents((string)($_POST['discount'] ?? '0'));
            $rate     = to_cents((string)($_POST['tax_rate'] ?? '0')); // 15% => 1500

            $payable = run_tx($pdo, function () use ($pdo, $dispatch_id, $buyer, $discount, $rate, $business_id, $branch_id, $role, $employee_id) {
                // Lock the dispatch so two people cannot bill it at once.
                if (!fetch_one($pdo, "SELECT dispatch_id FROM order_dispatch WHERE dispatch_id = ? FOR UPDATE", [$dispatch_id])) {
                    throw new DomainException('Dispatch order not found.');
                }
                $seller = fetch_one($pdo, "
                    SELECT b.branch_id, b.business_id FROM order_dispatch d
                    JOIN employee e ON d.employee_id = e.employee_id
                    JOIN branch b ON e.branch_id = b.branch_id
                    WHERE d.dispatch_id = ?", [$dispatch_id]);
                if (!$seller || (int)$seller['business_id'] !== $business_id
                    || (int)$seller['branch_id'] !== $branch_id) {
                    throw new DomainException('You cannot bill this dispatch order.');
                }
                if ($buyer === $business_id || !fetch_one($pdo, "SELECT business_id FROM business WHERE business_id = ?", [$buyer])) {
                    throw new DomainException('Choose another business as the buyer.');
                }
                if (fetch_one($pdo, "SELECT dispatch_id FROM dispatch_bill WHERE dispatch_id = ?", [$dispatch_id])) {
                    throw new DomainException('This dispatch order is already billed.');
                }
                $sum   = fetch_one($pdo, "SELECT SUM(quantity * unit_price_at_sale) AS total FROM order_line WHERE dispatch_id = ?", [$dispatch_id]);
                $total = to_cents((string)($sum['total'] ?? '0'));
                if ($discount >= $total || $rate > 10000) {
                    throw new DomainException('Discount must be below the order total, and tax at most 100%.');
                }
                $tax     = intdiv(($total - $discount) * $rate + 5000, 10000);
                $payable = $total - $discount + $tax;

                $pdo->prepare("
                    INSERT INTO dispatch_bill (dispatch_id, buyer_business_id, billed_by, total_price, discount, tax_amount, total_payable)
                    VALUES (?, ?, ?, ?, ?, ?, ?)")
                    ->execute([$dispatch_id, $buyer, $employee_id, from_cents($total), from_cents($discount), from_cents($tax), from_cents($payable)]);
                log_activity($pdo, (int)$seller['branch_id'], $employee_id, "Billed DSP-$dispatch_id to business #$buyer (payable " . from_cents($payable) . ").");
                return $payable;
            });
            $_SESSION['flash'] = ['ok', "DSP-$dispatch_id billed. Payable: " . from_cents($payable)];

        } elseif ($action === 'pay') {
            $amount = to_cents((string)($_POST['amount'] ?? ''));
            $method = (string)($_POST['payment_method'] ?? '');
            $token  = (string)($_POST['request_token'] ?? '');
            if ($amount <= 0 || !in_array($method, ['Cash', 'Bank Transfer', 'Mobile Banking', 'Card'], true)
                || !preg_match('/^[a-f0-9]{32}$/', $token)) {
                throw new DomainException('Enter a valid amount and payment method.');
            }

            $txn_id = run_tx($pdo, function () use ($pdo, $dispatch_id, $amount, $method, $token, $business_id, $branch_id, $employee_id) {
                // Row lock: other payments on this bill wait here until we commit.
                $bill = fetch_one($pdo, "
                    SELECT total_payable, paid_total FROM dispatch_bill
                    WHERE dispatch_id = ? AND buyer_business_id = ? FOR UPDATE", [$dispatch_id, $business_id]);
                if (!$bill) {
                    throw new DomainException('Bill not found for your business.');
                }
                if (fetch_one($pdo, "SELECT transaction_id FROM payment_transaction WHERE request_token = ?", [$token])) {
                    throw new DomainException('This payment was already recorded.');
                }
                $payable = to_cents($bill['total_payable']);
                $paid    = to_cents($bill['paid_total']);
                if ($amount > $payable - $paid) {
                    throw new DomainException('Amount is more than the outstanding ' . from_cents($payable - $paid) . '.');
                }
                $status = ($paid + $amount === $payable) ? 'Paid' : 'Partial';

                $pdo->prepare("
                    INSERT INTO payment_transaction (dispatch_id, paid_by, payment_method, amount_paid, payment_status, request_token)
                    VALUES (?, ?, ?, ?, ?, ?)")
                    ->execute([$dispatch_id, $employee_id, $method, from_cents($amount), $status, $token]);
                $txn_id = (int)$pdo->lastInsertId();
                $pdo->prepare("UPDATE dispatch_bill SET paid_total = ? WHERE dispatch_id = ?")
                    ->execute([from_cents($paid + $amount), $dispatch_id]);

                $seller = fetch_one($pdo, "
                    SELECT e.branch_id FROM order_dispatch d
                    JOIN employee e ON d.employee_id = e.employee_id
                    WHERE d.dispatch_id = ?", [$dispatch_id]);
                $note = "TXN-$txn_id: " . from_cents($amount) . " for DSP-$dispatch_id ($status).";
                log_activity($pdo, $branch_id, $employee_id, "Payment sent. $note");
                log_activity($pdo, (int)$seller['branch_id'], null, "Payment received. $note");
                return $txn_id;
            });
            $_SESSION['flash'] = ['ok', "Payment recorded as TXN-$txn_id."];
        }
    } catch (DomainException $e) {
        $_SESSION['flash'] = ['error', $e->getMessage()];
    } catch (Throwable $e) {
        error_log('transactions.php: ' . $e->getMessage());
        $_SESSION['flash'] = ['error', 'Nothing was saved because of a system error. Please try again.'];
    }
    header('Location: ' . url('transactions.php')); // a page refresh will not resubmit
    exit;
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

// Sales are shown for the open branch; bills this business has to pay are always shown.
$scope      = ' AND b.branch_id = ?';
$scope_args = [$business_id, $branch_id];

$billable = fetch_all($pdo, "
    SELECT d.dispatch_id, b.branch_name, SUM(ol.quantity * ol.unit_price_at_sale) AS total
    FROM order_dispatch d
    JOIN employee e ON d.employee_id = e.employee_id
    JOIN branch b ON e.branch_id = b.branch_id
    JOIN order_line ol ON d.dispatch_id = ol.dispatch_id
    LEFT JOIN dispatch_bill db ON d.dispatch_id = db.dispatch_id
    WHERE b.business_id = ? $scope AND db.dispatch_id IS NULL
    GROUP BY d.dispatch_id, b.branch_name
    ORDER BY d.dispatch_id", $scope_args);
$buyers = fetch_all($pdo, "SELECT business_id, name FROM business WHERE business_id <> ? ORDER BY name", [$business_id]);

$bill_sql = "
    FROM dispatch_bill db
    JOIN order_dispatch d ON db.dispatch_id = d.dispatch_id
    JOIN employee e ON d.employee_id = e.employee_id
    JOIN branch b ON e.branch_id = b.branch_id
    JOIN business seller ON b.business_id = seller.business_id
    JOIN business buyer ON db.buyer_business_id = buyer.business_id";
$visible      = "(db.buyer_business_id = ? OR (b.business_id = ? $scope))";
$visible_args = array_merge([$business_id], $scope_args);

$bills = fetch_all($pdo, "
    SELECT db.*, seller.name AS seller_name, buyer.name AS buyer_name
    $bill_sql WHERE $visible ORDER BY db.billed_at DESC, db.dispatch_id DESC", $visible_args);
$history = fetch_all($pdo, "
    SELECT t.*, seller.name AS seller_name, buyer.name AS buyer_name
    $bill_sql JOIN payment_transaction t ON t.dispatch_id = db.dispatch_id
    WHERE $visible ORDER BY t.transaction_id DESC", $visible_args);


page_header('Transactions and billing', ['switch' => true]);
?>
    
    <?php if ($flash): ?>
        <p class="flash <?php echo $flash[0] === 'ok' ? 'good' : 'bad'; ?>"><?php echo h($flash[1]); ?></p>
    <?php endif; ?>

    <h3>Bill a Dispatch Order to Another Business</h3>
    <?php if (!$billable || !$buyers): ?>
        <p>No unbilled dispatch orders. Staff can register one under Order Dispatch.</p>
    <?php else: ?>
        <form method="POST" action="<?php echo url('transactions.php'); ?>">
            <input type="hidden" name="csrf" value="<?php echo h($_SESSION['csrf']); ?>">
            <input type="hidden" name="action" value="create_bill">
            <label>Order:
                <select name="dispatch_id">
                    <?php foreach ($billable as $d): ?>
                        <option value="<?php echo (int)$d['dispatch_id']; ?>"><?php echo h("DSP-{$d['dispatch_id']} ({$d['branch_name']}, {$d['total']})"); ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>Buyer:
                <select name="buyer_business_id">
                    <?php foreach ($buyers as $bz): ?>
                        <option value="<?php echo (int)$bz['business_id']; ?>"><?php echo h($bz['name']); ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>Discount: <input type="number" name="discount" min="0" step="0.01" value="0" required></label>
            <label>Tax %: <input type="number" name="tax_rate" min="0" max="100" step="0.01" value="0" required></label>
            <button type="submit">Create Bill</button>
        </form>
    <?php endif; ?>
    <hr>

    <h3>Bills</h3>
    <table border="1" cellpadding="6" cellspacing="0">
        <tr><th>Order</th><th>Seller</th><th>Buyer</th><th>Total</th><th>Discount</th><th>Tax</th><th>Payable</th><th>Paid</th><th>Status / Pay</th></tr>
        <?php if (!$bills): ?><tr><td colspan="9">No bills yet.</td></tr><?php endif; ?>
        <?php foreach ($bills as $bl):
            $due = to_cents($bl['total_payable']) - to_cents($bl['paid_total']); ?>
            <tr>
                <td>DSP-<?php echo (int)$bl['dispatch_id']; ?></td>
                <td><?php echo h($bl['seller_name']); ?></td>
                <td><?php echo h($bl['buyer_name']); ?></td>
                <td><?php echo h($bl['total_price']); ?></td>
                <td><?php echo h($bl['discount']); ?></td>
                <td><?php echo h($bl['tax_amount']); ?></td>
                <td><?php echo h($bl['total_payable']); ?></td>
                <td><?php echo h($bl['paid_total']); ?></td>
                <td>
                    <?php echo $due === 0 ? 'Paid' : (to_cents($bl['paid_total']) > 0 ? 'Partial' : 'Unpaid'); ?>
                    <?php if ($due > 0 && (int)$bl['buyer_business_id'] === $business_id): ?>
                        <form method="POST" action="<?php echo url('transactions.php'); ?>">
                            <input type="hidden" name="csrf" value="<?php echo h($_SESSION['csrf']); ?>">
                            <input type="hidden" name="action" value="pay">
                            <input type="hidden" name="dispatch_id" value="<?php echo (int)$bl['dispatch_id']; ?>">
                            <input type="hidden" name="request_token" value="<?php echo bin2hex(random_bytes(16)); ?>">
                            <input type="number" name="amount" min="0.01" max="<?php echo from_cents($due); ?>" step="0.01" value="<?php echo from_cents($due); ?>" required>
                            <select name="payment_method">
                                <option>Cash</option><option>Bank Transfer</option><option>Mobile Banking</option><option>Card</option>
                            </select>
                            <button type="submit">Pay</button>
                        </form>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
    </table>
    <hr>

    <h3>Transaction History</h3>
    <table border="1" cellpadding="6" cellspacing="0">
        <tr><th>ID</th><th>Date</th><th>Order</th><th>From</th><th>To</th><th>Method</th><th>Amount</th><th>Status After</th><th>Paid By</th></tr>
        <?php if (!$history): ?><tr><td colspan="9">No payments yet.</td></tr><?php endif; ?>
        <?php foreach ($history as $t): ?>
            <tr>
                <td>TXN-<?php echo (int)$t['transaction_id']; ?></td>
                <td><?php echo h($t['transaction_date']); ?></td>
                <td>DSP-<?php echo (int)$t['dispatch_id']; ?></td>
                <td><?php echo h($t['buyer_name']); ?></td>
                <td><?php echo h($t['seller_name']); ?></td>
                <td><?php echo h($t['payment_method']); ?></td>
                <td><?php echo h($t['amount_paid']); ?></td>
                <td><?php echo h($t['payment_status']); ?></td>
                <td><?php echo h($t['paid_by']); ?></td>
            </tr>
        <?php endforeach; ?>
    </table>
<?php page_footer(); ?>
