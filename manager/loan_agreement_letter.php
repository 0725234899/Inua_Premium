<?php
use PHPMailer\PHPMailer\PHPMailer;

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (empty($_SESSION['email'])) {
    header('Location: ../index.html');
    exit();
}

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/PHPMailer/src/PHPMailer.php';
require_once __DIR__ . '/PHPMailer/src/Exception.php';
require_once __DIR__ . '/PHPMailer/src/SMTP.php';
require_once dirname(__DIR__) . '/admin/TCPDF/tcpdf.php';

function loanAgreementValue($value) {
    return htmlspecialchars(trim((string) $value), ENT_QUOTES, 'UTF-8');
}

function fetchLoanAgreementLoans($conn) {
    $interestCalculationColumn = $conn->query("SHOW COLUMNS FROM loan_applications LIKE 'interest_calculation'");
    if (!$interestCalculationColumn) {
        throw new RuntimeException('Unable to check loan interest calculation settings: ' . $conn->error);
    }

    $interestCalculationSelect = $interestCalculationColumn->num_rows > 0
        ? "COALESCE(la.interest_calculation, '') AS interest_calculation,"
        : "'' AS interest_calculation,";
    $interestCalculationColumn->free();

    $sql = "SELECT
                la.id AS loan_id,
                la.total_amount,
                COALESCE(NULLIF(la.loan_interest, 0), NULLIF(la.interest, 0), 0) AS normal_interest_rate,
                COALESCE(la.interest_method, '') AS interest_method,
                {$interestCalculationSelect}
                COALESCE(la.repayment_cycle, '') AS repayment_cycle,
                b.full_name AS borrower_name,
                b.mobile AS borrower_mobile,
                b.unique_number AS borrower_id_number,
                COALESCE(b.email, '') AS borrower_email,
                COALESCE(u.name, 'Unassigned') AS loan_officer_name,
                COALESCE(u.email, '') AS loan_officer_email,
                GREATEST(
                    COALESCE(la.total_amount, 0)
                    - COALESCE((SELECT SUM(r.paid) FROM repayments r WHERE r.loan_id = la.id), 0)
                    - COALESCE((SELECT SUM(pa.amount) FROM penalty_actions pa WHERE pa.loan_id = la.id), 0),
                    0
                ) AS outstanding_balance
            FROM borrowers b
            INNER JOIN loan_applications la ON la.borrower = b.id
            LEFT JOIN users u ON u.email = b.loan_officer
            WHERE (
                LOWER(TRIM(COALESCE(la.loan_status, ''))) = 'approved'
                OR LOWER(TRIM(COALESCE(la.loan_status, ''))) LIKE '%roll%'
            )
            HAVING outstanding_balance > 0
            ORDER BY b.full_name ASC, la.id DESC";

    $result = $conn->query($sql);
    if (!$result) {
        throw new RuntimeException('Unable to load loans for agreement: ' . $conn->error);
    }

    return $result->fetch_all(MYSQLI_ASSOC);
}

function fetchLoanAgreementManager($conn) {
    $email = trim((string) ($_SESSION['email'] ?? ''));
    $profile = [
        'name' => trim((string) ($_SESSION['name'] ?? '')) ?: 'Authorized Manager',
        'email' => $email,
        'phone' => 'N/A',
        'region' => 'Unassigned'
    ];

    $stmt = $conn->prepare(
        "SELECT u.name, u.email, u.phone, COALESCE(a.area_name, 'Unassigned') AS region_name
         FROM users u
         LEFT JOIN areas a ON a.area_id = u.area
         WHERE u.email = ?
         LIMIT 1"
    );
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare manager details for the agreement: ' . $conn->error);
    }

    $stmt->bind_param('s', $email);
    if (!$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();
        throw new RuntimeException('Unable to load manager details for the agreement: ' . $error);
    }

    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if ($row) {
        $profile['name'] = trim((string) ($row['name'] ?? '')) ?: $profile['name'];
        $profile['email'] = trim((string) ($row['email'] ?? '')) ?: $profile['email'];
        $profile['phone'] = trim((string) ($row['phone'] ?? '')) ?: $profile['phone'];
        $profile['region'] = trim((string) ($row['region_name'] ?? '')) ?: $profile['region'];
    }

    return $profile;
}

