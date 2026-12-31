<?php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

include 'db.php';
include '../includes/functions.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

require_once __DIR__ . '/PHPMailer/src/PHPMailer.php';
require_once __DIR__ . '/PHPMailer/src/Exception.php';
require_once __DIR__ . '/PHPMailer/src/SMTP.php';

$message = ""; // To store success or error messages

function formatLoanDurationDisplay($duration, $unit) {
    $duration = (int) $duration;
    $unit = strtolower(trim((string) $unit));

    if ($duration === 1) {
        $unit = rtrim($unit, 's');
    } elseif ($unit !== '' && !str_ends_with($unit, 's')) {
        $unit .= 's';
    }

    return $duration > 0 && $unit !== '' ? $duration . ' ' . ucfirst($unit) : '';
}

function normalizeDurationUnit($loan_duration_unit) {
    $unit = strtolower(trim((string) ($loan_duration_unit ?? 'months')));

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
    $loan_duration = (int) $loan_duration;
    $loan_duration_unit = normalizeDurationUnit($loan_duration_unit);

    if (empty($loan_release_date) || $loan_duration <= 0) {
        return null;
    }

    try {
        $maturity_date = new DateTime($loan_release_date);
        switch ($loan_duration_unit) {
            case 'days':
                $interval = new DateInterval('P' . $loan_duration . 'D');
                break;
            case 'weeks':
                $interval = new DateInterval('P' . $loan_duration . 'W');
                break;
            case 'months':
                $interval = new DateInterval('P' . $loan_duration . 'M');
                break;
            case 'years':
                $interval = new DateInterval('P' . $loan_duration . 'Y');
                break;
            default:
                $interval = new DateInterval('P' . $loan_duration . 'M');
                break;
        }

        return $maturity_date->add($interval);
    } catch (Exception $e) {
        return null;
    }
}

function getCycleInterval($cycle) {
    switch (strtolower(trim((string) $cycle))) {
        case 'daily':
            return '1 day';
        case 'weekly':
            return '1 week';
        case 'monthly':
            return '1 month';
        case 'yearly':
        case 'year':
            return '1 year';
        case 'once':
            return '1 month';
        default:
            return '1 month';
    }
}

