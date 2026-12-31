<?php
ini_set('display_startup_errors', 1);
error_reporting(E_ALL); 

// Start session only if not already started
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Ensure session variable is set
if (!isset($_SESSION['email'])) {
    die("Access denied. No session found.");
}

include_once('db.php');
include_once('../includes/functions.php');

$email = (string) $_SESSION['email'];
$profileStmt = $conn->prepare(
    "SELECT u.id, u.name, u.email, u.phone, a.area_name
     FROM users u
     LEFT JOIN areas a ON a.area_id = u.area
     WHERE u.email = ? AND u.role_id = '2'
     LIMIT 1"
);
if (!$profileStmt) {
    throw new RuntimeException('Unable to prepare the loan officer profile query: ' . $conn->error);
}
$profileStmt->bind_param('s', $email);
if (!$profileStmt->execute()) {
    throw new RuntimeException('Unable to load the loan officer profile: ' . $profileStmt->error);
}
$officerProfile = $profileStmt->get_result()->fetch_assoc();
if (!$officerProfile) {
    http_response_code(403);
    exit('The loan officer profile could not be found.');
}
$officerId = (int) $officerProfile['id'];

$profileUploadDirectory = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'loan_officer_profiles';
$profilePhotoExtensions = ['jpg', 'png', 'webp'];

if (empty($_SESSION['loan_officer_profile_csrf'])) {
    $_SESSION['loan_officer_profile_csrf'] = bin2hex(random_bytes(32));
}
$profileCsrfToken = (string) $_SESSION['loan_officer_profile_csrf'];
$profileFlash = $_SESSION['loan_officer_profile_flash'] ?? null;
unset($_SESSION['loan_officer_profile_flash']);

