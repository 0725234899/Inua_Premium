<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>New Loan Application</title>
    <link href="/assets/img/logo.png" rel="icon">
    <link href="/assets/img/logo.png" rel="apple-touch-icon">
    <link href="https://fonts.googleapis.com/css2?family=Open+Sans&family=Montserrat&family=Poppins&display=swap" rel="stylesheet">
    <link href="assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="assets/vendor/bootstrap-icons/bootstrap-icons.css" rel="stylesheet">
    <link href="assets/css/style.css" rel="stylesheet">
    <style>
        .custom-form-section {
            margin-bottom: 30px;
        }

        .custom-form-section h2 {
            margin-bottom: 20px;
        }

        .form-group label {
            font-weight: bold;
        }
        body {
            background-color: #ffffff;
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

        .header .navmenu ul li a.active, .header .navmenu ul li a:hover {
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

        .sidebar .nav-item .nav-link.active, .sidebar .nav-item .nav-link:hover {
            color: #e84545;
        }

        .main {
            margin-left: 270px;
            padding: 20px;
        }

        .table-container {
            overflow-x: auto;
        }

        .container h1 {
            font-size: 28px;
            margin-bottom: 20px;
        }

        .form-group {
            margin-bottom: 15px;
        }

        .form-group label {
            display: block;
            margin-bottom: 5px;
        }

        .form-group input, .form-group select, .form-group textarea {
            width: 100%;
            padding: 10px;
            border: 1px solid #ccc;
            border-radius: 4px;
        }

        .form-group button {
            background-color: #e84545;
            color: #ffffff;
            border: none;
            padding: 10px 20px;
            border-radius: 4px;
            cursor: pointer;
        }

        .form-group button:hover {
            background-color: #d73434;
        }

        .section {
            padding: 20px 0;
        }

        .form-group small {
            display: block;
            margin-top: 5px;
            color: #6c757d;
        }
    </style>
</head>
<body class="loan-officer-form-screen">
    <?php 
    include '../includes/functions.php';
    include 'includes/header.php'; 
    ?>
    <div class="sidebar" id="sidebarWrapper">
        <?php include '../includes/sidebar.php'; ?>
    </div>
    <?php
   
    include 'db.php';
    $email=$_SESSION['email'];
    $sql = "SELECT * FROM borrowers where loan_officer='$email'";
    $result = $conn->query($sql);
                
    $loanProducts = getLoanProducts();
    ?>
    <main class="main loan-officer-form-page">
        <div class="loan-officer-page-container">
            <header class="loan-officer-page-heading">
                <div>
                    <span class="loan-officer-eyebrow">Loan Officer Workspace</span>
                    <h1>New Loan Application</h1>
                    <p>Enter the borrower and facility details for review.</p>
                </div>
                <a href="index.php" class="btn btn-outline-secondary">Back to Dashboard</a>
            </header>

            <form action="submit_loan_application.php" method="POST" id="loanForm" enctype="multipart/form-data" class="loan-officer-form-card">
                <div class="row g-4">
                    <div class="col-lg-7">
                        <section class="loan-officer-form-panel">
                            <h2 class="loan-officer-panel-title">Borrower and Loan Details</h2>
                            <div class="mb-3">
                                <label for="borrower" class="form-label">Borrower</label>
                                <select class="form-control" name="borrower" id="borrower">
                                    <?php
                                    if ($result->num_rows > 0) {
                                        while ($row = $result->fetch_assoc()) {
                                            echo " <option value=" . $row["id"] . ">" . $row["full_name"] . "</option>";
                                        }
                                    } else {
                                        echo "<option>No borrowers found</option>";
                                    }
                                    ?>
                                </select>
                            </div>

                            <div class="mb-3">
                                <label for="loanProduct" class="form-label">Loan Product</label>
                                <select class="form-control" id="loanProduct" name="loan_product" required>
                                    <?php foreach ($loanProducts as $product): ?>
                                        <option value="<?= $product['id']; ?>"><?= $product['name']; ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="row g-3">
                                <div class="col-md-6">
                                    <label for="principal" class="form-label">Principal</label>
                                    <input type="number" class="form-control" id="principal" name="principal" required>
                                </div>
                                <div class="col-md-6">
                                    <label for="loanReleaseDate" class="form-label">Loan Release Date</label>
                                    <input type="date" class="form-control" id="loanReleaseDate" name="loan_release_date" required>
                                </div>
                                <div class="col-md-6">
                                    <label for="loanDuration" class="form-label">Loan Duration</label>
                                    <input type="number" class="form-control" id="loanDuration" name="loan_duration" required>
                                </div>
                                <div class="col-md-6">
                                    <label for="loanDurationUnit" class="form-label">Duration Unit</label>
                                    <select class="form-control" id="loanDurationUnit" name="loan_duration_unit" required>
                                        <option value="days">Days</option>
                                        <option value="weeks">Weeks</option>
                                        <option value="months">Months</option>
                                        <option value="years">Years</option>
                                    </select>
                                </div>
                                <div class="col-md-6">
                                    <label for="interestMethod" class="form-label">Interest Method</label>
                                    <select class="form-control" id="interestMethod" name="interest_method" required>
                                        <option value="flat_rate">Flat Rate</option>
                                        <option value="percentage">Percentage</option>
                                        <option value="fixed_amount">Fixed Amount Per Cycle</option>
                                    </select>
                                </div>
                                <div class="col-md-6">
                                    <label for="interestCalculation" class="form-label">Interest Calculation</label>
                                    <select class="form-control" id="interestCalculation" name="interest_calculation" required>
                                        <option value="weekly">Weekly</option>
                                        <option value="monthly">Monthly</option>
                                        <option value="yearly">Yearly</option>
                                    </select>
                                </div>
                                <div class="col-md-6">
                                    <label for="loanInterestPercentage" class="form-label">Loan Interest %</label>
                                    <input type="number" class="form-control" id="loanInterestPercentage" name="loan_interest_percentage" step="0.01">
                                </div>
                                <div class="col-md-6">
                                    <label for="repaymentCycle" class="form-label">Repayment Cycle</label>
                                    <select class="form-control" id="repaymentCycle" name="repayment_cycle" required>
                                        <option value="daily">Daily</option>
                                        <option value="weekly">Weekly</option>
                                        <option value="monthly">Monthly</option>
                                        <option value="yearly">Yearly</option>
                                        <option value="once">Once</option>
                                    </select>
                                </div>
                            </div>
                        </section>
                    </div>

                    <div class="col-lg-5">
                        <section class="loan-officer-summary-panel">
                            <h2 class="loan-officer-panel-title">Facility Summary</h2>
                            <div class="mb-3">
                                <label for="numberOfRepayments" class="form-label">Number of Repayments</label>
                                <input type="number" class="form-control" id="numberOfRepayments" name="number_of_repayments" required readonly>
                            </div>
                            <div class="row g-3">
                                <div class="col-md-6 col-lg-12">
                                    <label for="processingFee" class="form-label">Processing Fee</label>
                                    <input type="number" class="form-control" id="processingFee" name="processing_fee" step="0.01" min="0" required>
                                </div>
                                <div class="col-md-6 col-lg-12">
                                    <label for="registrationFee" class="form-label">Registration Fee</label>
                                    <input type="number" class="form-control" id="registrationFee" name="registration_fee" step="0.01" min="0" required>
                                </div>
                            </div>
                            <div class="loan-officer-calculated-fields mt-3">
                                <div class="mb-3">
                                    <label for="totalAmount" class="form-label">Total Amount</label>
                                    <input type="number" class="form-control" id="totalAmount" name="total_amount" readonly>
                                </div>
                                <div class="mb-3">
                                    <label for="totalAmount_inclusive" class="form-label">Total Amount Inclusive of Fees</label>
                                    <input type="number" class="form-control" id="totalAmount_inclusive" name="total_amount_inclusive" readonly>
                                </div>
                                <div class="mb-3">
                                    <label for="repaymentAmount" class="form-label">Repayment Amount Per Cycle</label>
                                    <input type="number" class="form-control" id="repaymentAmount" name="repayment_amount" readonly>
                                </div>
                            </div>
                            <p class="loan-officer-form-note">Submitting this application sends an approval request by SMS to manager accounts with a phone number on file.</p>
                            <button type="submit" class="btn btn-primary btn-lg w-100">Submit Loan Application</button>
                        </section>
                    </div>
                </div>
            </form>
        </div>
    </main>
    
    <script>
        document.getElementById('loanForm').addEventListener('input', calculateLoanDetails);

        function calculateLoanDetails() {
            var principal = parseFloat(document.getElementById('principal').value) || 0;
            var loanDuration = parseFloat(document.getElementById('loanDuration').value) || 0;
            var loanDurationUnit = document.getElementById('loanDurationUnit').value;
            var interestMethod = document.getElementById('interestMethod').value;
            var interestCalculation = document.getElementById('interestCalculation').value;
            var processingFee = parseFloat(document.getElementById('processingFee').value) || 0;
            var registrationFee = parseFloat(document.getElementById('registrationFee').value) || 0;
            var repaymentCycle = document.getElementById('repaymentCycle').value;
            var loanInterestPercentage = parseFloat(document.getElementById('loanInterestPercentage').value) || 0;

            var durationInWeeks = 0;

            // Convert loan duration to weeks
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

            var numberOfRepayments = 0;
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

            // Calculate interest based on method and cycle
            var totalInterest = 0;
            switch (interestMethod) {
                case 'flat_rate':
                    totalInterest = (principal * loanInterestPercentage * loanDuration) / 100;
                    break;
                case 'percentage':
                    switch (interestCalculation) {
                        case 'weekly':
                            totalInterest = (principal * (loanInterestPercentage / 100)) * durationInWeeks;
                            break;
                        case 'monthly':
                            totalInterest = (principal * (loanInterestPercentage / 100)) * (durationInWeeks / 4);
                            break;
                        case 'yearly':
                            totalInterest = (principal * (loanInterestPercentage / 100)) * (durationInWeeks / 52);
                            break;
                    }
                    break;
                case 'fixed_amount':
                    totalInterest = loanInterestPercentage * numberOfRepayments;
                    break;
            }
            var totalAmountInclusive=principal + totalInterest + processingFee + registrationFee;
            var totalAmount = principal + totalInterest;
            var repaymentAmount = totalAmount / numberOfRepayments;

            // Set the calculated values in the form
            document.getElementById('numberOfRepayments').value = numberOfRepayments.toFixed(2);
            document.getElementById('totalAmount').value = totalAmount.toFixed(2);
            document.getElementById('repaymentAmount').value = repaymentAmount.toFixed(2);
            document.getElementById('totalAmount_inclusive').value=totalAmountInclusive.toFixed(2);
        }
    </script>
     <script src="assets/vendor/bootstrap/js/bootstrap.bundle.min.js"></script>
    <script src="assets/vendor/aos/aos.js"></script>
    <script src="assets/vendor/glightbox/js/glightbox.min.js"></script>
    <script src="assets/vendor/swiper/swiper-bundle.min.js"></script>
    <script src="assets/js/main.js"></script>
</body>
</html>
<?php
$sql = "SELECT 
            id, 
            borrower, 
            loan_product, 
            principal, 
            interest, 
            DATE_FORMAT(application_date, '%d/%m/%Y') AS formatted_application_date, 
            DATE_FORMAT(loan_release_date, '%d/%m/%Y') AS formatted_loan_release_date 
        FROM loan_applications";
?>