function getRepaymentScheduleDates($loan_release_date, $loan_duration, $loan_duration_unit, $repayment_cycle) {
    $loan_duration_unit = normalizeDurationUnit($loan_duration_unit);
    $maturity_date = getMaturityDate($loan_release_date, $loan_duration, $loan_duration_unit);
    if (!$maturity_date) {
        return [];
    }

    $scheduleDates = [];
    $repayment_cycle = strtolower(trim((string) ($repayment_cycle ?? 'once')));

    if ($repayment_cycle === 'once') {
        $scheduleCycle = match ($loan_duration_unit) {
            'days', 'weeks' => 'weekly',
            'months' => 'monthly',
            'years' => 'yearly',
            default => 'monthly'
        };
    } else {
        $scheduleCycle = $repayment_cycle;
    }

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

function getProjectedMaturityDate($releaseDate, $loan_duration, $loan_duration_unit, $repayment_cycle = null) {
    if (empty($releaseDate) || (int) $loan_duration <= 0) {
        return null;
    }

    $dates = getRepaymentScheduleDates($releaseDate, (int) $loan_duration, $loan_duration_unit, $repayment_cycle ?? 'once');
    if (empty($dates)) {
        return null;
    }

    $last = end($dates);
    try {
        return new DateTime($last);
    } catch (Exception $e) {
        return null;
    }
}

if (isset($_POST['search'])) {
    $search_key = trim($_POST['search_key']);
    if (strlen($search_key) < 4 && !preg_match('/^\d{10}$/', $search_key)) {
        $message = "<div class='alert alert-warning text-center'>Please enter at least 4 characters or a valid 10-digit phone number.</div>";
    } else {
        echo "<script>
        document.addEventListener('DOMContentLoaded', function() {
            document.getElementById('search_btn').style.display = 'none';
            document.getElementById('search_form').style.display = 'none';
        });
        </script>";
        // Query to get loan details (include assigned loan officer name)
        $sql = "SELECT 
                borrowers.id AS borrower_id, 
                borrowers.full_name, 
                borrowers.mobile, 
                COALESCE(users.name, '') AS loan_officer_name,
                loan_applications.id AS loan_id, 
                loan_applications.loan_product, 
                COALESCE(SUM(repayments.amount), 0) AS total_due,
                COALESCE(SUM(repayments.paid), 0) + COALESCE((SELECT SUM(pa.amount) FROM penalty_actions pa WHERE pa.loan_id = loan_applications.id), 0) AS total_paid
            FROM borrowers
            INNER JOIN loan_applications ON borrowers.id = loan_applications.borrower
            LEFT JOIN users ON borrowers.loan_officer = users.email
            INNER JOIN repayments ON loan_applications.id = repayments.loan_id
            WHERE 
                borrowers.mobile LIKE ? 
                OR borrowers.full_name LIKE ? 
                OR borrowers.unique_number LIKE ?
            GROUP BY 
                borrowers.id, borrowers.full_name, borrowers.mobile, 
                loan_applications.id, loan_applications.loan_product, users.name
            ORDER BY total_due DESC";

        $search_term = "%$search_key%";
        $stmt = $conn->prepare($sql);
        $stmt->bind_param("sss", $search_term, $search_term, $search_term);
        $stmt->execute();
        $result = $stmt->get_result();

        if ($result->num_rows == 0) {
            $message = "<div class='alert alert-danger text-center'>No such client on our database</div>";
        }
    }
}

/**
 * Send a single combined email to the loan officer containing:
 * - payment received notification and portfolio metrics
 * - payslip-style payment record with recent payments and loan terms
 */
function sendCombinedStaffNotification($loan_id, $amount_paid, $conn) {
    $details = getLoanNotificationDetails($loan_id, $conn);
    if (!$details) return "<div class='alert alert-warning text-center'>Payment saved but loan/staff details not found for notification.</div>";

    try {
        $currentMonthInterest = getCurrentMonthInterestTotal($conn);
    } catch (RuntimeException $e) {
        return "<div class='alert alert-warning text-center'>Payment saved but current-month interest could not be calculated, so the staff notification was not sent: " . htmlspecialchars($e->getMessage()) . "</div>";
    }

    $officerEmail = trim($details['officer_email'] ?? '');
    $officerName = !empty($details['loan_officer_name']) ? $details['loan_officer_name'] : $officerEmail;
    $senderEmail = getConfiguredSenderEmail();
    if (empty($officerEmail) || !filter_var($officerEmail, FILTER_VALIDATE_EMAIL)) {
        $officerEmail = $senderEmail;
    }

    if (empty($officerEmail) || !filter_var($officerEmail, FILTER_VALIDATE_EMAIL)) {
        return "<div class='alert alert-warning text-center'>Payment saved but no valid loan officer email exists for notification.</div>";
    }

    $loanSummary = getLoanBalanceSummary($loan_id, $conn);
    $outstanding = number_format($loanSummary['outstanding_balance'] ?? 0, 2);
    $overdue = number_format($loanSummary['overdue_balance'] ?? 0, 2);

    try {
        $portfolioMetrics = getLoanOfficerPortfolioMetrics(trim($details['officer_email'] ?? ''), $conn);
    } catch (RuntimeException $e) {
        return "<div class='alert alert-warning text-center'>Payment saved but the officer notification was not sent because portfolio figures could not be calculated: " . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . "</div>";
    }

    // Recent payments
    $payments = [];
    $ps = $conn->prepare("SELECT id, PaymentDate, Amount FROM payment_date_records WHERE loan_id = ? ORDER BY PaymentDate ASC, id ASC");
    if ($ps) {
        $ps->bind_param('i', $loan_id);
        $ps->execute();
        $payments = $ps->get_result()->fetch_all(MYSQLI_ASSOC);
        $ps->close();
    }

    // Loan terms (best-effort)
    $loanTerms = getLoanTermsForEmail($loan_id, $conn);

    $emailCredentials = getEmailAccount();
    if (!$emailCredentials || empty($emailCredentials['sender_email']) || empty($emailCredentials['sender_app_password'])) {
        return "<div class='alert alert-warning text-center'>Payment saved but notification email was not sent because email settings are not configured.</div>";
    }

    $logoPath = __DIR__ . '/../assets/img/logo.png';

    // Build combined HTML
    $subject = 'Payment Received for ' . ($details['borrower_name'] ?? 'client');
    $greet = !empty($officerName) ? $officerName : 'Team';

    $body = '<html><body style="margin:0;padding:0;font-family:Inter,Arial,sans-serif;background:#eaf5ff;color:#0f172a;">';
    $body .= '<table width="100%" cellpadding="0" cellspacing="0" style="background:#eaf5ff;padding:24px;">';
    $body .= '<tr><td align="center">';
    $body .= '<table width="700" cellpadding="0" cellspacing="0" style="background:#ffffff;border-radius:16px;overflow:hidden;box-shadow:0 20px 60px rgba(14,88,161,0.12);border:1px solid #dbeafe;">';
    $body .= '<tr><td style="padding:20px 24px;background:#0ea5e9;color:#ffffff;text-align:center;">';
    if (file_exists($logoPath)) $body .= '<img src="cid:company_logo" alt="Company Logo" width="80" style="display:block;margin:0 auto 12px;">';
    $body .= '<h2 style="margin:0;font-size:20px;">Inua Premium Services</h2>';
    $body .= '<p style="margin:6px 0 0;font-size:13px;color:#dbeafe;">Payment Notification & Record</p>';
    $body .= '</td></tr>';

    $body .= '<tr><td style="padding:18px 24px;">';
    $body .= '<p style="margin:0 0 8px;">Dear ' . htmlspecialchars($greet) . ',</p>';
    $body .= '<p style="margin:0 0 12px;">The client <strong>' . htmlspecialchars($details['borrower_name'] ?? '') . '</strong> has paid <strong>KES ' . number_format($amount_paid, 2) . '</strong>.</p>';

    // Loan terms if available
    if (!empty($loanTerms)) {
        $prod = htmlspecialchars($loanTerms['loan_product_name'] ?? $loanTerms['loan_product'] ?? '');
        $principal = isset($loanTerms['principal']) ? number_format((float)$loanTerms['principal'], 2) : '';
        $totalAmt = isset($loanTerms['total_amount']) ? number_format((float)$loanTerms['total_amount'], 2) : '';
        $numRepay = isset($loanTerms['number_of_repayments']) ? intval($loanTerms['number_of_repayments']) : 0;
        $duration = isset($loanTerms['loan_duration']) ? intval($loanTerms['loan_duration']) : '';
        $durationUnit = htmlspecialchars($loanTerms['loan_duration_unit'] ?? '');
        $release = !empty($loanTerms['loan_release_date']) ? htmlspecialchars(date('d/m/Y', strtotime($loanTerms['loan_release_date']))) : '';
        $maturity = !empty($loanTerms['projected_maturity_date']) ? htmlspecialchars(date('d/m/Y', strtotime($loanTerms['projected_maturity_date']))) : '';
        $status = htmlspecialchars($loanTerms['loan_status'] ?? '');

        // Calculate total paid from actual payment records
        $totalPaidAmount = 0;
        foreach ($payments as $p) {
            $totalPaidAmount += (float)$p['Amount'];
        }
        $totalPaid = $totalPaidAmount > 0 ? number_format($totalPaidAmount, 2) : '';
        $totalBalance = number_format(max(0, (float)($loanTerms['total_amount'] ?? 0) - $totalPaidAmount), 2);
        $installmentAmount = ($numRepay > 0) ? number_format((float)($loanTerms['total_amount'] ?? 0) / $numRepay, 2) : '';

        $body .= '<h4 style="margin:12px 0 8px;font-size:15px;color:#0f172a;">Loan Terms</h4>';
        $body .= '<table width="100%" cellpadding="6" cellspacing="0" style="border-collapse:collapse;border:1px solid #e5e7eb;border-radius:8px;">';
        $body .= '<tr style="background:#f8fafc;color:#0f172a;font-weight:700;"><td><strong>Product</strong></td><td align="right"><strong>' . $prod . '</strong></td></tr>';
        if ($principal) {
            $body .= '<tr><td>Principal Amount</td><td align="right">KES ' . $principal . '</td></tr>';
        }
        $body .= '<tr><td>Total Amount</td><td align="right">KES ' . $totalAmt . '</td></tr>';
        if ($installmentAmount) {
            $body .= '<tr><td>Installment Amount</td><td align="right">KES ' . $installmentAmount . '</td></tr>';
        }
        if ($totalPaid) {
            $body .= '<tr><td>Total Paid</td><td align="right">KES ' . $totalPaid . '</td></tr>';
        }
        $body .= '<tr><td>Total Balance</td><td align="right">KES ' . $totalBalance . '</td></tr>';
        if ($status) {
            $statusDisplay = ucfirst($status);
            $body .= '<tr><td>Status</td><td align="right"><strong>' . $statusDisplay . '</strong></td></tr>';
        }
        $body .= '</table>';

        $summaryBlock = [];
        if ($release) {
            $summaryBlock[] = '<p style="margin:0 0 6px;font-size:14px;color:#0f172a;"><strong>Release Date:</strong> ' . htmlspecialchars($release) . '</p>';
        }
        if ($maturity) {
            $summaryBlock[] = '<p style="margin:0;font-size:14px;color:#0f172a;"><strong>Maturity Date:</strong> ' . htmlspecialchars($maturity) . '</p>';
        }

        if (!empty($summaryBlock)) {
            $body .= '<div style="margin-top:18px;padding:12px 14px;border:1px solid #e5e7eb;border-radius:8px;background:#f8fafc;">';
            $body .= implode('', $summaryBlock);
            $body .= '</div>';
        }

    }

    // Recent payments table
    if (!empty($payments)) {
        $body .= '<h4 style="margin:12px 0 8px;font-size:15px;color:#0f172a;">Recent Payments</h4>';
        $body .= '<table width="100%" cellpadding="6" cellspacing="0" style="border-collapse:collapse;border:1px solid #e5e7eb;border-radius:8px;">';
        $body .= '<tr style="background:#f1f5f9;color:#0f172a;font-weight:700;"><th align="left">Date</th><th align="right">Amount (KES)</th></tr>';
        foreach ($payments as $p) {
            $d = htmlspecialchars(date('d/m/Y', strtotime($p['PaymentDate'])));
            $a = number_format((float)$p['Amount'], 2);
            $body .= '<tr><td>' . $d . '</td><td align="right">' . $a . '</td></tr>';
        }
        $body .= '</table>';
    }

    if (empty($footerMetricsAppended)) {
        $body .= renderLoanOfficerPortfolioFooter($portfolioMetrics);
        $body .= '<p style="margin:12px 0 0;font-size:14px;color:#0f172a;">Thank you,<br>' . htmlspecialchars(!empty($officerName) ? $officerName : ($details['loan_officer_name'] ?? $officerEmail)) . (!empty($officerEmail) ? '<br>' . htmlspecialchars($officerEmail) : '') . '</p>';
        $footerMetricsAppended = true;
    }
    $body .= '</td></tr></table></td></tr></table></body></html>';

    // send
    try {
        $mail = new PHPMailer(true);
        $mail->SMTPOptions = [
            'ssl' => [
                'verify_peer' => false,
                'verify_peer_name' => false,
                'allow_self_signed' => true,
            ],
        ];
        $mail->SMTPDebug = 0;
        $mail->isSMTP();
        $mail->Host = 'smtp.gmail.com';
        $mail->SMTPAuth = true;
        $mail->Username = $emailCredentials['sender_email'];
        $mail->Password = $emailCredentials['sender_app_password'];
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port = 587;
        $mail->CharSet = 'UTF-8';
        $mail->setFrom($emailCredentials['sender_email'], 'Inua Premium Services');
        $mail->addAddress($officerEmail, $officerName);
        $mail->isHTML(true);
        $mail->Subject = $subject;
        if (file_exists($logoPath)) $mail->addEmbeddedImage($logoPath, 'company_logo');
        $mail->Body = $body;
        $mail->AltBody = strip_tags(str_replace(['<br>', '<br/>', '<p>', '</p>'], "\n", $body));
        $mail->send();
        return "<div class='alert alert-success text-center'>Combined payment notification & record sent to " . htmlspecialchars($officerEmail) . "</div>";
    } catch (Exception $e) {
        return "<div class='alert alert-warning text-center'>Payment saved but failed sending combined notification to staff: " . htmlspecialchars($e->getMessage()) . "</div>";
    }
}

function sendClientPaymentSms($loan_id, $amount_paid, $payment_date, $conn) {
    $detailsStmt = $conn->prepare("SELECT b.mobile
                                   FROM loan_applications la
                                   INNER JOIN borrowers b ON la.borrower = b.id
                                   WHERE la.id = ?
                                   LIMIT 1");
    if (!$detailsStmt) {
        throw new RuntimeException('Unable to prepare client payment SMS details query: ' . $conn->error);
    }
    $detailsStmt->bind_param('i', $loan_id);
    if (!$detailsStmt->execute()) {
        $error = $detailsStmt->error;
        $detailsStmt->close();
        throw new RuntimeException('Unable to load client payment SMS details: ' . $error);
    }
    $client = $detailsStmt->get_result()->fetch_assoc();
    $detailsStmt->close();

    if (!$client || trim((string) ($client['mobile'] ?? '')) === '') {
        throw new RuntimeException('The borrower has no mobile phone number saved.');
    }

    $balanceStmt = $conn->prepare("SELECT
        COALESCE(SUM(GREATEST(COALESCE(amount, 0) - COALESCE(paid, 0), 0)), 0) AS outstanding_balance,
        COALESCE(SUM(CASE
            WHEN repayment_date <= ? THEN GREATEST(COALESCE(amount, 0) - COALESCE(paid, 0), 0)
            ELSE 0
        END), 0) AS due_balance,
        COALESCE(SUM(CASE
            WHEN repayment_date < CURDATE() THEN GREATEST(COALESCE(amount, 0) - COALESCE(paid, 0), 0)
            ELSE 0
        END), 0) AS overdue_balance
        FROM repayments
        WHERE loan_id = ?");
    if (!$balanceStmt) {
        throw new RuntimeException('Unable to prepare client payment balance query: ' . $conn->error);
    }
    $balanceStmt->bind_param('si', $payment_date, $loan_id);
    if (!$balanceStmt->execute()) {
        $error = $balanceStmt->error;
        $balanceStmt->close();
        throw new RuntimeException('Unable to calculate client payment balances: ' . $error);
    }
    $balances = $balanceStmt->get_result()->fetch_assoc() ?: [];
    $balanceStmt->close();

    $smsText = 'Confirmed, your loan repayment of KES ' . number_format($amount_paid, 2) . ' has been received. '
        . 'Remaining amount due as of ' . date('d/m/Y', strtotime($payment_date)) . ': KES ' . number_format((float) ($balances['due_balance'] ?? 0), 2) . '. '
        . 'Overdue amount: KES ' . number_format((float) ($balances['overdue_balance'] ?? 0), 2) . '. '
        . 'Outstanding loan balance: KES ' . number_format((float) ($balances['outstanding_balance'] ?? 0), 2) . '.';

    if (!function_exists('sendMessage')) {
        throw new RuntimeException('SMS sending is unavailable on this server.');
    }

    return sendMessage($client['mobile'], $smsText);
}

// Repayment functionality
if (isset($_POST['repay'])) {
    $loan_id = $_POST['loan_id'];
    $amount_paid = $_POST['amount_paid'];
    $payment_date = !empty($_POST['payment_date']) ? $_POST['payment_date'] : date('Y-m-d');
    $payment_date = date('Y-m-d', strtotime($payment_date));

    if (!$payment_date || $payment_date === '1970-01-01') {
        $payment_date = date('Y-m-d');
    }

    if ($amount_paid > 0) {
        $amount_paid = floatval($amount_paid); // Ensure proper numeric type
        $distributedAmount = 0.0;
        $message = distributeRepayment($loan_id, $amount_paid, $conn, $payment_date, $distributedAmount);

        if ($distributedAmount > 0) {
            $insertPayment = "INSERT INTO payment_date_records (loan_id, PaymentDate, Amount) VALUES (?, ?, ?)";
            $insert_stmt = $conn->prepare($insertPayment);
            if (!$insert_stmt) {
                $message .= "<div class='alert alert-danger text-center'>Error preparing payment record: " . htmlspecialchars($conn->error) . "</div>";
            } else {
                $insert_stmt->bind_param("isd", $loan_id, $payment_date, $distributedAmount);
                if (!$insert_stmt->execute()) {
                    $message .= "<div class='alert alert-danger text-center'>Error saving payment record: " . htmlspecialchars($insert_stmt->error) . "</div>";
                } else {
                    $message .= "<div class='alert alert-info text-center'>Payment record saved successfully.</div>";
                }
                $insert_stmt->close();
            }

            try {
                sendClientPaymentSms($loan_id, $distributedAmount, $payment_date, $conn);
                $message .= "<div class='alert alert-success text-center'>Payment confirmation SMS sent to the client.</div>";
            } catch (Throwable $exception) {
                error_log('Client payment SMS failed (' . get_class($exception) . ', code ' . $exception->getCode() . '): ' . $exception->getMessage());
                $message .= "<div class='alert alert-warning text-center'>Payment was recorded, but the client SMS could not be sent. " . htmlspecialchars($exception->getMessage(), ENT_QUOTES, 'UTF-8') . "</div>";
            }

            // Send a single combined email to the loan officer that includes
            // the payment-received notification + payslip-style payment record
            $message .= sendCombinedStaffNotification($loan_id, $distributedAmount, $conn);
            // Also send payment receipt to the client (borrower) formatted like payslip
            $message .= sendPaymentRecordToClient($loan_id, $distributedAmount, $conn);
        }
    } else {
        $message = "<div class='alert alert-warning text-center'>Please enter a valid amount.</div>";
    }
}

// Bulk repayment functionality
if (isset($_POST['bulk_repay'])) {
    $mobiles = $_POST['bulk_mobile'] ?? [];
    $amounts = $_POST['bulk_amount'] ?? [];
    $dates = $_POST['bulk_date'] ?? [];
    $bulk_messages = [];

    for ($i = 0; $i < count($mobiles); $i++) {
        $mobile = trim($mobiles[$i]);
        $amount = floatval($amounts[$i] ?? 0);
        $payment_date = !empty($dates[$i]) ? date('Y-m-d', strtotime($dates[$i])) : date('Y-m-d');

        if ($mobile === '' || $amount <= 0) {
            $bulk_messages[] = "<div class='alert alert-warning'>Skipped empty or invalid row.</div>";
            continue;
        }

        // Find borrower by mobile or unique number
        $stmtB = $conn->prepare("SELECT id FROM borrowers WHERE mobile = ? OR unique_number = ? LIMIT 1");
        $stmtB->bind_param("ss", $mobile, $mobile);
        $stmtB->execute();
        $resB = $stmtB->get_result()->fetch_assoc();

        if (!$resB) {
            $bulk_messages[] = "<div class='alert alert-warning'>No borrower found for: " . htmlspecialchars($mobile) . "</div>";
            continue;
        }

        $borrower_id = $resB['id'];

        // Find an approved loan for borrower with outstanding balance
        $stmtL = $conn->prepare(
            "SELECT la.id FROM loan_applications la INNER JOIN repayments r ON la.id = r.loan_id WHERE la.borrower = ? AND la.loan_status = 'approved' GROUP BY la.id HAVING SUM(r.amount - r.paid) > 0 ORDER BY MIN(r.repayment_date) ASC LIMIT 1"
        );
        $stmtL->bind_param("i", $borrower_id);
        $stmtL->execute();
        $resL = $stmtL->get_result()->fetch_assoc();

        if (!$resL) {
            $bulk_messages[] = "<div class='alert alert-warning'>No outstanding approved loan for borrower: " . htmlspecialchars($mobile) . "</div>";
            continue;
        }

        $loan_id = $resL['id'];

        // Apply the repayment distribution
        $amount = floatval($amount); // Ensure proper numeric type
        $distributedAmount = 0.0;
        $msg = distributeRepayment($loan_id, $amount, $conn, $payment_date, $distributedAmount);
        $bulk_messages[] = $msg;
        if ($distributedAmount > 0) {
            try {
                sendClientPaymentSms($loan_id, $distributedAmount, $payment_date, $conn);
                $bulk_messages[] = "<div class='alert alert-success'>Payment confirmation SMS sent to " . htmlspecialchars($mobile) . ".</div>";
            } catch (Throwable $exception) {
                error_log('Bulk client payment SMS failed (' . get_class($exception) . ', code ' . $exception->getCode() . '): ' . $exception->getMessage());
                $bulk_messages[] = "<div class='alert alert-warning'>Payment was recorded for " . htmlspecialchars($mobile) . ", but SMS could not be sent: " . htmlspecialchars($exception->getMessage(), ENT_QUOTES, 'UTF-8') . "</div>";
            }
        }

        // Record payment date entry
        $ins = $conn->prepare("INSERT INTO payment_date_records (loan_id, PaymentDate, Amount) VALUES (?, ?, ?)");
        if (!$ins) {
            $bulk_messages[] = "<div class='alert alert-danger'>Error preparing payment record for " . htmlspecialchars($mobile) . ": " . htmlspecialchars($conn->error) . "</div>";
        } else {
            $ins->bind_param("isd", $loan_id, $payment_date, $amount);
            if (!$ins->execute()) {
                $bulk_messages[] = "<div class='alert alert-danger'>Error saving payment record for " . htmlspecialchars($mobile) . ": " . htmlspecialchars($ins->error) . "</div>";
            } else {
                $bulk_messages[] = "<div class='alert alert-info'>Payment record saved for " . htmlspecialchars($mobile) . ".</div>";
            }
            $ins->close();
        }

        // Send combined notification+record to loan officer
        $bulk_messages[] = sendCombinedStaffNotification($loan_id, $amount, $conn);
        // Also send client receipt email
        $bulk_messages[] = sendPaymentRecordToClient($loan_id, $amount, $conn);
    }

    $message = implode('', $bulk_messages);
}

// Function to distribute repayment
function distributeRepayment($loan_id, $amount_paid, $conn, $payment_date, &$distributedAmount = null) {
    $distributedAmount = 0.0;
    $sql = "SELECT * FROM repayments WHERE loan_id = ? AND COALESCE(paid, 0) < amount ORDER BY repayment_date ASC";
    
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        return "<div class='alert alert-danger text-center'>Error preparing repayment query: " . htmlspecialchars($conn->error) . "</div>";
    }
    
    $stmt->bind_param("i", $loan_id);
    if (!$stmt->execute()) {
        $stmt->close();
        return "<div class='alert alert-danger text-center'>Error executing repayment query: " . htmlspecialchars($stmt->error) . "</div>";
    }
    
    $result = $stmt->get_result();
    $total_distributed = 0;

    // Fetch borrower name for a friendlier success message
    $borrowerName = '';
    $bstmt = $conn->prepare("SELECT b.full_name FROM loan_applications la JOIN borrowers b ON la.borrower = b.id WHERE la.id = ? LIMIT 1");
    if ($bstmt) {
        $bstmt->bind_param('i', $loan_id);
        $bstmt->execute();
        $brow = $bstmt->get_result()->fetch_assoc();
        if ($brow && !empty($brow['full_name'])) {
            $borrowerName = $brow['full_name'];
        }
        $bstmt->close();
    }

    while ($row = $result->fetch_assoc()) {
        $installment_id = $row['id'];
        $remaining_due = $row['amount'] - $row['paid'];

        if ($amount_paid <= 0) {
            break;
        }

        if ($amount_paid >= $remaining_due) {
            $new_amount_paid = $row['amount']; // Full payment
            $applied_amount = $remaining_due;
            $amount_paid -= $remaining_due;
        } else {
            $new_amount_paid = $row['paid'] + $amount_paid;
            $applied_amount = $amount_paid;
            $amount_paid = 0;
        }

        // Update the installment with the new paid amount
        $update_sql = "UPDATE repayments SET paid = ?, repaid_date = ? WHERE id = ?";
        $update_stmt = $conn->prepare($update_sql);
        if ($update_stmt) {
            $update_stmt->bind_param("dsi", $new_amount_paid, $payment_date, $installment_id);
            $updated = $update_stmt->execute();
            $update_stmt->close();
            if ($updated) {
                $total_distributed += $applied_amount;
            }
        }
    }
    
    $stmt->close();
    $distributedAmount = $total_distributed;

    // Fetch the updated outstanding loan balance
    $outstanding_sql = "SELECT SUM(amount - COALESCE(paid, 0)) AS outstanding_balance FROM repayments WHERE loan_id = ?";
    $outstanding_stmt = $conn->prepare($outstanding_sql);
    if (!$outstanding_stmt) {
        return "<div class='alert alert-danger text-center'>Error preparing balance query: " . htmlspecialchars($conn->error) . "</div>";
    }
    
    $outstanding_stmt->bind_param("i", $loan_id);
    if (!$outstanding_stmt->execute()) {
        $outstanding_stmt->close();
        return "<div class='alert alert-danger text-center'>Error executing balance query: " . htmlspecialchars($outstanding_stmt->error) . "</div>";
    }
    
    $outstanding_balance = $outstanding_stmt->get_result()->fetch_assoc()['outstanding_balance'] ?? 0;
    $outstanding_stmt->close();

    if ($total_distributed > 0) {
        $clientLabel = $borrowerName !== '' ? htmlspecialchars($borrowerName) : 'Client';
        return "<div class='alert alert-success text-center'>" .
                    htmlspecialchars($clientLabel) . " has successfully paid KES: " . number_format($total_distributed, 2) . ".<br>" .
                    "Outstanding Loan Balance: " . number_format($outstanding_balance, 2) . " KES." .
                "</div>";
    } else {
        return "<div class='alert alert-warning text-center'>No repayments were necessary for this loan.</div>";
    }
}

function getLoanNotificationDetails($loan_id, $conn) {
    $sql = "SELECT b.full_name AS borrower_name, b.loan_officer AS officer_email, COALESCE(u.name, '') AS loan_officer_name, la.id AS loan_id
            FROM loan_applications la
            JOIN borrowers b ON la.borrower = b.id
            LEFT JOIN users u ON b.loan_officer = u.email
            WHERE la.id = ? LIMIT 1";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("i", $loan_id);
    $stmt->execute();
    return $stmt->get_result()->fetch_assoc();
}

function getLoanTermsForEmail($loan_id, $conn) {
    $sql = "SELECT 
        lp.name AS loan_product_name,
        la.loan_product,
        la.principal,
        la.total_amount,
        la.repayment_cycle,
        la.number_of_repayments,
        la.loan_release_date,
        la.loan_duration,
        la.loan_duration_unit,
        la.loan_status
    FROM loan_applications la
    LEFT JOIN loan_products lp ON la.loan_product = lp.id
    WHERE la.id = ?";

    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        return [];
    }

    $stmt->bind_param('i', $loan_id);
    if (!$stmt->execute()) {
        $stmt->close();
        return [];
    }

    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row) {
        return [];
    }

    $loanReleaseDate = $row['loan_release_date'] ?? null;
    $loanDuration = isset($row['loan_duration']) ? (int) $row['loan_duration'] : 0;
    $loanDurationUnit = normalizeDurationUnit($row['loan_duration_unit'] ?? 'months');
    $repaymentCycle = $row['repayment_cycle'] ?? 'once';
    
    // First, try to get the maturity date from the actual repayments table (last repayment date)
    $maturityStmt = $conn->prepare("SELECT MAX(repayment_date) AS projected_maturity_date FROM repayments WHERE loan_id = ?");
    $maturityStmt->bind_param('i', $loan_id);
    $maturityStmt->execute();
    $maturityResult = $maturityStmt->get_result()->fetch_assoc();
    $maturityStmt->close();
    
    $projectedMaturityDate = null;
    if (!empty($maturityResult['projected_maturity_date'])) {
        $projectedMaturityDate = $maturityResult['projected_maturity_date'];
    } else {
        // Fall back to calculating from schedule if no repayments exist
        $calcMaturityDate = getProjectedMaturityDate($loanReleaseDate, $loanDuration, $loanDurationUnit, $repaymentCycle);
        $projectedMaturityDate = $calcMaturityDate ? $calcMaturityDate->format('Y-m-d') : null;
        
        // Further fallback to duration-based calculation
        if (!$projectedMaturityDate) {
            $fallbackMaturityDate = getMaturityDate($loanReleaseDate, $loanDuration, $loanDurationUnit);
            $projectedMaturityDate = $fallbackMaturityDate ? $fallbackMaturityDate->format('Y-m-d') : null;
        }
    }

    $row['loan_duration_unit'] = $loanDurationUnit;
    $row['projected_maturity_date'] = $projectedMaturityDate;

    return $row;
}

