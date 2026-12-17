<?php
session_start();
if (!isset($_SESSION['user_id'])) {
    header('Location: ../login.php');
    exit;
}

require_once __DIR__ . '/../config/db_config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: salary.php');
    exit;
}

$token = $_POST['csrf_token'] ?? '';
if (!isset($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $token)) {
    header('Location: salary.php?status=invalid_request');
    exit;
}

$teacherId = filter_input(INPUT_POST, 'teacher_id', FILTER_VALIDATE_INT);
$action = $_POST['action'] ?? '';
$period = $_POST['salary_month'] ?? '';
$paymentDate = $_POST['payment_date'] ?? date('Y-m-d');
$remarks = trim($_POST['remarks'] ?? '');
$today = date('Y-m-d');
$allowedDate = DateTime::createFromFormat('Y-m-d', $paymentDate);
$validDate = $allowedDate && $allowedDate->format('Y-m-d') === $paymentDate && $paymentDate <= $today;

if (!$teacherId || !$validDate || !in_array($action, ['salary', 'advance'], true)) {
    header('Location: salary.php?status=invalid_request');
    exit;
}

if ($action === 'salary' && !preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period)) {
    header('Location: salary.php?status=invalid_request');
    exit;
}
if ($action === 'salary' && $period > date('Y-m')) {
    header('Location: salary.php?status=invalid_request');
    exit;
}

$amountCents = isset($_POST['amount']) && is_numeric($_POST['amount'])
    ? (int) round((float) $_POST['amount'] * 100)
    : 0;
if ($action === 'advance' && $amountCents <= 0) {
    header('Location: salary.php?status=invalid_amount');
    exit;
}
if ($action === 'advance' && $remarks === '') {
    header('Location: salary.php?status=invalid_request');
    exit;
}

