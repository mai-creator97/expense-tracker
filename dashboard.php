<?php
session_start();
require_once "db.php";

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

$user_id = (int) $_SESSION['user_id'];
$full_name = $_SESSION['full_name'] ?? 'User';
$error = "";
$success = "";

// Handle Add Transaction
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_transaction'])) {
    $type = ($_POST['type'] ?? 'expense') === 'income' ? 'income' : 'expense';
    $category_id = (int) ($_POST['category_id'] ?? 0);
    $amount = (float) ($_POST['amount'] ?? 0);
    $title = trim($_POST['title'] ?? '');
    $payment_method = $_POST['payment_method'] ?? 'cash';
    $transaction_date = $_POST['transaction_date'] ?? date('Y-m-d');
    $notes = trim($_POST['notes'] ?? '');

    $allowed_methods = ['cash', 'bank_transfer', 'mobile_money', 'card', 'other'];
    if (!in_array($payment_method, $allowed_methods, true)) {
        $payment_method = 'cash';
    }

    if ($title === '' || $amount <= 0 || $category_id <= 0) {
        $error = "Please enter a valid title, category, and positive amount.";
    } else {
        $stmt = $conn->prepare(
            "INSERT INTO transactions (user_id, category_id, type, amount, title, notes, payment_method, transaction_date)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $notes_or_null = $notes !== '' ? $notes : null;
        $stmt->bind_param(
            "iisdssss",
            $user_id,
            $category_id,
            $type,
            $amount,
            $title,
            $notes_or_null,
            $payment_method,
            $transaction_date
        );

        if ($stmt->execute()) {
            $success = "Transaction added.";
        } else {
            $error = "Could not add transaction.";
        }
        $stmt->close();
    }
}

// Handle Delete Transaction (scoped to logged-in user)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_id'])) {
    $delete_id = (int) $_POST['delete_id'];
    $stmt = $conn->prepare("DELETE FROM transactions WHERE id = ? AND user_id = ?");
    $stmt->bind_param("ii", $delete_id, $user_id);
    if ($stmt->execute() && $stmt->affected_rows > 0) {
        $success = "Transaction deleted.";
    } else {
        $error = "Could not delete transaction.";
    }
    $stmt->close();
}

// Load Categories (default + user-owned)
$categories = [];
$catStmt = $conn->prepare(
    "SELECT id, name, type FROM categories WHERE user_id IS NULL OR user_id = ? ORDER BY type, name"
);
$catStmt->bind_param("i", $user_id);
$catStmt->execute();
$catRes = $catStmt->get_result();
while ($row = $catRes->fetch_assoc()) {
    $categories[] = $row;
}
$catStmt->close();

// Load Summary Totals
$totals = ['income' => 0.0, 'expense' => 0.0];
$sumStmt = $conn->prepare(
    "SELECT type, COALESCE(SUM(amount), 0) AS total
     FROM transactions
     WHERE user_id = ?
     GROUP BY type"
);
$sumStmt->bind_param("i", $user_id);
$sumStmt->execute();
$sumRes = $sumStmt->get_result();
while ($row = $sumRes->fetch_assoc()) {
    $totals[$row['type']] = (float) $row['total'];
}
$sumStmt->close();
$balance = $totals['income'] - $totals['expense'];