function getLoanBalanceSummary($loan_id, $conn) {
    $sql = "SELECT 
                COALESCE(SUM(amount - COALESCE(paid, 0)), 0) AS outstanding_balance,
                COALESCE(SUM(CASE WHEN repayment_date < CURDATE() THEN GREATEST(amount - COALESCE(paid, 0), 0) ELSE 0 END), 0) AS overdue_balance
            FROM repayments
            WHERE loan_id = ?";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("i", $loan_id);
    $stmt->execute();
    return $stmt->get_result()->fetch_assoc();
}

function getLoanOfficerMetric($conn, $sql, $officerId, $column) {
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare loan officer portfolio metric query: ' . $conn->error);
    }

    $stmt->bind_param('i', $officerId);
    if (!$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();
        throw new RuntimeException('Unable to load loan officer portfolio metric: ' . $error);
    }

    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row[$column] ?? 0;
}

function getLoanOfficerPortfolioMetrics($officerEmail, $conn) {
    $officerEmail = trim((string) $officerEmail);
    if ($officerEmail === '') {
        return [
            'total_disbursed_principal' => 0.0,
            'loan_book' => 0.0,
            'performing_book' => 0.0,
            'overdue_balance' => 0.0,
            'par' => 0.0,
            'total_clients' => 0,
            'clients_in_arrears' => 0,
            'total_dues' => 0.0,
        ];
    }

    $officerStmt = $conn->prepare("SELECT id FROM users WHERE email = ? AND role_id = '2' LIMIT 1");
    if (!$officerStmt) {
        throw new RuntimeException('Unable to prepare loan officer lookup: ' . $conn->error);
    }
    $officerStmt->bind_param('s', $officerEmail);
    if (!$officerStmt->execute()) {
        $error = $officerStmt->error;
        $officerStmt->close();
        throw new RuntimeException('Unable to load loan officer: ' . $error);
    }
    $officerRow = $officerStmt->get_result()->fetch_assoc();
    $officerStmt->close();
    if (!$officerRow) {
        throw new RuntimeException('No loan officer was found for portfolio email ' . $officerEmail);
    }
    $officerId = (int) $officerRow['id'];

    $loanTotals = $conn->prepare("SELECT
            CEIL(COALESCE(SUM(loan_applications.principal), 0)) AS total_principal
        FROM loan_applications
        LEFT JOIN borrowers ON loan_applications.borrower = borrowers.id
        LEFT JOIN users ON borrowers.loan_officer = users.email
        WHERE loan_applications.loan_status = 'approved' AND users.id = ?");
    if (!$loanTotals) {
        throw new RuntimeException('Unable to prepare loan officer loan totals query: ' . $conn->error);
    }
    $loanTotals->bind_param('i', $officerId);
    if (!$loanTotals->execute()) {
        $error = $loanTotals->error;
        $loanTotals->close();
        throw new RuntimeException('Unable to load loan officer loan totals: ' . $error);
    }
    $loanTotalsRow = $loanTotals->get_result()->fetch_assoc();
    $loanTotals->close();

    $portfolioBalancesStmt = $conn->prepare("SELECT
            COALESCE(SUM(GREATEST(
                loan_applications.total_amount
                - COALESCE(repayment_totals.total_paid, 0)
                - COALESCE(penalty_totals.total_penalty, 0),
                0
            )), 0) AS total_outstanding_loan_balance,
            COALESCE(SUM(GREATEST(
                COALESCE(repayment_totals.overdue_amount, 0)
                - COALESCE(penalty_totals.total_penalty, 0),
                0
            )), 0) AS total_arrears
        FROM loan_applications
        LEFT JOIN borrowers ON loan_applications.borrower = borrowers.id
        LEFT JOIN users ON borrowers.loan_officer = users.email
        LEFT JOIN (
            SELECT
                loan_id,
                SUM(paid) AS total_paid,
                SUM(CASE
                    WHEN repayment_date < CURDATE()
                    THEN GREATEST(COALESCE(amount, 0) - COALESCE(paid, 0), 0)
                    ELSE 0
                END) AS overdue_amount
            FROM repayments
            GROUP BY loan_id
        ) repayment_totals ON repayment_totals.loan_id = loan_applications.id
        LEFT JOIN (
            SELECT loan_id, SUM(amount) AS total_penalty
            FROM penalty_actions
            GROUP BY loan_id
        ) penalty_totals ON penalty_totals.loan_id = loan_applications.id
        WHERE loan_applications.loan_status = 'approved' AND users.id = ?");
    if (!$portfolioBalancesStmt) {
        throw new RuntimeException('Unable to prepare loan officer portfolio balance query: ' . $conn->error);
    }
    $portfolioBalancesStmt->bind_param('i', $officerId);
    if (!$portfolioBalancesStmt->execute()) {
        $error = $portfolioBalancesStmt->error;
        $portfolioBalancesStmt->close();
        throw new RuntimeException('Unable to load loan officer portfolio balances: ' . $error);
    }
    $portfolioBalances = $portfolioBalancesStmt->get_result()->fetch_assoc();
    $portfolioBalancesStmt->close();

    $overdueSummary = getOverdueRepaymentSummary($conn, ['officer_id' => $officerId]);
    $overdueBalance = (float) ($portfolioBalances['total_arrears'] ?? 0);
    $totalClients = (int) getLoanOfficerMetric(
        $conn,
        "SELECT COUNT(*) AS total_clients
         FROM (
             SELECT borrowers.id
             FROM borrowers
             LEFT JOIN loan_applications ON borrowers.id = loan_applications.borrower
             LEFT JOIN repayments ON loan_applications.id = repayments.loan_id
             LEFT JOIN users ON borrowers.loan_officer = users.email
             WHERE loan_applications.loan_status = 'approved' AND users.id = ?
             GROUP BY borrowers.id
             HAVING SUM(COALESCE(repayments.amount - repayments.paid, 0))
                 - COALESCE((SELECT SUM(pa.amount)
                             FROM penalty_actions pa
                             INNER JOIN loan_applications pla ON pla.id = pa.loan_id
                             WHERE pla.borrower = borrowers.id), 0) > 0
         ) AS clients_with_balance",
        $officerId,
        'total_clients'
    );
    $totalOutstandingLoanBalance = (float) ($portfolioBalances['total_outstanding_loan_balance'] ?? 0);
    $performingBook = max(0, $totalOutstandingLoanBalance - $overdueBalance);
    $loanBook = $performingBook + $overdueBalance;

    return [
        'total_disbursed_principal' => (float) ($loanTotalsRow['total_principal'] ?? 0),
        'loan_book' => $loanBook,
        'performing_book' => $performingBook,
        'overdue_balance' => $overdueBalance,
        'par' => $loanBook > 0 ? ($overdueBalance / $loanBook) * 100 : 0,
        'total_clients' => $totalClients,
        'clients_in_arrears' => (int) $overdueSummary['total_overdue_count'],
        'total_dues' => getLoanOfficerTodayDues($officerEmail, $conn),
    ];
}

function getLoanOfficerTodayDues($officerEmail, $conn) {
    $sql = "SELECT CEIL(SUM(r.amount - r.paid - COALESCE(
                (SELECT SUM(pa.amount) FROM penalty_actions pa WHERE pa.loan_id = la.id), 0
            ))) AS total_dues_today
            FROM repayments r
            INNER JOIN loan_applications la ON r.loan_id = la.id
            LEFT JOIN borrowers b ON la.borrower = b.id
            LEFT JOIN users u ON b.loan_officer = u.email
            WHERE r.repayment_date = CURDATE()
                AND la.loan_status = 'approved'
                AND (r.amount - r.paid - COALESCE(
                    (SELECT SUM(pa.amount) FROM penalty_actions pa WHERE pa.loan_id = la.id), 0
                )) > 0
                AND u.email = ?";
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare loan officer due loans query: ' . $conn->error);
    }
    $stmt->bind_param('s', $officerEmail);
    if (!$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();
        throw new RuntimeException('Unable to load loan officer due loans: ' . $error);
    }
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return (float) ($row['total_dues_today'] ?? 0);
}

