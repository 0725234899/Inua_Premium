<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
$userId = 1; // Assume a logged-in user with ID 1
$roleId = $_SESSION['role'];
$navItems = getNavigationItems($roleId);

function renderNavItems($items, $parentId = NULL) {
    $html = '';
    $currentPage = basename((string) ($_SERVER['PHP_SELF'] ?? ''));
    foreach ($items as $item) {
        if ($item['parent_id'] == $parentId) {
            $advanceUrls = [
                'Add Advance' => '../manager/add_advance.php',
                'View Advance' => '../manager/view_Advance.php',
                'Advance Report' => '../manager/advance_report.php'
            ];
            $itemUrl = $advanceUrls[$item['title']] ?? $item['url'];
            $subItems = array_filter($items, function($i) use ($item) {
                return $i['parent_id'] == $item['id'];
            });

            $hasSubItems = !empty($subItems);
            $displayTitle = ucwords(str_replace(['_', '-'], ' ', (string) $item['title']));
            $itemPage = basename((string) (parse_url((string) $itemUrl, PHP_URL_PATH) ?: ''));
            $isCurrentPage = $itemPage !== '' && $itemPage === $currentPage;
            $html .= '<li class="nav-item">';
            $html .= '<a class="nav-link' . ($hasSubItems ? ' collapsed' : '') . ($isCurrentPage ? ' active' : '') . '" href="' . htmlspecialchars($itemUrl, ENT_QUOTES, 'UTF-8') . '"';
            if ($isCurrentPage) {
                $html .= ' aria-current="page"';
            }
            if ($hasSubItems) {
                $html .= ' data-bs-toggle="collapse" data-bs-target="#collapse-' . $item['id'] . '" aria-expanded="false" aria-controls="collapse-' . $item['id'] . '"';
            }
            $html .= '>';
            if ($item['icon']) {
                $html .= '<i class="' . htmlspecialchars($item['icon'], ENT_QUOTES, 'UTF-8') . '" title="' . htmlspecialchars($displayTitle, ENT_QUOTES, 'UTF-8') . '"></i>';
            }
            $html .= '<span>' . htmlspecialchars($displayTitle, ENT_QUOTES, 'UTF-8') . '</span>';
            if ($hasSubItems) {
                $html .= '<i class="bi bi-chevron-down nav-chevron" aria-hidden="true"></i>';
            }
            $html .= '</a>';

            if ($hasSubItems) {
                $html .= '<ul id="collapse-' . $item['id'] . '" class="collapse list-unstyled">';
                $html .= renderNavItems($items, $item['id']);
                $html .= '</ul>';
            }

            $html .= '</li>';
        }
    }
    return $html;
}

$scriptPath = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
$managerResponsiveHref = strpos($scriptPath, '/loanOfficer/') !== false
    ? '../manager/assets/css/manager-responsive.css'
    : 'assets/css/manager-responsive.css';
$showLoanOfficerProfile = strpos($scriptPath, '/loanOfficer/index.php') !== false
    && isset($officerProfile, $profilePhotoUrl, $profileCsrfToken);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Microfinance Dashboard</title>
    <?php if (!defined('MANAGER_RESPONSIVE_STYLESHEET')): define('MANAGER_RESPONSIVE_STYLESHEET', true); ?>
    <link href="<?php echo htmlspecialchars($managerResponsiveHref, ENT_QUOTES, 'UTF-8'); ?>?v=<?php echo filemtime(__DIR__ . '/../manager/assets/css/manager-responsive.css'); ?>" rel="stylesheet">
    <?php endif; ?>
    <link rel="stylesheet" href="../assets/css/bootstrap.min.css">
    <style>
        .sidebar {
            background-color: #f8f9fa;
            padding: 10px;
            height: 100vh;
            width: 250px; /* Adjust width as needed */
            position: fixed;
            max-height: 100vh;
            overflow-y: auto;
            overflow-x: hidden;
            box-sizing: border-box;
        }

        .sidebar .nav-link {
            color: #333;
            display: block;
            padding: 10px;
            text-decoration: none;
        }

        .sidebar .nav-link.active, .sidebar .nav-link:hover {
            background-color: #007bff;
            color: #fff;
        }

        .sidebar .collapse {
            margin-left: 20px; /* Indentation for sub-menu items */
            overflow: visible;
        }

        .sidebar-nav {
            box-sizing: border-box;
            min-height: 100%;
            padding-bottom: 80px;
        }
    </style>