// Load Transactions
$transactions = [];
$txStmt = $conn->prepare(
    "SELECT t.id, t.type, t.amount, t.title, t.notes, t.payment_method, t.transaction_date, c.name AS category_name
     FROM transactions t
     INNER JOIN categories c ON t.category_id = c.id
     WHERE t.user_id = ?
     ORDER BY t.transaction_date DESC, t.id DESC"
);
$txStmt->bind_param("i", $user_id);
$txStmt->execute();
$txRes = $txStmt->get_result();
while ($row = $txRes->fetch_assoc()) {
    $transactions[] = $row;
}
$txStmt->close();
?>
<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Expense Tracker - Dashboard</title>
    <link rel="stylesheet" href="style.css">
    <style>
        .dash-wrap {
            max-width: 1020px;
            margin: 0 auto;
            padding: 32px 20px 64px;
        }
        .dash-top {
            display: flex;
            flex-wrap: wrap;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            margin-bottom: 24px;
            padding-bottom: 16px;
            border-bottom: 2px solid var(--burgundy);
        }
        .dash-top h1 {
            color: var(--burgundy);
            font-size: 1.65rem;
        }
        html[data-theme="dark"] .dash-top h1 {
            color: #FFFFFF;
        }
        .dash-actions {
            display: flex;
            gap: 10px;
            align-items: center;
        }
        .dash-actions .theme-toggle {
            position: static;
        }
        .btn-logout {
            padding: 9px 15px;
            border-radius: 999px;
            border: 1px solid var(--burgundy);
            background: var(--burgundy);
            color: #FFFFFF;
            font-size: 0.875rem;
            font-weight: 600;
            text-decoration: none;
        }
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
            gap: 16px;
            margin-bottom: 24px;
        }
        .stat-card {
            background: var(--bg-surface);
            border: 1px solid var(--border-color);
            border-top: 4px solid var(--burgundy);
            border-radius: 14px;
            padding: 18px 20px;
        }
        .stat-label {
            font-size: 0.85rem;
            color: var(--text-muted);
        }
        .stat-value {
            font-size: 1.5rem;
            font-weight: 700;
            margin-top: 4px;
        }
        .panel {
            background: var(--bg-surface);
            border: 1px solid var(--border-color);
            border-radius: 16px;
            padding: 24px;
            margin-bottom: 24px;
            box-shadow: var(--shadow-card);
        }
        .panel h2 {
            font-size: 1.15rem;
            color: var(--burgundy);
            margin-bottom: 16px;
        }
        html[data-theme="dark"] .panel h2 {
            color: #FFFFFF;
        }
        .tx-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(190px, 1fr));
            gap: 14px;
        }
        .form-group select,
        .form-group input {
            width: 100%;
            padding: 10px 12px;
            border-radius: 10px;
            border: 1px solid var(--border-color);
            background: var(--bg-input);
            color: var(--text-main);
            font-size: 0.92rem;
        }
        .table-wrap {
            overflow-x: auto;
        }
        table {
            width: 100%;
            border-collapse: collapse;
            font-size: 0.92rem;
        }
        th, td {
            padding: 12px 10px;
            text-align: left;
            border-bottom: 1px solid var(--border-color);
        }
        th {
            color: var(--burgundy);
            font-weight: 700;
        }
        html[data-theme="dark"] th {
            color: #FFFFFF;
        }
        .badge-income {
            display: inline-block;
            padding: 3px 9px;
            border-radius: 999px;
            background: var(--bg-subtle);
            border: 1px solid var(--border-color);
            font-weight: 600;
            font-size: 0.8rem;
        }
        .badge-expense {
            display: inline-block;
            padding: 3px 9px;
            border-radius: 999px;
            background: var(--burgundy);
            color: #FFFFFF;
            font-weight: 600;
            font-size: 0.8rem;
        }
        .btn-delete {
            padding: 6px 12px;
            border-radius: 8px;
            border: 1px solid var(--burgundy);
            background: transparent;
            color: var(--burgundy);
            font-weight: 600;
            cursor: pointer;
        }
        html[data-theme="dark"] .btn-delete {
            color: #FFFFFF;
            border-color: #FFFFFF;
        }
        .btn-delete:hover {
            background: var(--burgundy);
            color: #FFFFFF;
        }
    </style>