function renderLoanOfficerPortfolioFooter($metrics) {
    $amount = function ($value) {
        return number_format(ceil((float) $value));
    };

    return '<div style="margin-top:12px;padding:10px 12px;background:#f0f4f8;border:1px solid #e2e8f0;border-radius:8px;font-size:13px;line-height:1.7;color:#475569;">'
        . 'LB: KES ' . $amount($metrics['loan_book'] ?? 0) . ' | '
        . 'Total Arrears: KES ' . $amount($metrics['overdue_balance'] ?? 0) . ' | '
        . 'PAR: ' . number_format((float) ($metrics['par'] ?? 0), 2) . '% | '
        . 'Total Clients: ' . (int) ($metrics['total_clients'] ?? 0) . ' | '
        . 'Clients in Arrears: ' . (int) ($metrics['clients_in_arrears'] ?? 0) . ' | '
        . 'Due Loans: KES ' . $amount($metrics['total_dues'] ?? 0)
        . '</div>';
}

function getCurrentMonthInterestTotal($conn) {
    $periodStart = date('Y-m-01');
    $periodEnd = date('Y-m-01', strtotime('first day of next month'));
    $sql = "SELECT COALESCE(SUM(GREATEST(0, l.total_amount - l.principal)), 0) AS total_interest
            FROM loan_applications l
            INNER JOIN borrowers b ON l.borrower = b.id
            LEFT JOIN users u ON b.loan_officer = u.email
            LEFT JOIN areas a ON u.area = a.area_id
            WHERE (
                l.loan_status IN ('approved', 'rolled_over')
                OR LOWER(TRIM(COALESCE(l.loan_status, ''))) LIKE '%roll%'
            )
            AND l.loan_release_date >= ?
            AND l.loan_release_date < ?";
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare the current-month interest query: ' . $conn->error);
    }

    $stmt->bind_param('ss', $periodStart, $periodEnd);
    if (!$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();
        throw new RuntimeException('Unable to calculate current-month interest: ' . $error);
    }

    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return (float) ($row['total_interest'] ?? 0);
}