</head>
<body>
    <aside class="sidebar">
        <?php if ($showLoanOfficerProfile): ?>
            <section class="loan-officer-sidebar-profile" id="sidebarOfficerProfile" aria-label="Loan officer profile">
                <div class="sidebar-profile-identity">
                    <div class="sidebar-profile-avatar">
                        <?php if ($profilePhotoUrl !== ''): ?>
                            <img src="<?= htmlspecialchars($profilePhotoUrl, ENT_QUOTES, 'UTF-8'); ?>" alt="<?= htmlspecialchars((string) $officerProfile['name'], ENT_QUOTES, 'UTF-8'); ?> profile photo">
                        <?php else: ?>
                            <i class="bi bi-person-circle" aria-hidden="true"></i>
                            <span class="visually-hidden">No profile photo uploaded</span>
                        <?php endif; ?>
                    </div>
                    <div>
                        <span class="sidebar-profile-label">Loan Officer</span>
                        <strong class="sidebar-profile-name"><?= htmlspecialchars((string) $officerProfile['name'], ENT_QUOTES, 'UTF-8'); ?></strong>
                    </div>
                </div>

                <?php if (is_array($profileFlash) && isset($profileFlash['message'])): ?>
                    <?php $sidebarProfileFlashType = in_array($profileFlash['type'] ?? '', ['success', 'warning'], true) ? $profileFlash['type'] : 'info'; ?>
                    <div class="alert alert-<?= htmlspecialchars($sidebarProfileFlashType, ENT_QUOTES, 'UTF-8'); ?> sidebar-profile-alert" role="status">
                        <?= htmlspecialchars((string) $profileFlash['message'], ENT_QUOTES, 'UTF-8'); ?>
                    </div>
                <?php endif; ?>

                <?php if (!empty($profileErrors)): ?>
                    <div class="alert alert-danger sidebar-profile-alert" role="alert">
                        <ul class="mb-0">
                            <?php foreach ($profileErrors as $profileError): ?>
                                <li><?= htmlspecialchars($profileError, ENT_QUOTES, 'UTF-8'); ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endif; ?>

                <details class="sidebar-profile-disclosure">
                    <summary>
                        <span>Account information</span>
                        <i class="bi bi-chevron-down" aria-hidden="true"></i>
                    </summary>
                    <div class="sidebar-profile-details">
                        <div class="sidebar-profile-detail">
                            <span>Work email</span>
                            <strong><?= htmlspecialchars((string) $officerProfile['email'], ENT_QUOTES, 'UTF-8'); ?></strong>
                        </div>
                        <div class="sidebar-profile-detail">
                            <span>Phone number</span>
                            <strong><?= htmlspecialchars((string) ($officerProfile['phone'] ?: 'Not provided'), ENT_QUOTES, 'UTF-8'); ?></strong>
                        </div>
                        <div class="sidebar-profile-detail">
                            <span>Assigned area</span>
                            <strong><?= htmlspecialchars((string) ($officerProfile['area_name'] ?: 'Not assigned'), ENT_QUOTES, 'UTF-8'); ?></strong>
                        </div>
                    </div>
                </details>

                <details class="sidebar-profile-editor"<?= $profileFormOpen ? ' open' : ''; ?>>
                    <summary>
                        <span><i class="bi bi-pencil-square me-1" aria-hidden="true"></i>Edit profile</span>
                        <i class="bi bi-chevron-down" aria-hidden="true"></i>
                    </summary>
                    <form method="post" action="index.php" enctype="multipart/form-data">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($profileCsrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="update_officer_profile" value="1">

                        <div>
                            <label class="form-label" for="officerProfileNameInput">Full name</label>
                            <input
                                class="form-control"
                                id="officerProfileNameInput"
                                name="name"
                                type="text"
                                maxlength="100"
                                value="<?= htmlspecialchars($profileFormName, ENT_QUOTES, 'UTF-8'); ?>"
                                required
                            >
                        </div>

                        <div>
                            <label class="form-label" for="officerProfilePhoneInput">Phone number</label>
                            <input
                                class="form-control"
                                id="officerProfilePhoneInput"
                                name="phone"
                                type="tel"
                                inputmode="numeric"
                                pattern="[0-9]{7,10}"
                                maxlength="10"
                                value="<?= htmlspecialchars($profileFormPhone, ENT_QUOTES, 'UTF-8'); ?>"
                            >
                        </div>

                        <div>
                            <label class="form-label" for="officerProfilePhotoInput">Passport photo</label>
                            <input
                                class="form-control"
                                id="officerProfilePhotoInput"
                                name="profile_photo"
                                type="file"
                                accept="image/jpeg,image/png,image/webp"
                            >
                            <span class="sidebar-profile-photo-help">JPEG, PNG or WebP. Maximum 5 MB.</span>
                            <div class="sidebar-profile-photo-preview" id="officerProfilePhotoPreview" aria-hidden="true">
                                <?php if ($profilePhotoUrl !== ''): ?>
                                    <img src="<?= htmlspecialchars($profilePhotoUrl, ENT_QUOTES, 'UTF-8'); ?>" alt="">
                                <?php else: ?>
                                    <i class="bi bi-person-circle"></i>
                                <?php endif; ?>
                            </div>
                        </div>

                        <div class="sidebar-profile-actions">
                            <button class="btn btn-primary" type="submit">
                                <i class="bi bi-check2-circle me-1" aria-hidden="true"></i>
                                Save profile
                            </button>
                        </div>
                    </form>
                </details>
            </section>
        <?php endif; ?>

        <ul class="sidebar-nav" id="sidebar-nav">
            <?= renderNavItems($navItems) ?>
            <?php
            // Fallback: if there is no navigation item for view_payroll.php, add a link
            $hasViewPayroll = false;
            foreach ($navItems as $ni) {
                if (isset($ni['url']) && stripos($ni['url'], 'view_payroll.php') !== false) {
                    $hasViewPayroll = true;
                    break;
                }
            }
            if (!$hasViewPayroll && file_exists(__DIR__ . '/../manager/view_payroll.php')) {
                echo '<li class="nav-item"><a class="nav-link" href="view_payroll.php"><i class="bi bi-file-earmark-text"></i><span>View Payroll</span></a></li>';
            }
            ?>
        </ul>
    </aside><!-- End Sidebar -->

    <!-- Include Bootstrap and jQuery JS -->
    <script src="../assets/js/jquery.min.js"></script>
    <script src="../assets/js/bootstrap.bundle.min.js"></script>
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            if (document.getElementById('sidebarToggle')) {
                return;
            }

            var sidebar = document.querySelector('.sidebar');
            var toggleButton = document.getElementById('sidebarToggleMain');
            var mainContent = document.querySelector('.main, main, #mainContent');
            if (!sidebar || !toggleButton) {
                return;
            }

            var mobileSidebarQuery = window.matchMedia('(max-width: 1199px)');
            function syncSidebarToViewport() {
                if (mobileSidebarQuery.matches) {
                    sidebar.classList.add('collapsed');
                    if (mainContent) {
                        mainContent.classList.remove('sidebar-collapsed');
                    }
                } else {
                    sidebar.classList.remove('collapsed');
                    if (mainContent) {
                        mainContent.classList.remove('sidebar-collapsed');
                    }
                }
            }

            syncSidebarToViewport();
            window.addEventListener('resize', syncSidebarToViewport);
        });
    </script>
</body>
</html>
