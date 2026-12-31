<?php
include '../includes/functions.php';
include 'db.php';

function getCycleInterval($cycle) {
    switch ($cycle) {
        case 'daily':
            return '1 day';
        case 'weekly':
            return '1 week';
        case 'monthly':
            return '1 month';
        case 'yearly':
            return '1 year';
        case 'once':
            return '0 days';
        default:
            return '1 month';
    }
}

function normalizeDurationUnit($loan_duration_unit) {
    $unit = strtolower(trim((string) $loan_duration_unit));
    switch ($unit) {
        case 'day':
        case 'days':
            return 'days';
        case 'week':
        case 'weeks':
            return 'weeks';
        case 'month':
        case 'months':
            return 'months';
        case 'year':
        case 'years':
            return 'years';
        default:
            return 'months';
    }
}

function getMaturityDate($loan_release_date, $loan_duration, $loan_duration_unit) {
    $loan_duration_unit = normalizeDurationUnit($loan_duration_unit);
    $maturity_date = new DateTime($loan_release_date);

    switch ($loan_duration_unit) {
        case 'days':
            $interval = new DateInterval('P' . (int) $loan_duration . 'D');
            break;
        case 'weeks':
            $interval = new DateInterval('P' . (int) $loan_duration . 'W');
            break;
        case 'months':
            $interval = new DateInterval('P' . (int) $loan_duration . 'M');
            break;
        case 'years':
            $interval = new DateInterval('P' . (int) $loan_duration . 'Y');
            break;
        default:
            $interval = new DateInterval('P' . (int) $loan_duration . 'M');
            break;
    }

    $maturity_date->add($interval);
    return $maturity_date;
}

function getRepaymentScheduleDates($loan_release_date, $loan_duration, $loan_duration_unit, $repayment_cycle) {
    $loan_duration_unit = normalizeDurationUnit($loan_duration_unit);
    $maturity_date = getMaturityDate($loan_release_date, $loan_duration, $loan_duration_unit);

    if ($repayment_cycle === 'once') {
        switch ($loan_duration_unit) {
            case 'days':
            case 'weeks':
                $scheduleCycle = 'weekly';
                break;
            case 'months':
                $scheduleCycle = 'monthly';
                break;
            case 'years':
                $scheduleCycle = 'yearly';
                break;
            default:
                $scheduleCycle = 'monthly';
                break;
        }

        $scheduleDates = [];
        $current = new DateTime($loan_release_date);
        $interval = DateInterval::createFromDateString(getCycleInterval($scheduleCycle));

        while (true) {
            $next = clone $current;
            $next->add($interval);
            if ($next >= $maturity_date) {
                $scheduleDates[] = $maturity_date->format('Y-m-d');
                break;
            }
            $scheduleDates[] = $next->format('Y-m-d');
            $current = $next;
        }

        return $scheduleDates;
    }

    $scheduleDates = [];
    $current = new DateTime($loan_release_date);
    $interval = DateInterval::createFromDateString(getCycleInterval($repayment_cycle));

    while (true) {
        $next = clone $current;
        $next->add($interval);
        if ($next >= $maturity_date) {
            $scheduleDates[] = $maturity_date->format('Y-m-d');
            break;
        }
        $scheduleDates[] = $next->format('Y-m-d');
        $current = $next;
    }

    return $scheduleDates;
}

function getProjectedMaturityDateForLoan($conn, $loan) {
    if (!empty($loan['projected_maturity_date'])) {
        return $loan['projected_maturity_date'];
    }

    $stmt = $conn->prepare("SELECT MAX(repayment_date) AS projected_maturity_date FROM repayments WHERE loan_id = ?");
    if ($stmt) {
        $stmt->bind_param('i', $loan['loan_id']);
        $stmt->execute();
        $result = $stmt->get_result();
        $row = $result->fetch_assoc();
        $stmt->close();

        if (!empty($row['projected_maturity_date'])) {
            return $row['projected_maturity_date'];
        }
    }

    return getProjectedMaturityDate(
        $loan['loan_release_date'],
        (int) ($loan['loan_duration'] ?? 0),
        $loan['loan_duration_unit'] ?? 'months',
        $loan['repayment_cycle'] ?? 'once'
    );
}

