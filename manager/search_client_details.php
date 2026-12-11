<?php
header('Content-Type: application/json');
include 'db.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
if (empty($_SESSION['email'])) {
    http_response_code(401);
    echo json_encode(['error' => 'Unauthorized']);
    exit();
}

$query = trim($_GET['query'] ?? '');
if ($query === '') {
    echo json_encode(['error' => 'Enter a client name or phone number.']);
    exit();
}

$search = '%' . $query . '%';
$sql_client = "SELECT b.id, b.full_name, b.mobile, b.unique_number, b.email,
                      b.loan_officer AS loan_officer_email,
                      COALESCE(u.name, '') AS loan_officer_name
               FROM borrowers b
               LEFT JOIN users u ON b.loan_officer = u.email
               WHERE b.full_name LIKE ? OR b.mobile LIKE ?
               ORDER BY b.full_name
               LIMIT 10";
$stmt_client = $conn->prepare($sql_client);
if (!$stmt_client) {
    http_response_code(500);
    echo json_encode(['error' => 'Unable to search clients.']);
    exit();
}

$stmt_client->bind_param('ss', $search, $search);
if (!$stmt_client->execute()) {
    $stmt_client->close();
    http_response_code(500);
    echo json_encode(['error' => 'Unable to search clients.']);
    exit();
}

$clientResult = $stmt_client->get_result();
$clients = [];
$clientIndexes = [];
$clientIds = [];
while ($client = $clientResult->fetch_assoc()) {
    $client['loans'] = [];
    $clientIndexes[(int) $client['id']] = count($clients);
    $clientIds[] = (int) $client['id'];
    $clients[] = $client;
}
$stmt_client->close();

if (!$clientIds) {
    echo json_encode([]);
    exit();
}

$borrowerIds = implode(',', $clientIds);
$sql_loans = "SELECT l.borrower, l.id, l.principal, l.total_amount, l.loan_duration,
                     l.loan_release_date,
                     COALESCE(r.paid_total, 0) + COALESCE(pa.penalty_total, 0) AS total_paid,
                     GREATEST(0, l.total_amount - COALESCE(r.paid_total, 0) - COALESCE(pa.penalty_total, 0)) AS dues_arrears,
                     CASE
                         WHEN LOWER(TRIM(COALESCE(l.loan_status, ''))) LIKE '%roll%' THEN 'Rolled Over'
                         WHEN l.total_amount - COALESCE(r.paid_total, 0) - COALESCE(pa.penalty_total, 0) <= 0 THEN 'Cleared'
                         WHEN COALESCE(pdr.payment_total, 0) + COALESCE(pa.penalty_total, 0)
                              > COALESCE(r.scheduled_total, 0) THEN 'Cleared'
                         ELSE 'Not Cleared'
                     END AS loan_status
              FROM loan_applications l
              LEFT JOIN (
                  SELECT repayments.loan_id,
                         SUM(repayments.paid) AS paid_total,
                         SUM(repayments.amount) AS scheduled_total
                  FROM repayments
                  INNER JOIN loan_applications scoped_loans ON scoped_loans.id = repayments.loan_id
                  WHERE scoped_loans.borrower IN ($borrowerIds)
                  GROUP BY repayments.loan_id
              ) r ON r.loan_id = l.id
              LEFT JOIN (
                  SELECT penalty_actions.loan_id, SUM(penalty_actions.amount) AS penalty_total
                  FROM penalty_actions
                  INNER JOIN loan_applications scoped_loans ON scoped_loans.id = penalty_actions.loan_id
                  WHERE scoped_loans.borrower IN ($borrowerIds)
                  GROUP BY penalty_actions.loan_id
              ) pa ON pa.loan_id = l.id
              LEFT JOIN (
                  SELECT payment_date_records.loan_id, SUM(payment_date_records.Amount) AS payment_total
                  FROM payment_date_records
                  INNER JOIN loan_applications scoped_loans ON scoped_loans.id = payment_date_records.loan_id
                  WHERE scoped_loans.borrower IN ($borrowerIds)
                  GROUP BY payment_date_records.loan_id
              ) pdr ON pdr.loan_id = l.id
              WHERE l.borrower IN ($borrowerIds)
              ORDER BY l.borrower, l.loan_release_date DESC, l.id DESC";
$loanResult = $conn->query($sql_loans);
if (!$loanResult) {
    http_response_code(500);
    echo json_encode(['error' => 'Unable to retrieve client loan details.']);
    exit();
}

while ($loan = $loanResult->fetch_assoc()) {
    $clientIndex = $clientIndexes[(int) $loan['borrower']] ?? null;
    if ($clientIndex !== null) {
        unset($loan['borrower']);
        $clients[$clientIndex]['loans'][] = $loan;
    }
}

echo json_encode($clients);
?>
