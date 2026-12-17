<?php
session_start();
if (!isset($_SESSION['user_id'])) {
    header('Location: ../login.php');
    exit;
}

require_once __DIR__ . '/../config/db_config.php';

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$month = $_GET['month'] ?? date('Y-m');
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
    $month = date('Y-m');
}
$selectedTeacher = filter_input(INPUT_GET, 'teacher_id', FILTER_VALIDATE_INT) ?: 0;
$monthStart = DateTime::createFromFormat('!Y-m', $month);
$monthLabel = $monthStart ? $monthStart->format('F Y') : $month;

$teachersStmt = $conn->prepare("SELECT t.id, t.tform_no, t.teacher_name, t.teacher_img, t.basic_salary,
    (SELECT a.id FROM accounts a WHERE a.teacher_id = t.id AND a.account_type = 'Teacher' AND a.status = 'Active' AND a.deleted_at IS NULL ORDER BY a.id LIMIT 1) AS account_id,
    COALESCE((SELECT SUM(CASE WHEN e.entry_type = 'Advance' THEN e.amount ELSE -e.advance_recovered END) FROM teacher_salary_entries e WHERE e.teacher_id = t.id), 0) AS outstanding_advance,
    EXISTS(SELECT 1 FROM teacher_salary_entries s WHERE s.teacher_id = t.id AND s.entry_type = 'Salary' AND s.salary_month = ?) AS salary_paid
    FROM teachers t WHERE t.deleted_at = 0 AND (? = 0 OR t.id = ?) ORDER BY t.teacher_name");
$teachersStmt->bind_param('sii', $month, $selectedTeacher, $selectedTeacher);
$teachersStmt->execute();
$teachersResult = $teachersStmt->get_result();
$teachers = [];
$totalMonthlySalary = 0;
$totalOutstanding = 0;
$unpaidCount = 0;
while ($teacher = $teachersResult->fetch_assoc()) {
    $teacher['basic_salary'] = (float) $teacher['basic_salary'];
    $teacher['outstanding_advance'] = max(0, (float) $teacher['outstanding_advance']);
    $teacher['net_salary'] = max(0, $teacher['basic_salary'] - $teacher['outstanding_advance']);
    $teacher['remaining_advance_limit'] = max(0, ($teacher['basic_salary'] * 2) - $teacher['outstanding_advance']);
    $teachers[] = $teacher;
    $totalMonthlySalary += $teacher['basic_salary'];
    $totalOutstanding += $teacher['outstanding_advance'];
    if (!$teacher['salary_paid']) {
        $unpaidCount++;
    }
}

if ($selectedTeacher > 0) {
    $historyStmt = $conn->prepare("SELECT e.*, t.teacher_name, t.tform_no FROM teacher_salary_entries e
        INNER JOIN teachers t ON t.id = e.teacher_id WHERE e.teacher_id = ? ORDER BY e.payment_date DESC, e.id DESC LIMIT 100");
    $historyStmt->bind_param('i', $selectedTeacher);
} else {
    $historyStmt = $conn->prepare("SELECT e.*, t.teacher_name, t.tform_no FROM teacher_salary_entries e
        INNER JOIN teachers t ON t.id = e.teacher_id ORDER BY e.payment_date DESC, e.id DESC LIMIT 100");
}
$historyStmt->execute();
$history = $historyStmt->get_result();

$statusMessages = [
    'salary_paid' => ['success', 'Salary recorded. The account ledger was updated.'],
    'advance_paid' => ['success', 'Salary advance recorded. The account ledger was updated.'],
    'salary_already_paid' => ['warning', 'Salary for that month has already been recorded.'],
    'advance_limit' => ['danger', 'That advance exceeds the teacher’s remaining two month limit.'],
    'teacher_account_missing' => ['danger', 'This teacher has no active linked account. Activate or create the teacher account first.'],
    'teacher_missing' => ['danger', 'The selected teacher could not be found.'],
    'invalid_amount' => ['danger', 'Enter an advance amount greater than zero.'],
    'invalid_salary' => ['danger', 'Set a valid monthly salary on the teacher record before paying salary.'],
    'invalid_request' => ['danger', 'The request was invalid or expired. Refresh and try again.'],
    'save_error' => ['danger', 'The salary entry could not be saved. No ledger change was committed.'],
];
$flash = $statusMessages[$_GET['status'] ?? ''] ?? null;
function salary_escape($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}
function salary_money($value): string
{
    return number_format((float) $value, 2);
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Teacher Salaries | Academy System</title>
    <link rel="stylesheet" href="../dist/css/adminlte.css">
    <link rel="stylesheet" href="../dist/css/custom.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.13.1/font/bootstrap-icons.min.css">
    <style>
        .salary-summary { border: 0; border-radius: 12px; box-shadow: 0 2px 12px rgba(28, 45, 61, .07); }
        .salary-summary .summary-icon { width: 46px; height: 46px; display: grid; place-items: center; border-radius: 12px; font-size: 1.3rem; }
        .salary-table th { white-space: nowrap; }
        .salary-amount { font-variant-numeric: tabular-nums; }
        .salary-action { min-width: 125px; }
        .advance-note { background: #f2f8f7; border-left: 3px solid #2c8982; }
    </style>
</head>
<body class="layout-fixed sidebar-expand-lg bg-body-tertiary">
<div class="app-wrapper">
    <?php include __DIR__ . '/../layout/sidebar.php'; ?>
    <div class="layout-page">
        <?php include __DIR__ . '/../layout/header.php'; ?>
        <main class="app-main py-4">
            <div class="container-fluid">
                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
                    <div>
                        <h1 class="fs-3 mb-1">Teacher Salaries</h1>
                        <p class="text-muted mb-0">Pay monthly salary, issue advances, and track every ledger entry.</p>
                    </div>
                    <a href="index.php" class="btn btn-outline-secondary"><i class="bi bi-people me-1"></i> Manage Teachers</a>
                </div>

                <?php if ($flash): ?>
                    <div class="alert alert-<?= salary_escape($flash[0]) ?> alert-dismissible fade show" role="alert">
                        <?= salary_escape($flash[1]) ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                    </div>
                <?php endif; ?>

                <div class="row g-3 mb-3">
                    <div class="col-md-4"><div class="card salary-summary h-100"><div class="card-body d-flex align-items-center gap-3"><div class="summary-icon bg-primary-subtle text-primary"><i class="bi bi-calendar2-check"></i></div><div><div class="text-muted small">Payroll period</div><div class="fw-semibold"><?= salary_escape($monthLabel) ?></div></div></div></div></div>
                    <div class="col-md-4"><div class="card salary-summary h-100"><div class="card-body d-flex align-items-center gap-3"><div class="summary-icon bg-warning-subtle text-warning-emphasis"><i class="bi bi-hourglass-split"></i></div><div><div class="text-muted small">Unpaid teachers</div><div class="fs-5 fw-semibold"><?= $unpaidCount ?> <span class="fs-6 fw-normal text-muted">of <?= count($teachers) ?></span></div></div></div></div></div>
                    <div class="col-md-4"><div class="card salary-summary h-100"><div class="card-body d-flex align-items-center gap-3"><div class="summary-icon bg-success-subtle text-success"><i class="bi bi-cash-stack"></i></div><div><div class="text-muted small">Monthly payroll · Outstanding advances</div><div class="fw-semibold salary-amount">Rs <?= salary_money($totalMonthlySalary) ?> <span class="text-muted fw-normal">· Rs <?= salary_money($totalOutstanding) ?></span></div></div></div></div></div>
                </div>

                <div class="card shadow-sm border-0">
                    <div class="card-header bg-white">
                        <form method="GET" class="row g-2 align-items-end">
                            <div class="col-sm-4 col-md-3">
                                <label class="form-label" for="month">Salary month</label>
                                <input class="form-control" type="month" id="month" name="month" max="<?= date('Y-m') ?>" value="<?= salary_escape($month) ?>">
                            </div>
                            <?php if ($selectedTeacher): ?><input type="hidden" name="teacher_id" value="<?= $selectedTeacher ?>"><?php endif; ?>
                            <div class="col-auto"><button class="btn btn-primary" type="submit"><i class="bi bi-filter me-1"></i> View period</button></div>
                            <div class="col-auto"><a class="btn btn-outline-secondary" href="salary.php"><i class="bi bi-arrow-counterclockwise me-1"></i> Reset</a></div>
                        </form>
                    </div>
                    <div class="card-body">
                        <div class="table-responsive">
                            <table class="table table-hover align-middle salary-table mb-0">
                                <thead class="table-light"><tr><th>#</th><th>Teacher</th><th>Monthly salary</th><th>Advance outstanding</th><th>Cash due now</th><th>Status · <?= salary_escape($monthLabel) ?></th><th class="text-end">Actions</th></tr></thead>
                                <tbody>
                                <?php foreach ($teachers as $index => $teacher): ?>
                                    <tr>
                                        <td><?= $index + 1 ?></td>
                                        <td><div class="fw-semibold"><?= salary_escape($teacher['teacher_name']) ?></div><small class="text-muted"><?= salary_escape($teacher['tform_no']) ?></small></td>
                                        <td class="salary-amount">Rs <?= salary_money($teacher['basic_salary']) ?></td>
                                        <td class="salary-amount">Rs <?= salary_money($teacher['outstanding_advance']) ?><small class="d-block text-muted">Limit: Rs <?= salary_money($teacher['basic_salary'] * 2) ?></small></td>
                                        <td class="fw-semibold salary-amount">Rs <?= salary_money($teacher['net_salary']) ?></td>
                                        <td>
                                            <?php if ($teacher['salary_paid']): ?><span class="badge text-bg-success"><i class="bi bi-check-circle me-1"></i>Paid</span>
                                            <?php elseif (!$teacher['account_id']): ?><span class="badge text-bg-secondary">Account created on payment</span>
                                            <?php else: ?><span class="badge text-bg-warning">Due</span><?php endif; ?>
                                        </td>
                                        <td class="text-end text-nowrap salary-action">
                                            <?php if (!$teacher['salary_paid']): ?>
                                                <button type="button" class="btn btn-sm btn-primary mb-1" data-bs-toggle="modal" data-bs-target="#salaryModal" data-teacher-id="<?= (int) $teacher['id'] ?>" data-teacher-name="<?= salary_escape($teacher['teacher_name']) ?>" data-month="<?= salary_escape($month) ?>" data-gross="<?= salary_escape($teacher['basic_salary']) ?>" data-outstanding="<?= salary_escape($teacher['outstanding_advance']) ?>">
                                                    <i class="bi bi-cash-coin me-1"></i> Pay salary
                                                </button>
                                            <?php endif; ?>
                                            <?php if ($teacher['remaining_advance_limit'] > 0): ?>
                                                <button type="button" class="btn btn-sm btn-outline-primary mb-1" data-bs-toggle="modal" data-bs-target="#advanceModal" data-teacher-id="<?= (int) $teacher['id'] ?>" data-teacher-name="<?= salary_escape($teacher['teacher_name']) ?>" data-limit="<?= salary_escape($teacher['remaining_advance_limit']) ?>">
                                                    <i class="bi bi-arrow-up-right-circle me-1"></i> Advance
                                                </button>
                                            <?php endif; ?>
                                            <a class="btn btn-sm btn-outline-secondary mb-1" href="salary.php?teacher_id=<?= (int) $teacher['id'] ?>&month=<?= salary_escape($month) ?>" title="View salary ledger"><i class="bi bi-clock-history"></i></a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                <?php if (!$teachers): ?><tr><td colspan="7" class="text-center text-muted py-4">No active teachers found.</td></tr><?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                        <div class="advance-note rounded p-3 mt-3 small text-muted"><i class="bi bi-info-circle me-1 text-primary"></i> Advances are limited to two monthly salaries outstanding. Future salary payments automatically recover the outstanding balance; any balance above one month carries forward. Every cash payment is recorded as a withdrawal in the teacher’s linked account.</div>
                    </div>
                </div>

                <div class="card shadow-sm border-0 mt-4">
                    <div class="card-header bg-white d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <div><h2 class="h5 mb-0">Salary and advance history</h2><small class="text-muted"><?= $selectedTeacher ? 'Selected teacher · ' . salary_escape($teachers[0]['teacher_name'] ?? '') : 'Latest 100 entries across teachers' ?></small></div>
                        <?php if ($selectedTeacher): ?><a href="salary.php?month=<?= salary_escape($month) ?>" class="btn btn-sm btn-outline-secondary">All teachers</a><?php endif; ?>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="table-light"><tr><th class="ps-3">Date</th><th>Teacher</th><th>Entry</th><th>Period</th><th>Gross salary</th><th>Advance recovered</th><th>Cash paid</th><th>Ledger</th></tr></thead>
                            <tbody>
                            <?php while ($entry = $history->fetch_assoc()): ?>
                                <tr>
                                    <td class="ps-3"><?= salary_escape(date('d M Y', strtotime($entry['payment_date']))) ?></td>
                                    <td><span class="fw-semibold"><?= salary_escape($entry['teacher_name']) ?></span><small class="d-block text-muted"><?= salary_escape($entry['tform_no']) ?></small></td>
                                    <td><span class="badge <?= $entry['entry_type'] === 'Advance' ? 'text-bg-info' : 'text-bg-success' ?>"><?= salary_escape($entry['entry_type']) ?></span></td>
                                    <td><?= $entry['salary_month'] ? salary_escape(date('M Y', strtotime($entry['salary_month'] . '-01'))) : '—' ?></td>
                                    <td>Rs <?= salary_money($entry['salary_amount']) ?></td>
                                    <td>Rs <?= salary_money($entry['advance_recovered']) ?></td>
                                    <td class="fw-semibold">Rs <?= salary_money($entry['amount']) ?></td>
                                    <td><?php if ($entry['ledger_transaction_id']): ?><a class="btn btn-sm btn-outline-primary" href="../accounts/view.php?id=<?= (int) $entry['account_id'] ?>" title="Open account ledger"><i class="bi bi-journal-text"></i> View</a><?php else: ?><span class="text-muted small">Recovered against advance</span><?php endif; ?></td>
                                </tr>
                            <?php endwhile; ?>
                            <?php if ($history->num_rows === 0): ?><tr><td colspan="8" class="text-center text-muted py-4">No salary or advance entries yet.</td></tr><?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </main>
    </div>
</div>

<div class="modal fade" id="salaryModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
        <form method="POST" action="salary_action.php">
            <div class="modal-header"><h2 class="modal-title fs-5"><i class="bi bi-cash-coin text-primary me-2"></i>Pay monthly salary</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <div class="modal-body">
                <p class="mb-3">Record salary payment for <strong id="salaryTeacherName"></strong>.</p>
                <div class="row g-3 mb-3"><div class="col-6"><div class="small text-muted">Gross salary</div><div class="fw-semibold" id="salaryGross"></div></div><div class="col-6"><div class="small text-muted">Advance recovery</div><div class="fw-semibold text-warning-emphasis" id="salaryRecovery"></div></div></div>
                <div class="alert alert-light border d-flex justify-content-between mb-3"><span>Cash paid from account</span><strong id="salaryNet"></strong></div>
                <label class="form-label" for="salaryDate">Payment date</label><input class="form-control" type="date" name="payment_date" id="salaryDate" value="<?= date('Y-m-d') ?>" required>
                <label class="form-label mt-3" for="salaryRemarks">Remarks <span class="text-muted">(optional)</span></label><textarea class="form-control" name="remarks" id="salaryRemarks" rows="2" maxlength="1000"></textarea>
                <input type="hidden" name="csrf_token" value="<?= salary_escape($_SESSION['csrf_token']) ?>"><input type="hidden" name="action" value="salary"><input type="hidden" name="teacher_id" id="salaryTeacherId"><input type="hidden" name="salary_month" id="salaryMonth">
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary"><i class="bi bi-check2-circle me-1"></i> Confirm salary</button></div>
        </form>
    </div></div>
</div>

<div class="modal fade" id="advanceModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
        <form method="POST" action="salary_action.php">
            <div class="modal-header"><h2 class="modal-title fs-5"><i class="bi bi-arrow-up-right-circle text-primary me-2"></i>Issue salary advance</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <div class="modal-body">
                <p>For <strong id="advanceTeacherName"></strong></p>
                <div class="alert alert-info py-2"><i class="bi bi-info-circle me-1"></i> Remaining advance limit: <strong id="advanceLimit"></strong>. Future salaries recover this amount automatically.</div>
                <label class="form-label" for="advanceAmount">Advance amount (Rs)</label><input class="form-control" type="number" name="amount" id="advanceAmount" min="0.01" step="0.01" required>
                <label class="form-label mt-3" for="advanceDate">Payment date</label><input class="form-control" type="date" name="payment_date" id="advanceDate" value="<?= date('Y-m-d') ?>" required>
                <label class="form-label mt-3" for="advanceRemarks">Reason / remarks</label><textarea class="form-control" name="remarks" id="advanceRemarks" rows="3" maxlength="1000" required></textarea>
                <input type="hidden" name="csrf_token" value="<?= salary_escape($_SESSION['csrf_token']) ?>"><input type="hidden" name="action" value="advance"><input type="hidden" name="teacher_id" id="advanceTeacherId">
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary"><i class="bi bi-wallet2 me-1"></i> Confirm advance</button></div>
        </form>
    </div></div>
</div>
<script src="../dist/js/adminlte.js"></script>
<script>
const money = value => 'Rs ' + Number(value).toLocaleString('en-PK', {minimumFractionDigits: 2, maximumFractionDigits: 2});
document.getElementById('salaryModal').addEventListener('show.bs.modal', event => {
    const button = event.relatedTarget;
    const gross = Number(button.dataset.gross);
    const recovery = Math.min(gross, Number(button.dataset.outstanding));
    document.getElementById('salaryTeacherName').textContent = button.dataset.teacherName;
    document.getElementById('salaryTeacherId').value = button.dataset.teacherId;
    document.getElementById('salaryMonth').value = button.dataset.month;
    document.getElementById('salaryGross').textContent = money(gross);
    document.getElementById('salaryRecovery').textContent = money(recovery);
    document.getElementById('salaryNet').textContent = money(gross - recovery);
});
document.getElementById('advanceModal').addEventListener('show.bs.modal', event => {
    const button = event.relatedTarget;
    const limit = Number(button.dataset.limit);
    document.getElementById('advanceTeacherName').textContent = button.dataset.teacherName;
    document.getElementById('advanceTeacherId').value = button.dataset.teacherId;
    document.getElementById('advanceLimit').textContent = money(limit);
    const amount = document.getElementById('advanceAmount');
    amount.max = limit.toFixed(2);
    amount.value = '';
});
</script>
</body>
</html>