function getProjectedMaturityDate($releaseDate, $loan_duration, $loan_duration_unit, $repayment_cycle = null) {
    if (empty($releaseDate)) {
        return null;
    }

    $repayment_cycle = $repayment_cycle ?? 'once';
    $dates = getRepaymentScheduleDates($releaseDate, (int)$loan_duration, $loan_duration_unit, $repayment_cycle);
    if (empty($dates)) {
        return null;
    }

    $last = end($dates);
    try {
        return $last;
    } catch (Exception $e) {
        return null;
    }
}

function calculateDaysOverdueAfterMaturityFromDatabase($conn, $loanId, $projectedMaturityDate, $totalDue) {
    if (empty($projectedMaturityDate) || (float) $totalDue <= 0) {
        return 0;
    }

    $projected = new DateTime($projectedMaturityDate);
    $today = new DateTime('today');
    if ($projected >= $today) {
        return 0;
    }

    $maturityDate = clone $projected;
    $cumulativePaid = 0.0;
    $clearingDate = null;

    $stmt = $conn->prepare("SELECT repayment_date, repaid_date, paid FROM repayments WHERE loan_id = ? ORDER BY repayment_date ASC");
    if ($stmt) {
        $stmt->bind_param('i', $loanId);
        $stmt->execute();
        $result = $stmt->get_result();

        while ($row = $result->fetch_assoc()) {
            $paymentDateValue = $row['repaid_date'] ?? $row['repayment_date'] ?? null;
            if (empty($paymentDateValue)) {
                continue;
            }

            $paymentDate = new DateTime($paymentDateValue);
            if ($paymentDate < $maturityDate) {
                continue;
            }

            $paidAmount = (float) ($row['paid'] ?? 0);
            if ($paidAmount <= 0) {
                continue;
            }

            $cumulativePaid += $paidAmount;
            if ($cumulativePaid >= (float) $totalDue) {
                $clearingDate = $paymentDate;
                break;
            }
        }

        $stmt->close();
    }

    if ($clearingDate === null) {
        return 0;
    }

    return max(0, (int) $maturityDate->diff($clearingDate)->days);
}

$loanId = isset($_GET['loanId']) ? intval($_GET['loanId']) : 0;
if ($loanId <= 0) {
    die('Invalid loan ID.');
}

$loanStmt = $conn->prepare("SELECT borrower FROM loan_applications WHERE id = ? LIMIT 1");
$loanStmt->bind_param('i', $loanId);
$loanStmt->execute();
$loanResult = $loanStmt->get_result();
$loanRow = $loanResult->fetch_assoc();
$loanStmt->close();

if (!$loanRow || empty($loanRow['borrower'])) {
    die('Loan not found or borrower missing.');
}

$borrowerId = intval($loanRow['borrower']);

$borrowerStmt = $conn->prepare(
    "SELECT b.*, u.name AS loan_officer_name
     FROM borrowers b
     LEFT JOIN users u ON b.loan_officer = u.email
     WHERE b.id = ? LIMIT 1"
);
$borrowerStmt->bind_param('i', $borrowerId);
$borrowerStmt->execute();
$borrowerResult = $borrowerStmt->get_result();
$borrower = $borrowerResult->fetch_assoc();
$borrowerStmt->close();

if (!$borrower) {
    die('Borrower record not found.');
}