$profileErrors = [];
$profileFormOpen = false;
$profileFormName = (string) $officerProfile['name'];
$profileFormPhone = (string) ($officerProfile['phone'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_officer_profile'])) {
    $profileFormOpen = true;
    $submittedName = $_POST['name'] ?? '';
    $submittedPhone = $_POST['phone'] ?? '';
    $submittedToken = $_POST['csrf_token'] ?? '';
    $profileFormName = is_string($submittedName) ? trim($submittedName) : '';
    $profileFormPhone = is_string($submittedPhone) ? trim($submittedPhone) : '';
    $submittedToken = is_string($submittedToken) ? $submittedToken : '';

    if (!hash_equals($profileCsrfToken, $submittedToken)) {
        $profileErrors[] = 'Your session could not be verified. Reload the page and try again.';
    }
    $nameLength = function_exists('mb_strlen')
        ? mb_strlen($profileFormName, 'UTF-8')
        : strlen($profileFormName);
    if ($profileFormName === '' || $nameLength > 100) {
        $profileErrors[] = 'Enter a name of 1 to 100 characters.';
    }
    if ($profileFormPhone !== '' && !preg_match('/^[0-9]{7,10}$/D', $profileFormPhone)) {
        $profileErrors[] = 'Enter a phone number containing 7 to 10 digits.';
    }

    $photoExtension = null;
    $photoUpload = $_FILES['profile_photo'] ?? null;
    if (is_array($photoUpload) && ($photoUpload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        if (($photoUpload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $profileErrors[] = 'The profile photo could not be uploaded. Please select it again.';
        } elseif ((int) ($photoUpload['size'] ?? 0) > 5 * 1024 * 1024) {
            $profileErrors[] = 'The profile photo must be 5 MB or smaller.';
        } else {
            $imageInfo = @getimagesize((string) ($photoUpload['tmp_name'] ?? ''));
            $imageExtensions = [
                IMAGETYPE_JPEG => 'jpg',
                IMAGETYPE_PNG => 'png',
            ];
            if (defined('IMAGETYPE_WEBP')) {
                $imageExtensions[IMAGETYPE_WEBP] = 'webp';
            }
            if ($imageInfo === false || !isset($imageExtensions[$imageInfo[2] ?? 0])) {
                $profileErrors[] = 'Choose a valid JPEG, PNG, or WebP image.';
            } elseif (($imageInfo[0] * $imageInfo[1]) > 20000000) {
                $profileErrors[] = 'The profile photo dimensions must be 20 megapixels or smaller.';
            } else {
                $photoExtension = $imageExtensions[$imageInfo[2]];
            }
        }
    }

    $stagedPhotoPath = null;
    if (empty($profileErrors) && $photoExtension !== null) {
        if (!is_dir($profileUploadDirectory) && !@mkdir($profileUploadDirectory, 0755, true) && !is_dir($profileUploadDirectory)) {
            $profileErrors[] = 'The profile photo directory could not be created.';
        } else {
            $stagedPhotoPath = $profileUploadDirectory . DIRECTORY_SEPARATOR . '.profile-' . (int) $officerProfile['id'] . '-' . bin2hex(random_bytes(12)) . '.tmp';
            if (!move_uploaded_file((string) $photoUpload['tmp_name'], $stagedPhotoPath)) {
                $stagedPhotoPath = null;
                $profileErrors[] = 'The profile photo could not be saved. Please try again.';
            }
        }
    }

    if (empty($profileErrors)) {
        try {
            $updateProfileStmt = $conn->prepare("UPDATE users SET name = ?, phone = ? WHERE id = ? AND role_id = '2'");
            if (!$updateProfileStmt) {
                throw new RuntimeException('Unable to prepare the profile update: ' . $conn->error);
            }
            $updateProfileStmt->bind_param('ssi', $profileFormName, $profileFormPhone, $officerId);
            if (!$updateProfileStmt->execute()) {
                throw new RuntimeException('Unable to update the profile: ' . $updateProfileStmt->error);
            }
        } catch (RuntimeException $exception) {
            if ($stagedPhotoPath !== null && is_file($stagedPhotoPath)) {
                if (!@unlink($stagedPhotoPath)) {
                    error_log('Unable to remove a staged loan officer profile photo.');
                }
            }
            error_log($exception->getMessage());
            $profileErrors[] = 'Your profile could not be saved. Please try again.';
        }

        if (empty($profileErrors)) {
            $flashType = 'success';
            $flashMessage = 'Your profile has been updated.';
            if ($stagedPhotoPath !== null) {
                $targetPhotoPath = $profileUploadDirectory . DIRECTORY_SEPARATOR . 'officer-' . (int) $officerProfile['id'] . '.' . $photoExtension;
                if (!@copy($stagedPhotoPath, $targetPhotoPath)) {
                    error_log('Unable to save the uploaded loan officer profile photo.');
                    $flashType = 'warning';
                    $flashMessage = 'Your profile details were saved, but the photo could not be updated.';
                } else {
                    foreach ($profilePhotoExtensions as $extension) {
                        $existingPhotoPath = $profileUploadDirectory . DIRECTORY_SEPARATOR . 'officer-' . (int) $officerProfile['id'] . '.' . $extension;
                        if ($extension !== $photoExtension && is_file($existingPhotoPath) && !@unlink($existingPhotoPath)) {
                            error_log('Unable to remove an old loan officer profile photo.');
                        }
                    }
                }
                if (is_file($stagedPhotoPath) && !@unlink($stagedPhotoPath)) {
                    error_log('Unable to remove a staged loan officer profile photo.');
                }
            }
            $_SESSION['loan_officer_profile_flash'] = [
                'type' => $flashType,
                'message' => $flashMessage,
            ];
            $_SESSION['loan_officer_profile_csrf'] = bin2hex(random_bytes(32));
            header('Location: index.php');
            exit();
        }
    }
    if ($stagedPhotoPath !== null && is_file($stagedPhotoPath)) {
        if (!@unlink($stagedPhotoPath)) {
            error_log('Unable to remove a staged loan officer profile photo.');
        }
    }
}

$profilePhotoUrl = '';
foreach ($profilePhotoExtensions as $extension) {
    $photoPath = $profileUploadDirectory . DIRECTORY_SEPARATOR . 'officer-' . (int) $officerProfile['id'] . '.' . $extension;
    if (is_file($photoPath)) {
        $profilePhotoUrl = '../uploads/loan_officer_profiles/officer-' . (int) $officerProfile['id'] . '.' . $extension . '?v=' . filemtime($photoPath);
        break;
    }
}

// Keep portfolio balances consistent with manager/manager_dashboard.php.
$sql_portfolio_balances = "SELECT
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
WHERE loan_applications.loan_status = 'approved'
  AND users.id = ?";
$stmt_portfolio_balances = $conn->prepare($sql_portfolio_balances);
if (!$stmt_portfolio_balances) {
    throw new RuntimeException('Unable to prepare the loan officer portfolio query: ' . $conn->error);
}
$stmt_portfolio_balances->bind_param('i', $officerId);
if (!$stmt_portfolio_balances->execute()) {
    throw new RuntimeException('Unable to load the loan officer portfolio: ' . $stmt_portfolio_balances->error);
}
$portfolioBalances = $stmt_portfolio_balances->get_result()->fetch_assoc();
$stmt_portfolio_balances->close();
$total_outstanding_loan_balance = (float) ($portfolioBalances['total_outstanding_loan_balance'] ?? 0);
$total_overdue_amount = (float) ($portfolioBalances['total_arrears'] ?? 0);

$overdue_summary = getOverdueRepaymentSummary($conn, ['officer_email' => $email]);

// Fetch total disbursed loans (Filtered by Loan Officer)
$sql_total_loans = "SELECT CEIL(SUM(loan_applications.total_amount)) AS total_loans 
                    FROM loan_applications 
                    INNER JOIN borrowers ON loan_applications.borrower = borrowers.id 
                    WHERE loan_applications.loan_status = 'approved' 
                      AND borrowers.loan_officer = ?";
$stmt_total_loans = $conn->prepare($sql_total_loans);
$stmt_total_loans->bind_param("s", $email);
$stmt_total_loans->execute();
$total_loan_amount = $stmt_total_loans->get_result()->fetch_assoc()['total_loans'] ?? 0;

// Calculate the performing book and PAR using the manager dashboard definitions.
$performing_book = max(0, $total_outstanding_loan_balance - $total_overdue_amount);

$loan_book = $performing_book + $total_overdue_amount;
$par = ($loan_book > 0) ? ($total_overdue_amount / $loan_book) * 100 : 0;

// Fetch total due amount for today (Filtered by Loan Officer)
$sql_due_loans = "SELECT CEIL(SUM(amount - paid)) AS total_due_loans 
                  FROM repayments 
                  INNER JOIN loan_applications ON repayments.loan_id = loan_applications.id 
                  INNER JOIN borrowers ON loan_applications.borrower = borrowers.id 
                  WHERE repayment_date = CURDATE() 
                    AND loan_applications.loan_status = 'approved' 
                    AND borrowers.loan_officer = ?
                    AND (amount - paid) > 0";
$stmt_due_loans = $conn->prepare($sql_due_loans);
$stmt_due_loans->bind_param("s", $email);
$stmt_due_loans->execute();
$total_due_loans = $stmt_due_loans->get_result()->fetch_assoc()['total_due_loans'] ?? 0;

// Calculate the share of scheduled installments due today that have been collected.
$sql_collection_rate = "SELECT
                            COALESCE(SUM(GREATEST(COALESCE(repayments.amount, 0), 0)), 0) AS scheduled_due_today,
                            COALESCE(SUM(LEAST(
                                GREATEST(COALESCE(repayments.paid, 0), 0),
                                GREATEST(COALESCE(repayments.amount, 0), 0)
                            )), 0) AS collected_due_today
                        FROM repayments
                        INNER JOIN loan_applications ON repayments.loan_id = loan_applications.id
                        INNER JOIN borrowers ON loan_applications.borrower = borrowers.id
                        INNER JOIN users ON borrowers.loan_officer = users.email
                        WHERE repayments.repayment_date = CURDATE()
                          AND loan_applications.loan_status = 'approved'
                          AND users.id = ?";
$stmt_collection_rate = $conn->prepare($sql_collection_rate);
if (!$stmt_collection_rate) {
    throw new RuntimeException('Unable to prepare the loan officer collection-rate query: ' . $conn->error);
}
$stmt_collection_rate->bind_param('i', $officerId);
if (!$stmt_collection_rate->execute()) {
    throw new RuntimeException('Unable to load the loan officer collection rate: ' . $stmt_collection_rate->error);
}
$collectionTotals = $stmt_collection_rate->get_result()->fetch_assoc();
$stmt_collection_rate->close();
$scheduled_due_today = (float) ($collectionTotals['scheduled_due_today'] ?? 0);
$collected_due_today = (float) ($collectionTotals['collected_due_today'] ?? 0);
$collection_rate = $scheduled_due_today > 0
    ? ($collected_due_today / $scheduled_due_today) * 100
    : 0;

// Match the manager dashboard's active-client definition: positive approved-loan balance.
$sql_total_clients = "SELECT COUNT(*) AS total_clients
                      FROM (
                          SELECT borrowers.id
                          FROM borrowers
                          LEFT JOIN loan_applications ON borrowers.id = loan_applications.borrower
                          LEFT JOIN repayments ON loan_applications.id = repayments.loan_id
                          LEFT JOIN users ON borrowers.loan_officer = users.email
                          WHERE loan_applications.loan_status = 'approved'
                            AND users.id = ?
                          GROUP BY borrowers.id
                          HAVING SUM(COALESCE(repayments.amount - repayments.paid, 0))
                              - COALESCE((
                                  SELECT SUM(pa.amount)
                                  FROM penalty_actions pa
                                  INNER JOIN loan_applications pla ON pla.id = pa.loan_id
                                  WHERE pla.borrower = borrowers.id
                              ), 0) > 0
                      ) AS clients_with_balance";
$stmt_total_clients = $conn->prepare($sql_total_clients);
if (!$stmt_total_clients) {
    throw new RuntimeException('Unable to prepare the active-client query: ' . $conn->error);
}
$stmt_total_clients->bind_param('i', $officerId);
if (!$stmt_total_clients->execute()) {
    throw new RuntimeException('Unable to load active clients: ' . $stmt_total_clients->error);
}
$total_clients = $stmt_total_clients->get_result()->fetch_assoc()['total_clients'] ?? 0;
$stmt_total_clients->close();

$clients_in_arrears = (int) ($overdue_summary['total_overdue_count'] ?? 0);
$arrears_client_percentage = $total_clients > 0
    ? ($clients_in_arrears / $total_clients) * 100
    : 0;

// Fetch names of clients with due repayments today and their due amounts filtered by loan officer
$sql_clients_due_today = "SELECT 
    borrowers.full_name AS client_name,
    SUM(repayments.amount - repayments.paid) AS due_amount
FROM 
    borrowers
INNER JOIN 
    loan_applications ON borrowers.id = loan_applications.borrower
INNER JOIN 
    repayments ON loan_applications.id = repayments.loan_id
WHERE 
    repayments.repayment_date = CURDATE()
    AND loan_applications.loan_status = 'approved'
    AND (repayments.amount - repayments.paid) > 0
    AND borrowers.loan_officer = ?
GROUP BY
    borrowers.id, borrowers.full_name
ORDER BY due_amount DESC";

$stmt_clients_due_today = $conn->prepare($sql_clients_due_today);
$stmt_clients_due_today->bind_param("s", $email);
$stmt_clients_due_today->execute();
$result_clients_due_today = $stmt_clients_due_today->get_result();

// Fetch recent repayments
$sql_recent_repayments = "SELECT 
    borrowers.full_name AS client_name,
    repayments.paid AS repaid_amount,
    DATE_FORMAT(repayments.repayment_date, '%d/%m/%Y') AS repayment_date
FROM 
    borrowers
INNER JOIN 
    loan_applications ON borrowers.id = loan_applications.borrower
INNER JOIN 
    repayments ON loan_applications.id = repayments.loan_id
WHERE 
    repayments.paid > 0
    AND borrowers.loan_officer = ?
ORDER BY repayments.repayment_date DESC
LIMIT 15";

$stmt_recent_repayments = $conn->prepare($sql_recent_repayments);
$stmt_recent_repayments->bind_param("s", $email);
$stmt_recent_repayments->execute();
$result_recent_repayments = $stmt_recent_repayments->get_result();
$recent_repayments = [];
while ($row = $result_recent_repayments->fetch_assoc()) {
    $recent_repayments[] = htmlspecialchars($row['client_name']) . " repaid KSH " . number_format($row['repaid_amount'], 2) . " on " . htmlspecialchars($row['repayment_date']);
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Loan Officer Dashboard | Inua Premium</title>
    <link href="/assets/img/logo.png" rel="icon">
    <link href="/assets/img/logo.png" rel="apple-touch-icon">
    <link href="https://fonts.googleapis.com/css2?family=Open+Sans&family=Montserrat&family=Poppins&display=swap" rel="stylesheet">
    <link href="assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="assets/vendor/bootstrap-icons/bootstrap-icons.css" rel="stylesheet">
    <link href="assets/css/style.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="../manager/assets/css/manager-responsive.css?v=<?php echo filemtime(__DIR__ . '/../manager/assets/css/manager-responsive.css'); ?>" rel="stylesheet">
    <style>
        :root {
            --ink: #172331;
            --muted: #687582;
            --line: #dbe3e8;
            --paper: #fff;
            --canvas: #f2f5f6;
            --teal: #147d78;
            --gold: #c7973e;
        }

        body {
            background: var(--canvas);
            color: var(--ink);
            font-family: "Trebuchet MS", Arial, sans-serif;
            margin: 0;
        }

        .loan-officer-page {
            min-height: 100vh;
        }

        #sidebarWrapper {
            background: #fff;
            border-right: 1px solid var(--line);
            box-sizing: border-box;
            box-shadow: 5px 0 18px rgba(23, 35, 49, .04);
            height: calc(100vh - 70px);
            height: calc(100dvh - 70px);
            left: 0;
            max-height: calc(100vh - 70px);
            overflow-x: hidden;
            overflow-y: auto;
            position: fixed;
            top: 70px;
            transform: translateX(0);
            transition: transform .3s ease;
            width: 250px;
            z-index: 1045;
        }

        #sidebarWrapper.collapsed {
            transform: translateX(-105%);
        }

        #sidebarWrapper .sidebar {
            background: #fff;
            border: 0;
            box-shadow: none;
            box-sizing: border-box;
            height: auto;
            max-height: none;
            overflow: visible;
            padding: 14px 12px;
            position: static;
            width: 100%;
        }

        #sidebarWrapper .sidebar-nav {
            box-sizing: border-box;
            min-height: 100%;
            padding: 0 0 80px;
        }

        #sidebarWrapper .sidebar-nav .nav-item {
            margin: 0 0 4px;
        }

        #sidebarWrapper .sidebar .nav-link {
            align-items: center;
            background: transparent;
            border-left: 3px solid transparent;
            border-radius: 8px;
            color: #344956;
            display: flex;
            font-size: .9rem;
            font-weight: 600;
            gap: 10px;
            line-height: 1.35;
            min-height: 44px;
            padding: 9px 10px;
            transition: background-color .18s ease, color .18s ease, border-color .18s ease;
        }

        #sidebarWrapper .sidebar .nav-link > i:first-child {
            color: #71838e;
            flex: 0 0 20px;
            font-size: 1rem;
            margin: 0;
            text-align: center;
        }

        #sidebarWrapper .sidebar .nav-link > span {
            flex: 1 1 auto;
            min-width: 0;
            overflow-wrap: anywhere;
        }

        #sidebarWrapper .sidebar .nav-link:hover {
            background: #f2f7f6;
            color: #126d67;
        }

        #sidebarWrapper .sidebar .nav-link.active,
        #sidebarWrapper .sidebar .nav-link[aria-current="page"] {
            background: #e8f4f2;
            border-left-color: var(--teal);
            color: #126d67;
        }

        #sidebarWrapper .sidebar .nav-link.active > i:first-child,
        #sidebarWrapper .sidebar .nav-link[aria-current="page"] > i:first-child {
            color: var(--teal);
        }

        #sidebarWrapper .sidebar .nav-chevron {
            color: #84939c;
            flex: 0 0 auto;
            font-size: .72rem;
            margin: 0 0 0 auto !important;
        }

        #sidebarWrapper .sidebar .collapse {
            border-left: 1px solid #dfe7ea;
            margin: 3px 0 8px 20px;
            overflow: visible;
            padding: 3px 0 3px 8px;
        }

        #sidebarWrapper .sidebar .collapse .nav-link {
            font-size: .84rem;
            font-weight: 500;
            min-height: 40px;
            padding: 8px 9px;
        }

        .main {
            margin-left: 250px;
            min-width: 0;
            padding: 28px 22px 60px;
            transition: margin-left .3s ease;
        }

        .main.sidebar-collapsed {
            margin-left: 0 !important;
        }

        #header {
            background: linear-gradient(110deg, #173b4c, #147d78) !important;
            border-bottom: 3px solid var(--gold);
            box-shadow: 0 4px 16px rgba(23, 35, 49, .16);
        }

        #header #navmenu button,
        #header #navmenu a {
            border-radius: 6px;
            transition: background-color .18s ease, color .18s ease;
        }

        #header #navmenu button:hover,
        #header #navmenu a:hover {
            background: rgba(255, 255, 255, .14);
            color: #fff;
        }

        #sidebarWrapper .sidebar-nav {
            min-height: 0;
            padding-bottom: 16px;
        }

        #sidebarWrapper .loan-officer-sidebar-profile {
            background: linear-gradient(145deg, #173b4c, #147d78);
            border-radius: 10px;
            box-shadow: 0 5px 14px rgba(23, 35, 49, .14);
            color: #fff;
            margin: 2px 0 14px;
            padding: 12px;
        }

        #sidebarWrapper .sidebar-profile-identity {
            align-items: center;
            display: flex;
            gap: 10px;
            min-width: 0;
        }

        #sidebarWrapper .sidebar-profile-avatar {
            align-items: center;
            background: rgba(255, 255, 255, .16);
            border: 2px solid rgba(255, 255, 255, .7);
            border-radius: 50%;
            color: #fff;
            display: flex;
            flex: 0 0 48px;
            height: 48px;
            justify-content: center;
            overflow: hidden;
            width: 48px;
        }

        #sidebarWrapper .sidebar-profile-avatar img {
            height: 100%;
            object-fit: cover;
            width: 100%;
        }

        #sidebarWrapper .sidebar-profile-avatar i {
            font-size: 1.5rem;
        }

        #sidebarWrapper .sidebar-profile-label {
            color: #e5c579;
            display: block;
            font-size: .58rem;
            font-weight: 700;
            letter-spacing: .08em;
            margin-bottom: 3px;
            text-transform: uppercase;
        }

        #sidebarWrapper .sidebar-profile-name {
            color: #fff;
            display: block;
            font-size: .86rem;
            line-height: 1.25;
            overflow-wrap: anywhere;
        }

        #sidebarWrapper .sidebar-profile-disclosure {
            border-top: 1px solid rgba(255, 255, 255, .2);
            margin-top: 11px;
            padding-top: 8px;
        }

        #sidebarWrapper .sidebar-profile-disclosure summary,
        #sidebarWrapper .sidebar-profile-editor summary {
            align-items: center;
            color: #f0f5f6;
            cursor: pointer;
            display: flex;
            font-size: .75rem;
            font-weight: 600;
            justify-content: space-between;
            list-style: none;
            min-height: 32px;
        }

        #sidebarWrapper .sidebar-profile-disclosure summary::-webkit-details-marker,
        #sidebarWrapper .sidebar-profile-editor summary::-webkit-details-marker {
            display: none;
        }

        #sidebarWrapper .sidebar-profile-disclosure summary > i,
        #sidebarWrapper .sidebar-profile-editor summary > i {
            color: #e5c579;
            transition: transform .18s ease;
        }

        #sidebarWrapper .sidebar-profile-disclosure[open] summary > i,
        #sidebarWrapper .sidebar-profile-editor[open] summary > i {
            transform: rotate(180deg);
        }

        #sidebarWrapper .sidebar-profile-details {
            display: grid;
            gap: 8px;
            margin-top: 8px;
        }

        #sidebarWrapper .sidebar-profile-detail span {
            color: #c3d0d6;
            display: block;
            font-size: .61rem;
            font-weight: 700;
            letter-spacing: .06em;
            text-transform: uppercase;
        }

        #sidebarWrapper .sidebar-profile-detail strong {
            color: #fff;
            display: block;
            font-size: .75rem;
            overflow-wrap: anywhere;
        }

        #sidebarWrapper .sidebar-profile-editor {
            border-top: 1px solid rgba(255, 255, 255, .2);
            margin-top: 7px;
            padding-top: 6px;
        }

        #sidebarWrapper .sidebar-profile-editor form {
            border-top: 1px solid rgba(255, 255, 255, .16);
            display: grid;
            gap: 9px;
            margin-top: 8px;
            padding-top: 10px;
        }

        #sidebarWrapper .sidebar-profile-editor .form-label {
            color: #edf3f5;
            font-size: .72rem;
            font-weight: 600;
            margin-bottom: 4px;
        }

        #sidebarWrapper .sidebar-profile-editor .form-control {
            font-size: .78rem;
            min-height: 38px;
            padding: 7px 8px;
        }

        #sidebarWrapper .sidebar-profile-photo-help {
            color: #c3d0d6;
            display: block;
            font-size: .65rem;
            margin-top: 4px;
        }

        #sidebarWrapper .sidebar-profile-photo-preview {
            align-items: center;
            background: rgba(255, 255, 255, .12);
            border-radius: 6px;
            display: flex;
            height: 44px;
            justify-content: center;
            margin-top: 7px;
            overflow: hidden;
            width: 44px;
        }

        #sidebarWrapper .sidebar-profile-photo-preview img {
            height: 100%;
            object-fit: cover;
            width: 100%;
        }

        #sidebarWrapper .sidebar-profile-photo-preview i {
            color: #fff;
            font-size: 1.4rem;
        }

        #sidebarWrapper .sidebar-profile-actions .btn {
            font-size: .78rem;
            min-height: 38px;
            width: 100%;
        }

        #sidebarWrapper .sidebar-profile-alert {
            font-size: .72rem;
            margin: 0 0 9px;
            padding: 8px;
        }

        .dashboard-content {
            margin: 18px auto 0;
            max-width: 1280px;
            padding: 0;
        }

        .dashboard-notices {
            display: grid;
            gap: 10px;
            margin: 18px 0;
        }

        .dashboard-notice {
            background: var(--paper);
            border: 1px solid var(--line);
            color: var(--ink);
            display: block;
            font-size: .86rem;
            font-weight: 600;
            margin: 0;
            min-height: 42px;
            overflow: hidden;
            padding: 11px 14px;
            white-space: nowrap;
        }

        .dashboard-notice-arrears {
            border-left: 4px solid #a95d55;
        }

        .dashboard-notice-due {
            border-left: 4px solid var(--teal);
        }

        .dashboard-notices .notice-arrears {
            color: #8f3d37;
            margin-right: 26px;
        }

        .dashboard-notices .notice-due {
            color: #146b67;
            margin-right: 26px;
        }

        .dashboard-metrics {
            display: grid;
            gap: 14px;
            grid-template-columns: repeat(4, minmax(0, 1fr));
        }

        .dashboard-metrics a {
            color: inherit;
            text-decoration: none;
        }

        .metric {
            background: var(--paper);
            border: 1px solid var(--line);
            border-left: 4px solid var(--teal);
            border-radius: 8px;
            box-shadow: 0 3px 12px rgba(23, 35, 49, .05);
            min-width: 0;
            padding: 18px 20px;
            text-align: left;
            transition: border-color .2s ease, transform .2s ease, box-shadow .2s ease;
        }

        .metric:nth-child(2),
        .metric:nth-child(6) {
            border-left-color: var(--gold);
        }

        .metric:nth-child(3),
        .metric:nth-child(7) {
            border-left-color: #5b7180;
        }

        .metric:nth-child(4),
        .metric:nth-child(8) {
            border-left-color: #a95d55;
        }

        .metric:hover {
            box-shadow: 0 7px 18px rgba(23, 35, 49, .1);
            transform: translateY(-2px);
        }

        .metric h2 {
            color: var(--ink);
            font-family: Georgia, serif;
            font-size: clamp(1.05rem, 1.6vw, 1.45rem);
            margin: 8px 0 0;
            overflow-wrap: anywhere;
        }

        .metric p {
            color: var(--muted);
            font-size: .74rem;
            letter-spacing: .08em;
            margin: 0;
            text-transform: uppercase;
        }

        @media (max-width: 1199px) {
            #sidebarWrapper {
                height: calc(100vh - 70px);
                height: calc(100dvh - 70px);
                max-width: calc(100vw - 32px);
                transform: translateX(-105%);
                width: min(280px, calc(100vw - 32px));
            }

            #sidebarWrapper.collapsed {
                transform: translateX(0);
            }

            .main,
            .main.sidebar-collapsed {
                margin-left: 0 !important;
                padding: 22px 18px 40px;
            }

            .dashboard-metrics {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        @media (max-width: 600px) {
            #header {
                padding: 8px 0 !important;
            }

            #header .container-fluid {
                flex-wrap: wrap;
                gap: 4px;
                padding-left: 12px;
                padding-right: 12px;
            }

            #header .sitename {
                font-size: clamp(14px, 4vw, 19px) !important;
            }

            #header .sitename img {
                height: 32px !important;
                margin-right: 6px !important;
            }

            #navmenu {
                gap: 5px;
            }

            #navmenu > button {
                margin-right: 6px !important;
            }

            #navmenu ul {
                gap: 8px !important;
            }

            #navmenu ul a {
                font-size: 14px !important;
                padding: 4px !important;
            }

            .main,
            .main.sidebar-collapsed {
                padding: 16px 12px 32px;
            }

            .dashboard-metrics {
                gap: 10px;
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .metric {
                padding: 14px 12px;
            }

            .metric h2 {
                font-size: clamp(.9rem, 4.1vw, 1.2rem);
            }

            .metric p {
                font-size: .64rem;
                letter-spacing: .045em;
            }

            .dashboard-notice {
                font-size: .78rem;
                padding: 10px 12px;
            }
        }

        @media (max-width: 359px) {
            .dashboard-metrics {
                grid-template-columns: 1fr;
            }
        }
    </style>