function sendPaymentNotificationEmail($loan_id, $amount_paid, $conn) {
    $details = getLoanNotificationDetails($loan_id, $conn);
    if (!$details) {
        return "<div class='alert alert-warning text-center'>Payment saved but loan details were not found for notification.</div>";
    }

    $officerEmail = trim($details['officer_email'] ?? '');
    $senderEmail = getConfiguredSenderEmail();
    if (empty($officerEmail) || !filter_var($officerEmail, FILTER_VALIDATE_EMAIL)) {
        $officerEmail = $senderEmail;
    }

    if (empty($officerEmail) || !filter_var($officerEmail, FILTER_VALIDATE_EMAIL)) {
        return "<div class='alert alert-warning text-center'>Payment saved but no valid loan officer email exists for notification.</div>";
    }

    $recipient_email = $officerEmail;

    $loanSummary = getLoanBalanceSummary($loan_id, $conn);
    $outstandingBalance = $loanSummary['outstanding_balance'] ?? 0;
    $overdueBalance = $loanSummary['overdue_balance'] ?? 0;
    $loanStatus = $outstandingBalance <= 0 ? 'Loan fully cleared.' : 'Loan still has an outstanding balance.';
    $arrearsStatus = $overdueBalance <= 0 ? 'No overdue balance remains.' : 'Overdue balance remaining: KSH ' . number_format($overdueBalance, 2) . '.';
    $officerDisplay = !empty($details['loan_officer_name']) ? $details['loan_officer_name'] : $officerEmail;

    try {
        $portfolioMetrics = getLoanOfficerPortfolioMetrics(trim($details['officer_email'] ?? ''), $conn);
    } catch (RuntimeException $e) {
        return "<div class='alert alert-warning text-center'>Payment saved but the officer notification was not sent because portfolio figures could not be calculated: " . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . "</div>";
    }
    $totalDisbursedPrincipal = number_format(ceil($portfolioMetrics['total_disbursed_principal'] ?? 0));
    $totalLoanBook = number_format(ceil($portfolioMetrics['loan_book'] ?? 0));
    $performingBook = number_format(ceil($portfolioMetrics['performing_book'] ?? 0));
    $totalArrears = number_format(ceil($portfolioMetrics['overdue_balance'] ?? 0));
    $totalClients = intval($portfolioMetrics['total_clients'] ?? 0);
    $clientsInArrears = intval($portfolioMetrics['clients_in_arrears'] ?? 0);
    $todayDues = number_format(ceil($portfolioMetrics['total_dues'] ?? 0));
    $parPercentage = number_format($portfolioMetrics['par'] ?? 0, 2);

        $subject = 'Payment Received for ' . $details['borrower_name'];
        $recipient_email = $officerEmail;
        $greetName = !empty($officerDisplay) ? $officerDisplay : 'Team';
        $body = '<p>Dear ' . htmlspecialchars($greetName) . ',</p>'
              . '<p>The client <strong>' . htmlspecialchars($details['borrower_name']) . '</strong> has paid <strong>KSH ' . number_format($amount_paid, 2) . '</strong>.</p>'
              . '<p><strong>Outstanding balance:</strong> KSH ' . number_format($outstandingBalance, 2) . '</p>'
              . '<p><strong>Arrears status:</strong> ' . $arrearsStatus . '</p>'
              . '<hr />'
              . '<p><strong>Total disbursed loans:</strong> KSH ' . $totalDisbursedPrincipal . '</p>'
              . '<p><strong>Total loan book:</strong> KSH ' . $totalLoanBook . '</p>'
              . '<p><strong>Performing book:</strong> KSH ' . $performingBook . '</p>'
              . '<p><strong>Total arrears (overdue):</strong> KSH ' . $totalArrears . '</p>'
              . '<p><strong>Total clients:</strong> ' . $totalClients . '</p>'
              . '<p><strong>Clients in arrears:</strong> ' . $clientsInArrears . '</p>'
              . '<p><strong>Total dues (today):</strong> KSH ' . $todayDues . '</p>'
              . '<p><strong>Portfolio at Risk (PAR):</strong> ' . $parPercentage . '%</p>'
              . '<p>Thank you,<br>' . htmlspecialchars($officerDisplay) . (!empty($officerEmail) ? '<br>' . htmlspecialchars($officerEmail) : '') . '</p>';

        $emailCredentials = getEmailAccount();
        if (!$emailCredentials || empty($emailCredentials['sender_email']) || empty($emailCredentials['sender_app_password'])) {
            return "<div class='alert alert-warning text-center'>Payment saved but notification email was not sent because email settings are not configured. Please configure sender email and app password in the email settings page.</div>";
        }

        try {
            ignore_user_abort(true);
            set_time_limit(130);

            $mail = new PHPMailer(true);
            $mail->Timeout = 120;
            $mail->SMTPOptions = [
                'ssl' => [
                    'verify_peer' => false,
                    'verify_peer_name' => false,
                    'allow_self_signed' => true,
                ],
            ];
            $mail->SMTPDebug = 0;
            $mail->isSMTP();
            $mail->Host = 'smtp.gmail.com';
            $mail->Port = 587;
            $mail->SMTPSecure = 'tls';
            $mail->SMTPAuth = true;
            $mail->Username = $emailCredentials['sender_email'];
            $mail->Password = $emailCredentials['sender_app_password'];
            $mail->CharSet = 'UTF-8';
            $mail->setFrom($emailCredentials['sender_email'], 'Inua Premium Services');
            $mail->addAddress($recipient_email);
            $mail->isHTML(true);
            $mail->Subject = $subject;
            $mail->Body = $body;
            $mail->AltBody = strip_tags($body);
            $mail->send();

            return "<div class='alert alert-success text-center'>Payment notification sent to " . htmlspecialchars($recipient_email) . ".</div>";
        } catch (Exception $e) {
            $errorInfo = isset($mail) ? $mail->ErrorInfo : $e->getMessage();
            return "<div class='alert alert-warning text-center'>Payment saved successfully. Notification email failed or timed out: " . htmlspecialchars($errorInfo) . "</div>";
        }
}

function sendPaymentRecordToClient($loan_id, $amount_paid, $conn) {
    // Get borrower contact and loan details
    $sql = "SELECT b.full_name AS borrower_name, COALESCE(b.email, '') AS borrower_email, b.mobile AS borrower_mobile, la.loan_product, la.id AS loan_id
            FROM loan_applications la
            JOIN borrowers b ON la.borrower = b.id
            WHERE la.id = ? LIMIT 1";
    $stmt = $conn->prepare($sql);
    if (!$stmt) return "";
    $stmt->bind_param('i', $loan_id);
    $stmt->execute();
    $details = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $borrowerEmail = trim($details['borrower_email'] ?? '');
    if (empty($borrowerEmail) || !filter_var($borrowerEmail, FILTER_VALIDATE_EMAIL)) {
        // No valid borrower email to send to — return informative warning
        return "<div class='alert alert-warning text-center'>Payment saved but borrower has no valid email; receipt not sent to client.</div>";
    }

    $borrowerName = $details['borrower_name'] ?? 'Client';

    // Fetch updated loan balances
    $summary = getLoanBalanceSummary($loan_id, $conn);
    $outstanding = number_format($summary['outstanding_balance'] ?? 0, 2);
    $overdue = number_format($summary['overdue_balance'] ?? 0, 2);

    // Fetch loan terms (best-effort)
    $loanTerms = getLoanTermsForEmail($loan_id, $conn);

    // Optional: fetch recent payment records for this loan
    $payments = [];
    $ps = $conn->prepare("SELECT id, PaymentDate, Amount FROM payment_date_records WHERE loan_id = ? ORDER BY PaymentDate ASC, id ASC");
    if ($ps) {
        $ps->bind_param('i', $loan_id);
        $ps->execute();
        $payments = $ps->get_result()->fetch_all(MYSQLI_ASSOC);
        $ps->close();
    }

    $emailCredentials = getEmailAccount();
    if (!$emailCredentials || empty($emailCredentials['sender_email']) || empty($emailCredentials['sender_app_password'])) {
        return "";
    }

    $logoPath = __DIR__ . '/../assets/img/logo.png';

    // Build HTML body similar to payslip in view_payroll.php
    $body = '<html><body style="margin:0;padding:0;font-family:Inter,Arial,sans-serif;background:#eaf5ff;color:#0f172a;">';
    $body .= '<table width="100%" cellpadding="0" cellspacing="0" style="background:#eaf5ff;padding:24px;">';
    $body .= '<tr><td align="center">';
    $body .= '<table width="600" cellpadding="0" cellspacing="0" style="background:#ffffff;border-radius:24px;overflow:hidden;box-shadow:0 28px 80px rgba(14,88,161,0.15);border:1px solid #dbeafe;">';
    $body .= '<tr><td style="padding:28px 32px;background:#0ea5e9;color:#ffffff;text-align:center;">';
    if (file_exists($logoPath)) {
        $body .= '<img src="cid:company_logo" alt="Company Logo" width="96" style="display:block;margin:0 auto 18px;">';
    }
    $body .= '<h1 style="margin:0;font-size:28px;font-weight:700;letter-spacing:-0.04em;">Inua Premium Services</h1>';
    $body .= '<p style="margin:10px 0 0;font-size:15px;color:#dbeafe;">Payment Receipt</p>';
    $body .= '</td></tr>';
    $body .= '<tr><td style="padding:0 32px 16px;">';
    $body .= '<p style="margin:0;font-size:14px;color:#475569;">Dear ' . htmlspecialchars($borrowerName) . ',</p>';
    $body .= '<p style="margin:8px 0 0;font-size:14px;color:#475569;">This email confirms receipt of your payment.</p>';
    $body .= '</td></tr>';
    $body .= '<tr><td style="padding:28px 32px 16px;">';
    $body .= '<table width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;">';
    $body .= '<tr><td style="padding:8px 0;font-size:14px;color:#111827;"><strong>Loan ID:</strong> ' . htmlspecialchars($loan_id) . '</td><td style="padding:8px 0;font-size:14px;color:#111827;text-align:right;"><strong>Amount Paid:</strong> KES ' . number_format((float)$amount_paid, 2) . '</td></tr>';
    $body .= '<tr><td style="padding:8px 0;font-size:14px;color:#111827;"><strong>Outstanding Balance:</strong> KES ' . $outstanding . '</td><td style="padding:8px 0;font-size:14px;color:#111827;text-align:right;"><strong>Overdue:</strong> KES ' . $overdue . '</td></tr>';
    $body .= '</table>';

    // Loan terms section
    if (!empty($loanTerms)) {
        $prod = htmlspecialchars($loanTerms['loan_product_name'] ?? $loanTerms['loan_product'] ?? '');
        $principal = isset($loanTerms['principal']) ? number_format((float)$loanTerms['principal'], 2) : '';
        $totalAmt = isset($loanTerms['total_amount']) ? number_format((float)$loanTerms['total_amount'], 2) : '';
        $numRepay = isset($loanTerms['number_of_repayments']) ? intval($loanTerms['number_of_repayments']) : 0;
        $duration = isset($loanTerms['loan_duration']) ? intval($loanTerms['loan_duration']) : 0;
        $durationUnit = $loanTerms['loan_duration_unit'] ?? '';
        $release = !empty($loanTerms['loan_release_date']) ? htmlspecialchars(date('d/m/Y', strtotime($loanTerms['loan_release_date']))) : '';
        $maturity = !empty($loanTerms['projected_maturity_date']) ? htmlspecialchars(date('d/m/Y', strtotime($loanTerms['projected_maturity_date']))) : '';
        $status = htmlspecialchars($loanTerms['loan_status'] ?? '');
        $durationDisplay = formatLoanDurationDisplay($duration, $durationUnit);

        // Calculate total paid from actual payment records
        $totalPaidAmount = 0;
        foreach ($payments as $p) {
            $totalPaidAmount += (float)$p['Amount'];
        }
        $totalPaid = $totalPaidAmount > 0 ? number_format($totalPaidAmount, 2) : '';
        $totalBalance = number_format(max(0, (float)($loanTerms['total_amount'] ?? 0) - $totalPaidAmount), 2);
        $installmentAmount = ($numRepay > 0) ? number_format((float)($loanTerms['total_amount'] ?? 0) / $numRepay, 2) : '';

        $officerInfo = getLoanNotificationDetails($loan_id, $conn);
        $officerEmail = trim($officerInfo['officer_email'] ?? '');
        $portfolioMetrics = getLoanOfficerPortfolioMetrics($officerEmail, $conn);
        $lb = number_format($portfolioMetrics['loan_book'] ?? 0, 2);
        $par = number_format($portfolioMetrics['par'] ?? 0, 2);
        $noc = intval($portfolioMetrics['total_clients'] ?? 0);
        $nocA = intval($portfolioMetrics['clients_in_arrears'] ?? 0);

        $body .= '<div style="margin-top:18px;">';
        $body .= '<h4 style="margin:0 0 8px;font-size:16px;color:#0f172a;">Loan Terms</h4>';
        $body .= '<table width="100%" cellpadding="6" cellspacing="0" style="border-collapse:collapse;border:1px solid #e5e7eb;border-radius:8px;">';
        $body .= '<tr style="background:#f8fafc;color:#0f172a;font-weight:700;"><td><strong>Product</strong></td><td align="right"><strong>' . $prod . '</strong></td></tr>';
        if ($principal) {
            $body .= '<tr><td>Principal Amount</td><td align="right">KES ' . $principal . '</td></tr>';
        }
        $body .= '<tr><td>Total Amount</td><td align="right">KES ' . $totalAmt . '</td></tr>';
        if ($installmentAmount) {
            $body .= '<tr><td>Installment Amount</td><td align="right">KES ' . $installmentAmount . '</td></tr>';
        }
        if ($totalPaid) {
            $body .= '<tr><td>Total Paid</td><td align="right">KES ' . $totalPaid . '</td></tr>';
        }
        $body .= '<tr><td>Total Balance</td><td align="right">KES ' . $totalBalance . '</td></tr>';
        if ($status) {
            $statusDisplay = ucfirst($status);
            $body .= '<tr><td>Status</td><td align="right"><strong>' . $statusDisplay . '</strong></td></tr>';
        }
        $body .= '</table></div>';

        $summaryBlock = [];
        if ($release) {
            $summaryBlock[] = '<p style="margin:0 0 6px;font-size:14px;color:#0f172a;"><strong>Release Date:</strong> ' . $release . '</p>';
        }
        if ($maturity) {
            $summaryBlock[] = '<p style="margin:0;font-size:14px;color:#0f172a;"><strong>Maturity Date:</strong> ' . $maturity . '</p>';
        }

        if (!empty($summaryBlock)) {
            $body .= '<div style="margin-top:18px;padding:12px 14px;border:1px solid #e5e7eb;border-radius:8px;background:#f8fafc;">';
            $body .= implode('', $summaryBlock);
            $body .= '</div>';
        }

        $body .= '<div style="margin-top:12px;padding:8px 10px;background:#f0f4f8;border:1px solid #e2e8f0;border-radius:8px;font-style:italic;font-size:13px;color:#475569;">LB: KES ' . $lb . ' | PAR: ' . $par . '% | NoC: ' . $noc . ' | NoC-A: ' . $nocA . '</div>';
    }

    if (!empty($payments)) {
        $body .= '<div style="margin-top:18px;">';
        $body .= '<h4 style="margin:0 0 8px;font-size:16px;color:#0f172a;">Recent Payments</h4>';
        $body .= '<table width="100%" cellpadding="6" cellspacing="0" style="border-collapse:collapse;border:1px solid #e5e7eb;border-radius:8px;">';
        $body .= '<tr style="background:#f1f5f9;color:#0f172a;font-weight:700;"><th align="left">Date</th><th align="right">Amount (KES)</th></tr>';
        foreach ($payments as $p) {
            $d = htmlspecialchars(date('d/m/Y', strtotime($p['PaymentDate'])));
            $a = number_format((float)$p['Amount'], 2);
            $body .= '<tr><td>' . $d . '</td><td align="right">' . $a . '</td></tr>';
        }
        $body .= '</table>';
        $body .= '</div>';
    }

    if (empty($footerMetricsAppended)) {
        $body .= '<div style="margin-top:12px;padding:8px 10px;background:#f0f4f8;border:1px solid #e2e8f0;border-radius:8px;font-style:italic;font-size:13px;color:#475569;">LB: KES ' . $lb . ' | PAR: ' . $par . '% | NoC: ' . $noc . ' | NoC-A: ' . $nocA . '</div>';
        $footerMetricsAppended = true;
    }
    $body .= '</td></tr></table></td></tr></table></body></html>';

    // Send email
    try {
        $mail = new PHPMailer(true);
        $mail->SMTPOptions = [
            'ssl' => [
                'verify_peer' => false,
                'verify_peer_name' => false,
                'allow_self_signed' => true,
            ],
        ];
        $mail->SMTPDebug = 0;
        $mail->isSMTP();
        $mail->Host = 'smtp.gmail.com';
        $mail->SMTPAuth = true;
        $mail->Username = $emailCredentials['sender_email'];
        $mail->Password = $emailCredentials['sender_app_password'];
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port = 587;
        $mail->CharSet = 'UTF-8';
        $mail->setFrom($emailCredentials['sender_email'], 'Inua Premium Services');
        $mail->addAddress($borrowerEmail, $borrowerName);
        $mail->isHTML(true);
        $mail->Subject = 'Payment Receipt - Inua Premium Services';
        if (file_exists($logoPath)) {
            $mail->addEmbeddedImage($logoPath, 'company_logo');
        }
        $mail->Body = $body;
        $mail->AltBody = strip_tags(str_replace(['<br>', '<br/>', '<p>', '</p>'], "\n", $body));
        $mail->send();
        return "<div class='alert alert-success text-center'>Payment receipt sent to client: " . htmlspecialchars($borrowerEmail) . "</div>";
    } catch (Exception $e) {
        return "<div class='alert alert-warning text-center'>Payment saved but failed sending receipt to client: " . htmlspecialchars($e->getMessage()) . "</div>";
    }
}

