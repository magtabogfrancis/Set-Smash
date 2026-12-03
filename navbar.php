<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
$currentPage = basename($_SERVER["PHP_SELF"]);
$isLoggedIn = isset($_SESSION["userid"]) && !empty($_SESSION["userid"]);
$loggedInName = $_SESSION["fullname"] ?? "";
$loggedInRole = trim((string)($_SESSION["userrole"] ?? ""));
$isVenueManager = $isLoggedIn && (
    strcasecmp($loggedInRole, "Manager") === 0 ||
    strcasecmp($loggedInRole, "Admin") === 0 ||
    strcasecmp($loggedInRole, "Venue Manager") === 0
);

// Feature toggle: set to true after presentation to re-enable Rankings
$showRankings = false;
?>
<!-- NAVIGATION BAR -->
<nav class="navbar navbar-expand-lg navbar-dark site-navbar sticky-top">
    <div class="container">
        <a class="navbar-brand d-inline-flex align-items-center gap-2 fw-bold" href="index.php">
            <svg width="32" height="32" viewBox="0 0 48 48" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
                <!-- Calendar Rings -->
                <rect x="11" y="9" width="3.5" height="7" rx="1.75" fill="#5BB594"/>
                <rect x="23" y="9" width="3.5" height="7" rx="1.75" fill="#5BB594"/>
                <!-- Calendar Top Bar -->
                <path d="M5 17C5 14.7909 6.79086 13 9 13H24.5V19.5H5V17Z" fill="#5BB594"/>
                <!-- Calendar Frame (Open at Top-Right for Paddle) -->
                <path d="M24.5 13H9C6.79086 13 5 14.7909 5 17V36C5 38.2091 6.79086 40 9 40H29C31.2091 40 33 38.2091 33 36V26" stroke="#5BB594" stroke-width="3" stroke-linecap="round"/>
                <!-- Checkmark Turning Into Paddle Handle -->
                <path d="M11.5 27.5L17.5 33.5L28 23" stroke="#5BB594" stroke-width="4" stroke-linecap="round" stroke-linejoin="round"/>
                <!-- Pickleball Paddle Head -->
                <g transform="translate(34.5 16.5) rotate(45)">
                    <rect x="-7.5" y="-9.5" width="15" height="18" rx="5.5" fill="#35856B" stroke="#5BB594" stroke-width="2.5"/>
                </g>
            </svg>
            <span>SET & SMASH</span>
        </a>

        <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#mainNavbar" aria-controls="mainNavbar" aria-expanded="false" aria-label="Toggle navigation">
            <span class="navbar-toggler-icon"></span>
        </button>

        <div class="collapse navbar-collapse" id="mainNavbar">
            <ul class="navbar-nav me-auto mb-2 mb-lg-0 ms-lg-3">
                <li class="nav-item">
                    <a class="nav-link <?php echo ($currentPage == 'index.php') ? 'active' : ''; ?>" href="index.php">Home</a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?php echo ($currentPage == 'openplays.php') ? 'active' : ''; ?>" href="openplays.php">Open Plays</a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?php echo ($currentPage == 'courtrental.php') ? 'active' : ''; ?>" href="courtrental.php">Court Rental</a>
                </li>
                <?php if ($showRankings): ?>
                    <li class="nav-item">
                        <a class="nav-link <?php echo ($currentPage == 'rankings.php') ? 'active' : ''; ?>" href="rankings.php">Rankings</a>
                    </li>
                <?php endif; ?>
                <?php if (!$isVenueManager): ?>
                    <li class="nav-item">
                        <a class="nav-link <?php echo ($currentPage == 'playerdashboard.php') ? 'active' : ''; ?>" href="playerdashboard.php">Player Dashboard</a>
                    </li>
                <?php endif; ?>
                <?php if ($isVenueManager): ?>
                    <li class="nav-item">
                        <a class="nav-link <?php echo ($currentPage == 'admindashboard.php') ? 'active' : ''; ?>" href="admindashboard.php">Admin</a>
                    </li>
                <?php endif; ?>
            </ul>

            <div class="d-flex flex-wrap align-items-center gap-2">
                <?php if ($isLoggedIn): ?>
                    <span class="small text-light-muted">
                        <i class="fas fa-user-circle text-green me-1"></i>
                        <?php echo htmlspecialchars($loggedInName); ?>
                        <span class="badge bg-dark border border-secondary ms-1"><?php echo htmlspecialchars($loggedInRole); ?></span>
                    </span>
                    <a href="logout.php" class="btn btn-outline-green btn-sm">Logout</a>
                <?php else: ?>
                    <a href="login.php" class="btn btn-outline-green btn-sm">Login</a>
                    <a href="register.php" class="btn btn-green btn-sm">Register</a>
                <?php endif; ?>
            </div>
        </div>
    </div>
</nav>