function loanAgreementNormalInterestTerms($loan) {
    $rate = (float) ($loan['normal_interest_rate'] ?? 0);
    $method = strtolower(trim((string) ($loan['interest_method'] ?? '')));

    if ($rate <= 0) {
        return 'The normal interest rate applicable under the original loan terms.';
    }

    if ($method === 'fixed_amount') {
        $cycle = strtolower(trim((string) ($loan['repayment_cycle'] ?? '')));
        $cycleLabel = $cycle !== '' && $cycle !== 'once'
            ? $cycle . ' repayment'
            : 'scheduled repayment';
        return 'KES ' . number_format($rate, 2) . ' per ' . $cycleLabel . ', as provided in the original loan terms.';
    }

    if ($method === 'flat_rate') {
        return number_format($rate, 2) . '% flat rate over the original loan term.';
    }

    if ($method === 'percentage') {
        $periods = ['weekly' => 'week', 'monthly' => 'month', 'yearly' => 'year'];
        $period = strtolower(trim((string) ($loan['interest_calculation'] ?? '')));
        if (isset($periods[$period])) {
            return number_format($rate, 2) . '% per ' . $periods[$period] . ', as provided in the original loan terms.';
        }
    }

    return number_format($rate, 2) . '% as provided in the original loan terms.';
}