function sendPaymentRecordToStaff($loan_id, $amount_paid, $conn) {
    $details = getLoanNotificationDetails($loan_id, $conn);
    if (!$details) return "<div class='alert alert-warning text-center'>Payment saved but staff details not found for sending payment record.</div>";

    $officerEmail = trim($details['officer_email'] ?? '');
    $officerName = !empty($details['loan_officer_name']) ? $details['loan_officer_name'] : $officerEmail;
    $senderEmail = getConfiguredSenderEmail();
    if (empty($officerEmail) || !filter_var($officerEmail, FILTER_VALIDATE_EMAIL)) {
        $officerEmail = $senderEmail;
    }
    try {
        $portfolioMetrics = getLoanOfficerPortfolioMetrics(trim($details['officer_email'] ?? ''), $conn);
    } catch (RuntimeException $e) {
        return "<div class='alert alert-warning text-center'>Payment saved but the staff payment record was not sent because portfolio figures could not be calculated: " . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . "</div>";
    }

    $summary = getLoanBalanceSummary($loan_id, $conn);
    $outstanding = number_format($summary['outstanding_balance'] ?? 0, 2);
    $overdue = number_format($summary['overdue_balance'] ?? 0, 2);

    // Fetch loan terms (best-effort)
    $loanTerms = getLoanTermsForEmail($loan_id, $conn);

    $payments = [];
    $ps = $conn->prepare("SELECT id, PaymentDate, Amount FROM payment_date_records WHERE loan_id = ? ORDER BY PaymentDate ASC, id ASC");
    if ($ps) {
        $ps->bind_param('i', $loan_id);
        $ps->execute();
        $payments = $ps->get_result()->fetch_all(MYSQLI_ASSOC);
        $ps->close();
    }

    $emailCredentials = getEmailAccount();
    if (!$emailCredentials || empty($emailCredentials['sender_email']) || empty($emailCredentials['sender_app_password'])) {
        return "<div class='alert alert-warning text-center'>Payment saved but notification email was not sent because email settings are not configured.</div>";
    }

    $logoPath = __DIR__ . '/../assets/img/logo.png';

    $body = '<html><body style="margin:0;padding:0;font-family:Inter,Arial,sans-serif;background:#eaf5ff;color:#0f172a;">';
    $body .= '<table width="100%" cellpadding="0" cellspacing="0" style="background:#eaf5ff;padding:24px;">';
    $body .= '<tr><td align="center">';
    $body .= '<table width="600" cellpadding="0" cellspacing="0" style="background:#ffffff;border-radius:24px;overflow:hidden;box-shadow:0 28px 80px rgba(14,88,161,0.15);border:1px solid #dbeafe;">';
    $body .= '<tr><td style="padding:28px 32px;background:#0ea5e9;color:#ffffff;text-align:center;">';
    if (file_exists($logoPath)) {
        $body .= '<img src="cid:company_logo" alt="Company Logo" width="96" style="display:block;margin:0 auto 18px;">';
    }
    $body .= '<h1 style="margin:0;font-size:28px;font-weight:700;letter-spacing:-0.04em;">Inua Premium Services</h1>';
    $body .= '<p style="margin:10px 0 0;font-size:15px;color:#dbeafe;">Payment Record</p>';
    $body .= '</td></tr>';
    $body .= '<tr><td style="padding:0 32px 16px;">';
    $body .= '<p style="margin:0;font-size:14px;color:#475569;">Dear ' . htmlspecialchars($officerName) . ',</p>';
    $body .= '<p style="margin:8px 0 0;font-size:14px;color:#475569;">A payment has been received for Loan ID ' . htmlspecialchars($loan_id) . '.</p>';
    $body .= '</td></tr>';
    $body .= '<tr><td style="padding:28px 32px 16px;">';
    $body .= '<table width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;">';
    $body .= '<tr><td style="padding:8px 0;font-size:14px;color:#111827;"><strong>Loan ID:</strong> ' . htmlspecialchars($loan_id) . '</td><td style="padding:8px 0;font-size:14px;color:#111827;text-align:right;"><strong>Amount Paid:</strong> KES ' . number_format((float)$amount_paid, 2) . '</td></tr>';
    $body .= '<tr><td style="padding:8px 0;font-size:14px;color:#111827;"><strong>Outstanding Balance:</strong> KES ' . $outstanding . '</td><td style="padding:8px 0;font-size:14px;color:#111827;text-align:right;"><strong>Overdue:</strong> KES ' . $overdue . '</td></tr>';
    $body .= '</table>';

    // Loan terms section for staff
    if (!empty($loanTerms)) {
        $prod = htmlspecialchars($loanTerms['loan_product_name'] ?? $loanTerms['loan_product'] ?? '');
        $principal = isset($loanTerms['principal']) ? number_format((float)$loanTerms['principal'], 2) : '';
        $totalAmt = isset($loanTerms['total_amount']) ? number_format((float)$loanTerms['total_amount'], 2) : '';
        $numRepay = isset($loanTerms['number_of_repayments']) ? intval($loanTerms['number_of_repayments']) : 0;
        $duration = isset($loanTerms['loan_duration']) ? intval($loanTerms['loan_duration']) : 0;
        $durationUnit = $loanTerms['loan_duration_unit'] ?? '';
        $release = !empty($loanTerms['loan_release_date']) ? htmlspecialchars(date('d/m/Y', strtotime($loanTerms['loan_release_date']))) : '';
        $maturity = !empty($loanTerms['projected_maturity_date']) ? htmlspecialchars(date('d/m/Y', strtotime($loanTerms['projected_maturity_date']))) : '';
        $status = htmlspecialchars($loanTerms['loan_status'] ?? '');

        // Calculate total paid from actual payment records
        $totalPaidAmount = 0;
        foreach ($payments as $p) {
            $totalPaidAmount += (float)$p['Amount'];
        }
        $totalPaid = $totalPaidAmount > 0 ? number_format($totalPaidAmount, 2) : '';
        $totalBalance = number_format(max(0, (float)($loanTerms['total_amount'] ?? 0) - $totalPaidAmount), 2);
        $installmentAmount = ($numRepay > 0) ? number_format((float)($loanTerms['total_amount'] ?? 0) / $numRepay, 2) : '';

        $body .= '<div style="margin-top:18px;">';
        $body .= '<h4 style="margin:0 0 8px;font-size:16px;color:#0f172a;">Loan Terms</h4>';
        $body .= '<table width="100%" cellpadding="6" cellspacing="0" style="border-collapse:collapse;border:1px solid #e5e7eb;border-radius:8px;">';
        $body .= '<tr style="background:#f8fafc;color:#0f172a;font-weight:700;"><td><strong>Product</strong></td><td align="right"><strong>' . $prod . '</strong></td></tr>';
        if ($principal) {
            $body .= '<tr><td>Principal Amount</td><td align="right">KES ' . $principal . '</td></tr>';
        }
        $body .= '<tr><td>Total Amount</td><td align="right">KES ' . $totalAmt . '</td></tr>';
        if ($installmentAmount) {
            $body .= '<tr><td>Installment Amount</td><td align="right">KES ' . $installmentAmount . '</td></tr>';
        }
        if ($totalPaid) {
            $body .= '<tr><td>Total Paid</td><td align="right">KES ' . $totalPaid . '</td></tr>';
        }
        $body .= '<tr><td>Total Balance</td><td align="right">KES ' . $totalBalance . '</td></tr>';
        if ($status) {
            $statusDisplay = ucfirst($status);
            $body .= '<tr><td>Status</td><td align="right"><strong>' . $statusDisplay . '</strong></td></tr>';
        }
        $body .= '</table></div>';

        $summaryBlock = [];
        if ($release) {
            $summaryBlock[] = '<p style="margin:0 0 6px;font-size:14px;color:#0f172a;"><strong>Release Date:</strong> ' . $release . '</p>';
        }
        if ($maturity) {
            $summaryBlock[] = '<p style="margin:0;font-size:14px;color:#0f172a;"><strong>Maturity Date:</strong> ' . $maturity . '</p>';
        }

        if (!empty($summaryBlock)) {
            $body .= '<div style="margin-top:18px;padding:12px 14px;border:1px solid #e5e7eb;border-radius:8px;background:#f8fafc;">';
            $body .= implode('', $summaryBlock);
            $body .= '</div>';
        }

    }

    if (!empty($payments)) {
        $body .= '<div style="margin-top:18px;">';
        $body .= '<h4 style="margin:0 0 8px;font-size:16px;color:#0f172a;">Recent Payments</h4>';
        $body .= '<table width="100%" cellpadding="6" cellspacing="0" style="border-collapse:collapse;border:1px solid #e5e7eb;border-radius:8px;">';
        $body .= '<tr style="background:#f1f5f9;color:#0f172a;font-weight:700;"><th align="left">Date</th><th align="right">Amount (KES)</th></tr>';
        foreach ($payments as $p) {
            $d = htmlspecialchars(date('d/m/Y', strtotime($p['PaymentDate'])));
            $a = number_format((float)$p['Amount'], 2);
            $body .= '<tr><td>' . $d . '</td><td align="right">' . $a . '</td></tr>';
        }
        $body .= '</table>';
        $body .= '</div>';
    }

    if (empty($footerMetricsAppended)) {
        $body .= renderLoanOfficerPortfolioFooter($portfolioMetrics);
        $footerMetricsAppended = true;
    }
    $body .= '</td></tr></table></td></tr></table></body></html>';

    try {
        $mail = new PHPMailer(true);
        $mail->SMTPOptions = [
            'ssl' => [
                'verify_peer' => false,
                'verify_peer_name' => false,
                'allow_self_signed' => true,
            ],
        ];
        $mail->SMTPDebug = 0;
        $mail->isSMTP();
        $mail->Host = 'smtp.gmail.com';
        $mail->SMTPAuth = true;
        $mail->Username = $emailCredentials['sender_email'];
        $mail->Password = $emailCredentials['sender_app_password'];
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port = 587;
        $mail->CharSet = 'UTF-8';
        $mail->setFrom($emailCredentials['sender_email'], 'Inua Premium Services');
        $mail->addAddress($officerEmail, $officerName);
        $mail->isHTML(true);
        $mail->Subject = 'Payment Record - Inua Premium Services';
        if (file_exists($logoPath)) {
            $mail->addEmbeddedImage($logoPath, 'company_logo');
        }
        $mail->Body = $body;
        $mail->AltBody = strip_tags(str_replace(['<br>', '<br/>', '<p>', '</p>'], "\n", $body));
        $mail->send();
        return "<div class='alert alert-success text-center'>Payment record sent to staff: " . htmlspecialchars($officerEmail) . "</div>";
    } catch (Exception $e) {
        return "<div class='alert alert-warning text-center'>Payment saved but failed sending record to staff: " . htmlspecialchars($e->getMessage()) . "</div>";
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Make Repayment</title>
    <link href="assets/css/manager-responsive.css?v=<?php echo filemtime(__DIR__ . '/assets/css/manager-responsive.css'); ?>" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.3/css/bootstrap.min.css">
    <style>
        :root {
            --repayment-ink: #172b45;
            --repayment-muted: #64748b;
            --repayment-line: #e2e8f0;
            --repayment-primary: #1769aa;
        }

        body {
            background: #f3f6fa;
            color: var(--repayment-ink);
            font-family: 'Poppins', sans-serif;
            margin: 0;
        }

        .repayment-page {
            min-height: 100vh;
            padding: 34px 18px 56px;
        }

        .repayment-shell {
            margin: 0 auto;
            max-width: 1120px;
        }

        .repayment-hero {
            align-items: center;
            background: linear-gradient(120deg, #172b45, #245b79);
            border-radius: 18px;
            box-shadow: 0 14px 32px rgba(23, 43, 69, .14);
            color: #fff;
            display: flex;
            gap: 24px;
            justify-content: space-between;
            margin-bottom: 22px;
            padding: 28px 32px;
        }

        .repayment-eyebrow {
            color: #b7d9ed;
            font-size: .75rem;
            font-weight: 700;
            letter-spacing: .12em;
            margin: 0 0 8px;
            text-transform: uppercase;
        }

        .repayment-hero h1 {
            color: #fff;
            font-size: clamp(1.7rem, 3vw, 2.35rem);
            font-weight: 700;
            letter-spacing: -.03em;
            margin: 0;
        }

        .repayment-hero p:last-child {
            color: #d3e2ed;
            margin: 8px 0 0;
        }

        .repayment-back-link {
            align-items: center;
            background: #fff;
            border: 0;
            border-radius: 9px;
            color: var(--repayment-ink);
            display: inline-flex;
            flex: 0 0 auto;
            font-weight: 700;
            justify-content: center;
            min-height: 46px;
            padding: 10px 16px;
            text-decoration: none;
        }

        .repayment-back-link:hover {
            background: #e9f4fb;
            color: var(--repayment-ink);
        }

        .repayment-page > .repayment-shell > .alert {
            border-radius: 12px;
            margin-bottom: 18px;
        }

        .bulk-repayment-card {
            background: #fff;
            border: 1px solid var(--repayment-line);
            border-radius: 18px;
            box-shadow: 0 8px 28px rgba(23, 43, 69, .07);
            overflow: hidden;
        }

        .bulk-card-heading {
            border-bottom: 1px solid var(--repayment-line);
            padding: 22px 28px 18px;
        }

        .bulk-card-heading h2 {
            color: var(--repayment-ink);
            font-size: 1.35rem;
            font-weight: 700;
            margin: 0;
        }

        .bulk-card-heading p {
            color: var(--repayment-muted);
            margin: 6px 0 0;
        }

        #bulk_section {
            padding: 24px 28px 28px;
        }

        .bulk-search {
            align-items: stretch;
            display: flex;
            gap: 10px;
            margin-bottom: 16px;
            max-width: 760px;
        }

        .bulk-search .form-control,
        .bulk-repayment-table .form-control {
            border-color: #cbd5e1;
            border-radius: 8px;
            min-height: 44px;
        }

        .bulk-search .btn,
        .bulk-actions .btn {
            align-items: center;
            border-radius: 8px;
            display: inline-flex;
            font-weight: 700;
            justify-content: center;
            min-height: 44px;
            padding: 9px 16px;
        }

        .bulk-search .btn {
            flex: 0 0 auto;
            white-space: nowrap;
        }

        #bulk_search_results {
            background: #fbfdff;
            border: 1px solid var(--repayment-line);
            border-radius: 10px;
        }

        #bulk_search_results .d-flex {
            gap: 12px;
        }

        #bulk_search_results .btn {
            border-radius: 8px;
            font-weight: 600;
            min-height: 40px;
        }

        .bulk-table-wrap {
            border: 1px solid var(--repayment-line);
            border-radius: 12px;
            overflow-x: auto;
            -webkit-overflow-scrolling: touch;
        }

        .bulk-repayment-table {
            margin: 0;
            min-width: 760px;
        }

        .bulk-repayment-table thead th {
            background: #203b5c;
            border-color: #203b5c;
            color: #fff;
            font-size: .82rem;
            font-weight: 600;
            padding: 13px 14px;
            vertical-align: middle;
            white-space: nowrap;
        }

        .bulk-repayment-table td {
            padding: 12px;
            vertical-align: middle;
        }

        .bulk-repayment-table tbody tr:hover {
            background: #f7fafc;
        }

        .bulk-repayment-table td:first-child {
            min-width: 240px;
        }

        .bulk-repayment-table td:nth-child(2),
        .bulk-repayment-table td:nth-child(3) {
            min-width: 170px;
        }

        .bulk-repayment-table .btn {
            border-radius: 8px;
            font-weight: 600;
            min-height: 40px;
        }

        .bulk-actions {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            justify-content: flex-end;
            margin-top: 16px;
        }

        .bulk-suggestions-box {
            border: 1px solid var(--repayment-line) !important;
            border-radius: 10px;
            box-shadow: 0 10px 28px rgba(23, 43, 69, .14);
            max-width: calc(100vw - 24px);
        }

        .bulk-suggestions-box > div {
            border-bottom: 1px solid #edf2f7;
            padding: 10px 12px !important;
        }

        .bulk-suggestions-box > div:hover {
            background: #f1f7fb;
        }

        @media (max-width: 760px) {
            .repayment-page {
                padding: 20px 14px 36px;
            }

            .repayment-hero {
                align-items: flex-start;
                flex-direction: column;
                padding: 24px;
            }

            .bulk-card-heading {
                padding: 20px 22px 16px;
            }

            #bulk_section {
                padding: 20px 22px 22px;
            }
        }

        @media (max-width: 600px) {
            .repayment-page {
                padding: 14px 10px 28px;
            }

            .repayment-hero {
                border-radius: 14px;
                gap: 16px;
                padding: 20px;
            }

            .repayment-back-link {
                width: 100%;
            }

            .bulk-repayment-card {
                border-radius: 14px;
            }

            .bulk-card-heading {
                padding: 18px 16px 14px;
            }

            #bulk_section {
                padding: 16px;
            }

            .bulk-search {
                flex-direction: column;
            }

            .bulk-search .btn {
                width: 100%;
            }

            .bulk-table-wrap {
                border: 0;
                overflow: visible;
            }

            .bulk-repayment-table {
                border: 0;
                display: block;
                min-width: 0;
                width: 100%;
            }

            .bulk-repayment-table thead {
                clip: rect(0, 0, 0, 0);
                height: 1px;
                overflow: hidden;
                position: absolute;
                white-space: nowrap;
                width: 1px;
            }

            .bulk-repayment-table tbody {
                display: grid;
                gap: 12px;
            }

            .bulk-repayment-table tbody tr {
                background: #fff;
                border: 1px solid var(--repayment-line);
                border-radius: 12px;
                display: block;
                overflow: hidden;
                padding: 6px 10px;
            }

            .bulk-repayment-table tbody td {
                align-items: center;
                border: 0;
                border-bottom: 1px solid #edf2f7;
                display: grid;
                gap: 10px;
                grid-template-columns: minmax(100px, 38%) minmax(0, 1fr);
                min-width: 0 !important;
                padding: 9px 2px;
                text-align: left;
            }

            .bulk-repayment-table tbody td::before {
                color: #52657c;
                content: attr(data-label);
                font-size: .78rem;
                font-weight: 700;
            }

            .bulk-repayment-table tbody td:last-child {
                border-bottom: 0;
            }

            .bulk-repayment-table tbody td .btn {
                width: 100%;
            }

            .bulk-actions {
                flex-direction: column;
            }

            .bulk-actions .btn {
                width: 100%;
            }

            #bulk_search_results .d-flex {
                align-items: stretch !important;
                flex-direction: column;
            }

            #bulk_search_results .btn {
                width: 100%;
            }
        }
    </style>
