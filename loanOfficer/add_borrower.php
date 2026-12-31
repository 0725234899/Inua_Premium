<?php
session_start();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta content="width=device-width, initial-scale=1.0" name="viewport">
    <title>Admin Dashboard - Microfinance</title>
    <meta content="" name="description">
    <meta content="" name="keywords">

    <style>
        :root {
            --background-color: #ffffff;
            --default-color: #212529;
            --heading-color: #32353a;
            --accent-color: #e84545;
            --surface-color: #ffffff;
            --contrast-color: #ffffff;
            --nav-color: #3a3939;
            --nav-hover-color: #e84545;
            --nav-mobile-background-color: #ffffff;
            --nav-dropdown-background-color: #ffffff;
            --nav-dropdown-color: #3a3939;
            --nav-dropdown-hover-color: #e84545;
        }

        body {
            background-color: var(--background-color);
            color: var(--default-color);
            font-family: 'Open Sans', sans-serif;
            margin: 0;
        }

        .header {
            background-color: var(--accent-color);
            color: var(--contrast-color);
            padding: 10px 0;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }

        .header .logo h1 {
            color: var(--contrast-color);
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
            color: var(--contrast-color);
            text-decoration: none;
        }

        .header .navmenu ul li a.active, .header .navmenu ul li a:hover {
            color: var(--nav-hover-color);
        }

        .sidebar {
            background-color: var(--nav-mobile-background-color);
            color: var(--nav-color);
            padding: 20px;
            width: 250px;
            position: fixed;
            height: 100%;
            overflow: auto;
        }

        .sidebar .nav-item .nav-link {
            color: var(--nav-color);
            padding: 10px 15px;
            text-decoration: none;
            display: block;
        }

        .sidebar .nav-item .nav-link.active, .sidebar .nav-item .nav-link:hover {
            color: var(--nav-hover-color);
        }

        .main {
            margin-left: 270px;
            padding: 20px;
        }

        .dashboard-metrics {
            display: flex;
            justify-content: space-around;
            margin-top: 20px;
        }

        .metric {
            background-color: var(--surface-color);
            border: 1px solid var(--default-color);
            border-radius: 8px;
            padding: 20px;
            text-align: center;
            flex: 1;
            margin: 0 10px;
        }

        .metric h2 {
            margin: 0;
            font-size: 2em;
        }

        .metric p {
            margin: 5px 0 0;
        }
    </style>

    <!-- Favicons -->
    <link href="/assets/img/logo.png" rel="icon">
    <link href="/assets/img/logo.png" rel="apple-touch-icon">

    <!-- Fonts -->
    <link href="https://fonts.googleapis.com/css2?family=Open+Sans&family=Montserrat&family=Poppins&display=swap" rel="stylesheet">

    <!-- Vendor CSS Files -->
    <link href="assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="assets/vendor/bootstrap-icons/bootstrap-icons.css" rel="stylesheet">

    <!-- Main CSS File -->
    <link href="assets/css/style.css" rel="stylesheet">
</head>

<body class="admin-page loan-officer-form-screen">

    <!-- End Header -->