$loanListStmt = $conn->prepare(
    "SELECT
         l.id AS loan_id,
         l.principal,
         l.loan_status,
         l.loan_release_date,
         l.loan_duration,
         l.loan_duration_unit,
         l.repayment_cycle,
         l.processing_fee,
         COALESCE(SUM(r.amount), 0) AS total_amount_due,
         COALESCE(p.total_paid, 0) + COALESCE((SELECT SUM(pa.amount) FROM penalty_actions pa WHERE pa.loan_id = l.id), 0) AS total_paid
     FROM loan_applications l
     LEFT JOIN repayments r ON l.id = r.loan_id
     LEFT JOIN (
         SELECT loan_id, SUM(Amount) AS total_paid
         FROM payment_date_records
         GROUP BY loan_id
     ) p ON l.id = p.loan_id
     WHERE l.borrower = ?
     GROUP BY l.id
     ORDER BY l.loan_release_date DESC"
);
$loanListStmt->bind_param('i', $borrowerId);
$loanListStmt->execute();
$loanListResult = $loanListStmt->get_result();
$loans = [];
$totalPrincipal = 0.0;
$totalProcessingFee = 0.0;
$totalInterest = 0.0;
$totalPaidAcrossLoans = 0.0;
$totalLoanAmount = 0.0;
$totalOverpayment = 0.0;

while ($row = $loanListResult->fetch_assoc()) {
    $row['principal'] = (float) ($row['principal'] ?? 0);
    $row['total_amount_due'] = (float) ($row['total_amount_due'] ?? 0);
    $row['processing_fee'] = (float) ($row['processing_fee'] ?? 0);
    $row['total_paid'] = (float) ($row['total_paid'] ?? 0);
    $row['projected_maturity_date'] = getProjectedMaturityDateForLoan($conn, $row);
    $row['days_overdue'] = calculateDaysOverdueAfterMaturityFromDatabase($conn, $row['loan_id'], $row['projected_maturity_date'], $row['total_amount_due']);

    $totalPrincipal += $row['principal'];
    $totalProcessingFee += $row['processing_fee'];
    $totalInterest += max(0, $row['total_amount_due'] - $row['principal']);
    $totalPaidAcrossLoans += $row['total_paid'];
    $totalLoanAmount += $row['total_amount_due'];
    $totalOverpayment += max(0, $row['total_paid'] - $row['total_amount_due']);

    $loans[] = $row;
}
$loanListStmt->close();

