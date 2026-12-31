<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Loan Applications</title>
    <link href="/assets/img/logo.png" rel="icon">
    <link href="/assets/img/logo.png" rel="apple-touch-icon">
    <link href="https://fonts.googleapis.com/css2?family=Open+Sans&family=Montserrat&family=Poppins&display=swap" rel="stylesheet">
    <link href="assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="assets/vendor/bootstrap-icons/bootstrap-icons.css" rel="stylesheet">
    <link href="assets/css/style.css" rel="stylesheet">
    <style>
        body {
            background-color: #f8f9fa;
            color: #212529;
            font-family: 'Open Sans', sans-serif;
            margin: 0;
        }

        .header {
            background-color: #e84545;
            color: #ffffff;
            padding: 10px 0;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }

        .header .logo h1 {
            color: #ffffff;
            margin: 0;
            font-size: 24px;
        }

        .header .navmenu ul {
            list-style: none;
            padding: 0;
            margin: 0;
            display: flex;
        }

        .header .navmenu ul li {
            margin-right: 20px;
        }

        .header .navmenu ul li a {
            color: #ffffff;
            text-decoration: none;
        }

        .header .navmenu ul li a.active,
        .header .navmenu ul li a:hover {
            color: #e84545;
        }

        .sidebar {
            background-color: #ffffff;
            color: #3a3939;
            padding: 20px;
            width: 250px;
            position: fixed;
            height: 100%;
            overflow: auto;
        }

        .sidebar .nav-item .nav-link {
            color: #3a3939;
            padding: 10px 15px;
            text-decoration: none;
            display: block;
        }

        .sidebar .nav-item .nav-link.active,
        .sidebar .nav-item .nav-link:hover {
            color: #e84545;
        }

        .main {
            margin-left: 270px;
            padding: 20px;
        }

        .container {
            margin-top: 20px;
        }

        table {
            width: 100%;
            margin-bottom: 1rem;
            background-color: #fff;
        }

        table thead th {
            vertical-align: bottom;
            border-bottom: 2px solid #dee2e6;
        }

        table tbody tr {
            border-bottom: 1px solid #dee2e6;
        }

        table tbody td {
            vertical-align: middle;
        }
    </style>
</head>