<?php
include("../includes/functions.php");
include("includes/header.php");
?>
    <!-- ======= Sidebar ======= -->
    <div class="sidebar" id="sidebarWrapper">
        <?php include("../includes/sidebar.php"); ?>
    </div>
    <!-- ======= Main ======= -->
    <main class="main loan-officer-form-page">
        <div class="loan-officer-page-container">
            <header class="loan-officer-page-heading">
                <div>
                    <span class="loan-officer-eyebrow">Borrower Management</span>
                    <h1>Add Borrower</h1>
                    <p>Register borrower details for your loan portfolio.</p>
                </div>
                <a href="index.php" class="btn btn-outline-secondary">Back to Dashboard</a>
            </header>

            <form action="insert_borrower.php" method="post" enctype="multipart/form-data" class="loan-officer-form-card">
                <div class="row g-4">
                    <div class="col-lg-8">
                        <section class="loan-officer-form-panel">
                            <h2 class="loan-officer-panel-title">Borrower and Guarantor Details</h2>
                            <div class="row g-3">
                                <div class="col-12">
                                    <label for="loanOfficer" class="form-label">Loan Officer</label>
                                    <input type="text" id="loanOfficer" name="loanOfficer" value="<?php echo $_SESSION['email']; ?>" class="form-control" required readonly>
                                </div>
                                <div class="col-md-6">
                                    <label for="borrowerFullName" class="form-label">Full Name</label>
                                    <input type="text" id="borrowerFullName" name="full_name" class="form-control" required>
                                </div>
                                <div class="col-md-6">
                                    <label for="borrowerMobile" class="form-label">Mobile</label>
                                    <input type="text" id="borrowerMobile" name="mobile" class="form-control">
                                </div>
                                <div class="col-md-6">
                                    <label for="passportPhoto" class="form-label">Passport Photo</label>
                                    <input type="file" id="passportPhoto" name="passport_photo" class="form-control" accept=".jpg, .jpeg, .png" required>
                                </div>
                                <div class="col-md-6">
                                    <label for="borrowerIdNumber" class="form-label">ID Number</label>
                                    <input type="text" id="borrowerIdNumber" name="id_number" class="form-control" required>
                                </div>
                                <div class="col-md-6">
                                    <label for="idUpload" class="form-label">Upload ID Document (PDF or Image)</label>
                                    <input type="file" id="idUpload" name="id_upload" class="form-control" accept=".pdf, .jpg, .jpeg, .png" required>
                                </div>
                                <div class="col-md-6">
                                    <label for="workingStatus" class="form-label">Working Status</label>
                                    <input type="text" id="workingStatus" name="status" class="form-control">
                                </div>
                                <div class="col-md-6">
                                    <label for="guarantorName" class="form-label">Guarantor Name</label>
                                    <input type="text" id="guarantorName" name="guarantor_name" class="form-control">
                                </div>
                                <div class="col-md-6">
                                    <label for="guarantorPhone" class="form-label">Guarantor Phone Number</label>
                                    <input type="text" id="guarantorPhone" name="guarantor_phone" class="form-control">
                                </div>
                                <div class="col-md-6">
                                    <label for="businessName" class="form-label">Business Name</label>
                                    <input type="text" id="businessName" name="business_name" class="form-control">
                                </div>
                                <div class="col-md-6">
                                    <label for="additionalMobile" class="form-label">Mobile</label>
                                    <input type="text" id="additionalMobile" name="mobile" class="form-control">
                                </div>
                            </div>
                            <input type="number" step="0.01" value="0.00" class="form-control" name="total_paid" hidden>
                            <input type="number" step="0.01" value="0.00" class="form-control" name="open_loans_balance" hidden>
                            <button type="submit" class="btn btn-primary btn-lg w-100 mt-4">Add Borrower</button>
                        </section>
                    </div>

                    <div class="col-lg-4">
                        <aside class="loan-officer-summary-panel">
                            <h2 class="loan-officer-panel-title">Registration Summary</h2>
                            <div class="loan-officer-summary-item">
                                <span>Assigned Officer</span>
                                <strong><?php echo htmlspecialchars($_SESSION['email'], ENT_QUOTES, 'UTF-8'); ?></strong>
                            </div>
                            <div class="loan-officer-summary-item">
                                <span>Profile</span>
                                <strong>Individual borrower</strong>
                            </div>
                            <div class="loan-officer-summary-item">
                                <span>Status</span>
                                <strong>New registration</strong>
                            </div>
                        </aside>
                    </div>
                </div>
            </form>
        </div>
    </main>

    <!-- Vendor JS Files -->
    <script src="assets/vendor/bootstrap/js/bootstrap.bundle.min.js"></script>
    <script src="assets/vendor/aos/aos.js"></script>
    <script src="assets/vendor/glightbox/js/glightbox.min.js"></script>
    <script src="assets/vendor/swiper/swiper-bundle.min.js"></script>

    <!-- Main JS File -->
    <script src="assets/js/main.js"></script>
</body>
</html>
