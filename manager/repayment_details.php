<?php 
error_reporting(E_ALL);
ini_set('display_errors', 1);
include '../includes/functions.php';
include 'includes/header.php'; 
include 'db.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

require_once __DIR__ . '/PHPMailer/src/PHPMailer.php';
require_once __DIR__ . '/PHPMailer/src/Exception.php';
require_once __DIR__ . '/PHPMailer/src/SMTP.php';
require_once dirname(__DIR__) . '/admin/TCPDF/tcpdf.php';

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

function rebuildLoanRepaymentScheduleFromCurrentTerms($conn, $loanId) {
    $loanStmt = $conn->prepare("SELECT principal, total_amount, loan_release_date, loan_duration, loan_duration_unit, repayment_cycle, number_of_repayments FROM loan_applications WHERE id = ?");
    if (!$loanStmt) {
        return false;
    }

    $loanStmt->bind_param("i", $loanId);
    $loanStmt->execute();
    $loanRow = $loanStmt->get_result()->fetch_assoc();
    $loanStmt->close();

    if (!$loanRow) {
        return false;
    }

    $principalAmount = (float) ($loanRow['principal'] ?? 0);
    $interestAmount = max(0, ((float) ($loanRow['total_amount'] ?? 0)) - $principalAmount);
    $loanReleaseDate = $loanRow['loan_release_date'];
    $loanDuration = (int) ($loanRow['loan_duration'] ?? 0);
    $loanDurationUnit = normalizeDurationUnit($loanRow['loan_duration_unit'] ?? 'months');
    $repaymentCycle = $loanRow['repayment_cycle'] ?? 'once';
    $numberOfRepayments = max(1, (int) ($loanRow['number_of_repayments'] ?? 0));

    $conn->begin_transaction();

    try {
        $deleteStmt = $conn->prepare("DELETE FROM repayments WHERE loan_id = ?");
        $deleteStmt->bind_param("i", $loanId);
        $deleteStmt->execute();
        $deleteStmt->close();

        $startDate = new DateTime($loanReleaseDate);

        $projectedMaturityDate = !empty($loanRow['projected_maturity_date']) ? $loanRow['projected_maturity_date'] : null;

        if ($repaymentCycle === 'once') {
            if (!empty($projectedMaturityDate)) {
                $maturityDate = new DateTime($projectedMaturityDate);
            } else {
                $maturityDate = getMaturityDate($loanReleaseDate, $loanDuration, $loanDurationUnit);
            }
            $repaymentDate = $maturityDate->format('Y-m-d');
            $repaymentAmount = $principalAmount + $interestAmount;
            $insertStmt = $conn->prepare("INSERT INTO repayments (loan_id, repayment_date, amount) VALUES (?, ?, ?)");
            $insertStmt->bind_param("isd", $loanId, $repaymentDate, $repaymentAmount);
            $insertStmt->execute();
            $insertStmt->close();
        } else {
            for ($i = 1; $i <= $numberOfRepayments; $i++) {
                if ($i === $numberOfRepayments && !empty($projectedMaturityDate)) {
                    $scheduleDate = new DateTime($projectedMaturityDate);
                } else {
                    $scheduleDate = clone $startDate;
                    $scheduleDate->modify('+' . getCycleInterval($repaymentCycle));
                }
                $repaymentAmount = ($principalAmount + $interestAmount) / max(1, $numberOfRepayments);
                $repaymentDate = $scheduleDate->format('Y-m-d');
                $insertStmt = $conn->prepare("INSERT INTO repayments (loan_id, repayment_date, amount) VALUES (?, ?, ?)");
                $insertStmt->bind_param("isd", $loanId, $repaymentDate, $repaymentAmount);
                $insertStmt->execute();
                $insertStmt->close();
                $startDate = $scheduleDate;
            }
        }

        $paymentStmt = $conn->prepare("SELECT id, Amount, PaymentDate FROM payment_date_records WHERE loan_id = ? ORDER BY PaymentDate ASC, id ASC");
        $paymentStmt->bind_param("i", $loanId);
        $paymentStmt->execute();
        $paymentResult = $paymentStmt->get_result();
        $paymentRecords = [];
        while ($paymentRow = $paymentResult->fetch_assoc()) {
            $paymentRecords[] = $paymentRow;
        }
        $paymentStmt->close();

        $repaymentRowsStmt = $conn->prepare("SELECT id, amount, paid FROM repayments WHERE loan_id = ? ORDER BY repayment_date ASC");
        $repaymentRowsStmt->bind_param("i", $loanId);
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

function generate_repayment_details_pdf($loan, $guarantors, $adjusted_history, $daysInArrears, $projectedMaturityDate, $daysAfterProjectedMaturity, $payment_records, $totalPaid, $overpayments) {
    $overdueAmount = 0.0;
    $pdf = new TCPDF('P', 'mm', 'A4', true, 'UTF-8', false);
    $pdf->SetCreator('Inua Premium Services');
    $pdf->SetAuthor('Inua Premium Services');
    $pdf->SetTitle('Payment Records');
    $pdf->SetMargins(15, 20, 15);
    $pdf->SetAutoPageBreak(true, 25);
    $pdf->AddPage();

    $pdf->SetTextColor(56, 152, 219);
    $pdf->SetFont('helvetica', 'B', 16);
    $pdf->Cell(0, 8, 'Inua Premium Services', 0, 1, 'C');
    $pdf->SetFont('helvetica', 'B', 14);
    $pdf->Cell(0, 8, 'Payment Records', 0, 1, 'C');
    // draw a top divider that matches the content margins
    $margin = 15; // left/right margin in mm (same as SetMargins above)
    $contentWidth = $pdf->getPageWidth() - ($margin * 2);
    $pdf->SetDrawColor(56, 152, 219);
    $pdf->SetLineWidth(0.3);
    $yLine = $pdf->GetY() + 2;
    $pdf->Line($margin, $yLine, $margin + $contentWidth, $yLine);
    $pdf->Ln(4);

    $pdf->SetTextColor(33, 37, 41);
    // print loan officer under title for clarity
    $pdf->SetFont('helvetica', '', 10);
    $loanOfficerDisplay = !empty($loan['loan_officer_name']) ? $loan['loan_officer_name'] : 'Unassigned';
    $pdf->Cell(0, 6, 'Loan Officer: ' . $loanOfficerDisplay, 0, 1, 'C');
    $pdf->Ln(2);
    $pdf->SetFont('helvetica', 'B', 10);
    $pdf->Cell(0, 6, 'Loan Terms', 0, 1, 'L');
    $pdf->SetFont('helvetica', '', 8);

    $colWidth = 58;
    $leftX = 15;
    $midX = 15 + $colWidth;
    $rightX = 15 + ($colWidth * 2);

    $pdf->SetFont('helvetica', 'B', 8);
    $pdf->SetXY($leftX, $pdf->GetY());
    $pdf->Cell($colWidth, 5, 'Borrower Information', 0, 0, 'L');
    $pdf->SetXY($midX, $pdf->GetY());
    $pdf->Cell($colWidth, 5, 'Loan Summary', 0, 0, 'L');
    $pdf->SetXY($rightX, $pdf->GetY());
    $pdf->Cell($colWidth, 5, 'Arrears Summary', 0, 1, 'L');

    $guarantor_names = [];
    foreach ($guarantors as $guarantor) {
        $guarantor_names[] = $guarantor['full_name'];
    }

    $guarantorNameDisplay = !empty($loan['guarantor_name'])
        ? $loan['guarantor_name']
        : (!empty($guarantor_names) ? implode(', ', $guarantor_names) : 'No guarantor recorded.');
    $guarantorPhoneDisplay = !empty($loan['guarantor_phone']) ? $loan['guarantor_phone'] : 'N/A';

    $borrowerInfo = [
        'Borrower: ' . $loan['borrower_name'],
        'Phone: ' . $loan['phone_number'],
        'ID Number: ' . $loan['id_number'],
        'Loan Product: ' . $loan['loan_product_name'],
        'Guarantor Name: ' . $guarantorNameDisplay,
        'Guarantor Phone: ' . $guarantorPhoneDisplay
    ];

    $loanSummary = [
        'Principal: KSH ' . number_format($loan['principal_amount'], 2),
        'Duration: ' . ((int)($loan['loan_duration'] ?? 0)) . ' ' . strtoupper($loan['loan_duration_unit'] ?? 'months'),
        'Total Amount: KSH ' . number_format(($loan['total_amount_due'] ?? 0), 2),
        'Total Paid: KSH ' . number_format($totalPaid, 2) . ($overpayments > 0 ? ' (Overpaid by KSh ' . number_format($overpayments, 2) . ')' : ''),
        'Balance: KSH ' . number_format((($loan['total_amount_due'] ?? 0) - $totalPaid), 2),
        'Loan Officer: ' . (!empty($loan['loan_officer_name']) ? $loan['loan_officer_name'] : 'Unassigned')
    ];

    $arrearsInfo = [
        'Arrears Amount: KSH ' . number_format($overdueAmount, 2),
        'Release Date: ' . (!empty($loan['loan_release_date']) ? date('d/m/Y', strtotime($loan['loan_release_date'])) : 'N/A'),
        'Projected maturity date: ' . ($projectedMaturityDate ? $projectedMaturityDate->format('d/m/Y') : 'N/A'),
        'Overpayments: KSH ' . number_format($overpayments, 2),
        'Days in arrears: ' . $daysInArrears,
        'Days overdue: ' . $daysAfterProjectedMaturity
    ];

    $pdf->SetFont('helvetica', '', 8);
    $startY = $pdf->GetY() + 2;
    $pdf->SetXY($leftX, $startY);
    $pdf->MultiCell($colWidth, 4.2, implode(PHP_EOL, $borrowerInfo), 0, 'L');

    $pdf->SetXY($midX, $startY);
    $pdf->MultiCell($colWidth, 4.2, implode(PHP_EOL, $loanSummary), 0, 'L');

    $pdf->SetXY($rightX, $startY);
    $pdf->MultiCell($colWidth, 4.2, implode(PHP_EOL, $arrearsInfo), 0, 'L');

    $pdf->Ln(6);

    $pdf->SetFont('helvetica', 'B', 10);
    $pdf->Cell(0, 6, 'Payment Records', 0, 1, 'L');
    // align table with same margins and content width
    $pdf->Ln(1);
    $pdf->SetFillColor(56, 152, 219);
    $pdf->SetTextColor(255, 255, 255);
    $pdf->SetFont('helvetica', 'B', 10);
    // calculate column widths (sum must be <= contentWidth)
    $col1 = 120; // Payment Date column width
    $col2 = $contentWidth - $col1; // Amount Paid column width
    // ensure X is at left margin
    $pdf->SetX($margin);
    $pdf->Cell($col1, 9, 'Payment Date', 1, 0, 'L', true);
    $pdf->Cell($col2, 9, 'Amount Paid', 1, 1, 'R', true);

    $pdf->SetFillColor(255, 255, 255);
    $pdf->SetTextColor(33, 37, 41);
    $pdf->SetFont('helvetica', '', 9);
    if (!empty($payment_records)) {
        foreach ($payment_records as $row) {
            $payment_date = !empty($row['PaymentDate']) ? date('d/m/Y', strtotime($row['PaymentDate'])) : 'N/A';
            $amount = !empty($row['Amount']) ? number_format((float) $row['Amount'], 2) : '0.00';
            $payment_label = !empty($row['is_penalty_writeoff']) ? 'Write-off (' . $payment_date . ')' : $payment_date;
            $pdf->SetX($margin);
            $pdf->Cell($col1, 7, $payment_label, 1, 0, 'L');
            $pdf->Cell($col2, 7, 'KSH ' . $amount, 1, 1, 'R');
        }
    } else {
        $pdf->SetX($margin);
        $pdf->Cell($contentWidth, 8, 'No payment records found.', 1, 1, 'C');
    }

    $pdf->Ln(4);
    $pdf->SetTextColor(56, 152, 219);
    $pdf->SetFont('helvetica', 'I', 8);
    $pdf->Cell(0, 6, 'Powered by AntonTech', 0, 1, 'C');

    return $pdf->Output('', 'S');
}

function send_pdf_email($recipient_email, $subject, $body, $pdf_content, $filename) {
    $emailCredentials = getEmailAccount();
    if (empty($emailCredentials['sender_email']) || empty($emailCredentials['sender_app_password'])) {
        throw new Exception('Email settings are not configured.');
    }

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
    $mail->addStringAttachment($pdf_content, $filename, 'base64', 'application/pdf');
    $mail->send();
}

/**
 * Determine projected maturity date using loan duration and unit.
 * This uses the explicit loan duration (eg 2) and unit (days/weeks/months/years)
 */
// Compute projected maturity by generating the repayment schedule and taking its last date.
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
        return new DateTime($last);
    } catch (Exception $e) {
        return null;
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

    return $maturity_date->add($interval);
}

function getRepaymentScheduleDates($loan_release_date, $loan_duration, $loan_duration_unit, $repayment_cycle) {
    $loan_duration_unit = normalizeDurationUnit($loan_duration_unit);
    $maturity_date = getMaturityDate($loan_release_date, $loan_duration, $loan_duration_unit);

    // If repayment is a single ('once') payment, compute the booking schedule
    // using a sensible periodic cycle derived from the duration unit so that
    // the single payment date aligns with the last periodic booking.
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

        $scheduleDates = array();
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

    $scheduleDates = array();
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

if (!isset($_GET['loanId']) || !is_numeric($_GET['loanId'])) {
    die("Invalid Loan ID.");
}

$loanId = intval($_GET['loanId']); // Secure the input

rebuildLoanRepaymentScheduleFromCurrentTerms($conn, $loanId);

// Distribute a payment amount across unpaid installments and set repaid_date
function distributeRepayment($loan_id, $amount_paid, $conn, $payment_date) {
    $sql = "SELECT * FROM repayments WHERE loan_id = ? AND COALESCE(paid, 0) < amount ORDER BY repayment_date ASC";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("i", $loan_id);
    $stmt->execute();
    $result = $stmt->get_result();

    while ($row = $result->fetch_assoc()) {
        $installment_id = $row['id'];
        $remaining_due = $row['amount'] - $row['paid'];

        if ($amount_paid <= 0) {
            break;
        }

        if ($amount_paid >= $remaining_due) {
            $new_amount_paid = $row['amount']; // full payment
            $amount_paid -= $remaining_due;
        } else {
            $new_amount_paid = $row['paid'] + $amount_paid;
            $amount_paid = 0;
        }

        $update_sql = "UPDATE repayments SET paid = ?, repaid_date = ? WHERE id = ?";
        $update_stmt = $conn->prepare($update_sql);
        $update_stmt->bind_param("dsi", $new_amount_paid, $payment_date, $installment_id);
        $update_stmt->execute();
    }
}

function resetRepaymentSchedule($loan_id, $conn) {
    $resetStmt = $conn->prepare("UPDATE repayments SET paid = 0, repaid_date = NULL WHERE loan_id = ?");
    $resetStmt->bind_param("i", $loan_id);
    $resetStmt->execute();
    $resetStmt->close();
}

function rebuildRepaymentSchedule($loan_id, $conn) {
    resetRepaymentSchedule($loan_id, $conn);

    $recordsStmt = $conn->prepare("SELECT PaymentDate, Amount FROM payment_date_records WHERE loan_id = ? ORDER BY PaymentDate ASC, id ASC");
    $recordsStmt->bind_param("i", $loan_id);
    $recordsStmt->execute();
    $recordsResult = $recordsStmt->get_result();

    while ($recordRow = $recordsResult->fetch_assoc()) {
        $paymentAmount = isset($recordRow['Amount']) ? floatval($recordRow['Amount']) : 0.0;
        $paymentDate = !empty($recordRow['PaymentDate']) ? date('Y-m-d', strtotime($recordRow['PaymentDate'])) : null;

        if ($paymentAmount > 0 && $paymentDate) {
            distributeRepayment($loan_id, $paymentAmount, $conn, $paymentDate);
        }
    }

    $recordsStmt->close();
}

// Save payment records if submitted
$message = '';
if (isset($_POST['action']) && $_POST['action'] === 'clear' && isset($_POST['record_id'])) {
    $recordId = intval($_POST['record_id']);
    // fetch record details before deletion
    $fetchStmt = $conn->prepare("SELECT Amount, PaymentDate FROM payment_date_records WHERE id = ? AND loan_id = ? LIMIT 1");
    $fetchStmt->bind_param("ii", $recordId, $loanId);
    $fetchStmt->execute();
    $resFetch = $fetchStmt->get_result();
    $rowFetch = $resFetch->fetch_assoc();
    $fetchStmt->close();

    // delete the payment_date_records row
    $deleteStmt = $conn->prepare("DELETE FROM payment_date_records WHERE id = ? AND loan_id = ?");
    $deleteStmt->bind_param("ii", $recordId, $loanId);
    $deleteStmt->execute();

    // also remove any matching payments entry (best-effort): match on loan_id, amount and date
    if ($rowFetch) {
        $amt = $rowFetch['Amount'];
        $pdate = $rowFetch['PaymentDate']; // YYYY-MM-DD
        $delPay = $conn->prepare("DELETE FROM payments WHERE loan_id = ? AND amount = ? AND DATE(payment_date) = ? LIMIT 1");
        $delPay->bind_param("ids", $loanId, $amt, $pdate);
        $delPay->execute();
        $delPay->close();
    }

    rebuildRepaymentSchedule($loanId, $conn);

    header("Location: repayment_details.php?loanId={$loanId}&cleared=1");
    exit;
}

if (isset($_POST['save_payment_records'])) {
    $recordIds = $_POST['record_id'] ?? [];
    $amounts = $_POST['amount_paid_record'] ?? [];
    $dates = $_POST['payment_date_record'] ?? [];

    foreach ($recordIds as $index => $recordId) {
        $recordId = intval($recordId);
        $amount = isset($amounts[$index]) && $amounts[$index] !== '' ? floatval($amounts[$index]) : 0.0;
        $paymentDate = !empty($dates[$index]) ? date('Y-m-d', strtotime($dates[$index])) : null;

        if ($recordId > 0) {
            $updateStmt = $conn->prepare("UPDATE payment_date_records SET Amount = ?, PaymentDate = ? WHERE id = ? AND loan_id = ?");
            $updateStmt->bind_param("dsii", $amount, $paymentDate, $recordId, $loanId);
            $updateStmt->execute();
        }
    }

    $newAmounts = $_POST['new_amount_paid'] ?? [];
    $newDates = $_POST['new_payment_date'] ?? [];
    foreach ($newAmounts as $index => $newAmountValue) {
        $newAmount = isset($newAmountValue) && $newAmountValue !== '' ? floatval($newAmountValue) : 0.0;
        $newDate = !empty($newDates[$index]) ? date('Y-m-d', strtotime($newDates[$index])) : null;
        if ($newAmount > 0 && $newDate !== null) {
            $insertStmt = $conn->prepare("INSERT INTO payment_date_records (loan_id, PaymentDate, Amount) VALUES (?, ?, ?)");
            $insertStmt->bind_param("isd", $loanId, $newDate, $newAmount);
            $insertStmt->execute();
        }
    }

    rebuildRepaymentSchedule($loanId, $conn);

    header("Location: repayment_details.php?loanId={$loanId}&saved=1");
    exit;
}

// Fetch loan details
$sql_loan = "SELECT 
                borrowers.full_name AS borrower_name, 
                borrowers.mobile AS phone_number,
                borrowers.unique_number AS id_number,
                borrowers.guarantor_name,
                borrowers.guarantor_phone,
                loan_products.name AS loan_product_name,
                loan_applications.loan_product, 
                loan_applications.principal AS principal_amount,
                loan_applications.loan_release_date,
                loan_applications.loan_duration,
                loan_applications.loan_duration_unit,
                loan_applications.loan_interest,
                loan_applications.repayment_cycle,
                loan_applications.number_of_repayments,
                loan_applications.total_amount,
                COALESCE(users.name, '') AS loan_officer_name,
                COALESCE(users.email, '') AS loan_officer_email,
                SUM(repayments.amount) AS total_amount_due, 
                SUM(repayments.paid) AS total_amount_paid,
                MAX(repayments.repayment_date) AS last_repayment_date
            FROM 
                repayments
            INNER JOIN 
                loan_applications ON repayments.loan_id = loan_applications.id
            INNER JOIN 
                borrowers ON loan_applications.borrower = borrowers.id
            INNER JOIN 
                loan_products ON loan_applications.loan_product = loan_products.id
            LEFT JOIN
                users ON borrowers.loan_officer = users.email
            WHERE 
                repayments.loan_id = ?
            GROUP BY 
                repayments.loan_id, borrowers.full_name, borrowers.mobile, borrowers.unique_number, borrowers.guarantor_name, borrowers.guarantor_phone,
                loan_applications.loan_product, loan_applications.principal, loan_applications.loan_release_date,
                loan_applications.loan_duration,
                loan_applications.loan_duration_unit,
                loan_applications.loan_interest,
                loan_applications.repayment_cycle, loan_applications.number_of_repayments,
                loan_applications.total_amount, users.name";

$stmt_loan = $conn->prepare($sql_loan);
$stmt_loan->bind_param("i", $loanId);
$stmt_loan->execute();
$result_loan = $stmt_loan->get_result();
$loan = $result_loan->fetch_assoc();

if (!$loan) {
    die("Loan details not found.");
}

$loan_overdue_amount_stmt = $conn->prepare(
    "SELECT GREATEST(
        COALESCE(
            SUM(CASE
                WHEN r.repayment_date < CURDATE()
                THEN GREATEST(COALESCE(r.amount, 0) - COALESCE(r.paid, 0), 0)
                ELSE 0
            END),
            0
        )
        - COALESCE((SELECT SUM(pa.amount) FROM penalty_actions pa WHERE pa.loan_id = ?), 0),
        0
    ) AS total_overdue
    FROM repayments r
    WHERE r.loan_id = ?"
);
$loan_overdue_amount_stmt->bind_param("ii", $loanId, $loanId);
$loan_overdue_amount_stmt->execute();
$loan_overdue_amount_result = $loan_overdue_amount_stmt->get_result();
$loan_overdue_amount_row = $loan_overdue_amount_result->fetch_assoc();
$loan_overdue_amount = (float) ($loan_overdue_amount_row['total_overdue'] ?? 0.0);
$loan_overdue_amount_stmt->close();

$totalDue = $loan['total_amount_due'];
$totalPaid = 0.0;
$balance = 0.0;
$overpayments = 0.0;

$guarantorStmt = $conn->prepare(
    "SELECT g.full_name, g.phone, g.email FROM guarantors g INNER JOIN loan_guarantors lg ON g.id = lg.guarantor_id WHERE lg.loan_id = ? ORDER BY g.full_name"
);
$guarantorStmt->bind_param("i", $loanId);
$guarantorStmt->execute();
$guarantorResult = $guarantorStmt->get_result();
$guarantors = [];
while ($guarantorRow = $guarantorResult->fetch_assoc()) {
    $guarantors[] = [
        'full_name' => $guarantorRow['full_name'] ?? 'N/A',
        'phone' => $guarantorRow['phone'] ?? 'N/A',
        'email' => $guarantorRow['email'] ?? 'N/A'
    ];
}
$guarantorStmt->close();

$overdueStmt = $conn->prepare("SELECT repayment_date, amount, paid, repaid_date FROM repayments WHERE loan_id = ? ORDER BY repayment_date ASC");
$overdueStmt->bind_param("i", $loanId);
$overdueStmt->execute();
$overdueResult = $overdueStmt->get_result();
$overdueRows = [];
while ($overdueRow = $overdueResult->fetch_assoc()) {
    $overdueRows[] = $overdueRow;
}
$overdueStmt->close();

$daysInArrears = calculateDaysInArrearsFromRepaymentSchedule($overdueRows);
$overdueAmount = $loan_overdue_amount;

// Use the stored projected maturity date if available, otherwise fall back to the repayment schedule or loan duration.
$projectedMaturityDate = null;
if (!empty($loan['projected_maturity_date'])) {
    $projectedMaturityDate = new DateTime($loan['projected_maturity_date']);
}

if ($projectedMaturityDate === null) {
    $projectedStmt = $conn->prepare("SELECT MAX(repayment_date) AS projected_maturity_date FROM repayments WHERE loan_id = ?");
    if ($projectedStmt) {
        $projectedStmt->bind_param("i", $loanId);
        $projectedStmt->execute();
        $projectedResult = $projectedStmt->get_result();
        $projectedRow = $projectedResult->fetch_assoc();
        $projectedStmt->close();

        if (!empty($projectedRow['projected_maturity_date'])) {
            $projectedMaturityDate = new DateTime($projectedRow['projected_maturity_date']);
        }
    }
}

if ($projectedMaturityDate === null) {
    $projectedMaturityDate = getProjectedMaturityDate(
        $loan['loan_release_date'],
        (int) ($loan['loan_duration'] ?? 0),
        $loan['loan_duration_unit'] ?? 'months',
        $loan['repayment_cycle'] ?? 'once'
    );
}
$daysAfterProjectedMaturity = 0;

$sql_records = "SELECT id, Amount, PaymentDate 
                FROM payment_date_records 
                WHERE loan_id = ? 
                ORDER BY PaymentDate DESC";
$stmt_records = $conn->prepare($sql_records);
$stmt_records->bind_param("i", $loanId);
$stmt_records->execute();
$result_records = $stmt_records->get_result();

$payment_records = [];
while ($row_records = $result_records->fetch_assoc()) {
    $payment_records[] = $row_records;
}
$stmt_records->close();

$penaltyActions = [];
$totalPenaltyWrittenOff = 0.0;
$penaltyWriteOffDate = null;
$penaltyActionsStmt = $conn->prepare("SELECT amount, note, created_at, acted_by FROM penalty_actions WHERE loan_id = ? ORDER BY created_at DESC");

if ($penaltyActionsStmt) {
    $penaltyActionsStmt->bind_param("i", $loanId);
    $penaltyActionsStmt->execute();
    $penaltyActionsResult = $penaltyActionsStmt->get_result();
    while ($penaltyAction = $penaltyActionsResult->fetch_assoc()) {
        $penaltyActions[] = $penaltyAction;
        $totalPenaltyWrittenOff += (float) $penaltyAction['amount'];
        if ($penaltyWriteOffDate === null && !empty($penaltyAction['created_at'])) {
            $penaltyWriteOffDate = date('Y-m-d', strtotime($penaltyAction['created_at']));
        }
    }
    $penaltyActionsStmt->close();
}

$totalPaid = 0.0;
foreach ($payment_records as $record) {
    $totalPaid += (float) ($record['Amount'] ?? 0);
}
$totalPaid += $totalPenaltyWrittenOff;
$balance = $totalDue - $totalPaid;
$overpayments = max(0, $totalPaid - $totalDue);

// Fetch repayment history with adjusted logic
$sql_history = "SELECT 
                    amount, 
                    paid, 
                    repayment_date 
                FROM repayments 
                WHERE loan_id = ? 
                ORDER BY repayment_date ASC";
$stmt_history = $conn->prepare($sql_history);
$stmt_history->bind_param("i", $loanId);
$stmt_history->execute();
$result_history = $stmt_history->get_result();

$adjusted_history = [];
$remaining_paid = $totalPaid; // Start with the total paid amount

while ($row = $result_history->fetch_assoc()) {
    $amount_due = $row['amount'];
    $paid_for_this_due = min($amount_due, $remaining_paid); // Deduct from the remaining paid amount
    $remaining_paid -= $paid_for_this_due;

    $adjusted_history[] = [
        'amount_due' => $amount_due,
        'paid' => $paid_for_this_due,
        'repayment_date' => date('d/m/Y', strtotime($row['repayment_date'])) // Format date as dd/mm/yyyy
    ];
}

$repayment_rows_stmt = $conn->prepare("SELECT amount, paid, repayment_date, repaid_date FROM repayments WHERE loan_id = ? ORDER BY COALESCE(repaid_date, repayment_date) ASC, repayment_date ASC");
$repayment_rows_stmt->bind_param("i", $loanId);
$repayment_rows_stmt->execute();
$repayment_rows_result = $repayment_rows_stmt->get_result();
$repayment_rows = [];
while ($repayment_row = $repayment_rows_result->fetch_assoc()) {
    $repayment_rows[] = $repayment_row;
}
$repayment_rows_stmt->close();

if ($totalPenaltyWrittenOff > 0 && $penaltyWriteOffDate !== null) {
    $remainingWriteOff = $totalPenaltyWrittenOff;
    foreach ($repayment_rows as &$repaymentRow) {
        if ($remainingWriteOff <= 0) {
            break;
        }

        $scheduledAmount = (float) ($repaymentRow['amount'] ?? 0);
        $alreadyPaid = (float) ($repaymentRow['paid'] ?? 0);
        $remainingDue = max(0, $scheduledAmount - $alreadyPaid);
        if ($remainingDue <= 0) {
            continue;
        }

        $creditedAmount = min($remainingWriteOff, $remainingDue);
        $repaymentRow['paid'] = $alreadyPaid + $creditedAmount;
        $repaymentRow['repaid_date'] = $penaltyWriteOffDate;
        $remainingWriteOff -= $creditedAmount;
    }
    unset($repaymentRow);

    $daysInArrears = calculateDaysInArrearsFromRepaymentSchedule($repayment_rows);
    $overdueAmount = $loan_overdue_amount;
}

$daysAfterProjectedMaturity = calculateDaysOverdueAfterMaturity(
    $projectedMaturityDate,
    $repayment_rows,
    (float) ($totalDue ?? 0)
);
$durationUnitDays = [
    'days' => 1,
    'weeks' => 7,
    'months' => 30,
    'years' => 365,
][normalizeDurationUnit($loan['loan_duration_unit'] ?? 'months')];
$dailyPenaltyRate = ((float) ($loan['loan_interest'] ?? 0) / 100) / $durationUnitDays;
$accruedPenalty = max(0, $dailyPenaltyRate * $daysAfterProjectedMaturity * (float) ($loan['principal_amount'] ?? 0));

$email_message = '';
$email_status = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['send_email'])) {
    $payment_records_for_email = $payment_records;

    $posted_record_ids = $_POST['record_id'] ?? [];
    $posted_payment_dates = $_POST['payment_date_record'] ?? [];
    $posted_payment_amounts = $_POST['amount_paid_record'] ?? [];
    $posted_new_dates = $_POST['new_payment_date'] ?? [];
    $posted_new_amounts = $_POST['new_amount_paid'] ?? [];

    $payment_records_for_email = [];
    foreach ($posted_record_ids as $index => $record_id) {
        $date_value = isset($posted_payment_dates[$index]) ? $posted_payment_dates[$index] : null;
        $amount_value = isset($posted_payment_amounts[$index]) ? (float) $posted_payment_amounts[$index] : 0.0;

        if (!empty($date_value) || $amount_value > 0) {
            $payment_records_for_email[] = [
                'id' => (int) $record_id,
                'PaymentDate' => $date_value,
                'Amount' => $amount_value,
            ];
        }
    }

    foreach ($posted_new_dates as $index => $date_value) {
        $amount_value = isset($posted_new_amounts[$index]) ? (float) $posted_new_amounts[$index] : 0.0;

        if (!empty($date_value) || $amount_value > 0) {
            $payment_records_for_email[] = [
                'id' => 0,
                'PaymentDate' => $date_value,
                'Amount' => $amount_value,
            ];
        }
    }

    if (empty($payment_records_for_email)) {
        $payment_records_for_email = $payment_records;
    }

    if ($totalPenaltyWrittenOff > 0) {
        $payment_records_for_email[] = [
            'id' => 0,
            'PaymentDate' => $penaltyWriteOffDate,
            'Amount' => $totalPenaltyWrittenOff,
            'is_penalty_writeoff' => true,
        ];
    }

    $sender_email = getConfiguredSenderEmail();
    $recipient_email = (!empty($loan['loan_officer_email']) && filter_var($loan['loan_officer_email'], FILTER_VALIDATE_EMAIL))
        ? $loan['loan_officer_email']
        : $sender_email;
    $subject = 'Payment Records - ' . htmlspecialchars($loan['borrower_name']);
    $loan_officer_name = !empty($loan['loan_officer_name']) ? trim($loan['loan_officer_name']) : 'Team';
    $body = '<p>Dear ' . htmlspecialchars($loan_officer_name) . ',</p><p>Please find the attached payment records report for <strong>' . htmlspecialchars($loan['borrower_name']) . '</strong>.</p><p>This report was generated automatically by Inua Premium Services.</p>';

    try {
        $pdf_content = generate_repayment_details_pdf($loan, $guarantors, $adjusted_history, $daysInArrears, $projectedMaturityDate, $daysAfterProjectedMaturity, $payment_records_for_email, $totalPaid, $overpayments);
        $filename = 'repayment_details_' . date('Ymd_His') . '.pdf';
        send_pdf_email($recipient_email, $subject, $body, $pdf_content, $filename);
        $email_status = 'success';
        $email_message = 'Repayment details PDF sent successfully to ' . $recipient_email . '.';
    } catch (Exception $e) {
        error_log('Repayment details email send failed: ' . $e->getMessage());
        $email_status = 'danger';
        $email_message = 'Unable to send the repayment details PDF email. Please review the SMTP configuration.';
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Repayment Details</title>
    <link href="/assets/img/logo.png" rel="icon">
    <link href="/assets/img/logo.png" rel="apple-touch-icon">
    <link href="https://fonts.googleapis.com/css2?family=Open+Sans:wght@400;600&family=Montserrat:wght@500;700&display=swap" rel="stylesheet">
    <link href="assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="assets/vendor/bootstrap-icons/bootstrap-icons.css" rel="stylesheet">
    <link href="../assets/css/style.css" rel="stylesheet">
    <style>
        body {
            font-family: 'Open Sans', sans-serif;
            background: #f3f6fb;
            color: #253247;
        }
        .repayment-header {
            background: linear-gradient(120deg, #172b4d, #244a73);
            border-bottom: 4px solid #e84545;
            color: #fff;
            padding: clamp(20px, 4vw, 34px) 16px;
            text-align: center;
        }
        .repayment-header h1 {
            font-size: clamp(1.4rem, 4vw, 2rem);
            font-weight: 600;
            letter-spacing: -.02em;
            margin: 0;
        }
        .repayment-container {
            margin: clamp(16px, 3vw, 32px) auto;
            max-width: 1180px;
            padding: 0;
            width: calc(100% - 32px);
        }
        .page-toolbar,
        .section-toolbar {
            align-items: center;
            display: flex;
            flex-wrap: wrap;
            gap: 12px;
            justify-content: space-between;
        }
        .page-toolbar {
            background: #fff;
            border: 1px solid #e3eaf2;
            border-radius: 12px;
            box-shadow: 0 4px 14px rgba(29, 54, 84, .04);
            margin-bottom: 24px;
            padding: 12px;
        }
        .page-toolbar__actions,
        .payment-actions {
            align-items: center;
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
        }
        .page-toolbar__actions {
            margin-left: auto;
        }
        .repayment-container .btn {
            align-items: center;
            border-radius: 10px;
            display: inline-flex;
            font-size: .92rem;
            font-weight: 600;
            gap: .5rem;
            justify-content: center;
            letter-spacing: .005em;
            max-width: 100%;
            min-height: 46px;
            padding: .7rem 1.05rem;
            box-shadow: 0 1px 3px rgba(29, 54, 84, .08);
            transition: background-color .18s ease, border-color .18s ease, box-shadow .18s ease, color .18s ease, transform .18s ease;
            white-space: normal;
        }
        .repayment-container .btn i {
            align-items: center;
            border-radius: 6px;
            display: inline-flex;
            flex: 0 0 auto;
            height: 22px;
            justify-content: center;
            line-height: 1;
            width: 22px;
        }
        .repayment-container .btn-primary i {
            background: rgba(255, 255, 255, .16);
        }
        .repayment-container .btn-primary {
            background: linear-gradient(135deg, #2875b3, #1d5b93);
            border-color: #1d5b93;
            color: #fff;
            box-shadow: 0 4px 10px rgba(29, 91, 147, .18);
        }
        .repayment-container .btn-primary:hover {
            background: linear-gradient(135deg, #22679f, #194c7b);
            border-color: #194c7b;
            box-shadow: 0 6px 14px rgba(29, 91, 147, .24);
            transform: translateY(-1px);
        }
        .repayment-container .btn-outline-primary {
            background: #fff;
            border-color: #c6d5e4;
            color: #245d8e;
        }
        .repayment-container .btn-outline-primary i {
            background: #edf5fc;
        }
        .repayment-container .btn-outline-primary:hover {
            background: #edf5fc;
            border-color: #91b1cf;
            color: #194c7b;
            transform: translateY(-1px);
        }
        .repayment-container .btn-outline-secondary {
            background: #fff;
            border-color: #d2dbe5;
            color: #465b73;
        }
        .repayment-container .btn-outline-secondary i {
            background: #f0f3f7;
        }
        .repayment-container .btn-outline-secondary:hover {
            background: #f2f5f8;
            border-color: #aebdcd;
            color: #30455d;
            transform: translateY(-1px);
        }
        .repayment-container .btn-outline-danger {
            background: #fff;
            border-color: #e4b9bd;
            color: #b3343e;
        }
        .repayment-container .btn-outline-danger i {
            background: #fff1f2;
        }
        .repayment-container .btn-outline-danger:hover {
            background: #fff1f2;
            border-color: #d98b93;
            color: #992630;
            transform: translateY(-1px);
        }
        .repayment-container .btn:focus-visible {
            box-shadow: 0 0 0 3px rgba(37, 99, 150, .22);
            outline: 0;
        }
        .section-toolbar {
            background: #fff;
            border: 1px solid #e3eaf2;
            border-radius: 12px;
            padding: 12px;
        }
        .section-heading-row {
            align-items: center;
            display: flex;
            gap: 14px;
            justify-content: space-between;
            margin: 32px 0 14px;
        }
        .section-heading-row .section-title {
            margin: 0;
        }
        .loan-summary-card {
            border: 1px solid #e3eaf2;
            border-radius: 16px;
            box-shadow: 0 8px 24px rgba(29, 54, 84, .07);
            overflow: hidden;
        }
        .card-title {
            color: #1d3654;
            font-size: 1.3rem;
            font-weight: 700;
            margin-bottom: 20px;
        }
        .loan-term-panel {
            background: #f7f9fc;
            border: 1px solid #e7edf4;
            border-radius: 12px;
            height: 100%;
            padding: 16px;
        }
        .loan-term-panel h6 {
            color: #435a75;
            font-size: .82rem;
            letter-spacing: .06em;
            margin-bottom: 12px;
            text-transform: uppercase;
        }
        .loan-term-panel p {
            line-height: 1.55;
            overflow-wrap: anywhere;
        }
        .section-title {
            border-left: 4px solid #e84545;
            color: #1d3654;
            font-size: clamp(1.2rem, 3vw, 1.55rem);
            font-weight: 700;
            margin: 32px 0 14px;
            padding-left: 12px;
        }
        .repayment-table-frame {
            background: #fff;
            border: 1px solid #e3eaf2;
            border-radius: 12px;
            box-shadow: 0 6px 20px rgba(29, 54, 84, .05);
            margin-bottom: 28px;
        }
        .repayment-table-frame .table {
            background: #fff;
            margin: 0;
            min-width: 100%;
        }
        .repayment-table-frame .table th {
            background: #203b5c;
            color: #fff;
            font-size: .88rem;
            font-weight: 600;
            text-align: left;
            white-space: nowrap;
        }
        .repayment-table-frame .table td,
        .repayment-table-frame .table th {
            padding: 12px;
            vertical-align: middle;
        }
        #paymentRecordsTable {
            min-width: 600px;
        }
        #repaymentHistoryTable {
            min-width: 480px;
        }
        #paymentRecordsTable .form-control {
            min-width: 0;
            width: 100%;
        }
        .clear-record-btn {
            min-width: 76px;
        }
        .penalty-writeoff-row td {
            background: #fff4d6;
            border-top: 2px solid #c7973e;
            color: #604817;
            font-weight: 600;
        }
        .penalty-writeoff-label {
            letter-spacing: .04em;
            text-transform: uppercase;
        }
        .page-footer {
            color: #748196;
            padding: 12px 16px 24px;
        }
        @media (max-width: 767.98px) {
            .page-toolbar {
                align-items: stretch;
                flex-direction: column;
            }
            .page-toolbar > .btn,
            .page-toolbar__actions,
            .page-toolbar__actions > *,
            .payment-actions,
            .payment-actions > * {
                width: 100%;
            }
            .page-toolbar__actions {
                margin-left: 0;
            }
            .page-toolbar__actions > form .btn {
                width: 100%;
            }
            .payment-actions {
                flex-direction: column;
            }
            .section-toolbar {
                align-items: stretch;
                flex-direction: column;
            }
            .section-heading-row {
                align-items: stretch;
                flex-direction: column;
            }
            .section-heading-row .btn {
                width: 100%;
            }
        }
        @media (max-width: 575.98px) {
            .repayment-container {
                width: calc(100% - 24px);
            }
            .loan-summary-card .card-body {
                padding: 16px;
            }
            .loan-term-panel {
                padding: 14px;
            }
            .repayment-table-frame {
                background: transparent;
                border: 0;
                box-shadow: none;
                overflow: visible;
            }
            .repayment-table-frame .table {
                display: block;
                min-width: 0 !important;
                width: 100%;
            }
            .repayment-table-frame thead {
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
            .repayment-table-frame tbody {
                display: grid;
                gap: 12px;
            }
            .repayment-table-frame tbody tr {
                background: #fff;
                border: 1px solid #e3eaf2;
                border-radius: 12px;
                box-shadow: 0 4px 14px rgba(29, 54, 84, .05);
                display: grid;
                gap: 0 12px;
                grid-template-columns: repeat(2, minmax(0, 1fr));
                margin: 0;
                padding: 6px;
            }
            .repayment-table-frame tbody td {
                background: transparent;
                border: 0;
                display: block;
                min-width: 0;
                overflow-wrap: anywhere;
                padding: 10px 8px;
                text-align: left;
            }
            .repayment-table-frame tbody td::before {
                color: #65758b;
                content: attr(data-label);
                display: block;
                font-size: .68rem;
                font-weight: 700;
                letter-spacing: .04em;
                margin-bottom: 4px;
                text-transform: uppercase;
            }
            .repayment-table-frame tbody td:nth-of-type(3) {
                border-top: 1px solid #eef2f6;
                grid-column: 1 / -1;
            }
            .repayment-table-frame tbody td[colspan]::before {
                content: none;
            }
            .repayment-table-frame tbody td[colspan] {
                grid-column: 1 / -1;
                text-align: center;
            }
            .repayment-table-frame .penalty-writeoff-row td {
                background: #fff4d6;
                color: #604817;
                font-weight: 600;
            }
            #paymentRecordsTable .form-control {
                font-size: .9rem;
                padding: .45rem;
            }
            .clear-record-btn {
                width: 100%;
            }
        }
        @media (max-width: 359.98px) {
            .repayment-container .btn {
                font-size: .875rem;
                gap: .4rem;
                padding: .6rem .8rem;
            }
        }
    </style>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.4.0/jspdf.umd.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf-autotable/3.5.25/jspdf.plugin.autotable.min.js"></script>
</head>
<body>
    <header class="repayment-header">
        <h1>Repayment Details</h1>
    </header>
    <main class="container repayment-container">
        <div class="page-toolbar">
            <a href="index.php" class="btn btn-outline-secondary">
                <i class="bi bi-arrow-left" aria-hidden="true"></i>
                <span>Back to Dashboard</span>
            </a>
            <div class="page-toolbar__actions">
                <a href="full_information.php?loanId=<?= intval($loanId); ?>" class="btn btn-outline-secondary">
                    <i class="bi bi-info-circle" aria-hidden="true"></i>
                    <span>More Info</span>
                </a>
                <form method="post" class="d-inline-block">
                    <input type="hidden" name="send_email" value="1">
                    <input type="hidden" name="loanId" value="<?= intval($loanId); ?>">
                    <button type="submit" class="btn btn-primary">
                        <i class="bi bi-envelope" aria-hidden="true"></i>
                        <span>Send Email</span>
                    </button>
                </form>
            </div>
        </div>
        <?php if (!empty($email_message)): ?>
            <div class="alert alert-<?= htmlspecialchars($email_status); ?> text-center" role="alert">
                <?= htmlspecialchars($email_message); ?>
            </div>
        <?php endif; ?>
        <div class="card loan-summary-card mb-4">
            <div class="card-body">
                <h5 class="card-title">Loan Terms</h5>
                <div class="row g-3">
                    <div class="col-md-4">
                        <div class="loan-term-panel">
                            <h6 class="fw-bold">Borrower Information</h6>
                            <p class="mb-1"><strong>Borrower:</strong> <?php echo htmlspecialchars($loan['borrower_name']); ?></p>
                            <p class="mb-1"><strong>Phone:</strong> <?php echo htmlspecialchars($loan['phone_number']); ?></p>
                            <p class="mb-1"><strong>ID Number:</strong> <?php echo htmlspecialchars($loan['id_number']); ?></p>
                            <p class="mb-1"><strong>Loan Product:</strong> <?php echo htmlspecialchars($loan['loan_product_name']); ?></p>
                            <p class="mb-1"><strong>Guarantor Name:</strong> <?php echo htmlspecialchars(!empty($loan['guarantor_name']) ? $loan['guarantor_name'] : (!empty($guarantors) ? implode(', ', array_map(function($guarantor) { return $guarantor['full_name']; }, $guarantors)) : 'No guarantor recorded.')); ?></p>
                            <p class="mb-1"><strong>Guarantor Phone:</strong> <?php echo htmlspecialchars(!empty($loan['guarantor_phone']) ? $loan['guarantor_phone'] : (!empty($guarantors) ? implode(', ', array_filter(array_map(function($guarantor) { return $guarantor['phone'] ?? null; }, $guarantors))) : 'N/A')); ?></p>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="loan-term-panel">
                            <h6 class="fw-bold">Loan Summary</h6>
                            <p class="mb-1"><strong>Principal:</strong> <?php echo number_format($loan['principal_amount'], 2); ?> KES</p>
                            <p class="mb-1"><strong>Duration:</strong> <?php echo (int)($loan['loan_duration'] ?? 0); ?> <?php echo htmlspecialchars(strtoupper($loan['loan_duration_unit'] ?? 'months')); ?></p>
                            <p class="mb-1"><strong>Total Amount:</strong> <?php echo number_format($totalDue, 2); ?> KES</p>
                            <p class="mb-1"><strong>Total Paid:</strong> <?php echo number_format($totalPaid, 2); ?> KES<?php echo $overpayments > 0 ? ' <span class="text-success">(Overpaid by KSh ' . number_format($overpayments, 2) . ')</span>' : ''; ?></p>
                            <p class="mb-1"><strong>Balance:</strong> <?php echo number_format($balance, 2); ?> KES</p>
                            <p class="mb-1"><strong>Loan Officer:</strong> <?php echo !empty($loan['loan_officer_name']) ? htmlspecialchars($loan['loan_officer_name']) : 'Unassigned'; ?></p>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="loan-term-panel">
                            <h6 class="fw-bold">Arrears Summary</h6>
                            <p class="mb-1"><strong>Arrears Amount:</strong> <?php echo number_format($overdueAmount, 2); ?> KES</p>
                            <p class="mb-1"><strong>Release Date:</strong> <?php echo !empty($loan['loan_release_date']) ? date('d/m/Y', strtotime($loan['loan_release_date'])) : 'N/A'; ?></p>
                            <p class="mb-1"><strong>Projected Maturity Date:</strong> <?php echo $projectedMaturityDate ? $projectedMaturityDate->format('d/m/Y') : 'N/A'; ?></p>
                            <p class="mb-1"><strong>Overpayments:</strong> <?php echo number_format($overpayments, 2); ?> KES</p>
                            <p class="mb-1"><strong>Days in Arrears:</strong> <?php echo (int) $daysInArrears; ?></p>
                            <p class="mb-1"><strong>Days Overdue:</strong> <?php echo (int) $daysAfterProjectedMaturity; ?> (Accrued penalty: <?php echo number_format($accruedPenalty, 2); ?> KES)</p>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <h3 class="section-title">Payment Records</h3>
        <?php if (isset($_GET['saved'])): ?>
            <div class="alert alert-success">Payment records saved successfully.</div>
        <?php endif; ?>
        <?php if (isset($_GET['cleared'])): ?>
            <div class="alert alert-success">Payment record cleared successfully.</div>
        <?php endif; ?>
        <form method="POST" id="paymentRecordsForm">
            <div class="section-toolbar mb-3">
                <button type="button" id="addPaymentRow" class="btn btn-outline-primary">
                    <i class="bi bi-plus-lg" aria-hidden="true"></i>
                    <span>Add Payment Row</span>
                </button>
                <div class="payment-actions">
                    <button type="submit" name="save_payment_records" class="btn btn-primary">
                        <i class="bi bi-check2" aria-hidden="true"></i>
                        <span>Save Changes</span>
                    </button>
                    <button type="button" id="downloadPaymentRecords" class="btn btn-outline-primary">
                        <i class="bi bi-file-earmark-pdf" aria-hidden="true"></i>
                        <span>Download Payment Records</span>
                    </button>
                </div>
            </div>
            <div class="table-responsive repayment-table-frame">
            <table class="table table-bordered" id="paymentRecordsTable">
                <thead>
                    <tr>
                        <th scope="col">Payment Date</th>
                        <th scope="col">Amount Paid</th>
                        <th scope="col" class="no-export">Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($payment_records as $row_records): ?>
                        <tr>
                            <td data-label="Payment Date">
                                <input type="hidden" name="record_id[]" value="<?= intval($row_records['id']); ?>">
                                <input type="date" name="payment_date_record[]" class="form-control" value="<?= !empty($row_records['PaymentDate']) ? date('Y-m-d', strtotime($row_records['PaymentDate'])) : ''; ?>" required>
                            </td>
                            <td data-label="Amount Paid">
                                <input type="number" step="0.01" name="amount_paid_record[]" class="form-control" value="<?= number_format($row_records['Amount'], 2, '.', ''); ?>" required>
                            </td>
                            <td data-label="Action" class="text-center no-export">
                                <button type="button" class="btn btn-outline-danger btn-sm clear-record-btn" data-record-id="<?= intval($row_records['id']); ?>">
                                    <i class="bi bi-eraser" aria-hidden="true"></i>
                                    <span>Clear</span>
                                </button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (empty($payment_records)): ?>
                        <tr><td colspan="3">No payment records found.</td></tr>
                    <?php endif; ?>
                    <?php if (!empty($penaltyActions)): ?>
                        <tr class="penalty-writeoff-row">
                            <td data-label="Write-off Date"><span class="penalty-writeoff-label"><?php echo htmlspecialchars($penaltyWriteOffDate ?? 'N/A'); ?></span></td>
                            <td data-label="Amount">KSH <?php echo number_format($totalPenaltyWrittenOff, 2); ?></td>
                            <td data-label="Type" class="no-export">Write-off</td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
            </div>
            <div id="newPaymentRows"></div>
            <input type="hidden" name="loanId" value="<?= $loanId; ?>">
        </form>

        <form id="clearRecordForm" method="POST" style="display:none;">
            <input type="hidden" name="action" value="clear">
            <input type="hidden" name="record_id" id="clearRecordId" value="">
        </form>
        <div class="section-heading-row">
            <h3 class="section-title">Repayment Schedule</h3>
            <button id="downloadRepaymentHistory" class="btn btn-outline-primary">
                <i class="bi bi-download" aria-hidden="true"></i>
                <span>Download Repayment Schedule</span>
            </button>
        </div>
        <div class="table-responsive repayment-table-frame">
        <table class="table table-bordered" id="repaymentHistoryTable">
            <thead>
                <tr>
                    <th scope="col">Amount Due</th>
                    <th scope="col">Amount Paid</th>
                    <th scope="col">Repayment Date</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($adjusted_history as $row): ?>
                    <tr>
                        <td data-label="Amount Due"><?php echo number_format($row['amount_due'], 2); ?> KES</td>
                        <td data-label="Amount Paid"><?php echo number_format($row['paid'], 2); ?> KES</td>
                        <td data-label="Repayment Date"><?php echo htmlspecialchars($row['repayment_date']); ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (empty($adjusted_history)): ?>
                    <tr><td colspan="3">No repayment history found.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
        </div>
    </div>
    </main>
    <footer class="page-footer text-center mt-5">
        <p><em>Powered by AntonTech</em></p>
    </footer>
    <script>
        const loanDetails = {
            borrower: <?= json_encode($loan['borrower_name']); ?>,
            phone: <?= json_encode($loan['phone_number']); ?>,
            idNumber: <?= json_encode($loan['id_number']); ?>,
            loanProduct: <?= json_encode($loan['loan_product_name']); ?>,
            principal: <?= json_encode(number_format($loan['principal_amount'], 2)); ?>,
            totalAmount: <?= json_encode(number_format($totalDue, 2)); ?>,
            totalPaid: <?= json_encode(number_format($totalPaid, 2)); ?>,
            balance: <?= json_encode(number_format($balance, 2)); ?>,
            overpayments: <?= json_encode(number_format($overpayments, 2)); ?>,
            overdueAmount: <?= json_encode(number_format($overdueAmount, 2)); ?>,
            loanReleaseDate: <?= json_encode(!empty($loan['loan_release_date']) ? date('d/m/Y', strtotime($loan['loan_release_date'])) : 'N/A'); ?>,
            loanOfficer: <?= json_encode(!empty($loan['loan_officer_name']) ? $loan['loan_officer_name'] : 'Unassigned'); ?>
        };
        const guarantorDetails = <?= json_encode($guarantors); ?>;
        const arrearsSummary = {
            daysInArrears: <?= json_encode($daysInArrears); ?>,
            projectedMaturityDate: <?= json_encode($projectedMaturityDate ? $projectedMaturityDate->format('d/m/Y') : 'N/A'); ?>,
            daysAfterProjectedMaturity: <?= json_encode($daysAfterProjectedMaturity); ?>
        };

        document.addEventListener('DOMContentLoaded', function () {
            function generateLoanTermsLines() {
                return [
                    `Borrower: ${loanDetails.borrower}`,
                    `Phone Number: ${loanDetails.phone}`,
                    `ID Number: ${loanDetails.idNumber}`,
                    `Loan Product: ${loanDetails.loanProduct}`,
                    `Principal Amount: ${loanDetails.principal} KES`,
                    `Total Amount: ${loanDetails.totalAmount} KES`,
                    `Total Paid: ${loanDetails.totalPaid} KES`,
                    `Balance: ${loanDetails.balance} KES`,
                    `Loan Release Date: ${loanDetails.loanReleaseDate}`
                ];
            }

            async function loadImageAsDataUrl(url) {
                const response = await fetch(url);
                const blob = await response.blob();
                return await new Promise((resolve, reject) => {
                    const reader = new FileReader();
                    reader.onloadend = () => resolve(reader.result);
                    reader.onerror = reject;
                    reader.readAsDataURL(blob);
                });
            }

            async function downloadTableAsPDF(tableId, title, includeTerms = false) {
                const { jsPDF } = window.jspdf;
                const doc = new jsPDF({ unit: 'pt', format: 'a4' });
                const pageWidth = doc.internal.pageSize.getWidth();
                const margin = 40;
                let cursorY = 48;

                doc.setTextColor(33, 37, 41);
                doc.setFontSize(18);
                doc.setFont('helvetica', 'bold');

                if (includeTerms) {
                    try {
                        const logoDataUrl = await loadImageAsDataUrl('/assets/img/logo.png');
                        doc.addImage(logoDataUrl, 'PNG', margin, 12, 90, 28);
                    } catch (error) {
                        // Ignore logo errors and continue with the PDF
                    }

                    cursorY = 50;
                    doc.setFontSize(10);
                    doc.setFont('helvetica', 'bold');
                    doc.text('Loan Terms', margin + 220, cursorY, { align: 'center' });
                    cursorY += 16;

                    const sectionGap = 10;
                    const lineHeight = 12;
                    const colWidth = (pageWidth - margin * 2) / 3;
                    const leftX = margin;
                    const midX = margin + colWidth;
                    const rightX = margin + colWidth * 2;

                    doc.setFontSize(9);
                    doc.setFont('helvetica', 'bold');
                    doc.text('Borrower Information', leftX, cursorY);
                    doc.text('Loan Summary', midX, cursorY);
                    doc.text('Arrears Summary', rightX, cursorY);
                    cursorY += sectionGap;

                    doc.setFont('helvetica', 'normal');
                    const borrowerInfo = [
                        `Borrower: ${loanDetails.borrower}`,
                        `Phone: ${loanDetails.phone}`,
                        `ID Number: ${loanDetails.idNumber}`,
                        `Loan Product: ${loanDetails.loanProduct}`,
                        `Guarantor: ${guarantorDetails.length > 0 ? guarantorDetails.map(g => g.full_name).join(', ') : 'No guarantor recorded.'}`
                    ];
                    const guarantorContact = guarantorDetails.length > 0
                        ? guarantorDetails.map(g => `Phone: ${g.phone}${g.email ? ' • ' + g.email : ''}`).join(' | ')
                        : '';
                    if (guarantorContact) borrowerInfo.push(guarantorContact);

                    const loanSummary = [
                        `Principal: ${loanDetails.principal} KES`,
                        `Total Amount: ${loanDetails.totalAmount} KES`,
                        `Total Paid: ${loanDetails.totalPaid} KES${loanDetails.overpayments > 0 ? ' (Overpaid by KSh ' + loanDetails.overpayments + ')' : ''}`,
                        `Balance: ${loanDetails.balance} KES`,
                        `Release Date: ${loanDetails.loanReleaseDate}`,
                        `Loan Officer: ${loanDetails.loanOfficer}`
                    ];

                    const arrearsInfo = [
                        `Arrears Amount: ${loanDetails.overdueAmount} KES`,
                        `Overpayments: ${loanDetails.overpayments} KES`,
                        `Days in arrears: ${arrearsSummary.daysInArrears}`,
                        `Projected maturity date: ${arrearsSummary.projectedMaturityDate}`,
                        `Days overdue: ${arrearsSummary.daysAfterProjectedMaturity}`
                    ];

                    const maxRows = Math.max(borrowerInfo.length, loanSummary.length, arrearsInfo.length);
                    for (let i = 0; i < maxRows; i++) {
                        const y = cursorY + i * lineHeight;
                        if (borrowerInfo[i]) {
                            doc.text(borrowerInfo[i], leftX, y);
                        }
                        if (loanSummary[i]) {
                            doc.text(loanSummary[i], midX, y);
                        }
                        if (arrearsInfo[i]) {
                            doc.text(arrearsInfo[i], rightX, y);
                        }
                    }
                    cursorY += maxRows * lineHeight + 10;
                }

                const table = document.getElementById(tableId);
                const headers = ['Payment Date', 'Amount Paid'];
                const rows = Array.from(table.querySelectorAll('tbody tr')).map(row => {
                    const dateInput = row.querySelector('input[name="payment_date_record[]"], input[name="new_payment_date[]"]');
                    const amountInput = row.querySelector('input[name="amount_paid_record[]"], input[name="new_amount_paid[]"]');
                    const paymentDate = dateInput && dateInput.value ? new Date(dateInput.value).toLocaleDateString('en-GB') : 'N/A';
                    const amountPaid = amountInput && amountInput.value ? parseFloat(amountInput.value).toFixed(2) : '0.00';
                    return [paymentDate, `${amountPaid} KES`];
                }).filter(row => row[0] !== 'N/A' || row[1] !== '0.00 KES');

                doc.setFontSize(12);
                doc.setFont('helvetica', 'bold');
                doc.text('Payment History', margin, cursorY);
                cursorY += 16;

                doc.autoTable({
                    startY: cursorY,
                    head: [headers],
                    body: rows,
                    theme: 'grid',
                    headStyles: { fillColor: [232, 69, 69], textColor: [255, 255, 255], fontStyle: 'bold' },
                    styles: { fontSize: 9, cellPadding: 5 },
                    alternateRowStyles: { fillColor: [248, 249, 250] },
                    margin: { left: margin, right: margin }
                });

                const footerText = `Prepared for ${loanDetails.borrower} • Loan Officer: ${loanDetails.loanOfficer}`;
                doc.setFontSize(9);
                doc.setFont('helvetica', 'italic');
                doc.text(footerText, pageWidth / 2, doc.internal.pageSize.getHeight() - 20, { align: 'center' });

                doc.save(`${title.replace(/\s+/g, '_')}.pdf`);
            }

            async function downloadPaymentRecordsAsPDF() {
                await downloadTableAsPDF('paymentRecordsTable', 'Payment Records', true);
            }

            document.getElementById('addPaymentRow').addEventListener('click', function () {
                const tbody = document.querySelector('#paymentRecordsTable tbody');
                const tr = document.createElement('tr');
                tr.innerHTML = `
                    <td data-label="Payment Date">
                        <input type="hidden" name="record_id[]" value="0">
                        <input type="date" name="new_payment_date[]" class="form-control" required>
                    </td>
                    <td data-label="Amount Paid">
                        <input type="number" step="0.01" name="new_amount_paid[]" class="form-control" placeholder="0.00" required>
                    </td>
                    <td data-label="Action" class="text-center no-export">
                        <button type="button" class="btn btn-outline-danger btn-sm" onclick="this.closest('tr').remove();">
                            <i class="bi bi-x-lg" aria-hidden="true"></i>
                            <span>Remove</span>
                        </button>
                    </td>
                `;
                tbody.appendChild(tr);
            });

            document.querySelectorAll('.clear-record-btn').forEach(function (button) {
                button.addEventListener('click', function () {
                    const recordId = this.getAttribute('data-record-id');
                    document.getElementById('clearRecordId').value = recordId;
                    document.getElementById('clearRecordForm').submit();
                });
            });

            document.getElementById('downloadPaymentRecords').addEventListener('click', async function () {
                await downloadPaymentRecordsAsPDF();
            });

            document.getElementById('downloadRepaymentHistory').addEventListener('click', function () {
                downloadTableAsPDF('repaymentHistoryTable', 'Repayment Schedule', false);
            });
        });
    </script>
    <script src="assets/vendor/bootstrap/js/bootstrap.bundle.min.js"></script>
</body>
</html>

<?php 
$stmt_loan->close();
$stmt_history->close();
$conn->close();
?>