</head>
<body class="loan-officer-page">
<?php include 'includes/header.php'; ?>
<div class="sidebar" id="sidebarWrapper">
    <?php include '../includes/sidebar.php'; ?>
</div>

<main class="main" id="mainContent">
    <div class="container-fluid dashboard-content">
        <div class="dashboard-notices" aria-label="Client payment notices">
            <?php if (!empty($overdue_summary['rows'])): ?>
                <marquee class="dashboard-notice dashboard-notice-arrears" behavior="scroll" direction="left" scrollamount="3">
                    <?php foreach ($overdue_summary['rows'] as $row): ?>
                        <span class="notice-arrears">
                            <?= htmlspecialchars((string) $row['borrower_name'], ENT_QUOTES, 'UTF-8') . " (Arrears: KSH " . number_format((float) $row['total_overdue'], 2) . ")"; ?>
                        </span>
                    <?php endforeach; ?>
                </marquee>
            <?php else: ?>
                <div class="dashboard-notice dashboard-notice-arrears">No clients currently have overdue repayments.</div>
            <?php endif; ?>
            <?php if ($result_clients_due_today->num_rows > 0): ?>
                <marquee class="dashboard-notice dashboard-notice-due" behavior="scroll" direction="left" scrollamount="3">
                    <?php while ($row = $result_clients_due_today->fetch_assoc()): ?>
                        <span class="notice-due">
                            <?= htmlspecialchars($row['client_name']) . " (Due Today: KSH " . number_format($row['due_amount'], 2) . ")"; ?>
                        </span>
                    <?php endwhile; ?>
                </marquee>
            <?php else: ?>
                <div class="dashboard-notice dashboard-notice-due">No repayments are due today.</div>
            <?php endif; ?>
        </div>
        <div class="dashboard-metrics">
            <a href="overdue_repayments.php" class="metric">
                <h2>KSH <?php echo number_format(ceil($total_overdue_amount)); ?></h2>
                <p>Total Arrears</p>
            </a>
            <a href="approved-loans.php" class="metric">
                <h2>KSH <?php echo number_format(ceil($total_loan_amount)); ?></h2>
                <p>Total Disbursed Loans</p>
            </a>
            <a href="performingBook.php" class="metric">
                <h2>KSH <?php echo number_format(ceil($performing_book)); ?></h2>
                <p>Performing Book</p>
            </a>
            <div class="metric loan-book">
                <h2>KSH <?php echo number_format(ceil($loan_book)); ?></h2>
                <p>Loan Book</p>
            </div>
            <div class="metric">
                <h2><?php echo number_format($par, 2); ?>%</h2>
                <p>Portfolio At Risk</p>
            </div>
            <div class="metric">
                <h2><?php echo $total_clients; ?></h2>
                <p>Active Clients</p>
            </div>
            <div class="metric">
                <h2><?php echo $clients_in_arrears; ?></h2>
                <p>Clients in Arrears</p>
            </div>
            <div class="metric">
                <h2><?php echo number_format($arrears_client_percentage, 2); ?>%</h2>
                <p>% of Active Clients in Arrears</p>
            </div>
            <a href="due_loans.php" class="metric">
                <h2>KSH <?php echo number_format(ceil($total_due_loans)); ?></h2>
                <p>Due Loans</p>
            </a>
            <div class="metric">
                <h2><?php echo number_format($collection_rate, 2); ?>%</h2>
                <p>Today's Collection Rate</p>
            </div>
        </div>

    </div>
</main>

<script src="assets/vendor/bootstrap/js/bootstrap.bundle.min.js"></script>
<script src="assets/js/main.js"></script>
<script>
    document.addEventListener('DOMContentLoaded', function () {
        const profilePhotoInput = document.getElementById('officerProfilePhotoInput');
        const profilePhotoPreview = document.getElementById('officerProfilePhotoPreview');
        if (profilePhotoInput && profilePhotoPreview) {
            let previewUrl = null;
            profilePhotoInput.addEventListener('change', function () {
                const file = profilePhotoInput.files && profilePhotoInput.files[0];
                if (!file) {
                    return;
                }
                if (previewUrl) {
                    URL.revokeObjectURL(previewUrl);
                }
                previewUrl = URL.createObjectURL(file);
                const previewImage = new Image();
                previewImage.src = previewUrl;
                previewImage.alt = '';
                profilePhotoPreview.replaceChildren(previewImage);
            });
        }

    });
</script>
</body>
</html>