</head>
<body>
    <main class="repayment-page">
        <div class="repayment-shell">
            <header class="repayment-hero">
                <div>
                    <p class="repayment-eyebrow">Collections · Loan servicing</p>
                    <h1>Record loan repayments</h1>
                    <p>Add one or more borrower payments to the repayment register.</p>
                </div>
                <a href="manager_dashboard.php" class="repayment-back-link">Back to dashboard</a>
            </header>
        <?= $message; ?>

            <section class="bulk-repayment-card" aria-labelledby="bulk-repayment-heading">
                <div class="bulk-card-heading">
                    <h2 id="bulk-repayment-heading">Bulk repayments</h2>
                    <p>Add multiple payments, or search for a borrower to add them to the list.</p>
                </div>
            <div id="bulk_section">
                <div class="bulk-search">
                    <label class="visually-hidden" for="bulk_search_key">Search borrowers by name, phone, or unique ID</label>
                    <input type="text" id="bulk_search_key" class="form-control" placeholder="Search by name, phone, or unique ID">
                    <button type="button" id="bulk_search_btn" class="btn btn-primary">Search borrowers</button>
                </div>
                <div id="bulk_search_results" style="max-height:250px; overflow:auto; display:none;" class="mb-3" aria-live="polite"></div>
                <form method="POST" id="bulk_form">
                    <div class="table-responsive bulk-table-wrap">
                    <table class="table table-bordered align-middle bulk-repayment-table" id="bulk_table">
                        <caption class="visually-hidden">Repayment entries to submit</caption>
                        <thead>
                            <tr>
                                <th>Borrower Mobile / ID</th>
                                <th>Amount (KES)</th>
                                <th>Payment Date</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <td data-label="Borrower mobile / ID"><input type="text" name="bulk_mobile[]" class="form-control bulk_mobile_input" placeholder="Mobile or unique ID" required autocomplete="off" aria-label="Borrower mobile or unique ID"></td>
                                <td data-label="Amount (KES)"><input type="number" step="0.01" name="bulk_amount[]" class="form-control" required aria-label="Repayment amount in KES"></td>
                                <td data-label="Payment date"><input type="date" name="bulk_date[]" class="form-control" value="<?= date('Y-m-d'); ?>" required aria-label="Payment date"></td>
                                <td data-label="Action"><button type="button" class="btn btn-outline-danger btn-sm" onclick="removeRow(this)" aria-label="Remove repayment row">Remove</button></td>
                            </tr>
                        </tbody>
                    </table>
                    </div>
                    <div class="bulk-actions">
                        <button type="button" class="btn btn-outline-secondary" onclick="addRow()">Add another repayment</button>
                        <button type="submit" name="bulk_repay" class="btn btn-success">Submit repayments</button>
                    </div>
                </form>
            </div>
            </section>

        <script>
            document.getElementById('bulk_search_btn').addEventListener('click', function() {
                const key = document.getElementById('bulk_search_key').value.trim();
                const results = document.getElementById('bulk_search_results');
                results.innerHTML = '';
                if (key.length < 2) {
                    results.style.display = 'none';
                    return;
                }
                fetch(`search_borrowers.php?query=${encodeURIComponent(key)}`)
                    .then(res => res.json())
                    .then(data => {
                        if (!data || data.length === 0) {
                            results.style.display = 'none';
                            return;
                        }
                        data.forEach(b => {
                            const div = document.createElement('div');
                            div.className = 'd-flex justify-content-between align-items-center p-2 border-bottom';
                            const officer = b.loan_officer_name && b.loan_officer_name.trim() !== '' ? b.loan_officer_name : 'Unassigned';
                            div.innerHTML = `<div>${b.full_name} (${b.mobile}) - ${officer}</div><div><button type="button" class="btn btn-sm btn-success">Add to Bulk</button></div>`;
                            div.querySelector('button').addEventListener('click', function() {
                                addRowFromData(b.mobile);
                            });
                            results.appendChild(div);
                        });
                        results.style.display = 'block';
                    })
                    .catch(() => { results.style.display = 'none'; });
            });

            function addRowFromData(mobile) {
                const tbody = document.querySelector('#bulk_table tbody');
                const tr = document.createElement('tr');
                tr.innerHTML = `
                    <td data-label="Borrower mobile / ID"><input type="text" name="bulk_mobile[]" class="form-control bulk_mobile_input" value="${mobile}" required autocomplete="off" aria-label="Borrower mobile or unique ID"></td>
                    <td data-label="Amount (KES)"><input type="number" step="0.01" name="bulk_amount[]" class="form-control" required aria-label="Repayment amount in KES"></td>
                    <td data-label="Payment date"><input type="date" name="bulk_date[]" class="form-control" value="<?= date('Y-m-d'); ?>" required aria-label="Payment date"></td>
                    <td data-label="Action"><button type="button" class="btn btn-outline-danger btn-sm" onclick="removeRow(this)" aria-label="Remove repayment row">Remove</button></td>
                `;
                tbody.appendChild(tr);
                document.getElementById('bulk_search_results').style.display = 'none';
            }
        </script>

        <script>
                function addRow() {
                const tbody = document.querySelector('#bulk_table tbody');
                const tr = document.createElement('tr');
                tr.innerHTML = `
                        <td data-label="Borrower mobile / ID"><input type="text" name="bulk_mobile[]" class="form-control bulk_mobile_input" placeholder="Mobile or unique ID" required autocomplete="off" aria-label="Borrower mobile or unique ID"></td>
                        <td data-label="Amount (KES)"><input type="number" step="0.01" name="bulk_amount[]" class="form-control" required aria-label="Repayment amount in KES"></td>
                        <td data-label="Payment date"><input type="date" name="bulk_date[]" class="form-control" value="<?= date('Y-m-d'); ?>" required aria-label="Payment date"></td>
                        <td data-label="Action"><button type="button" class="btn btn-outline-danger btn-sm" onclick="removeRow(this)" aria-label="Remove repayment row">Remove</button></td>
                `;
                tbody.appendChild(tr);
            }

            function removeRow(btn) {
                const tr = btn.closest('tr');
                if (tr) tr.remove();
            }
        </script>

        <script>
            (function() {
                let bulkSuggestionsBox = document.createElement('div');
                bulkSuggestionsBox.className = 'bulk-suggestions-box';
                bulkSuggestionsBox.style.position = 'absolute';
                bulkSuggestionsBox.style.zIndex = '1100';
                bulkSuggestionsBox.style.backgroundColor = '#fff';
                bulkSuggestionsBox.style.border = '1px solid #ddd';
                bulkSuggestionsBox.style.display = 'none';
                bulkSuggestionsBox.style.maxHeight = '250px';
                bulkSuggestionsBox.style.overflowY = 'auto';
                document.body.appendChild(bulkSuggestionsBox);

                let activeInput = null;

                document.addEventListener('input', function(e) {
                    if (!e.target.classList.contains('bulk_mobile_input')) return;
                    const input = e.target;
                    activeInput = input;
                    const query = input.value.trim();
                    if (query.length < 2) {
                        bulkSuggestionsBox.style.display = 'none';
                        return;
                    }

                    fetch(`search_borrowers.php?query=${encodeURIComponent(query)}`)
                        .then(res => res.json())
                        .then(data => {
                            bulkSuggestionsBox.innerHTML = '';
                            if (!data || data.length === 0) {
                                bulkSuggestionsBox.style.display = 'none';
                                return;
                            }
                            data.forEach(b => {
                                const div = document.createElement('div');
                                div.style.padding = '8px';
                                div.style.cursor = 'pointer';
                                const officer = b.loan_officer_name && b.loan_officer_name.trim() !== '' ? b.loan_officer_name : 'Unassigned';
                                div.textContent = `${b.full_name} (${b.mobile}) - ${officer}`;
                                div.addEventListener('click', function() {
                                    if (activeInput) {
                                        activeInput.value = b.mobile;
                                        bulkSuggestionsBox.style.display = 'none';
                                    }
                                });
                                bulkSuggestionsBox.appendChild(div);
                            });
                            const rect = input.getBoundingClientRect();
                            bulkSuggestionsBox.style.top = rect.bottom + window.scrollY + 'px';
                            bulkSuggestionsBox.style.left = rect.left + window.scrollX + 'px';
                            bulkSuggestionsBox.style.minWidth = rect.width + 'px';
                            bulkSuggestionsBox.style.display = 'block';
                        })
                        .catch(() => {
                            bulkSuggestionsBox.style.display = 'none';
                        });
                });

                document.addEventListener('click', function(e) {
                    if (e.target.classList && e.target.classList.contains('bulk_mobile_input')) return;
                    if (bulkSuggestionsBox.contains(e.target)) return;
                    bulkSuggestionsBox.style.display = 'none';
                });
            })();
        </script>

        <!-- Single repayment results removed; bulk repayments only -->
        </div>
    </main>
</body>
</html>