//$totalOverpayment = max(0, $totalPaidAcrossLoans - $totalLoanAmount);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Borrower Loan History</title>
    <link href="/assets/img/logo.png" rel="icon">
    <link href="https://fonts.googleapis.com/css2?family=Open+Sans:wght@400;600&display=swap" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.3/css/bootstrap.min.css" rel="stylesheet">
    <link href="../assets/css/style.css" rel="stylesheet">
    <style>
        body {
            font-family: 'Open Sans', sans-serif;
            background: #f3f6fb;
            color: #253247;
        }
        .history-page {
            margin: clamp(18px, 3vw, 32px) auto 48px;
            max-width: 1220px;
            padding: 0;
            width: calc(100% - 32px);
        }
        .history-heading {
            align-items: center;
            background: linear-gradient(120deg, #172b4d, #244a73);
            border-bottom: 4px solid #e84545;
            border-radius: 18px;
            box-shadow: 0 10px 28px rgba(29, 54, 84, .12);
            color: #fff;
            display: flex;
            gap: 24px;
            justify-content: space-between;
            margin-bottom: 24px;
            padding: clamp(20px, 4vw, 32px);
        }
        .history-heading__eyebrow {
            color: #c9d8e8;
            display: block;
            font-size: .72rem;
            font-weight: 700;
            letter-spacing: .12em;
            margin-bottom: 8px;
            text-transform: uppercase;
        }
        .history-heading h1 {
            font-size: clamp(1.45rem, 3vw, 2rem);
            font-weight: 700;
            letter-spacing: -.02em;
            margin: 0 0 8px;
        }
        .history-heading p {
            color: #e2eaf3;
            margin-bottom: 4px;
            overflow-wrap: anywhere;
        }
        .history-heading .history-heading__meta {
            color: #c9d8e8;
            font-size: .88rem;
            margin: 8px 0 0;
        }
        .history-page .btn {
            align-items: center;
            border-radius: 9px;
            display: inline-flex;
            font-weight: 600;
            justify-content: center;
            min-height: 44px;
            padding: .6rem 1rem;
            white-space: normal;
        }
        .history-heading .btn-outline-light {
            background: rgba(255, 255, 255, .08);
            border-color: rgba(255, 255, 255, .55);
            color: #fff;
            flex: 0 0 auto;
        }
        .history-heading .btn-outline-light:hover {
            background: #fff;
            color: #1d4268;
        }
        .history-card {
            background: #fff;
            border: 1px solid #e3eaf2;
            border-radius: 16px;
            box-shadow: 0 7px 22px rgba(29, 54, 84, .06);
            height: 100%;
        }
        .history-card__title {
            color: #1d3654;
            font-size: 1.15rem;
            font-weight: 700;
        }
        .borrower-facts p {
            border-bottom: 1px solid #eef2f6;
            display: flex;
            gap: 6px;
            line-height: 1.5;
            overflow-wrap: anywhere;
            padding: 7px 0;
        }
        .borrower-facts p:last-child {
            border-bottom: 0;
            margin-bottom: 0;
        }
        .borrower-facts strong {
            color: #465b73;
            flex: 0 0 38%;
        }
        .summary-metrics {
            display: grid;
            gap: 10px;
            grid-template-columns: repeat(3, minmax(0, 1fr));
        }
        .summary-metric {
            background: #f7f9fc;
            border: 1px solid #e7edf4;
            border-radius: 11px;
            min-width: 0;
            padding: 12px;
        }
        .summary-metric span {
            color: #65758b;
            display: block;
            font-size: .76rem;
            font-weight: 600;
            line-height: 1.4;
            margin-bottom: 5px;
        }
        .summary-metric strong {
            color: #1d3654;
            display: block;
            font-size: 1rem;
            overflow-wrap: anywhere;
        }
        .history-table-card {
            padding: clamp(16px, 2vw, 24px) !important;
        }
        .loan-table-scroll {
            border: 1px solid #e3eaf2;
            border-radius: 12px;
            max-width: 100%;
        }
        .loan-history-table {
            margin: 0;
            min-width: 1080px;
        }
        .loan-history-table thead th {
            background: #203b5c;
            border-color: #38536f;
            color: #fff;
            font-size: .82rem;
            font-weight: 600;
            white-space: nowrap;
        }
        .loan-history-table tbody td {
            vertical-align: middle;
        }
        .loan-history-table tbody tr:hover {
            background: #f5f9fc;
        }
        .loan-history-table td:first-child a {
            font-weight: 700;
            text-decoration: none;
        }
        .loan-history-table td:first-child a:hover {
            text-decoration: underline;
        }
        .loan-status {
            border-radius: 999px;
            display: inline-flex;
            font-size: .78rem;
            font-weight: 700;
            padding: 5px 10px;
            text-transform: capitalize;
            white-space: nowrap;
        }
        .loan-status.approved,
        .loan-status.active {
            background: #e8f6ee;
            color: #157347;
        }
        .loan-status.pending {
            background: #eaf2ff;
            color: #245caa;
        }
        .loan-status.rejected {
            background: #fff0f1;
            color: #b02a37;
        }
        .loan-status.rolled_over {
            background: #fff4e5;
            color: #a85b00;
        }
        .loan-status.closed {
            background: #eef1f4;
            color: #586574;
        }
        @media (max-width: 1199.98px) {
            .history-page {
                width: calc(100% - 24px);
            }
            .history-heading {
                align-items: stretch;
                flex-direction: column;
                gap: 16px;
            }
            .history-heading .btn {
                width: 100%;
            }
            .summary-metrics {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
            .loan-table-scroll {
                border: 0;
                overflow: visible !important;
            }
            .loan-history-table {
                display: block;
                min-width: 0 !important;
                width: 100%;
            }
            .loan-history-table thead {
                border: 0;
                clip: rect(0, 0, 0, 0);
                height: 1px;
                margin: -1px;
                overflow: hidden;
                padding: 0;
                position: absolute;
                white-space: nowrap;
                width: 1px;
            }
            .loan-history-table tbody {
                display: grid;
                gap: 12px;
            }
            .loan-history-table tbody tr {
                background: #fff;
                border: 1px solid #e3eaf2;
                border-radius: 13px;
                box-shadow: 0 4px 14px rgba(29, 54, 84, .05);
                display: grid;
                gap: 0 12px;
                grid-template-columns: repeat(2, minmax(0, 1fr));
                margin: 0;
                padding: 6px;
            }
            .loan-history-table tbody td {
                background: transparent;
                border: 0;
                display: block;
                min-width: 0;
                overflow-wrap: anywhere;
                padding: 10px 8px;
            }
            .loan-history-table tbody td::before {
                color: #65758b;
                content: attr(data-label);
                display: block;
                font-size: .68rem;
                font-weight: 700;
                letter-spacing: .04em;
                margin-bottom: 4px;
                text-transform: uppercase;
            }
            .loan-history-table tbody td:nth-of-type(9),
            .loan-history-table tbody td:nth-of-type(10) {
                grid-column: 1 / -1;
            }
            .loan-history-table tbody td:nth-of-type(10) {
                border-top: 1px solid #eef2f6;
            }
            .loan-history-table .loan-action .btn {
                width: 100%;
            }
        }
        @media (max-width: 520px) {
            .summary-metrics {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
            .summary-metric {
                padding: 10px;
            }
            .borrower-facts strong {
                flex-basis: 36%;
            }
        }
    </style>
</head>
<body>
    <?php include 'includes/header.php'; ?>
    <main class="container history-page">
        <header class="history-heading">
            <div class="history-heading__copy">
                <span class="history-heading__eyebrow">Account overview</span>
                <h1>Borrower Loan History</h1>
                <p class="mb-0">Showing all loans for <strong><?= htmlspecialchars($borrower['full_name'] ?? 'Unknown'); ?></strong>.</p>
                <p class="history-heading__meta">Borrower ID: <?= intval($borrowerId); ?> <span aria-hidden="true">|</span> Phone: <?= htmlspecialchars($borrower['mobile'] ?? 'N/A'); ?></p>
            </div>
            <a href="repayment_details.php?loanId=<?= intval($loanId); ?>" class="btn btn-outline-light">Back to Loan</a>
        </header>

        <div class="row history-summary mb-4">
            <div class="col-md-4">
                <div class="card history-card borrower-card p-3 mb-3">
                    <h2 class="history-card__title">Borrower Details</h2>
                    <div class="borrower-facts">
                        <p class="mb-1"><strong>Name:</strong> <?= htmlspecialchars($borrower['full_name']); ?></p>
                        <p class="mb-1"><strong>ID Number:</strong> <?= htmlspecialchars($borrower['unique_number'] ?? 'N/A'); ?></p>
                        <p class="mb-1"><strong>Phone:</strong> <?= htmlspecialchars($borrower['mobile'] ?? 'N/A'); ?></p>
                        <p class="mb-1"><strong>Email:</strong> <?= htmlspecialchars($borrower['email'] ?? 'N/A'); ?></p>
                        <p class="mb-1"><strong>Loan Officer:</strong> <?= htmlspecialchars($borrower['loan_officer_name'] ?? 'Unassigned'); ?></p>
                    </div>
                </div>
            </div>
            <div class="col-md-8">
                <div class="card history-card loan-summary-card p-3 mb-3">
                    <h2 class="history-card__title">Loan Summary</h2>
                    <div class="summary-metrics">
                        <div class="summary-metric"><span>Total Loans</span><strong><?= count($loans); ?></strong></div>
                        <div class="summary-metric"><span>Total Principal</span><strong>KSh <?= number_format($totalPrincipal, 2); ?></strong></div>
                        <div class="summary-metric"><span>Processing Fees</span><strong>KSh <?= number_format($totalProcessingFee, 2); ?></strong></div>
                        <div class="summary-metric"><span>Total Interest</span><strong>KSh <?= number_format($totalInterest, 2); ?></strong></div>
                        <div class="summary-metric"><span>Total Overpayment</span><strong>KSh <?= number_format($totalOverpayment, 2); ?></strong></div>
                        <div class="summary-metric"><span>Current Loan</span><strong><?= htmlspecialchars($loans[0]['loan_id'] ?? $loanId); ?></strong></div>
                    </div>
                </div>
            </div>
        </div>

        <section class="card history-card history-table-card">
            <h2 class="history-card__title mb-3">Loans for this Borrower</h2>
            <?php if (empty($loans)): ?>
                <div class="alert alert-warning">No loans found for this borrower.</div>
            <?php else: ?>
                <div class="table-responsive loan-table-scroll">
                    <table class="table table-bordered table-striped align-middle loan-history-table">
                        <thead>
                            <tr>
                                <th scope="col">Loan ID</th>
                                <th scope="col">Principal</th>
                                <th scope="col">Total Amount</th>
                                <th scope="col">Total Paid</th>
                                <th scope="col">Balance</th>
                                <th scope="col">Release Date</th>
                                <th scope="col">Projected Maturity Date</th>
                                <th scope="col">Days Overdue</th>
                                <th scope="col">Status</th>
                                <th scope="col">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($loans as $loan): ?>
                                <?php
                                    $balance = max(0, (float) $loan['total_amount_due'] - (float) $loan['total_paid']);
                                    $statusClass = strtolower(str_replace(' ', '_', $loan['loan_status'] ?? ''));
                                    $releaseDate = !empty($loan['loan_release_date']) ? date('d/m/Y', strtotime($loan['loan_release_date'])) : 'N/A';
                                    $projectedMaturity = !empty($loan['projected_maturity_date']) ? date('d/m/Y', strtotime($loan['projected_maturity_date'])) : 'N/A';
                                ?>
                                        <tr>
                                    <td data-label="Loan ID"><a href="repayment_details.php?loanId=<?= intval($loan['loan_id']); ?>"><?= intval($loan['loan_id']); ?></a></td>
                                    <td data-label="Principal">KSh <?= number_format((float) $loan['principal'], 2); ?></td>
                                    <td data-label="Total Amount">KSh <?= number_format((float) $loan['total_amount_due'], 2); ?></td>
                                    <td data-label="Total Paid">KSh <?= number_format((float) $loan['total_paid'], 2); ?></td>
                                    <td data-label="Balance">KSh <?= number_format($balance, 2); ?></td>
                                    <td data-label="Release Date"><?= htmlspecialchars($releaseDate); ?></td>
                                    <td data-label="Projected Maturity"><?= htmlspecialchars($projectedMaturity); ?></td>
                                    <td data-label="Days Overdue"><?= intval($loan['days_overdue']); ?></td>
                                    <td data-label="Status"><span class="loan-status <?= htmlspecialchars($statusClass); ?>"><?= htmlspecialchars($loan['loan_status'] ?? 'N/A'); ?></span></td>
                                    <td data-label="Action" class="loan-action">
                                        <a href="repayment_details.php?loanId=<?= intval($loan['loan_id']); ?>" class="btn btn-sm btn-outline-primary">View Loan</a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
    </main>

    <script src="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.3/js/bootstrap.bundle.min.js"></script>
</body>
</html>