<body>
    <?php
    use PHPMailer\PHPMailer\PHPMailer;

    require_once __DIR__ . '/PHPMailer/src/PHPMailer.php';
    require_once __DIR__ . '/PHPMailer/src/Exception.php';
    require_once __DIR__ . '/PHPMailer/src/SMTP.php';
    include '../includes/functions.php';
    include 'includes/header.php';
    ?>
    <div class="sidebar">
        <?php include '../includes/sidebar.php'; ?>
    </div>
    <?php
    include 'db.php';

    function ensureLoanApprovalTimestampColumn($conn) {
        $result = $conn->query("SHOW COLUMNS FROM loan_applications LIKE 'approved_at'");
        if (!$result) {
            throw new RuntimeException('Unable to check the loan approval timestamp column.');
        }

        if ($result->num_rows === 0 && !$conn->query("ALTER TABLE loan_applications ADD COLUMN approved_at DATETIME NULL DEFAULT NULL")) {
            throw new RuntimeException('Unable to add the loan approval timestamp column: ' . $conn->error);
        }
    }

    function loanApplicationColumnExists($conn, $columnName) {
        $stmt = $conn->prepare(
            "SELECT COUNT(*) AS column_count
             FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = 'loan_applications'
               AND COLUMN_NAME = ?"
        );
        if (!$stmt) {
            throw new RuntimeException('Unable to check loan application columns: ' . $conn->error);
        }

        $stmt->bind_param('s', $columnName);
        if (!$stmt->execute()) {
            $error = $stmt->error;
            $stmt->close();
            throw new RuntimeException('Unable to check loan application columns: ' . $error);
        }

        $exists = (int) ($stmt->get_result()->fetch_assoc()['column_count'] ?? 0) > 0;
        $stmt->close();

        return $exists;
    }

    function getLoanApprovalNotificationDetails($conn, $loanId) {
        $stmt = $conn->prepare(
            "SELECT la.id AS loan_id, la.principal, la.total_amount, la.number_of_repayments,
                    la.repayment_cycle, la.loan_release_date, la.loan_duration,
                    la.loan_duration_unit, b.full_name AS borrower_name,
                    b.loan_officer AS officer_email, COALESCE(u.name, '') AS officer_name,
                    (SELECT MAX(r.repayment_date) FROM repayments r WHERE r.loan_id = la.id) AS scheduled_maturity_date
             FROM loan_applications la
             INNER JOIN borrowers b ON b.id = la.borrower
             LEFT JOIN users u ON u.email = b.loan_officer
             WHERE la.id = ?
             LIMIT 1"
        );
        if (!$stmt) {
            throw new RuntimeException('Unable to prepare loan approval notification details.');
        }

        $stmt->bind_param('i', $loanId);
        if (!$stmt->execute()) {
            $stmt->close();
            throw new RuntimeException('Unable to retrieve loan approval notification details.');
        }

        $details = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$details) {
            throw new RuntimeException('Approved loan details were not found for email notification.');
        }

        return $details;
    }

    function getLoanRepaymentScheduleForNotification($conn, $loanId) {
        $stmt = $conn->prepare(
            "SELECT repayment_date, amount
             FROM repayments
             WHERE loan_id = ?
             ORDER BY repayment_date ASC"
        );
        if (!$stmt) {
            throw new RuntimeException('Unable to prepare the repayment schedule for loan notification.');
        }

        $stmt->bind_param('i', $loanId);
        if (!$stmt->execute()) {
            $error = $stmt->error;
            $stmt->close();
            throw new RuntimeException('Unable to retrieve the repayment schedule for loan notification: ' . $error);
        }

        $schedule = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        return $schedule;
    }

    function getTodaysLoanApprovalTotals($conn) {
        $result = $conn->query(
            "SELECT COALESCE(SUM(COALESCE(principal, 0)), 0) AS total_principal,
                    COALESCE(SUM(COALESCE(total_amount, 0) - COALESCE(principal, 0)), 0) AS total_projected_interest
             FROM loan_applications
             WHERE loan_status = 'approved'
               AND approved_at >= CURDATE()
               AND approved_at < CURDATE() + INTERVAL 1 DAY"
        );
        if (!$result) {
            throw new RuntimeException('Unable to calculate today’s approved-loan totals.');
        }

        return $result->fetch_assoc();
    }

    function getMonthLoanApprovalTotals($conn) {
        $result = $conn->query(
            "SELECT COALESCE(SUM(COALESCE(principal, 0)), 0) AS total_principal,
                    COALESCE(SUM(COALESCE(total_amount, 0) - COALESCE(principal, 0)), 0) AS total_projected_interest
             FROM loan_applications
             WHERE loan_status = 'approved'
               AND approved_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01')
               AND approved_at < DATE_FORMAT(DATE_ADD(CURDATE(), INTERVAL 1 MONTH), '%Y-%m-01')"
        );
        if (!$result) {
            throw new RuntimeException('Unable to calculate the current month’s approved-loan totals.');
        }

        return $result->fetch_assoc();
    }

    function getLoanOfficerApprovalPrincipalTotals($conn, $officerEmail) {
        $stmt = $conn->prepare(
            "SELECT
                COALESCE(SUM(CASE
                    WHEN la.approved_at >= CURDATE()
                     AND la.approved_at < CURDATE() + INTERVAL 1 DAY
                    THEN COALESCE(la.principal, 0)
                    ELSE 0
                END), 0) AS today_total_principal,
                COALESCE(SUM(CASE
                    WHEN la.approved_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01')
                     AND la.approved_at < DATE_FORMAT(DATE_ADD(CURDATE(), INTERVAL 1 MONTH), '%Y-%m-01')
                    THEN COALESCE(la.principal, 0)
                    ELSE 0
                END), 0) AS month_total_principal
             FROM loan_applications la
             INNER JOIN borrowers b ON b.id = la.borrower
             WHERE la.loan_status = 'approved'
               AND b.loan_officer = ?"
        );
        if (!$stmt) {
            throw new RuntimeException('Unable to prepare loan officer approval totals: ' . $conn->error);
        }

        $stmt->bind_param('s', $officerEmail);
        if (!$stmt->execute()) {
            $error = $stmt->error;
            $stmt->close();
            throw new RuntimeException('Unable to calculate loan officer approval totals: ' . $error);
        }

        $totals = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$totals) {
            throw new RuntimeException('Loan officer approval totals were not returned.');
        }

        return $totals;
    }

    function getCurrentMonthInterestBreakdownTotal($conn) {
        $result = $conn->query(
            "SELECT COALESCE(SUM(GREATEST(0, l.total_amount - l.principal)), 0) AS total_interest
             FROM loan_applications l
             INNER JOIN borrowers b ON l.borrower = b.id
             LEFT JOIN users u ON b.loan_officer = u.email
             LEFT JOIN areas a ON u.area = a.area_id
             WHERE (
                    l.loan_status IN ('approved', 'rolled_over')
                    OR LOWER(TRIM(COALESCE(l.loan_status, ''))) LIKE '%roll%'
             )
               AND l.loan_release_date >= DATE_FORMAT(CURDATE(), '%Y-%m-01')
               AND l.loan_release_date < DATE_FORMAT(DATE_ADD(CURDATE(), INTERVAL 1 MONTH), '%Y-%m-01')"
        );
        if (!$result) {
            throw new RuntimeException('Unable to calculate current-month interest from the interest breakdown: ' . $conn->error);
        }

        $totals = $result->fetch_assoc();
        return (float) ($totals['total_interest'] ?? 0);
    }

    function buildLoanApprovalEmailBody($recipientName, $details, $installmentAmount, $maturityDate, $managerTotals = null, $includeProjectedInterest = true, $repaymentSchedule = []) {
        $escape = static function ($value) {
            return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        };
        $cycle = strtolower(trim((string) ($details['repayment_cycle'] ?? '')));
        $cycleLabel = $cycle !== '' ? ucfirst($cycle) : 'Installment';
        $logoPath = __DIR__ . '/../assets/img/logo.png';

        $body = '<html><body style="margin:0;padding:0;font-family:Inter,Arial,sans-serif;background:#eaf5ff;color:#0f172a;">';
        $body .= '<table width="100%" cellpadding="0" cellspacing="0" style="background:#eaf5ff;padding:24px;"><tr><td align="center">';
        $body .= '<table width="600" cellpadding="0" cellspacing="0" style="max-width:600px;background:#fff;border-radius:24px;overflow:hidden;border:1px solid #dbeafe;">';
        $body .= '<tr><td style="padding:28px 32px;background:#0ea5e9;color:#fff;text-align:center;">';
        if (file_exists($logoPath)) {
            $body .= '<img src="cid:company_logo" alt="Company Logo" width="96" style="display:block;margin:0 auto 18px;">';
        }
        $body .= '<h1 style="margin:0;font-size:26px;">Inua Premium Services</h1>';
        $body .= '<p style="margin:10px 0 0;font-size:15px;color:#dbeafe;">Loan Approval Notice</p></td></tr>';
        $body .= '<tr><td style="padding:24px 32px 8px;">';
        $body .= '<p style="margin:0;font-size:14px;color:#475569;">Dear ' . $escape($recipientName) . ',</p>';
        $body .= '<p style="margin:8px 0 0;font-size:14px;color:#475569;">Loan ' . $escape($details['loan_id']) . ' for ' . $escape($details['borrower_name']) . ' has been approved.</p>';
        $body .= '</td></tr><tr><td style="padding:16px 32px 28px;">';
        $body .= '<table width="100%" cellpadding="8" cellspacing="0" style="border-collapse:collapse;border:1px solid #e5e7eb;">';
        $body .= '<tr style="background:#f1f5f9;"><td><strong>Principal Amount</strong></td><td align="right">KES ' . number_format((float) $details['principal'], 2) . '</td></tr>';
        $body .= '<tr><td><strong>Total Amount</strong></td><td align="right">KES ' . number_format((float) $details['total_amount'], 2) . '</td></tr>';
        $body .= '<tr style="background:#f8fafc;"><td><strong>' . $escape($cycleLabel) . ' Installment Amount</strong></td><td align="right">KES ' . number_format($installmentAmount, 2) . '</td></tr>';
        if ($includeProjectedInterest) {
            $body .= '<tr><td><strong>Projected Interest</strong></td><td align="right">KES ' . number_format(max(0, (float) $details['total_amount'] - (float) $details['principal']), 2) . '</td></tr>';
        }
        $body .= '<tr style="background:#f8fafc;"><td><strong>Projected Maturity Date</strong></td><td align="right">' . $escape($maturityDate) . '</td></tr>';
        $body .= '</table>';
        if (!empty($repaymentSchedule)) {
            $body .= '<h2 style="margin:24px 0 10px;font-size:18px;color:#0f172a;">Repayment Schedule</h2>';
            $body .= '<table width="100%" cellpadding="8" cellspacing="0" style="border-collapse:collapse;border:1px solid #e5e7eb;">';
            $body .= '<tr style="background:#f1f5f9;"><th align="left" style="border:1px solid #e5e7eb;">Installment</th><th align="left" style="border:1px solid #e5e7eb;">Due Date</th><th align="right" style="border:1px solid #e5e7eb;">Amount</th></tr>';
            foreach ($repaymentSchedule as $index => $repayment) {
                $dueDate = !empty($repayment['repayment_date'])
                    ? date('d/m/Y', strtotime($repayment['repayment_date']))
                    : 'Not available';
                $rowStyle = $index % 2 === 0 ? 'background:#f8fafc;' : '';
                $body .= '<tr style="' . $rowStyle . '"><td style="border:1px solid #e5e7eb;">' . ($index + 1) . '</td>';
                $body .= '<td style="border:1px solid #e5e7eb;">' . $escape($dueDate) . '</td>';
                $body .= '<td align="right" style="border:1px solid #e5e7eb;">KES ' . number_format((float) ($repayment['amount'] ?? 0), 2) . '</td></tr>';
            }
            $body .= '</table>';
        }
        if ($managerTotals !== null) {
            $body .= '<div style="margin-top:18px;padding:14px 16px;background:#f0f4f8;border:1px solid #e2e8f0;border-radius:8px;">';
            $body .= '<strong>Today\'s Principal:</strong> KES ' . number_format((float) $managerTotals['today_total_principal'], 2) . '<br>';
            $body .= '<strong>Month Principal:</strong> KES ' . number_format((float) $managerTotals['month_total_principal'], 2);
            if ($includeProjectedInterest) {
                $body .= '<br><strong>Today\'s Interest:</strong> KES ' . number_format((float) $managerTotals['today_total_projected_interest'], 2);
                $body .= '<br><strong>Current-Month Interest:</strong> KES ' . number_format((float) $managerTotals['month_total_interest'], 2);
            }
            $body .= '</div>';
        }
        $body .= '<p style="margin:18px 0 0;font-size:12px;color:#64748b;">This is an automated loan approval notification from Inua Premium Services.</p>';
        $body .= '</td></tr></table></td></tr></table></body></html>';

        return $body;
    }

    function sendLoanApprovalEmail($emailCredentials, $recipientEmail, $recipientName, $subject, $body) {
        if (empty($emailCredentials['sender_email']) || empty($emailCredentials['sender_app_password'])) {
            throw new RuntimeException('Manager payroll email settings are not configured. Configure the sender email and app password in Payroll Settings.');
        }
        if (!filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('The notification recipient does not have a valid email address.');
        }

        $mail = new PHPMailer(true);
        $mail->SMTPOptions = [
            'ssl' => [
                'verify_peer' => false,
                'verify_peer_name' => false,
                'allow_self_signed' => true,
            ],
        ];
        $smtpSettings = getPayrollSmtpSettings($emailCredentials['sender_email']);
        $mail->isSMTP();
        $mail->Host = $smtpSettings['host'];
        $mail->SMTPAuth = true;
        $mail->Username = $emailCredentials['sender_email'];
        $mail->Password = $emailCredentials['sender_app_password'];
        $mail->SMTPSecure = $smtpSettings['encryption'];
        $mail->SMTPAutoTLS = true;
        $mail->Port = $smtpSettings['port'];
        $mail->CharSet = 'UTF-8';
        $mail->setFrom($emailCredentials['sender_email'], 'Inua Premium Services');
        $mail->addReplyTo($emailCredentials['sender_email'], 'Inua Premium Services');
        $mail->addAddress($recipientEmail, $recipientName);
        $mail->isHTML(true);
        $mail->Subject = $subject;
        $logoPath = __DIR__ . '/../assets/img/logo.png';
        if (file_exists($logoPath)) {
            $mail->addEmbeddedImage($logoPath, 'company_logo');
        }
        $mail->Body = $body;
        $mail->AltBody = strip_tags(str_replace(['<br>', '<br/>', '</p>'], "\n", $body));
        $mail->send();
    }

    function updateLoanStatus($loan_id, $status) {
        global $conn;
        $sql = "UPDATE loan_applications
                SET loan_status = ?,
                    approved_at = CASE WHEN ? = 'approved' THEN CURRENT_TIMESTAMP ELSE NULL END
                WHERE id = ?";
        $stmt = $conn->prepare($sql);
        $stmt->bind_param("ssi", $status, $status, $loan_id);
        return $stmt->execute();
    }

    function getLoanStatus($conn, $loan_id) {
        $stmt = $conn->prepare("SELECT loan_status FROM loan_applications WHERE id = ? LIMIT 1");
        if (!$stmt) {
            throw new RuntimeException('Unable to prepare loan status lookup.');
        }

        $stmt->bind_param('i', $loan_id);
        if (!$stmt->execute()) {
            $stmt->close();
            throw new RuntimeException('Unable to retrieve loan status.');
        }

        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return strtolower(trim((string) ($row['loan_status'] ?? '')));
    }

    function getBorrowers($conn) {
        $borrowers = array();
        $sql = "SELECT id, full_name FROM borrowers ORDER BY full_name";
        $result = $conn->query($sql);

        if ($result && $result->num_rows > 0) {
            while ($row = $result->fetch_assoc()) {
                $borrowers[] = $row;
            }
        }

        return $borrowers;
    }

    function calculateLoanDetails($principal, $loan_interest_percentage, $loan_duration, $loan_duration_unit, $interest_method, $interest_calculation, $repayment_cycle, $processing_fee, $registration_fee) {
        $duration_in_weeks = 0;

        switch ($loan_duration_unit) {
            case 'days':
                $duration_in_weeks = $loan_duration / 7;
                break;
            case 'weeks':
                $duration_in_weeks = $loan_duration;
                break;
            case 'months':
                $duration_in_weeks = $loan_duration * 4;
                break;
            case 'years':
                $duration_in_weeks = $loan_duration * 52;
                break;
        }

        $number_of_repayments = 0;
        switch ($repayment_cycle) {
            case 'daily':
                $number_of_repayments = $duration_in_weeks * 7;
                break;
            case 'weekly':
                $number_of_repayments = $duration_in_weeks;
                break;
            case 'monthly':
                $number_of_repayments = $duration_in_weeks / 4;
                break;
            case 'yearly':
                $number_of_repayments = $duration_in_weeks / 52;
                break;
            case 'once':
                $number_of_repayments = 1;
                break;
        }

        $total_interest = 0;
        switch ($interest_method) {
            case 'flat_rate':
                $total_interest = ($principal * $loan_interest_percentage * $loan_duration) / 100;
                break;
            case 'percentage':
                $interest_per_period = $principal * ($loan_interest_percentage / 100);
                switch ($interest_calculation) {
                    case 'weekly':
                        $total_interest = $interest_per_period * $duration_in_weeks;
                        break;
                    case 'monthly':
                        $total_interest = $interest_per_period * ($duration_in_weeks / 4);
                        break;
                    case 'yearly':
                        $total_interest = $interest_per_period * ($duration_in_weeks / 52);
                        break;
                }
                break;
            case 'fixed_amount':
                $total_interest = $loan_interest_percentage * $number_of_repayments;
                break;
        }

        $total_amount_inclusive = $principal + $total_interest + $processing_fee + $registration_fee;
        $total_amount = $principal + $total_interest;
        $repayment_amount = $number_of_repayments > 0 ? $total_amount / $number_of_repayments : 0;

        return array(
            'number_of_repayments' => round($number_of_repayments, 2),
            'total_amount' => round($total_amount, 2),
            'total_amount_inclusive' => round($total_amount_inclusive, 2),
            'repayment_amount' => round($repayment_amount, 2),
            'total_interest' => round($total_interest, 2)
        );
    }

    function generateRepaymentSchedule($conn, $loan_id, $principal_amount, $interest_amount, $repayment_cycle, $number_of_repayments, $loan_release_date) {
        $start_date = new DateTime($loan_release_date);

        for ($i = 1; $i <= $number_of_repayments; $i++) {
            $schedule_date = clone $start_date;
            $schedule_date->modify('+' . getCycleInterval($repayment_cycle));

            $repayment_amount = calculateRepaymentAmount($principal_amount, $interest_amount, $number_of_repayments);

            $sql = "INSERT INTO repayments (loan_id, repayment_date, amount) VALUES (?, ?, ?)";
            $stmt = $conn->prepare($sql);
            $repayment_date = $schedule_date->format('Y-m-d');
            $stmt->bind_param("iss", $loan_id, $repayment_date, $repayment_amount);
            $stmt->execute();

            $start_date = $schedule_date;
        }
    }

    function calculateRepaymentAmount($principal_amount, $interest_amount, $number_of_repayments) {
        $total_amount = $principal_amount + $interest_amount;
        return $number_of_repayments > 0 ? $total_amount / $number_of_repayments : 0;
    }

    function syncLoanRepaymentSchedule($conn, $loan_id) {
        $loanStmt = $conn->prepare("SELECT principal, total_amount, loan_interest, repayment_cycle, loan_release_date, loan_duration, loan_duration_unit, number_of_repayments FROM loan_applications WHERE id = ?");
        if (!$loanStmt) {
            return false;
        }

        $loanStmt->bind_param("i", $loan_id);
        $loanStmt->execute();
        $loanRow = $loanStmt->get_result()->fetch_assoc();
        $loanStmt->close();

        if (!$loanRow) {
            return false;
        }

        $principalAmount = (float) ($loanRow['principal'] ?? 0);
        $interestAmount = max(0, ((float) ($loanRow['total_amount'] ?? 0)) - $principalAmount);
        $repaymentCycle = $loanRow['repayment_cycle'] ?? 'monthly';
        $numberOfRepayments = (int) ($loanRow['number_of_repayments'] ?? 0);
        $loanReleaseDate = $loanRow['loan_release_date'];
        $loanDuration = (int) ($loanRow['loan_duration'] ?? 0);
            // Default unit
            $loanDurationUnit = 'months';

            // Safely detect if the column exists and read it if present
            try {
                $colCheck = $conn->prepare("SELECT COUNT(*) AS c FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'loan_applications' AND COLUMN_NAME = 'loan_duration_unit'");
                if ($colCheck) {
                    $colCheck->execute();
                    $colRes = $colCheck->get_result()->fetch_assoc();
                    if ($colRes && (int)$colRes['c'] > 0) {
                        $unitStmt = $conn->prepare("SELECT loan_duration_unit FROM loan_applications WHERE id = ?");
                        if ($unitStmt) {
                            $unitStmt->bind_param("i", $loan_id);
                            $unitStmt->execute();
                            $unitRow = $unitStmt->get_result()->fetch_assoc();
                            if ($unitRow && !empty($unitRow['loan_duration_unit'])) {
                                $loanDurationUnit = $unitRow['loan_duration_unit'];
                            }
                            $unitStmt->close();
                        }
                    }
                    $colCheck->close();
                }
            } catch (Exception $e) {
                // ignore and proceed with default unit
            }

        return rebuildRepaymentSchedule(
            $conn,
            $loan_id,
            $principalAmount,
            $interestAmount,
            $repaymentCycle,
            $numberOfRepayments,
            $loanReleaseDate,
            $loanDuration,
            $loanDurationUnit
        );
    }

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

    function getMaturityDate($loan_release_date, $loan_duration, $loan_duration_unit) {
        $maturity_date = new DateTime($loan_release_date);

        switch ($loan_duration_unit) {
            case 'days':
                $maturity_date->modify('+' . (int) $loan_duration . ' days');
                break;
            case 'weeks':
                $maturity_date->modify('+' . (int) $loan_duration . ' weeks');
                break;
            case 'months':
                $maturity_date->modify('+' . (int) $loan_duration . ' months');
                break;
            case 'years':
                $maturity_date->modify('+' . (int) $loan_duration . ' years');
                break;
            default:
                break;
        }

        return $maturity_date;
    }

    function rebuildRepaymentSchedule($conn, $loan_id, $principal_amount, $interest_amount, $repayment_cycle, $number_of_repayments, $loan_release_date, $loan_duration, $loan_duration_unit) {
        $conn->begin_transaction();

        try {
            $stmt = $conn->prepare("DELETE FROM repayments WHERE loan_id = ?");
            $stmt->bind_param("i", $loan_id);
            $stmt->execute();

            $start_date = new DateTime($loan_release_date);

            if ($repayment_cycle === 'once') {
                $maturity_date = getMaturityDate($loan_release_date, $loan_duration, $loan_duration_unit);
                $repayment_amount = calculateRepaymentAmount($principal_amount, $interest_amount, 1);
                $repayment_date = $maturity_date->format('Y-m-d');
                $stmt = $conn->prepare("INSERT INTO repayments (loan_id, repayment_date, amount) VALUES (?, ?, ?)");
                $stmt->bind_param("isd", $loan_id, $repayment_date, $repayment_amount);
                $stmt->execute();
            } else {
                for ($i = 1; $i <= $number_of_repayments; $i++) {
                    $schedule_date = clone $start_date;
                    $schedule_date->modify('+' . getCycleInterval($repayment_cycle));

                    $repayment_amount = calculateRepaymentAmount($principal_amount, $interest_amount, $number_of_repayments);
                    $repayment_date = $schedule_date->format('Y-m-d');
                    $stmt = $conn->prepare("INSERT INTO repayments (loan_id, repayment_date, amount) VALUES (?, ?, ?)");
                    $stmt->bind_param("isd", $loan_id, $repayment_date, $repayment_amount);
                    $stmt->execute();

                    $start_date = $schedule_date;
                }
            }

            $paymentRecordsStmt = $conn->prepare("SELECT PaymentDate, Amount FROM payment_date_records WHERE loan_id = ? ORDER BY PaymentDate ASC, id ASC");
            $paymentRecordsStmt->bind_param("i", $loan_id);
            $paymentRecordsStmt->execute();
            $paymentRecordsResult = $paymentRecordsStmt->get_result();

            $paymentRecords = [];
            while ($paymentRecord = $paymentRecordsResult->fetch_assoc()) {
                $paymentRecords[] = $paymentRecord;
            }
            $paymentRecordsStmt->close();

            $repaymentRowsStmt = $conn->prepare("SELECT id, amount, paid FROM repayments WHERE loan_id = ? ORDER BY repayment_date ASC");
            $repaymentRowsStmt->bind_param("i", $loan_id);
            $repaymentRowsStmt->execute();
            $repaymentRowsResult = $repaymentRowsStmt->get_result();

            $repaymentRows = [];
            while ($repaymentRow = $repaymentRowsResult->fetch_assoc()) {
                $repaymentRows[] = $repaymentRow;
            }
            $repaymentRowsStmt->close();

            foreach ($paymentRecords as $paymentRecord) {
                $paymentAmount = (float) ($paymentRecord['Amount'] ?? 0);
                $paymentDate = !empty($paymentRecord['PaymentDate']) ? date('Y-m-d', strtotime($paymentRecord['PaymentDate'])) : null;

                if ($paymentAmount <= 0 || $paymentDate === null) {
                    continue;
                }

                foreach ($repaymentRows as &$repaymentRow) {
                    if ($paymentAmount <= 0) {
                        break;
                    }

                    $dueAmount = (float) ($repaymentRow['amount'] ?? 0);
                    $alreadyPaid = (float) ($repaymentRow['paid'] ?? 0);
                    $remainingDue = max(0, $dueAmount - $alreadyPaid);

                    if ($remainingDue <= 0) {
                        continue;
                    }

                    $appliedAmount = min($paymentAmount, $remainingDue);
                    $paymentAmount -= $appliedAmount;
                    $repaymentRow['paid'] = $alreadyPaid + $appliedAmount;

                    $updateStmt = $conn->prepare("UPDATE repayments SET paid = ?, repaid_date = ? WHERE id = ?");
                    $updateStmt->bind_param("dsi", $repaymentRow['paid'], $paymentDate, $repaymentRow['id']);
                    $updateStmt->execute();
                    $updateStmt->close();
                }
                unset($repaymentRow);
            }

            $conn->commit();
            return true;
        } catch (Exception $e) {
            $conn->rollback();
            return false;
        }
    }

    function deleteLoanAndRepayments($conn, $loan_id) {
        $conn->begin_transaction();

        try {
            $stmt = $conn->prepare("DELETE FROM repayments WHERE loan_id = ?");
            $stmt->bind_param("i", $loan_id);
            $stmt->execute();

            $stmt = $conn->prepare("DELETE FROM loan_applications WHERE id = ?");
            $stmt->bind_param("i", $loan_id);
            $stmt->execute();

            $conn->commit();
            return true;
        } catch (Exception $e) {
            $conn->rollback();
            return false;
        }
    }

    $borrowers = getBorrowers($conn);
    $loanProducts = getLoanProducts();
    ensureLoanApprovalTimestampColumn($conn);

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $loan_id = isset($_POST['loan_id']) ? (int)$_POST['loan_id'] : 0;
        $action = $_POST['action'] ?? '';

        if ($action === 'approve' || $action === 'deny') {
            $status = ($action === 'approve') ? 'approved' : 'declined';
            $scheduleSynced = true;
            $wasPending = false;

            if ($action === 'approve') {
                try {
                    $wasPending = getLoanStatus($conn, $loan_id) === 'pending';
                    $scheduleSynced = syncLoanRepaymentSchedule($conn, $loan_id);
                } catch (Throwable $e) {
                    error_log('Loan status check failed before approval for loan ' . $loan_id . ': ' . $e->getMessage());
                    $scheduleSynced = false;
                }
            }

            if ($scheduleSynced && updateLoanStatus($loan_id, $status)) {
                if ($action === 'approve' && $wasPending) {
                    try {
                        $loanDetails = getLoanApprovalNotificationDetails($conn, $loan_id);
                        $managerEmail = trim((string) ($_SESSION['email'] ?? ''));
                        $managerName = trim((string) ($_SESSION['name'] ?? 'Manager'));
                        $managerName = $managerName !== '' ? $managerName : 'Manager';
                        $emailCredentials = getPayrollEmailAccount();
                        $numberOfRepayments = (int) ($loanDetails['number_of_repayments'] ?? 0);
                        $installmentAmount = $numberOfRepayments > 0
                            ? (float) $loanDetails['total_amount'] / $numberOfRepayments
                            : (float) $loanDetails['total_amount'];
                        $maturityDate = !empty($loanDetails['scheduled_maturity_date'])
                            ? new DateTime($loanDetails['scheduled_maturity_date'])
                            : getMaturityDate(
                                $loanDetails['loan_release_date'],
                                $loanDetails['loan_duration'],
                                $loanDetails['loan_duration_unit'] ?? 'months'
                            );
                        $maturityDateDisplay = $maturityDate ? $maturityDate->format('d/m/Y') : 'Not available';
                        $todayTotals = getTodaysLoanApprovalTotals($conn);
                        $monthTotals = getMonthLoanApprovalTotals($conn);
                        $currentMonthInterest = getCurrentMonthInterestBreakdownTotal($conn);
                        $managerTotals = [
                            'today_total_principal' => (float) ($todayTotals['total_principal'] ?? 0),
                            'month_total_principal' => (float) ($monthTotals['total_principal'] ?? 0),
                            'today_total_projected_interest' => (float) ($todayTotals['total_projected_interest'] ?? 0),
                            'month_total_interest' => $currentMonthInterest,
                        ];
                        $officerEmail = trim((string) ($loanDetails['officer_email'] ?? ''));
                        $officerName = trim((string) ($loanDetails['officer_name'] ?? ''));

                        if ($officerEmail !== '') {
                            try {
                                $officerPrincipalTotals = getLoanOfficerApprovalPrincipalTotals($conn, $officerEmail);
                                $officerTotals = [
                                    'today_total_principal' => (float) ($officerPrincipalTotals['today_total_principal'] ?? 0),
                                    'month_total_principal' => (float) ($officerPrincipalTotals['month_total_principal'] ?? 0),
                                ];
                                $repaymentSchedule = getLoanRepaymentScheduleForNotification($conn, $loan_id);
                                $officerBody = buildLoanApprovalEmailBody(
                                    $officerName !== '' ? $officerName : 'Loan Officer',
                                    $loanDetails,
                                    $installmentAmount,
                                    $maturityDateDisplay,
                                    $officerTotals,
                                    false,
                                    $repaymentSchedule
                                );
                                sendLoanApprovalEmail(
                                    $emailCredentials,
                                    $officerEmail,
                                    $officerName !== '' ? $officerName : 'Loan Officer',
                                    'Loan Approved - ' . $loanDetails['borrower_name'],
                                    $officerBody
                                );
                            } catch (Throwable $e) {
                                error_log('Loan approval email to officer failed for loan ' . $loan_id . ': ' . $e->getMessage());
                            }
                        }

                        $managerRecipient = filter_var($managerEmail, FILTER_VALIDATE_EMAIL)
                            ? $managerEmail
                            : trim((string) ($emailCredentials['sender_email'] ?? ''));
                        try {
                            $managerBody = buildLoanApprovalEmailBody(
                                $managerName,
                                $loanDetails,
                                $installmentAmount,
                                $maturityDateDisplay,
                                $managerTotals
                            );
                            sendLoanApprovalEmail(
                                $emailCredentials,
                                $managerRecipient,
                                $managerName,
                                'Loan Approved - Manager Summary - ' . $loanDetails['borrower_name'],
                                $managerBody
                            );
                        } catch (Throwable $e) {
                            error_log('Loan approval email to manager failed for loan ' . $loan_id . ': ' . $e->getMessage());
                        }
                    } catch (Throwable $e) {
                        error_log('Loan approval notification preparation failed for loan ' . $loan_id . ': ' . $e->getMessage());
                    }

                    echo "<div class='alert alert-success text-center'>Loan approved successfully.</div>";
                } else {
                    echo "<div class='alert alert-success'>Loan already approved.</div>";
                }
            } else {
                echo "<div class='alert alert-danger'>Failed to $action the loan.</div>";
            }
        } elseif ($action === 'clear') {
            if (deleteLoanAndRepayments($conn, $loan_id)) {
                echo "<div class='alert alert-success'>Loan application and repayment records cleared successfully.</div>";
            } else {
                echo "<div class='alert alert-danger'>Failed to clear the loan application.</div>";
            }
        } elseif ($action === 'edit') {
            $borrower = $_POST['borrower'] ?? null;
            $loan_product = $_POST['loan_product'] ?? null;
            $principal = (float)($_POST['principal'] ?? 0);
            $loan_release_date = $_POST['loan_release_date'] ?? null;
            $interest_method = $_POST['interest_method'] ?? 'flat_rate';
            $interest_calculation = $_POST['interest_calculation'] ?? 'monthly';
            $loan_interest_percentage = (float)($_POST['loan_interest_percentage'] ?? 0);
            $loan_duration = (int)($_POST['loan_duration'] ?? 0);
            $loan_duration_unit = $_POST['loan_duration_unit'] ?? 'months';
            $repayment_cycle = $_POST['repayment_cycle'] ?? 'monthly';
            $processing_fee = (float)($_POST['processing_fee'] ?? 0);
            $registration_fee = (float)($_POST['registration_fee'] ?? 0);
            $loanDetails = calculateLoanDetails($principal, $loan_interest_percentage, $loan_duration, $loan_duration_unit, $interest_method, $interest_calculation, $repayment_cycle, $processing_fee, $registration_fee);
            $number_of_repayments = isset($_POST['number_of_repayments']) ? (int)round((float)$_POST['number_of_repayments']) : (int)round($loanDetails['number_of_repayments']);
            $total_amount = isset($_POST['total_amount']) ? (float)$_POST['total_amount'] : $loanDetails['total_amount'];
            $total_amount_inclusive = isset($_POST['total_amount_inclusive']) ? (float)$_POST['total_amount_inclusive'] : $loanDetails['total_amount_inclusive'];
            $total_interest = $loanDetails['total_interest'];
            $hasInterestCalculationColumn = loanApplicationColumnExists($conn, 'interest_calculation');

            $statusRow = $conn->query("SELECT loan_status FROM loan_applications WHERE id = $loan_id");
            $currentStatus = 'pending';
            if ($statusRow && $statusRow->num_rows > 0) {
                $current = $statusRow->fetch_assoc();
                $currentStatus = $current['loan_status'];
            }

            $conn->begin_transaction();
            try {
                if ($hasInterestCalculationColumn) {
                    $stmt = $conn->prepare("UPDATE loan_applications SET borrower = ?, loan_product = ?, principal = ?, loan_release_date = ?, interest = ?, interest_method = ?, interest_calculation = ?, loan_interest = ?, loan_duration = ?, loan_duration_unit = ?, repayment_cycle = ?, number_of_repayments = ?, processing_fee = ?, registration_fee = ?, loan_status = ?, total_amount = ?, total_amount_inclusive = ? WHERE id = ?");
                    $stmt->bind_param("iidsdssdissiddsddi", $borrower, $loan_product, $principal, $loan_release_date, $loan_interest_percentage, $interest_method, $interest_calculation, $loan_interest_percentage, $loan_duration, $loan_duration_unit, $repayment_cycle, $number_of_repayments, $processing_fee, $registration_fee, $currentStatus, $total_amount, $total_amount_inclusive, $loan_id);
                } else {
                    $stmt = $conn->prepare("UPDATE loan_applications SET borrower = ?, loan_product = ?, principal = ?, loan_release_date = ?, interest = ?, interest_method = ?, loan_interest = ?, loan_duration = ?, loan_duration_unit = ?, repayment_cycle = ?, number_of_repayments = ?, processing_fee = ?, registration_fee = ?, loan_status = ?, total_amount = ?, total_amount_inclusive = ? WHERE id = ?");
                    $stmt->bind_param("iidsdsdissiddsddi", $borrower, $loan_product, $principal, $loan_release_date, $loan_interest_percentage, $interest_method, $loan_interest_percentage, $loan_duration, $loan_duration_unit, $repayment_cycle, $number_of_repayments, $processing_fee, $registration_fee, $currentStatus, $total_amount, $total_amount_inclusive, $loan_id);
                }
                $stmt->execute();
                $stmt->close();

                $scheduleUpdated = rebuildRepaymentSchedule($conn, $loan_id, $principal, $total_interest, $repayment_cycle, $number_of_repayments, $loan_release_date, $loan_duration, $loan_duration_unit);
                if ($scheduleUpdated) {
                    $conn->commit();
                    echo "<div class='alert alert-success'>Loan application updated successfully and repayment schedule was refreshed.</div>";
                } else {
                    $conn->rollback();
                    echo "<div class='alert alert-danger'>Loan application updated, but repayment schedule refresh failed.</div>";
                }
            } catch (Exception $e) {
                $conn->rollback();
                echo "<div class='alert alert-danger'>Failed to update the loan application.</div>";
            }
        } elseif ($action === 'rollover') {
            $rollover_date = $_POST['rollover_date'] ?? null;
            $rollover_duration = (int)($_POST['rollover_duration'] ?? 0);
            $rollover_duration_unit = $_POST['rollover_duration_unit'] ?? 'months';

            $loanRow = $conn->query("SELECT * FROM loan_applications WHERE id = $loan_id");
            $loanRow = $loanRow ? $loanRow->fetch_assoc() : null;
            $paidRow = $conn->query("SELECT COALESCE(SUM(paid), 0) AS total_paid FROM repayments WHERE loan_id = $loan_id")->fetch_assoc();
            $total_paid = (float)($paidRow['total_paid'] ?? 0);

            if ($loanRow) {
                $interest_amount = (float)($loanRow['total_amount'] - $loanRow['principal']);
                $remaining_balance = max(0, $loanRow['total_amount'] - $total_paid);

                if ($total_paid >= $interest_amount && $remaining_balance > 0 && $rollover_date !== null && $rollover_duration > 0) {
                    $newLoanDetails = calculateLoanDetails($remaining_balance, $loanRow['loan_interest'], $rollover_duration, $rollover_duration_unit, $loanRow['interest_method'], $loanRow['interest_calculation'] ?? 'monthly', $loanRow['repayment_cycle'], 0, 0);
                    $newPrincipal = $remaining_balance;
                    $borrowerId = $loanRow['borrower'];
                    $loanProductName = $loanRow['loan_product'];
                    $newTotalAmount = $newLoanDetails['total_amount'];
                    $newTotalAmountInclusive = $newLoanDetails['total_amount_inclusive'];
                    $newRepayments = (int)round($newLoanDetails['number_of_repayments']);
                    $rolloverInterest = (float)$loanRow['loan_interest'];
                    $rolloverInterestMethod = $loanRow['interest_method'];
                    $processingFee = 0.0;
                    $registrationFee = 0.0;
                    $rolloverRepaymentCycle = $loanRow['repayment_cycle'];

                    $stmt = $conn->prepare("INSERT INTO loan_applications (borrower, loan_product, principal, loan_release_date, interest, interest_method, loan_interest, loan_duration, repayment_cycle, number_of_repayments, processing_fee, registration_fee, loan_status, total_amount, total_amount_inclusive) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'approved', ?, ?)");
                    if ($stmt) {
                        $stmt->bind_param("isdsdsisdidddd", $borrowerId, $loanProductName, $newPrincipal, $rollover_date, $rolloverInterest, $rolloverInterestMethod, $rolloverInterest, $rollover_duration, $rolloverRepaymentCycle, $newRepayments, $processingFee, $registrationFee, $newTotalAmount, $newTotalAmountInclusive);
                    }

                    if ($stmt->execute()) {
                        $newLoanId = $stmt->insert_id;
                        generateRepaymentSchedule($conn, $newLoanId, $newPrincipal, $newTotalAmount - $newPrincipal, $loanRow['repayment_cycle'], $newRepayments, $rollover_date);
                        $conn->query("UPDATE loan_applications SET loan_status = 'rolled_over' WHERE id = $loan_id");
                        echo "<div class='alert alert-success'>Rollover created successfully and new loan schedule generated.</div>";
                    } else {
                        echo "<div class='alert alert-danger'>Failed to create rollover loan.</div>";
                    }
                } else {
                    echo "<div class='alert alert-danger'>Rollover conditions were not met or invalid rollover details provided.</div>";
                }
            } else {
                echo "<div class='alert alert-danger'>Loan not found for rollover.</div>";
            }
        }
    }

    function getLoanCount($search = '') {
        global $conn;

        $sql = "SELECT COUNT(*) AS loan_count
                FROM loan_applications l
                INNER JOIN borrowers b ON l.borrower = b.id";
        if ($search !== '') {
            $sql .= " WHERE b.full_name LIKE ? OR b.mobile LIKE ?";
        }

        $stmt = $conn->prepare($sql);
        if ($stmt === false) {
            echo "Error preparing loan count query: " . $conn->error;
            return 0;
        }

        if ($search !== '') {
            $param = "%" . $search . "%";
            $stmt->bind_param("ss", $param, $param);
        }

        if (!$stmt->execute()) {
            echo "Error retrieving loan count: " . $stmt->error;
            $stmt->close();
            return 0;
        }

        $loanCount = (int) ($stmt->get_result()->fetch_assoc()['loan_count'] ?? 0);
        $stmt->close();

        return $loanCount;
    }

    function getLoans($search = '', $limit = 25, $offset = 0) {
        global $conn;
        $loans = array();
        $durationUnitSelect = loanApplicationColumnExists($conn, 'loan_duration_unit')
            ? 'l.loan_duration_unit'
            : "'months' AS loan_duration_unit";
        $interestCalculationSelect = loanApplicationColumnExists($conn, 'interest_calculation')
            ? 'l.interest_calculation'
            : "'monthly' AS interest_calculation";

        $sql = "SELECT 
                    page.loan_id,
                    page.borrower,
                    page.borrower_name,
                    page.borrower_mobile,
                    page.principal,
                    page.duration,
                    page.repayments_count,
                    page.total_amount,
                    page.loan_product,
                    page.loan_release_date,
                    page.interest_method,
                    page.interest_calculation,
                    page.loan_interest,
                    page.loan_duration_unit,
                    page.repayment_cycle,
                    page.processing_fee,
                    page.registration_fee,
                    page.total_amount_inclusive,
                    COALESCE((SELECT MAX(rm.repayment_date) FROM repayments rm WHERE rm.loan_id = page.loan_id), '') AS projected_maturity_date,
                    COALESCE((SELECT rs.amount FROM repayments rs WHERE rs.loan_id = page.loan_id ORDER BY rs.repayment_date ASC LIMIT 1), 0) AS repayment_amount,
                    page.status,
                    COALESCE((SELECT SUM(r.paid) FROM repayments r WHERE r.loan_id = page.loan_id), 0) + COALESCE((SELECT SUM(pa.amount) FROM penalty_actions pa WHERE pa.loan_id = page.loan_id), 0) AS total_paid,
                    (page.total_amount - page.principal) AS interest_amount
                FROM (
                    SELECT
                        l.id AS loan_id,
                        l.borrower,
                        b.full_name AS borrower_name,
                        b.mobile AS borrower_mobile,
                        l.principal,
                        l.loan_duration AS duration,
                        l.number_of_repayments AS repayments_count,
                        l.total_amount,
                        l.loan_product,
                        l.loan_release_date,
                        l.interest_method,
                        {$interestCalculationSelect},
                        l.loan_interest,
                        {$durationUnitSelect},
                        l.repayment_cycle,
                        l.processing_fee,
                        l.registration_fee,
                        l.total_amount_inclusive,
                        l.loan_status AS status
                    FROM loan_applications l
                    INNER JOIN borrowers b ON l.borrower = b.id";

        if ($search !== '') {
            $sql .= " WHERE b.full_name LIKE ? OR b.mobile LIKE ?";
        }

        $sql .= " ORDER BY CASE WHEN l.loan_status = 'pending' OR l.loan_status = '0' THEN 0 ELSE 1 END, l.id DESC
                  LIMIT ? OFFSET ?
                ) AS page
                ORDER BY CASE WHEN page.status = 'pending' OR page.status = '0' THEN 0 ELSE 1 END, page.loan_id DESC";

        $stmt = $conn->prepare($sql);
        if ($stmt === false) {
            echo "Error preparing query: " . $conn->error;
            return $loans;
        }

        if ($search !== '') {
            $param = "%" . $search . "%";
            $stmt->bind_param("ssii", $param, $param, $limit, $offset);
        } else {
            $stmt->bind_param("ii", $limit, $offset);
        }

        if (!$stmt->execute()) {
            echo "Error retrieving loans: " . $stmt->error;
            $stmt->close();
            return $loans;
        }
        $result = $stmt->get_result();

        if ($result === FALSE) {
            echo "Error: " . $conn->error;
            $stmt->close();
            return $loans;
        }

        while ($row = $result->fetch_assoc()) {
            $loans[] = $row;
        }

        $stmt->close();
        return $loans;
    }
    
    $searchQuery = trim($_GET['search'] ?? '');
    $loanPageSize = 25;
    $totalLoans = getLoanCount($searchQuery);
    $totalLoanPages = max(1, (int) ceil($totalLoans / $loanPageSize));
    $currentLoanPage = min(max(1, (int) ($_GET['page'] ?? 1)), $totalLoanPages);
    $loans = getLoans($searchQuery, $loanPageSize, ($currentLoanPage - 1) * $loanPageSize);
    ?>
    <main class="main">
        <section class="section">
            <div class="container">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h1>Loan Applications</h1>
                    <form method="get" class="d-flex" style="max-width: 420px; width: 100%;">
                        <input type="search" name="search" class="form-control me-2" placeholder="Search by phone number or name" value="<?= htmlspecialchars($searchQuery); ?>">
                        <input type="hidden" name="page" value="1">
                        <button type="submit" class="btn btn-primary">Search</button>
                    </form>
                </div>
                <div class="table-responsive">
                <table class="table table-striped">
                    <thead>
                        <tr>
                            <th>Borrower's Name</th>
                            <th>Principal</th>
                            <!-- Duration column hidden -->
                            <!-- Number of Repayments column hidden -->
                            <th>Total Amount</th>
                            <th>Status</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($loans)): ?>
                            <tr>
                                <td colspan="5" class="text-center">No loan records found.</td>
                            </tr>
                        <?php endif; ?>
                        <?php foreach ($loans as $loan): ?>
                            <tr>
                                <td><?= htmlspecialchars($loan['borrower_name']); ?></td>
                                <td><?= number_format($loan['principal'], 2); ?> KES</td>
                                <!-- Duration column hidden -->
                                <!-- Number of Repayments column hidden -->
                                <td><?= number_format($loan['total_amount'], 2); ?> KES</td>
                                <td><?= htmlspecialchars($loan['status']); ?></td>
                                <td>
                                    <form method="POST" style="display:inline-block;">
                                        <input type="hidden" name="loan_id" value="<?= $loan['loan_id']; ?>">
                                        <input type="hidden" name="action" value="approve">
                                        <button type="submit" class="btn btn-success btn-sm">Approve</button>
                                    </form>
                                    <form method="POST" style="display:inline-block;">
                                        <input type="hidden" name="loan_id" value="<?= $loan['loan_id']; ?>">
                                        <input type="hidden" name="action" value="deny">
                                        <button type="submit" class="btn btn-danger btn-sm">Decline</button>
                                    </form>
                                    <form method="POST" style="display:inline-block;" onsubmit="return confirm('Clear this loan application and all repayment records?');">
                                        <input type="hidden" name="loan_id" value="<?= $loan['loan_id']; ?>">
                                        <input type="hidden" name="action" value="clear">
                                        <button type="submit" class="btn btn-secondary btn-sm">Clear</button>
                                    </form>
                                    <button type="button" class="btn btn-warning btn-sm" data-bs-toggle="modal" data-bs-target="#editLoanModal<?= $loan['loan_id']; ?>">Edit</button>

                                    <div class="modal fade" id="editLoanModal<?= $loan['loan_id']; ?>" tabindex="-1" aria-hidden="true">
                                        <div class="modal-dialog modal-lg">
                                            <div class="modal-content">
                                                <form method="POST" class="edit-loan-form">
                                                    <div class="modal-header">
                                                        <h5 class="modal-title">Edit Loan Application</h5>
                                                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                                    </div>
                                                    <div class="modal-body">
                                                        <input type="hidden" name="loan_id" value="<?= $loan['loan_id']; ?>">
                                                        <input type="hidden" name="action" value="edit">
                                                        <div class="row g-3">
                                                            <div class="col-md-6">
                                                                <label class="form-label">Borrower</label>
                                                                <select class="form-select" name="borrower" required>
                                                                    <?php foreach ($borrowers as $borrower): ?>
                                                                        <option value="<?= $borrower['id']; ?>" <?= ($borrower['id'] == $loan['borrower']) ? 'selected' : ''; ?>><?= htmlspecialchars($borrower['full_name']); ?></option>
                                                                    <?php endforeach; ?>
                                                                </select>
                                                            </div>
                                                            <div class="col-md-6">
                                                                <label class="form-label">Loan Product</label>
                                                                <select class="form-select" name="loan_product" required>
                                                                    <?php foreach ($loanProducts as $product): ?>
                                                                        <option value="<?= $product['id']; ?>" <?= ($product['id'] == $loan['loan_product']) ? 'selected' : ''; ?>><?= htmlspecialchars($product['name']); ?></option>
                                                                    <?php endforeach; ?>
                                                                </select>
                                                            </div>
                                                            <div class="col-md-6">
                                                                <label class="form-label">Principal</label>
                                                                <input type="number" step="0.01" class="form-control" name="principal" value="<?= htmlspecialchars($loan['principal']); ?>" required>
                                                            </div>
                                                            <div class="col-md-6">
                                                                <label class="form-label">Loan Release Date</label>
                                                                <input type="date" class="form-control" name="loan_release_date" value="<?= htmlspecialchars($loan['loan_release_date']); ?>" required>
                                                            </div>
                                                            <div class="col-md-6">
                                                                <label class="form-label">Projected Maturity Date</label>
                                                                <input type="date" class="form-control" name="projected_maturity_date" value="<?= htmlspecialchars($loan['projected_maturity_date'] ?? ''); ?>" readonly>
                                                            </div>
                                                            <div class="col-md-6">
                                                                <label class="form-label">Interest Method</label>
                                                                <select class="form-select" name="interest_method" required>
                                                                    <option value="flat_rate" <?= ($loan['interest_method'] == 'flat_rate') ? 'selected' : ''; ?>>Flat Rate</option>
                                                                    <option value="percentage" <?= ($loan['interest_method'] == 'percentage') ? 'selected' : ''; ?>>Percentage</option>
                                                                    <option value="fixed_amount" <?= ($loan['interest_method'] == 'fixed_amount') ? 'selected' : ''; ?>>Fixed Amount</option>
                                                                </select>
                                                            </div>
                                                            <div class="col-md-6">
                                                                <label class="form-label">Interest Calculation</label>
                                                                <select class="form-select" name="interest_calculation" required>
                                                                    <option value="weekly" <?= (($loan['interest_calculation'] ?? 'monthly') === 'weekly') ? 'selected' : ''; ?>>Weekly</option>
                                                                    <option value="monthly" <?= (($loan['interest_calculation'] ?? 'monthly') === 'monthly') ? 'selected' : ''; ?>>Monthly</option>
                                                                    <option value="yearly" <?= (($loan['interest_calculation'] ?? 'monthly') === 'yearly') ? 'selected' : ''; ?>>Yearly</option>
                                                                </select>
                                                            </div>
                                                            <div class="col-md-6">
                                                                <label class="form-label">Loan Interest %</label>
                                                                <input type="number" step="0.01" class="form-control" name="loan_interest_percentage" value="<?= htmlspecialchars($loan['loan_interest']); ?>" required>
                                                            </div>
                                                            <div class="col-md-6">
                                                                <label class="form-label">Total Interest</label>
                                                                <input type="number" step="0.01" class="form-control" name="total_interest" value="<?= htmlspecialchars($loan['interest_amount']); ?>" readonly>
                                                            </div>
                                                            <div class="col-md-6">
                                                                <label class="form-label">Loan Duration</label>
                                                                <input type="number" class="form-control" name="loan_duration" value="<?= htmlspecialchars($loan['duration']); ?>" required>
                                                            </div>
                                                            <div class="col-md-6">
                                                                <label class="form-label">Loan Duration Unit</label>
                                                                <select class="form-select" name="loan_duration_unit" required>
                                                                    <option value="days" <?= (($loan['loan_duration_unit'] ?? 'months') === 'days') ? 'selected' : ''; ?>>Days</option>
                                                                    <option value="weeks" <?= (($loan['loan_duration_unit'] ?? 'months') === 'weeks') ? 'selected' : ''; ?>>Weeks</option>
                                                                    <option value="months" <?= (($loan['loan_duration_unit'] ?? 'months') === 'months') ? 'selected' : ''; ?>>Months</option>
                                                                    <option value="years" <?= (($loan['loan_duration_unit'] ?? 'months') === 'years') ? 'selected' : ''; ?>>Years</option>
                                                                </select>
                                                            </div>
                                                            <div class="col-md-6">
                                                                <label class="form-label">Repayment Cycle</label>
                                                                <select class="form-select" name="repayment_cycle" required>
                                                                    <option value="daily" <?= ($loan['repayment_cycle'] == 'daily') ? 'selected' : ''; ?>>Daily</option>
                                                                    <option value="weekly" <?= ($loan['repayment_cycle'] == 'weekly') ? 'selected' : ''; ?>>Weekly</option>
                                                                    <option value="monthly" <?= ($loan['repayment_cycle'] == 'monthly') ? 'selected' : ''; ?>>Monthly</option>
                                                                    <option value="yearly" <?= ($loan['repayment_cycle'] == 'yearly') ? 'selected' : ''; ?>>Yearly</option>
                                                                    <option value="once" <?= ($loan['repayment_cycle'] == 'once') ? 'selected' : ''; ?>>Once</option>
                                                                </select>
                                                            </div>
                                                            <div class="col-md-6">
                                                                <label class="form-label">Number of Repayments</label>
                                                                <input type="number" class="form-control" name="number_of_repayments" value="<?= htmlspecialchars($loan['repayments_count']); ?>" readonly>
                                                            </div>
                                                            <div class="col-md-6">
                                                                <label class="form-label">Processing Fee</label>
                                                                <input type="number" step="0.01" min="0" class="form-control" name="processing_fee" value="<?= htmlspecialchars($loan['processing_fee']); ?>" required>
                                                            </div>
                                                            <div class="col-md-6">
                                                                <label class="form-label">Registration Fee</label>
                                                                <input type="number" step="0.01" min="0" class="form-control" name="registration_fee" value="<?= htmlspecialchars($loan['registration_fee']); ?>" required>
                                                            </div>
                                                            <div class="col-md-6">
                                                                <label class="form-label">Total Amount</label>
                                                                <input type="number" step="0.01" class="form-control" name="total_amount" value="<?= htmlspecialchars($loan['total_amount']); ?>" readonly>
                                                            </div>
                                                            <div class="col-md-6">
                                                                <label class="form-label">Total Amount Inclusive</label>
                                                                <input type="number" step="0.01" class="form-control" name="total_amount_inclusive" value="<?= htmlspecialchars($loan['total_amount_inclusive']); ?>" readonly>
                                                            </div>
                                                            <div class="col-md-6">
                                                                <label class="form-label">Repayment Amount Per Cycle</label>
                                                                <input type="number" step="0.01" class="form-control" name="repayment_amount" value="<?= htmlspecialchars($loan['repayment_amount']); ?>" readonly>
                                                            </div>
                                                        </div>
                                                    </div>
                                                    <div class="modal-footer">
                                                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                                                        <button type="submit" class="btn btn-primary">Save Changes</button>
                                                    </div>
                                                </form>
                                            </div>
                                        </div>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
                <div class="d-flex justify-content-between align-items-center mt-3">
                    <span>
                        <?php
                        $firstLoanOnPage = $totalLoans === 0 ? 0 : (($currentLoanPage - 1) * $loanPageSize) + 1;
                        $lastLoanOnPage = min($currentLoanPage * $loanPageSize, $totalLoans);
                        ?>
                        Showing <?= $firstLoanOnPage; ?>–<?= $lastLoanOnPage; ?> of <?= $totalLoans; ?> loans
                    </span>
                    <nav aria-label="Loan pages">
                        <ul class="pagination mb-0">
                            <li class="page-item <?= $currentLoanPage <= 1 ? 'disabled' : ''; ?>">
                                <a class="page-link" href="?search=<?= rawurlencode($searchQuery); ?>&amp;page=<?= max(1, $currentLoanPage - 1); ?>" aria-label="Previous page">Previous</a>
                            </li>
                            <li class="page-item disabled">
                                <span class="page-link">Page <?= $currentLoanPage; ?> of <?= $totalLoanPages; ?></span>
                            </li>
                            <li class="page-item <?= $currentLoanPage >= $totalLoanPages ? 'disabled' : ''; ?>">
                                <a class="page-link" href="?search=<?= rawurlencode($searchQuery); ?>&amp;page=<?= min($totalLoanPages, $currentLoanPage + 1); ?>" aria-label="Next page">Next</a>
                            </li>
                        </ul>
                    </nav>
                </div>
            </div>
        </section>
    </main>

    <script>
        function calculateEditLoanDetails(form) {
            const principal = parseFloat(form.querySelector('[name="principal"]').value) || 0;
            const loanDuration = parseFloat(form.querySelector('[name="loan_duration"]').value) || 0;
            const loanDurationUnit = form.querySelector('[name="loan_duration_unit"]').value;
            const releaseDateValue = form.querySelector('[name="loan_release_date"]').value;
            const interestMethod = form.querySelector('[name="interest_method"]').value;
            const interestCalculation = form.querySelector('[name="interest_calculation"]').value;
            const repaymentCycle = form.querySelector('[name="repayment_cycle"]').value;
            const processingFee = parseFloat(form.querySelector('[name="processing_fee"]').value) || 0;
            const registrationFee = parseFloat(form.querySelector('[name="registration_fee"]').value) || 0;
            const loanInterestPercentage = parseFloat(form.querySelector('[name="loan_interest_percentage"]').value) || 0;

            let durationInWeeks = 0;
            switch (loanDurationUnit) {
                case 'days':
                    durationInWeeks = loanDuration / 7;
                    break;
                case 'weeks':
                    durationInWeeks = loanDuration;
                    break;
                case 'months':
                    durationInWeeks = loanDuration * 4;
                    break;
                case 'years':
                    durationInWeeks = loanDuration * 52;
                    break;
            }

            let numberOfRepayments = 0;
            switch (repaymentCycle) {
                case 'daily':
                    numberOfRepayments = durationInWeeks * 7;
                    break;
                case 'weekly':
                    numberOfRepayments = durationInWeeks;
                    break;
                case 'monthly':
                    numberOfRepayments = durationInWeeks / 4;
                    break;
                case 'yearly':
                    numberOfRepayments = durationInWeeks / 52;
                    break;
                case 'once':
                    numberOfRepayments = 1;
                    break;
            }

            let totalInterest = 0;
            switch (interestMethod) {
                case 'flat_rate':
                    totalInterest = (principal * loanInterestPercentage * loanDuration) / 100;
                    break;
                case 'percentage':
                    const interestPerPeriod = principal * (loanInterestPercentage / 100);
                    switch (interestCalculation) {
                        case 'weekly':
                            totalInterest = interestPerPeriod * durationInWeeks;
                            break;
                        case 'monthly':
                            totalInterest = interestPerPeriod * (durationInWeeks / 4);
                            break;
                        case 'yearly':
                            totalInterest = interestPerPeriod * (durationInWeeks / 52);
                            break;
                    }
                    break;
                case 'fixed_amount':
                    totalInterest = loanInterestPercentage * numberOfRepayments;
                    break;
            }

            const totalAmount = principal + totalInterest;
            const totalAmountInclusive = totalAmount + processingFee + registrationFee;
            const repaymentAmount = numberOfRepayments > 0 ? totalAmount / numberOfRepayments : 0;

            form.querySelector('[name="number_of_repayments"]').value = numberOfRepayments.toFixed(2);
            form.querySelector('[name="total_interest"]').value = totalInterest.toFixed(2);
            form.querySelector('[name="total_amount"]').value = totalAmount.toFixed(2);
            form.querySelector('[name="total_amount_inclusive"]').value = totalAmountInclusive.toFixed(2);
            form.querySelector('[name="repayment_amount"]').value = repaymentAmount.toFixed(2);

            const maturityInput = form.querySelector('[name="projected_maturity_date"]');
            if (maturityInput) {
                if (!releaseDateValue || loanDuration <= 0) {
                    maturityInput.value = '';
                } else {
                    const maturityDate = new Date(releaseDateValue + 'T00:00:00');
                    switch (loanDurationUnit) {
                        case 'days':
                            maturityDate.setDate(maturityDate.getDate() + loanDuration);
                            break;
                        case 'weeks':
                            maturityDate.setDate(maturityDate.getDate() + (loanDuration * 7));
                            break;
                        case 'years':
                            maturityDate.setFullYear(maturityDate.getFullYear() + loanDuration);
                            break;
                        default:
                            maturityDate.setMonth(maturityDate.getMonth() + loanDuration);
                            break;
                    }

                    const year = maturityDate.getFullYear();
                    const month = String(maturityDate.getMonth() + 1).padStart(2, '0');
                    const day = String(maturityDate.getDate()).padStart(2, '0');
                    maturityInput.value = `${year}-${month}-${day}`;
                }
            }
        }

        document.querySelectorAll('.edit-loan-form').forEach(function(form) {
            form.addEventListener('input', function() {
                calculateEditLoanDetails(form);
            });
            form.addEventListener('change', function() {
                calculateEditLoanDetails(form);
            });
        });
    </script>
    <script src="assets/vendor/bootstrap/js/bootstrap.bundle.min.js"></script>
    <script src="assets/vendor/aos/aos.js"></script>
    <script src="assets/vendor/glightbox/js/glightbox.min.js"></script>
    <script src="assets/vendor/swiper/swiper-bundle.min.js"></script>
    <script src="assets/js/main.js"></script>
</body>

</html>