function generateLoanAgreementPdf($loan, $companyName, $manager, $reason, $agreementDate, $clearanceDate) {
    $pdf = new TCPDF('P', 'mm', 'A4', true, 'UTF-8', false);
    $pdf->SetCreator($companyName);
    $pdf->SetAuthor($manager['name']);
    $pdf->SetTitle('Loan Agreement Letter - ' . $loan['borrower_name']);
    $pdf->SetMargins(15, 15, 15);
    $pdf->SetAutoPageBreak(true, 18);
    $pdf->AddPage();

    $logoPath = dirname(__DIR__) . '/assets/img/logo.png';
    if (file_exists($logoPath)) {
        $pdf->Image($logoPath, 150, 10, 40, 0, 'PNG');
    }

    $pdf->SetDrawColor(0, 47, 196);
    $pdf->SetLineWidth(1.2);
    $pdf->Line(15, 13, 145, 13);
    $pdf->SetDrawColor(210, 0, 0);
    $pdf->SetLineWidth(0.6);
    $pdf->Line(15, 15, 145, 15);

    $pdf->SetTextColor(0, 47, 196);
    $pdf->SetFont('helvetica', 'B', 18);
    $pdf->Cell(0, 10, $companyName, 0, 1, 'L');
    $pdf->SetTextColor(40, 40, 40);
    $pdf->SetFont('helvetica', '', 9);
    $pdf->Cell(0, 5, 'Loan Management Department', 0, 1, 'L');
    $pdf->Cell(0, 5, 'Tel: ' . $manager['phone'] . ' | Email: ' . $manager['email'], 0, 1, 'L');
    $pdf->Cell(0, 5, 'Region: ' . $manager['region'], 0, 1, 'L');
    $pdf->Ln(3);

    $reference = 'LA-' . $agreementDate->format('Ymd') . '-' . (int) $loan['loan_id'] . '-' . date('His');
    $pdf->SetFont('helvetica', 'B', 9.5);
    $pdf->Cell(0, 5, 'REFERENCE: ' . $reference, 0, 1, 'R');
    $pdf->Cell(0, 5, 'AGREEMENT DATE: ' . $agreementDate->format('d F Y'), 0, 1, 'R');
    $pdf->Cell(0, 5, 'FULL PAYMENT DEADLINE: ' . $clearanceDate->format('d F Y'), 0, 1, 'R');
    $pdf->Ln(3);

    $pdf->SetTextColor(0, 47, 196);
    $pdf->SetFont('helvetica', 'B', 13);
    $pdf->Cell(0, 8, 'LOAN REPAYMENT AND CONDITIONAL INTEREST WAIVER AGREEMENT', 0, 1, 'C');
    $pdf->SetTextColor(40, 40, 40);
    $pdf->Ln(2);

    $safeCompanyName = loanAgreementValue($companyName);
    $safeClientName = loanAgreementValue($loan['borrower_name']);
    $safeClientPhone = loanAgreementValue($loan['borrower_mobile'] ?? 'N/A');
    $safeClientId = loanAgreementValue($loan['borrower_id_number'] ?? 'N/A');
    $safeClientEmail = loanAgreementValue($loan['borrower_email'] ?? 'Not provided');
    $safeManagerName = loanAgreementValue($manager['name']);
    $safeReason = nl2br(loanAgreementValue($reason));
    $normalInterestTerms = loanAgreementValue(loanAgreementNormalInterestTerms($loan));
    $balance = number_format((float) $loan['outstanding_balance'], 2);
    $safeBalance = loanAgreementValue($balance);
    $safeLoanId = (int) $loan['loan_id'];
    $safeAgreementDate = loanAgreementValue($agreementDate->format('d F Y'));
    $safeClearanceDate = loanAgreementValue($clearanceDate->format('d F Y'));

    $pdf->SetFont('helvetica', '', 10);
    $pdf->writeHTML(
        '<b>PARTIES TO THIS AGREEMENT</b><br>' .
        'This agreement is between <b>' . $safeCompanyName . '</b> (the "Company") and <b>' . $safeClientName . '</b> (the "Client").<br>' .
        'Client phone: <b>' . $safeClientPhone . '</b> &nbsp;&nbsp; ID number: <b>' . $safeClientId . '</b><br>' .
        'Client email: <b>' . $safeClientEmail . '</b> &nbsp;&nbsp; Loan reference: <b>#' . $safeLoanId . '</b>',
        true,
        false,
        true,
        false,
        'L'
    );
    $pdf->Ln(3);

    $pdf->writeHTML('<b>1. CLIENT\'S REQUEST AND REASON</b>', true, false, true, false, 'L');
    $pdf->writeHTML(
        'The Client has requested a temporary waiver of the normal interest terms to allow time to settle the loan in full. The reason provided by the Client is:<br><i>' . $safeReason . '</i>',
        true,
        false,
        true,
        false,
        'L'
    );
    $pdf->Ln(2);

    $pdf->writeHTML('<b>2. OUTSTANDING LOAN BALANCE</b>', true, false, true, false, 'L');
    $pdf->writeHTML(
        'As at the agreement date of <b>' . $safeAgreementDate . '</b>, the outstanding loan balance for loan <b>#' . $safeLoanId . '</b> is <b>KES ' . $safeBalance . '</b>. This amount is the full balance to be cleared under this agreement.',
        true,
        false,
        true,
        false,
        'L'
    );
    $pdf->Ln(2);

    $pdf->writeHTML('<b>3. CONDITIONAL 28-DAY INTEREST WAIVER</b>', true, false, true, false, 'L');
    $pdf->writeHTML(
        'The Company grants a conditional 28-calendar-day (four-week) period beginning on <b>' . $safeAgreementDate . '</b>. The Client must pay the full outstanding balance of <b>KES ' . $safeBalance . '</b> on or before <b>' . $safeClearanceDate . '</b>. The waiver applies only to normal interest accruing during this period; it does not forgive principal or reduce the balance stated above.',
        true,
        false,
        true,
        false,
        'L'
    );
    $pdf->Ln(2);

    $pdf->writeHTML('<b>4. FAILURE TO CLEAR THE BALANCE BY THE DEADLINE</b>', true, false, true, false, 'L');
    $pdf->writeHTML(
        'If the full balance is not cleared by <b>' . $safeClearanceDate . '</b>, this conditional waiver ends. Any balance then remaining unpaid will be subject to the normal interest terms in the original loan agreement from the day after the deadline until paid in full. The normal interest terms for this loan are: <b>' . $normalInterestTerms . '</b>.',
        true,
        false,
        true,
        false,
        'L'
    );
    $pdf->Ln(2);

    $pdf->writeHTML('<b>5. OTHER LOAN TERMS</b>', true, false, true, false, 'L');
    $pdf->writeHTML(
        'Except for the conditional interest waiver and full-payment period stated in this agreement, the original loan terms remain in effect. Payments must be made through the Company\'s approved payment channels and will be credited to the loan account in the ordinary course.',
        true,
        false,
        true,
        false,
        'L'
    );
    $pdf->Ln(6);

    $pdf->writeHTML(
        '<table cellpadding="8" border="1">' .
        '<tr><td width="50%"><b>CLIENT</b><br><br>Name: ' . $safeClientName . '<br><br>Signature: __________________________<br><br>Date: __________________</td>' .
        '<td width="50%"><b>FOR ' . $safeCompanyName . '</b><br><br>Name: ' . $safeManagerName . '<br><br>Authorized signature: __________________<br><br>Date: __________________</td></tr>' .
        '</table>',
        true,
        false,
        true,
        false,
        'L'
    );
    $pdf->Ln(4);
    $pdf->SetFont('helvetica', '', 8);
    $pdf->MultiCell(
        0,
        5,
        'Issued by ' . $manager['name'] . ' | Phone: ' . $manager['phone'] . ' | Email: ' . $manager['email'] . ' | Region: ' . $manager['region'],
        0,
        'L'
    );
    $pdf->SetFont('helvetica', 'I', 8);
    $pdf->MultiCell(
        0,
        5,
        'This agreement records the repayment and conditional interest waiver terms for the selected loan. It does not record a payment; payments must still be entered through the normal repayment process.',
        1,
        'L'
    );
    $pdf->Ln(3);
    $pdf->Cell(0, 5, $companyName . ' | Loan Repayment Agreement', 0, 1, 'C');

    return $pdf->Output('', 'S');
}