</head>
<body>
    <div class="dash-wrap">
        <div class="dash-top">
            <div>
                <h1>Expense Tracker</h1>
                <p class="stat-label">Welcome, <?php echo htmlspecialchars($full_name); ?></p>
            </div>
            <div class="dash-actions">
                <button class="theme-toggle" id="themeToggle" type="button">Dark Mode</button>
                <a href="logout.php" class="btn-logout">Logout</a>
            </div>
        </div>

        <?php if ($error): ?>
            <div class="alert alert-error"><?php echo htmlspecialchars($error); ?></div>
        <?php endif; ?>
        <?php if ($success): ?>
            <div class="alert alert-success"><?php echo htmlspecialchars($success); ?></div>
        <?php endif; ?>

        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-label">Total Income</div>
                <div class="stat-value"><?php echo number_format($totals['income'], 2); ?> ETB</div>
            </div>
            <div class="stat-card">
                <div class="stat-label">Total Expenses</div>
                <div class="stat-value"><?php echo number_format($totals['expense'], 2); ?> ETB</div>
            </div>
            <div class="stat-card">
                <div class="stat-label">Balance</div>
                <div class="stat-value"><?php echo number_format($balance, 2); ?> ETB</div>
            </div>
        </div>

        <div class="panel">
            <h2>Add Transaction</h2>
            <form method="POST" class="auth-form">
                <div class="tx-grid">
                    <div class="form-group">
                        <label for="type">Type</label>
                        <select id="type" name="type" required>
                            <option value="expense">Expense</option>
                            <option value="income">Income</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="category_id">Category</label>
                        <select id="category_id" name="category_id" required>
                            <?php foreach ($categories as $cat): ?>
                                <option value="<?php echo (int) $cat['id']; ?>">
                                    <?php echo htmlspecialchars($cat['name'] . " (" . $cat['type'] . ")"); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="amount">Amount (ETB)</label>
                        <input type="number" step="0.01" min="0.01" id="amount" name="amount" placeholder="0.00" required>
                    </div>
                    <div class="form-group">
                        <label for="transaction_date">Date</label>
                        <input type="date" id="transaction_date" name="transaction_date" value="<?php echo date('Y-m-d'); ?>" required>
                    </div>
                </div>
                <div class="tx-grid">
                    <div class="form-group">
                        <label for="title">Title</label>
                        <input type="text" id="title" name="title" placeholder="e.g. Lunch or Salary" required>
                    </div>
                    <div class="form-group">
                        <label for="payment_method">Payment Method</label>
                        <select id="payment_method" name="payment_method">
                            <option value="cash">Cash</option>
                            <option value="mobile_money">Mobile Money</option>
                            <option value="bank_transfer">Bank Transfer</option>
                            <option value="card">Card</option>
                            <option value="other">Other</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="notes">Notes (optional)</label>
                        <input type="text" id="notes" name="notes" placeholder="Short note">
                    </div>
                </div>
                <button type="submit" name="add_transaction" class="btn-primary">Save Transaction</button>
            </form>
        </div>

        <div class="panel">
            <h2>Transactions</h2>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Date</th>
                            <th>Title</th>
                            <th>Category</th>
                            <th>Type</th>
                            <th>Method</th>
                            <th>Amount</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($transactions)): ?>
                            <tr>
                                <td colspan="7">No transactions yet. Add one above.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($transactions as $tx): ?>
                                <tr>
                                    <td><?php echo htmlspecialchars($tx['transaction_date']); ?></td>
                                    <td>
                                        <?php echo htmlspecialchars($tx['title']); ?>
                                        <?php if (!empty($tx['notes'])): ?>
                                            <div class="stat-label"><?php echo htmlspecialchars($tx['notes']); ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td><?php echo htmlspecialchars($tx['category_name']); ?></td>
                                    <td>
                                        <span class="<?php echo $tx['type'] === 'income' ? 'badge-income' : 'badge-expense'; ?>">
                                            <?php echo htmlspecialchars(ucfirst($tx['type'])); ?>
                                        </span>
                                    </td>
                                    <td><?php echo htmlspecialchars(str_replace('_', ' ', $tx['payment_method'])); ?></td>
                                    <td><strong><?php echo number_format((float) $tx['amount'], 2); ?> ETB</strong></td>
                                    <td>
                                        <form method="POST" onsubmit="return confirm('Delete this transaction?');">
                                            <input type="hidden" name="delete_id" value="<?php echo (int) $tx['id']; ?>">
                                            <button type="submit" class="btn-delete">Delete</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <script>
        const themeToggle = document.getElementById('themeToggle');
        const html = document.documentElement;
        const savedTheme = localStorage.getItem('theme') || 'light';
        html.setAttribute('data-theme', savedTheme);
        themeToggle.textContent = savedTheme === 'dark' ? 'Light Mode' : 'Dark Mode';

        themeToggle.addEventListener('click', () => {
            const next = html.getAttribute('data-theme') === 'dark' ? 'light' : 'dark';
            html.setAttribute('data-theme', next);
            localStorage.setItem('theme', next);
            themeToggle.textContent = next === 'dark' ? 'Light Mode' : 'Dark Mode';
        });
    </script>
</body>
</html>