$conn->begin_transaction();
try {
    $teacherStmt = $conn->prepare('SELECT id, teacher_name, teacher_contact, teacher_address, basic_salary FROM teachers WHERE id = ? AND deleted_at = 0 FOR UPDATE');
    $teacherStmt->bind_param('i', $teacherId);
    $teacherStmt->execute();
    $teacher = $teacherStmt->get_result()->fetch_assoc();
    if (!$teacher) {
        throw new RuntimeException('teacher_missing');
    }

    $accountStmt = $conn->prepare("SELECT id, name FROM accounts WHERE teacher_id = ? AND account_type = 'Teacher' AND status = 'Active' AND deleted_at IS NULL ORDER BY id LIMIT 1 FOR UPDATE");
    $accountStmt->bind_param('i', $teacherId);
    $accountStmt->execute();
    $account = $accountStmt->get_result()->fetch_assoc();
    if (!$account) {
        $createAccountStmt = $conn->prepare("INSERT INTO accounts (teacher_id, name, phoneno, address, account_type, status) VALUES (?, ?, ?, ?, 'Teacher', 'Active')");
        $createAccountStmt->bind_param('isss', $teacherId, $teacher['teacher_name'], $teacher['teacher_contact'], $teacher['teacher_address']);
        $createAccountStmt->execute();
        $account = ['id' => $conn->insert_id, 'name' => $teacher['teacher_name']];
    }

    $balanceStmt = $conn->prepare("SELECT COALESCE(SUM(CASE WHEN entry_type = 'Advance' THEN amount ELSE 0 END), 0) - COALESCE(SUM(CASE WHEN entry_type = 'Salary' THEN advance_recovered ELSE 0 END), 0) AS outstanding FROM teacher_salary_entries WHERE teacher_id = ?");
    $balanceStmt->bind_param('i', $teacherId);
    $balanceStmt->execute();
    $outstandingCents = (int) round((float) $balanceStmt->get_result()->fetch_assoc()['outstanding'] * 100);
    $salaryCents = (int) round((float) $teacher['basic_salary'] * 100);

    if ($action === 'salary') {
        if ($salaryCents <= 0) {
            throw new RuntimeException('invalid_salary');
        }

        $duplicateStmt = $conn->prepare("SELECT id FROM teacher_salary_entries WHERE teacher_id = ? AND entry_type = 'Salary' AND salary_month = ? LIMIT 1");
        $duplicateStmt->bind_param('is', $teacherId, $period);
        $duplicateStmt->execute();
        if ($duplicateStmt->get_result()->fetch_assoc()) {
            throw new RuntimeException('salary_already_paid');
        }

        $recoveredCents = min($salaryCents, $outstandingCents);
        $cashCents = $salaryCents - $recoveredCents;
        $gross = number_format($salaryCents / 100, 2, '.', '');
        $recovered = number_format($recoveredCents / 100, 2, '.', '');
        $cash = number_format($cashCents / 100, 2, '.', '');
        $ledgerId = null;

        if ($cashCents > 0) {
            $reference = 'Salary ' . $period . ' - ' . $teacher['teacher_name'];
            $ledgerRemarks = 'Monthly salary: ' . $period . '. Advance recovered: ' . $recovered . '.';
            if ($remarks !== '') {
                $ledgerRemarks .= ' ' . $remarks;
            }
            $ledgerStmt = $conn->prepare("INSERT INTO transactions (account_id, account_name, transaction_type, amount, reference, remarks, transaction_date, is_reconcile) VALUES (?, ?, 'Withdraw', ?, ?, ?, ?, 0)");
            $ledgerStmt->bind_param('isdsss', $account['id'], $account['name'], $cash, $reference, $ledgerRemarks, $paymentDate);
            $ledgerStmt->execute();
            $ledgerId = $conn->insert_id;
        }

        $entryStmt = $conn->prepare("INSERT INTO teacher_salary_entries (teacher_id, account_id, entry_type, salary_month, salary_amount, advance_recovered, amount, payment_date, ledger_transaction_id, remarks, created_by) VALUES (?, ?, 'Salary', ?, ?, ?, ?, ?, ?, ?, ?)");
        $userId = (int) $_SESSION['user_id'];
        $entryStmt->bind_param('iisdddsisi', $teacherId, $account['id'], $period, $gross, $recovered, $cash, $paymentDate, $ledgerId, $remarks, $userId);
        $entryStmt->execute();
        $status = 'salary_paid';
    } else {
        $limitCents = $salaryCents * 2;
        if ($salaryCents <= 0 || $amountCents > $limitCents - $outstandingCents) {
            throw new RuntimeException('advance_limit');
        }

        $amount = number_format($amountCents / 100, 2, '.', '');
        $reference = 'Salary advance - ' . $teacher['teacher_name'];
        $ledgerRemarks = $remarks !== '' ? $remarks : 'Salary advance. Outstanding advances are recovered from future monthly salary.';
        $ledgerStmt = $conn->prepare("INSERT INTO transactions (account_id, account_name, transaction_type, amount, reference, remarks, transaction_date, is_reconcile) VALUES (?, ?, 'Withdraw', ?, ?, ?, ?, 0)");
        $ledgerStmt->bind_param('isdsss', $account['id'], $account['name'], $amount, $reference, $ledgerRemarks, $paymentDate);
        $ledgerStmt->execute();
        $ledgerId = $conn->insert_id;

        $entryStmt = $conn->prepare("INSERT INTO teacher_salary_entries (teacher_id, account_id, entry_type, salary_month, salary_amount, advance_recovered, amount, payment_date, ledger_transaction_id, remarks, created_by) VALUES (?, ?, 'Advance', NULL, 0, 0, ?, ?, ?, ?, ?)");
        $userId = (int) $_SESSION['user_id'];
        $entryStmt->bind_param('iidsisi', $teacherId, $account['id'], $amount, $paymentDate, $ledgerId, $remarks, $userId);
        $entryStmt->execute();
        $status = 'advance_paid';
    }

    $conn->commit();
} catch (RuntimeException $e) {
    $conn->rollback();
    $status = $e->getMessage();
} catch (Throwable $e) {
    $conn->rollback();
    error_log('Teacher salary action failed: ' . $e->getMessage());
    $status = 'save_error';
}

$redirect = 'salary.php?status=' . rawurlencode($status);
if ($teacherId) {
    $redirect .= '&teacher_id=' . $teacherId;
}
if ($action === 'salary' && $period !== '') {
    $redirect .= '&month=' . rawurlencode($period);
}
header('Location: ' . $redirect);
exit;