function sendLoanAgreementEmail($recipientEmail, $recipientName, $clientName, $loanId, $companyName, $pdfContent, $filename, $clearanceDate) {
    $credentials = getEmailAccount();
    if (empty($credentials['sender_email']) || empty($credentials['sender_app_password'])) {
        throw new RuntimeException('Email settings are not configured. Configure the sender email and app password before sending the agreement.');
    }
    if (!filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('The selected recipient does not have a valid email address.');
    }

    $smtpSettings = getPayrollSmtpSettings($credentials['sender_email']);
    $mail = new PHPMailer(true);
    $mail->isSMTP();
    $mail->Host = $smtpSettings['host'];
    $mail->Port = (int) $smtpSettings['port'];
    $mail->SMTPSecure = $smtpSettings['encryption'];
    $mail->SMTPAuth = true;
    $mail->SMTPAutoTLS = true;
    $mail->Username = $credentials['sender_email'];
    $mail->Password = $credentials['sender_app_password'];
    $mail->CharSet = 'UTF-8';
    $mail->setFrom($credentials['sender_email'], $companyName);
    $mail->addAddress($recipientEmail, $recipientName);
    $mail->isHTML(true);
    $mail->Subject = 'Loan Repayment Agreement - ' . $clientName . ' - Loan #' . (int) $loanId;

    $safeRecipientName = loanAgreementValue($recipientName);
    $safeClientName = loanAgreementValue($clientName);
    $safeCompanyName = loanAgreementValue($companyName);
    $safeDeadline = loanAgreementValue($clearanceDate->format('d F Y'));
    $mail->Body = '<p>Dear ' . $safeRecipientName . ',</p>' .
        '<p>Please find attached the loan repayment and conditional interest waiver agreement for <strong>' . $safeClientName . '</strong>, loan #' . (int) $loanId . '.</p>' .
        '<p>The agreement requires full repayment by <strong>' . $safeDeadline . '</strong>. Please review the agreement and arrange the required signatures.</p>' .
        '<p>Regards,<br>' . $safeCompanyName . '</p>';
    $mail->AltBody = 'Please find attached the loan repayment and conditional interest waiver agreement for ' . $clientName .
        ', loan #' . (int) $loanId . '. Full repayment is due by ' . $clearanceDate->format('d F Y') . '.';
    $mail->addStringAttachment($pdfContent, $filename, 'base64', 'application/pdf');
    $mail->send();
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$settings = getSettings() ?: [];
$companyName = trim((string) ($settings['company_name'] ?? '')) ?: 'Inua Premium Services';
$loans = fetchLoanAgreementLoans($conn);
$selectedLoanIdValue = $_POST['loan_id'] ?? $_GET['loan_id'] ?? 0;
$selectedLoanId = is_scalar($selectedLoanIdValue) ? (int) $selectedLoanIdValue : 0;
$selectedLoan = null;
foreach ($loans as $loan) {
    if ((int) $loan['loan_id'] === $selectedLoanId) {
        $selectedLoan = $loan;
        break;
    }
}

$agreementDate = new DateTimeImmutable('today');
$clearanceDate = $agreementDate->modify('+28 days');
$waiverReasonValue = $_POST['waiver_reason'] ?? '';
$waiverReason = is_string($waiverReasonValue) ? trim($waiverReasonValue) : '';
$recipientTypeValue = $_POST['recipient_type'] ?? 'client';
$recipientTypeValid = is_string($recipientTypeValue) && in_array($recipientTypeValue, ['client', 'loan_officer'], true);
$recipientType = $recipientTypeValid ? $recipientTypeValue : 'client';
$message = '';
$messageType = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = $_POST['csrf_token'] ?? '';
    $actionValue = $_POST['agreement_action'] ?? '';
    $agreementAction = is_string($actionValue) ? $actionValue : '';

    if (!is_string($csrfToken) || !hash_equals($_SESSION['csrf_token'], $csrfToken)) {
        $message = 'Your session token is invalid. Refresh the page and try again.';
        $messageType = 'danger';
    } elseif (!$selectedLoan) {
        $message = 'Select a loan with an outstanding balance before creating the agreement.';
        $messageType = 'danger';
    } elseif ($waiverReason === '') {
        $message = 'Enter the reason the client requested the temporary interest waiver.';
        $messageType = 'danger';
    } elseif ((function_exists('mb_strlen') ? mb_strlen($waiverReason, 'UTF-8') : strlen($waiverReason)) > 2000) {
        $message = 'The waiver reason must not exceed 2,000 characters.';
        $messageType = 'danger';
    } elseif (!$recipientTypeValid) {
        $message = 'Select a valid recipient for the agreement email.';
        $messageType = 'danger';
    } elseif (!in_array($agreementAction, ['download', 'email'], true)) {
        $message = 'Choose whether to download or email the agreement.';
        $messageType = 'danger';
    } else {
        $recipientEmail = $recipientType === 'client'
            ? trim((string) ($selectedLoan['borrower_email'] ?? ''))
            : trim((string) ($selectedLoan['loan_officer_email'] ?? ''));
        $recipientName = $recipientType === 'client'
            ? trim((string) ($selectedLoan['borrower_name'] ?? 'Client'))
            : trim((string) ($selectedLoan['loan_officer_name'] ?? 'Loan Officer'));

        if ($agreementAction === 'email' && !filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
            $recipientLabel = $recipientType === 'client' ? 'client' : 'assigned loan officer';
            $message = 'The selected ' . $recipientLabel . ' does not have a valid email address. Choose another recipient or download the agreement.';
            $messageType = 'danger';
        } else {
            try {
                $manager = fetchLoanAgreementManager($conn);
                $pdfContent = generateLoanAgreementPdf(
                    $selectedLoan,
                    $companyName,
                    $manager,
                    $waiverReason,
                    $agreementDate,
                    $clearanceDate
                );
                $filename = 'loan_agreement_loan_' . (int) $selectedLoan['loan_id'] . '.pdf';

                if ($agreementAction === 'download') {
                    header('Content-Type: application/pdf');
                    header('Content-Disposition: attachment; filename="' . $filename . '"');
                    header('Content-Length: ' . strlen($pdfContent));
                    echo $pdfContent;
                    exit();
                }

                sendLoanAgreementEmail(
                    $recipientEmail,
                    $recipientName,
                    (string) $selectedLoan['borrower_name'],
                    (int) $selectedLoan['loan_id'],
                    $companyName,
                    $pdfContent,
                    $filename,
                    $clearanceDate
                );
                $message = 'The loan agreement PDF was emailed to the ' .
                    ($recipientType === 'client' ? 'selected client' : 'assigned loan officer') . '.';
                $messageType = 'success';
            } catch (Throwable $e) {
                error_log('Loan agreement action failed for loan ' . (int) $selectedLoan['loan_id'] . ': ' . $e->getMessage());
                $message = $agreementAction === 'email'
                    ? 'The agreement could not be generated or emailed: ' . $e->getMessage()
                    : 'The agreement PDF could not be generated: ' . $e->getMessage();
                $messageType = 'danger';
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Loan Agreement Letter</title>
    <link rel="icon" href="../assets/img/logo.png">
    <link rel="stylesheet" href="../assets/vendor/bootstrap/css/bootstrap.min.css">
    <style>
        body { background:#f8f8f8; color:#282828; font-family:'Segoe UI',Tahoma,Geneva,Verdana,sans-serif; }
        .page-container { max-width:1200px; margin:30px auto; padding:24px; }
        .shell { background:#fff; border-radius:18px; box-shadow:0 12px 28px rgba(0,0,0,.08); }
        .company-header { display:flex; justify-content:space-between; align-items:center; border-bottom:2px solid #ef4444; padding-bottom:18px; margin-bottom:24px; }
        .company-header img { height:70px; width:auto; object-fit:contain; }
        .form-panel { background:#fff7f7; border:1px solid #f4d1d1; border-radius:12px; padding:20px; }
        .preview-panel { background:#fff; border:1px solid #e7e7e7; border-radius:16px; padding:28px; min-height:100%; }
        .section-title { color:#0b2f9f; font-size:1.05rem; font-weight:700; margin-bottom:18px; padding-bottom:10px; border-bottom:2px solid #ef4444; }
        .form-label { font-weight:600; }
        .form-control,.form-select { border-radius:8px; border-color:#d9d9d9; }
        .form-control:focus,.form-select:focus { border-color:#0b2f9f; box-shadow:0 0 0 .2rem rgba(11,47,159,.12); }
        .btn-primary { background:linear-gradient(135deg,#e84545,#ff6b6b); border:none; }
        .preview-line { border-bottom:1px solid #d9d9d9; padding:8px 0; overflow-wrap:anywhere; }
        @media(max-width:768px){ .page-container{margin:10px auto;padding:10px;} .company-header img{height:52px;} }
    </style>
</head>
<body>
<?php include 'includes/header.php'; ?>
<div class="page-container">
    <div class="shell p-4">
        <div class="company-header">
            <div>
                <div class="fw-bold text-uppercase text-secondary" style="letter-spacing:1px;"><?= loanAgreementValue($companyName); ?></div>
                <div class="text-muted small">Loan Management Department</div>
            </div>
            <img src="../assets/img/logo.png" alt="<?= loanAgreementValue($companyName); ?> Logo">
        </div>
        <?php if ($message !== ''): ?>
            <div class="alert alert-<?= loanAgreementValue($messageType); ?>" role="alert"><?= loanAgreementValue($message); ?></div>
        <?php endif; ?>
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">
            <div>
                <h2 class="mb-1">Loan Agreement Letter</h2>
                <div class="text-muted">Record the client's waiver reason, agree a 28-day full-payment deadline, then download or email the PDF.</div>
            </div>
            <a href="index.php" class="btn btn-secondary">Back to Dashboard</a>
        </div>

        <?php if (empty($loans)): ?>
            <div class="alert alert-info">There are no approved or rolled-over loans with an outstanding balance available for an agreement.</div>
        <?php endif; ?>

        <div class="row g-4">
            <div class="col-lg-7">
                <div class="form-panel">
                    <div class="section-title">Agreement Details</div>
                    <form method="post" action="loan_agreement_letter.php">
                        <input type="hidden" name="csrf_token" value="<?= loanAgreementValue($_SESSION['csrf_token']); ?>">
                        <div class="mb-3">
                            <label class="form-label" for="loanId">Client and Loan</label>
                            <select class="form-select" name="loan_id" id="loanId" required>
                                <option value="">Select a client loan</option>
                                <?php foreach ($loans as $loan): ?>
                                    <option
                                        value="<?= (int) $loan['loan_id']; ?>"
                                        <?= $selectedLoan && (int) $selectedLoan['loan_id'] === (int) $loan['loan_id'] ? 'selected' : ''; ?>
                                        data-client-name="<?= loanAgreementValue($loan['borrower_name']); ?>"
                                        data-client-phone="<?= loanAgreementValue($loan['borrower_mobile'] ?? 'N/A'); ?>"
                                        data-client-email="<?= loanAgreementValue($loan['borrower_email'] ?? ''); ?>"
                                        data-officer-name="<?= loanAgreementValue($loan['loan_officer_name'] ?? 'Unassigned'); ?>"
                                        data-officer-email="<?= loanAgreementValue($loan['loan_officer_email'] ?? ''); ?>"
                                        data-outstanding-balance="<?= htmlspecialchars((string) (float) $loan['outstanding_balance'], ENT_QUOTES, 'UTF-8'); ?>"
                                        data-interest-terms="<?= loanAgreementValue(loanAgreementNormalInterestTerms($loan)); ?>"
                                    >
                                        <?= loanAgreementValue($loan['borrower_name']); ?> - Loan #<?= (int) $loan['loan_id']; ?> - KES <?= number_format((float) $loan['outstanding_balance'], 2); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <div class="form-text">Only approved or rolled-over loans with a remaining balance are listed.</div>
                        </div>

                        <div class="row g-3 mb-3">
                            <div class="col-md-6">
                                <label class="form-label" for="clientName">Client</label>
                                <input id="clientName" class="form-control" value="<?= loanAgreementValue($selectedLoan['borrower_name'] ?? ''); ?>" readonly>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" for="outstandingBalance">Current Outstanding Balance</label>
                                <input id="outstandingBalance" class="form-control" value="<?= $selectedLoan ? 'KES ' . number_format((float) $selectedLoan['outstanding_balance'], 2) : ''; ?>" readonly>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" for="clientPhone">Client Phone</label>
                                <input id="clientPhone" class="form-control" value="<?= loanAgreementValue($selectedLoan['borrower_mobile'] ?? ''); ?>" readonly>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" for="assignedOfficer">Assigned Loan Officer</label>
                                <input id="assignedOfficer" class="form-control" value="<?= loanAgreementValue($selectedLoan['loan_officer_name'] ?? ''); ?>" readonly>
                            </div>
                            <div class="col-12">
                                <label class="form-label" for="normalInterestTerms">Normal Interest Terms After Deadline</label>
                                <input id="normalInterestTerms" class="form-control" value="<?= loanAgreementValue($selectedLoan ? loanAgreementNormalInterestTerms($selectedLoan) : ''); ?>" readonly>
                            </div>
                        </div>

                        <div class="alert alert-warning">
                            Agreement date: <strong><?= loanAgreementValue($agreementDate->format('d F Y')); ?></strong>.
                            The full balance must be cleared within 28 calendar days, by
                            <strong><?= loanAgreementValue($clearanceDate->format('d F Y')); ?></strong>.
                            If any balance remains after the deadline, normal loan interest applies to the remaining balance.
                        </div>

                        <div class="mb-3">
                            <label class="form-label" for="waiverReason">Reason the Client Requested the Waiver</label>
                            <textarea class="form-control" id="waiverReason" name="waiver_reason" rows="4" maxlength="2000" required><?= loanAgreementValue($waiverReason); ?></textarea>
                            <div class="form-text">This reason will appear in the agreement PDF sent to the selected recipient.</div>
                        </div>

                        <div class="mb-3">
                            <label class="form-label" for="recipientType">Email the Agreement To</label>
                            <select class="form-select" id="recipientType" name="recipient_type">
                                <option value="client" <?= $recipientType === 'client' ? 'selected' : ''; ?>>Selected Client</option>
                                <option value="loan_officer" <?= $recipientType === 'loan_officer' ? 'selected' : ''; ?>>Assigned Loan Officer</option>
                            </select>
                            <div class="form-text" id="recipientEmail">
                                <?php if ($selectedLoan): ?>
                                    <?= loanAgreementValue($recipientType === 'client' ? ($selectedLoan['borrower_email'] ?? 'No client email on file') : ($selectedLoan['loan_officer_email'] ?? 'No officer email on file')); ?>
                                <?php else: ?>
                                    Select a loan to view the recipient email.
                                <?php endif; ?>
                            </div>
                        </div>

                        <div class="d-flex flex-wrap gap-2 mt-4">
                            <button type="submit" name="agreement_action" value="download" class="btn btn-outline-primary btn-lg">Download Agreement PDF</button>
                            <button type="submit" name="agreement_action" value="email" class="btn btn-primary btn-lg">Email Agreement PDF</button>
                        </div>
                    </form>
                </div>
            </div>

            <div class="col-lg-5">
                <div class="preview-panel">
                    <div class="section-title">Agreement Summary</div>
                    <p class="text-muted">The PDF records the selected loan, the client's stated reason, the conditional 28-day waiver period, the full-payment deadline, and the original interest terms that apply if the balance is not cleared.</p>
                    <div class="preview-line"><strong>Company:</strong> <?= loanAgreementValue($companyName); ?></div>
                    <div class="preview-line"><strong>Client:</strong> <span id="previewClient"><?= loanAgreementValue($selectedLoan['borrower_name'] ?? 'Not selected'); ?></span></div>
                    <div class="preview-line"><strong>Loan:</strong> <span id="previewLoan"><?= $selectedLoan ? '#' . (int) $selectedLoan['loan_id'] : 'Not selected'; ?></span></div>
                    <div class="preview-line"><strong>Outstanding:</strong> <span id="previewBalance"><?= $selectedLoan ? 'KES ' . number_format((float) $selectedLoan['outstanding_balance'], 2) : 'Not selected'; ?></span></div>
                    <div class="preview-line"><strong>Agreement Date:</strong> <?= loanAgreementValue($agreementDate->format('d F Y')); ?></div>
                    <div class="preview-line"><strong>Full Payment Deadline:</strong> <?= loanAgreementValue($clearanceDate->format('d F Y')); ?></div>
                    <div class="preview-line"><strong>Normal Interest Terms:</strong> <span id="previewInterest"><?= loanAgreementValue($selectedLoan ? loanAgreementNormalInterestTerms($selectedLoan) : 'Select a loan'); ?></span></div>
                    <div class="preview-line"><strong>Waiver Reason:</strong> <span id="previewReason"><?= loanAgreementValue($waiverReason !== '' ? $waiverReason : 'Not entered'); ?></span></div>
                    <div class="alert alert-light border mt-4 mb-0">
                        The agreement does not record a payment or reduce the balance shown. Record any client payment through the normal repayment process.
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
<script>
    const loanSelect = document.getElementById('loanId');
    const recipientType = document.getElementById('recipientType');
    const waiverReason = document.getElementById('waiverReason');
    const recipientEmail = document.getElementById('recipientEmail');

    function updateLoanAgreementPreview() {
        const selectedLoan = loanSelect.options[loanSelect.selectedIndex];
        const hasLoan = selectedLoan && selectedLoan.value !== '';
        const clientName = hasLoan ? selectedLoan.dataset.clientName : '';
        const loanOfficerName = hasLoan ? selectedLoan.dataset.officerName : '';
        const clientEmail = hasLoan ? selectedLoan.dataset.clientEmail : '';
        const officerEmail = hasLoan ? selectedLoan.dataset.officerEmail : '';
        const email = recipientType.value === 'client' ? clientEmail : officerEmail;
        const balance = hasLoan ? Number(selectedLoan.dataset.outstandingBalance || 0) : 0;

        document.getElementById('clientName').value = clientName;
        document.getElementById('clientPhone').value = hasLoan ? selectedLoan.dataset.clientPhone : '';
        document.getElementById('assignedOfficer').value = loanOfficerName;
        document.getElementById('outstandingBalance').value = hasLoan
            ? 'KES ' + balance.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })
            : '';
        document.getElementById('normalInterestTerms').value = hasLoan ? selectedLoan.dataset.interestTerms : '';
        document.getElementById('previewClient').textContent = hasLoan ? clientName : 'Not selected';
        document.getElementById('previewLoan').textContent = hasLoan ? '#' + selectedLoan.value : 'Not selected';
        document.getElementById('previewBalance').textContent = hasLoan
            ? 'KES ' + balance.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })
            : 'Not selected';
        document.getElementById('previewInterest').textContent = hasLoan ? selectedLoan.dataset.interestTerms : 'Select a loan';
        recipientEmail.textContent = !hasLoan
            ? 'Select a loan to view the recipient email.'
            : (email || 'No email address on file for the selected recipient.');
    }

    loanSelect.addEventListener('change', updateLoanAgreementPreview);
    recipientType.addEventListener('change', updateLoanAgreementPreview);
    waiverReason.addEventListener('input', function () {
        document.getElementById('previewReason').textContent = waiverReason.value.trim() || 'Not entered';
    });
    updateLoanAgreementPreview();
</script>
</body>
</html>