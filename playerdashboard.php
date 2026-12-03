<?php
$servername = "Chuck\\SQLEXPRESS";
$connectionOptions = [
    "Database" => "DLSU",
    "Uid" => "",
    "PWD" => ""
];

$connect = sqlsrv_connect($servername, $connectionOptions);
if ($connect === false) {
    die(print_r(sqlsrv_errors(), true));
}
require_once "auth.php";

require_login();

$sessionRole = "";
if (isset($_SESSION["userrole"])) {
    $sessionRole = trim((string)$_SESSION["userrole"]);
}
if (
    strcasecmp($sessionRole, "Manager") === 0 ||
    strcasecmp($sessionRole, "Admin") === 0 ||
    strcasecmp($sessionRole, "Venue Manager") === 0
) {
    header("Location: admindashboard.php?err=" . urlencode("Player Dashboard is for players only."));
    exit();
}

$currentUserId = 0;
if (isset($_SESSION["userid"])) {
    $currentUserId = (int)$_SESSION["userid"];
}

$pageTitle = "Player Dashboard | Set & Smash";
$errorMsg = "";
$successMsg = "";

if (isset($_GET["msg"]) && trim($_GET["msg"]) !== "") {
    $successMsg = trim($_GET["msg"]);
}
if (isset($_GET["err"]) && trim($_GET["err"]) !== "") {
    $errorMsg = trim($_GET["err"]);
}

function escape_sql_str(string $val): string {
    return str_replace("'", "''", $val);
}

function sync_openplay_status($connect, int $sessionid): void {
    $checkSql = "SELECT s.maxslots, s.sessionstatus, COALESCE(p.taken_slots, 0) AS takenslots
                 FROM dbo.openplaysessions s
                 LEFT JOIN (
                     SELECT sessionid, SUM(slotsreserved) AS taken_slots
                     FROM dbo.openplayparticipants
                     WHERE participationstatus IN ('Joined', 'Completed')
                     GROUP BY sessionid
                 ) p ON s.sessionid = p.sessionid
                 WHERE s.sessionid = $sessionid";
    $checkStmt = sqlsrv_query($connect, $checkSql);
    if ($checkStmt === false) {
        die(print_r(sqlsrv_errors(), true));
    }
    $row = sqlsrv_fetch_array($checkStmt, SQLSRV_FETCH_ASSOC);
    sqlsrv_free_stmt($checkStmt);

    if (!$row || $row["sessionstatus"] === "Cancelled" || $row["sessionstatus"] === "Completed") {
        return;
    }

    $newStatus = ((int)$row["takenslots"] >= (int)$row["maxslots"]) ? "Full" : "Open";
    if ($row["sessionstatus"] !== $newStatus) {
        $safeStatus = escape_sql_str($newStatus);
        $updSql = "UPDATE dbo.openplaysessions SET sessionstatus = '$safeStatus' WHERE sessionid = $sessionid";
        $updStmt = sqlsrv_query($connect, $updSql);
        if ($updStmt === false) {
            die(print_r(sqlsrv_errors(), true));
        }
        sqlsrv_free_stmt($updStmt);
    }
}

function handle_dashboard_avatar_upload(string $fieldName, string &$errOut): ?string {
    if (!isset($_FILES[$fieldName]) || $_FILES[$fieldName]["error"] === UPLOAD_ERR_NO_FILE) {
        return null;
    }

    $file = $_FILES[$fieldName];
    if ($file["error"] !== UPLOAD_ERR_OK) {
        $errOut = "Failed to upload profile picture. Please try again.";
        return null;
    }

    if ($file["size"] > 2 * 1024 * 1024) {
        $errOut = "Profile picture must be 2MB or smaller.";
        return null;
    }

    $allowedMime = [
        "image/jpeg" => "jpg",
        "image/png"  => "png",
        "image/webp" => "webp",
    ];
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = "";
    if ($finfo) {
        $mime = finfo_file($finfo, $file["tmp_name"]);
    }

    if (!isset($allowedMime[$mime])) {
        $errOut = "Profile picture must be a JPG, PNG, or WEBP image.";
        return null;
    }

    $uploadDir = __DIR__ . "/uploads/avatars";
    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0755, true)) {
        $errOut = "Unable to create upload folder for profile pictures.";
        return null;
    }

    $ext = $allowedMime[$mime];
    $fileName = "avatar_" . time() . "_" . bin2hex(random_bytes(4)) . "." . $ext;
    $destPath = $uploadDir . "/" . $fileName;

    if (!move_uploaded_file($file["tmp_name"], $destPath)) {
        $errOut = "Unable to save uploaded profile picture.";
        return null;
    }

    return "uploads/avatars/" . $fileName;
}

// Handle POST actions strictly scoped to $currentUserId
if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $action = "";
    if (isset($_POST["action"])) {
        $action = $_POST["action"];
    }

    // Update player profile details and avatar
    if ($action === "update_profile") {
        $fullname = isset($_POST["fullname"]) ? trim($_POST["fullname"]) : "";
        $email = isset($_POST["email"]) ? trim($_POST["email"]) : "";
        $preferredsports = isset($_POST["preferredsports"]) ? trim($_POST["preferredsports"]) : "Pickleball";
        $skilllevel = isset($_POST["skilllevel"]) ? trim($_POST["skilllevel"]) : "All Levels";
        $avatarpath = isset($_POST["avatarpath"]) ? trim($_POST["avatarpath"]) : "";
        $bio = isset($_POST["bio"]) ? trim($_POST["bio"]) : "";

        $allowedSkills = ["Beginner", "Intermediate", "Advanced", "All Levels"];

        if ($fullname === "" || $email === "") {
            $errorMsg = "Full name and email address are required.";
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errorMsg = "Please enter a valid email address.";
        } elseif (!in_array($skilllevel, $allowedSkills, true)) {
            $errorMsg = "Invalid skill level selected.";
        } else {
            $safeEmailCheck = escape_sql_str($email);
            $dupSql = "SELECT userid FROM dbo.users WHERE LOWER(email) = LOWER('$safeEmailCheck') AND userid <> $currentUserId";
            $dupStmt = sqlsrv_query($connect, $dupSql);
            if ($dupStmt === false) {
                die(print_r(sqlsrv_errors(), true));
            }
            $dupUser = sqlsrv_fetch_array($dupStmt, SQLSRV_FETCH_ASSOC);
            sqlsrv_free_stmt($dupStmt);

            if ($dupUser) {
                $errorMsg = "That email address is already registered to another account.";
            } else {
                $uploadErr = "";
                $uploadedAvatar = handle_dashboard_avatar_upload("avatar_file", $uploadErr);

                if ($uploadErr !== "") {
                    $errorMsg = $uploadErr;
                } else {
                    $finalAvatarPath = "default-avatar.png";
                    if ($uploadedAvatar !== null && $uploadedAvatar !== "") {
                        $finalAvatarPath = $uploadedAvatar;
                    } elseif ($avatarpath !== "") {
                        $finalAvatarPath = $avatarpath;
                    }

                    $sportsToSave = ($preferredsports !== "") ? $preferredsports : "Pickleball";
                    $safeFullname = escape_sql_str($fullname);
                    $safeEmail = escape_sql_str($email);
                    $safeSports = escape_sql_str($sportsToSave);
                    $safeSkill = escape_sql_str($skilllevel);
                    $safeAvatar = escape_sql_str($finalAvatarPath);
                    $safeBio = escape_sql_str($bio);

                    $updSql = "UPDATE dbo.users
                               SET fullname = '$safeFullname',
                                   email = '$safeEmail',
                                   preferredsports = '$safeSports',
                                   skilllevel = '$safeSkill',
                                   avatarpath = '$safeAvatar',
                                   bio = '$safeBio'
                               WHERE userid = $currentUserId";
                    $updStmt = sqlsrv_query($connect, $updSql);
                    if ($updStmt === false) {
                        die(print_r(sqlsrv_errors(), true));
                    }
                    sqlsrv_free_stmt($updStmt);

                    $_SESSION["fullname"] = $fullname;
                    $_SESSION["email"] = $email;

                    header("Location: playerdashboard.php?msg=" . urlencode("Profile updated successfully!"));
                    exit();
                }
            }
        }
    }

    // Mark an open play session as completed and award points
    elseif ($action === "complete_openplay") {
        $participantid = isset($_POST["participantid"]) ? (int)$_POST["participantid"] : 0;
        $didWin = (isset($_POST["did_win"]) && $_POST["did_win"] === "1");

        if ($participantid <= 0) {
            $errorMsg = "Invalid participation record.";
        } else {
            if (sqlsrv_begin_transaction($connect) === false) {
                die(print_r(sqlsrv_errors(), true));
            }

            $ownSql = "SELECT participantid
                       FROM dbo.openplayparticipants
                       WHERE participantid = $participantid AND userid = $currentUserId AND participationstatus = 'Joined'";
            $ownStmt = sqlsrv_query($connect, $ownSql);
            if ($ownStmt === false) {
                sqlsrv_rollback($connect);
                die(print_r(sqlsrv_errors(), true));
            }
            $partRow = sqlsrv_fetch_array($ownStmt, SQLSRV_FETCH_ASSOC);
            sqlsrv_free_stmt($ownStmt);

            if (!$partRow) {
                sqlsrv_rollback($connect);
                $errorMsg = "This game is already marked as done or cancelled.";
            } else {
                $donePartSql = "UPDATE dbo.openplayparticipants
                                SET participationstatus = 'Completed'
                                WHERE participantid = $participantid AND userid = $currentUserId";
                $donePartStmt = sqlsrv_query($connect, $donePartSql);
                if ($donePartStmt === false) {
                    sqlsrv_rollback($connect);
                    die(print_r(sqlsrv_errors(), true));
                }
                sqlsrv_free_stmt($donePartStmt);

                $pointsEarned = $didWin ? 15 : 10;
                $winIncrement = $didWin ? 1 : 0;

                $statSql = "UPDATE dbo.users
                            SET matchesplayed = matchesplayed + 1,
                                wins = wins + $winIncrement,
                                rankingpoints = rankingpoints + $pointsEarned
                            WHERE userid = $currentUserId";
                $statStmt = sqlsrv_query($connect, $statSql);
                if ($statStmt === false) {
                    sqlsrv_rollback($connect);
                    die(print_r(sqlsrv_errors(), true));
                }
                sqlsrv_free_stmt($statStmt);

                sqlsrv_commit($connect);
                $label = $didWin
                    ? "Game marked as Done (Win)! You earned +15 ranking points and +1 win."
                    : "Game marked as Done! You earned +10 ranking points.";
                header("Location: playerdashboard.php?msg=" . urlencode($label));
                exit();
            }
        }
    }

    // Leave a joined open play session
    elseif ($action === "leave_openplay") {
        $participantid = isset($_POST["participantid"]) ? (int)$_POST["participantid"] : 0;
        if ($participantid <= 0) {
            $errorMsg = "Invalid participation record.";
        } else {
            $ownSql = "SELECT sessionid FROM dbo.openplayparticipants
                       WHERE participantid = $participantid AND userid = $currentUserId AND participationstatus = 'Joined'";
            $ownStmt = sqlsrv_query($connect, $ownSql);
            if ($ownStmt === false) {
                die(print_r(sqlsrv_errors(), true));
            }
            $partRow = sqlsrv_fetch_array($ownStmt, SQLSRV_FETCH_ASSOC);
            sqlsrv_free_stmt($ownStmt);

            if (!$partRow) {
                $errorMsg = "Participation record not found or already cancelled.";
            } else {
                $targetSessionId = (int)$partRow["sessionid"];
                $leaveSql = "UPDATE dbo.openplayparticipants
                             SET participationstatus = 'Cancelled'
                             WHERE participantid = $participantid AND userid = $currentUserId";
                $leaveStmt = sqlsrv_query($connect, $leaveSql);
                if ($leaveStmt === false) {
                    die(print_r(sqlsrv_errors(), true));
                }
                sqlsrv_free_stmt($leaveStmt);

                sync_openplay_status($connect, $targetSessionId);
                header("Location: playerdashboard.php?msg=" . urlencode("You have left the open play session."));
                exit();
            }
        }
    }

    // Mark a confirmed court reservation as completed
    elseif ($action === "complete_booking") {
        $bookingid = isset($_POST["bookingid"]) ? (int)$_POST["bookingid"] : 0;
        if ($bookingid <= 0) {
            $errorMsg = "Invalid court booking ID.";
        } else {
            $doneBkSql = "UPDATE dbo.courtbookings
                          SET bookingstatus = 'Completed'
                          WHERE bookingid = $bookingid AND userid = $currentUserId AND bookingstatus = 'Confirmed'";
            $doneBkStmt = sqlsrv_query($connect, $doneBkSql);
            if ($doneBkStmt === false) {
                die(print_r(sqlsrv_errors(), true));
            }
            $affected = sqlsrv_rows_affected($doneBkStmt);
            sqlsrv_free_stmt($doneBkStmt);

            if ($affected > 0) {
                header("Location: playerdashboard.php?msg=" . urlencode("Court reservation marked as Completed!"));
                exit();
            } else {
                $errorMsg = "Unable to update booking status.";
            }
        }
    }

    // Cancel a court reservation
    elseif ($action === "cancel_booking") {
        $bookingid = isset($_POST["bookingid"]) ? (int)$_POST["bookingid"] : 0;
        if ($bookingid <= 0) {
            $errorMsg = "Invalid court booking ID.";
        } else {
            $cancelSql = "UPDATE dbo.courtbookings
                          SET bookingstatus = 'Cancelled'
                          WHERE bookingid = $bookingid AND userid = $currentUserId AND bookingstatus <> 'Cancelled'";
            $cancelStmt = sqlsrv_query($connect, $cancelSql);
            if ($cancelStmt === false) {
                die(print_r(sqlsrv_errors(), true));
            }
            $affected = sqlsrv_rows_affected($cancelStmt);
            sqlsrv_free_stmt($cancelStmt);

            if ($affected > 0) {
                header("Location: playerdashboard.php?msg=" . urlencode("Court reservation cancelled."));
                exit();
            } else {
                $errorMsg = "Unable to cancel booking or it is already cancelled.";
            }
        }
    }
}

// Fetch current user's profile
$userSql = "SELECT userid, fullname, email, userrole, avatarpath, preferredsports, skilllevel,
                   bio, rankingpoints, matchesplayed, wins, isactive, createdat
            FROM dbo.users
            WHERE userid = $currentUserId";
$userStmt = sqlsrv_query($connect, $userSql);
if ($userStmt === false) {
    die(print_r(sqlsrv_errors(), true));
}
$userProfile = sqlsrv_fetch_array($userStmt, SQLSRV_FETCH_ASSOC);
sqlsrv_free_stmt($userStmt);

if (!$userProfile) {
    header("Location: logout.php");
    exit();
}

$displayRole = "Player";
if (isset($userProfile["userrole"]) && $userProfile["userrole"] !== "") {
    $displayRole = $userProfile["userrole"];
}

$memberSince = "";
if (isset($userProfile["createdat"])) {
    if ($userProfile["createdat"] instanceof DateTime) {
        $memberSince = $userProfile["createdat"]->format("M d, Y");
    } else {
        $memberSince = (string)$userProfile["createdat"];
    }
}

$avatarSrc = "default-avatar.png";
if (isset($userProfile["avatarpath"]) && trim((string)$userProfile["avatarpath"]) !== "") {
    $avatarSrc = trim((string)$userProfile["avatarpath"]);
}

$skillDisplay = "All Levels";
if (isset($userProfile["skilllevel"]) && $userProfile["skilllevel"] !== "") {
    $skillDisplay = $userProfile["skilllevel"];
}

$sportsDisplay = "Pickleball";
if (isset($userProfile["preferredsports"]) && $userProfile["preferredsports"] !== "") {
    $sportsDisplay = $userProfile["preferredsports"];
}

$rankingPoints = isset($userProfile["rankingpoints"]) ? (int)$userProfile["rankingpoints"] : 0;
$matchesPlayed = isset($userProfile["matchesplayed"]) ? (int)$userProfile["matchesplayed"] : 0;
$winsCount = isset($userProfile["wins"]) ? (int)$userProfile["wins"] : 0;

// Fetch all Open Play participations for current user
$opSql = "SELECT p.participantid, p.sessionid, p.slotsreserved, p.amountpaid, p.receiptcode,
                 p.participationstatus, p.joinedat,
                 s.title, s.sporttype, s.skilllevel, s.sessiondate, s.starttime, s.endtime, s.sessionstatus,
                 v.venuename, v.locationcity, c.courtname
          FROM dbo.openplayparticipants p
          INNER JOIN dbo.openplaysessions s ON p.sessionid = s.sessionid
          INNER JOIN dbo.venues v ON s.venueid = v.venueid
          INNER JOIN dbo.courts c ON s.courtid = c.courtid
          WHERE p.userid = $currentUserId
          ORDER BY s.sessiondate DESC, p.joinedat DESC";
$opStmt = sqlsrv_query($connect, $opSql);
if ($opStmt === false) {
    die(print_r(sqlsrv_errors(), true));
}

$upcomingOpenPlays = [];
$pastOpenPlays = [];

while ($op = sqlsrv_fetch_array($opStmt, SQLSRV_FETCH_ASSOC)) {
    $rawDate = ($op["sessiondate"] instanceof DateTime)
        ? $op["sessiondate"]->format("Y-m-d")
        : substr((string)$op["sessiondate"], 0, 10);
    $op["formatted_date"] = ($op["sessiondate"] instanceof DateTime)
        ? $op["sessiondate"]->format("M d, Y")
        : $rawDate;

    $isActiveJoined = ($op["participationstatus"] === "Joined") && ($op["sessionstatus"] !== "Cancelled");
    if ($isActiveJoined) {
        $upcomingOpenPlays[] = $op;
    } else {
        $pastOpenPlays[] = $op;
    }
}
sqlsrv_free_stmt($opStmt);

// Fetch all Court Bookings for current user
$cbSql = "SELECT cb.bookingid, cb.courtid, cb.bookingdate, cb.starttime, cb.endtime,
                 cb.totalamount, cb.bookingstatus, cb.receiptcode, cb.createdat,
                 c.courtname, c.sporttype, v.venuename, v.locationcity
          FROM dbo.courtbookings cb
          INNER JOIN dbo.courts c ON cb.courtid = c.courtid
          INNER JOIN dbo.venues v ON c.venueid = v.venueid
          WHERE cb.userid = $currentUserId
          ORDER BY cb.bookingdate DESC, cb.bookingid DESC";
$cbStmt = sqlsrv_query($connect, $cbSql);
if ($cbStmt === false) {
    die(print_r(sqlsrv_errors(), true));
}

$upcomingBookings = [];
$pastBookings = [];

while ($cb = sqlsrv_fetch_array($cbStmt, SQLSRV_FETCH_ASSOC)) {
    $rawBDate = ($cb["bookingdate"] instanceof DateTime)
        ? $cb["bookingdate"]->format("Y-m-d")
        : substr((string)$cb["bookingdate"], 0, 10);
    $cb["formatted_date"] = ($cb["bookingdate"] instanceof DateTime)
        ? $cb["bookingdate"]->format("M d, Y")
        : $rawBDate;

    if ($cb["bookingstatus"] === "Confirmed") {
        $upcomingBookings[] = $cb;
    } else {
        $pastBookings[] = $cb;
    }
}
sqlsrv_free_stmt($cbStmt);

// Build combined recent activity list (latest 10 items)
$recentActivities = [];
foreach (array_merge($upcomingOpenPlays, $pastOpenPlays) as $opItem) {
    $sortKey = ($opItem["joinedat"] instanceof DateTime) ? $opItem["joinedat"]->getTimestamp() : 0;
    $recentActivities[] = [
        "type" => "Open Play",
        "title" => $opItem["title"],
        "venue" => $opItem["venuename"] . " — " . $opItem["courtname"],
        "schedule" => $opItem["formatted_date"] . " (" . $opItem["starttime"] . " - " . $opItem["endtime"] . ")",
        "amount" => (float)$opItem["amountpaid"],
        "receipt" => $opItem["receiptcode"],
        "status" => $opItem["participationstatus"],
        "sort_key" => $sortKey,
    ];
}
foreach (array_merge($upcomingBookings, $pastBookings) as $cbItem) {
    $sortKey = ($cbItem["createdat"] instanceof DateTime) ? $cbItem["createdat"]->getTimestamp() : 0;
    $recentActivities[] = [
        "type" => "Court Rental",
        "title" => $cbItem["courtname"] . " (" . $cbItem["sporttype"] . ")",
        "venue" => $cbItem["venuename"] . " — " . $cbItem["locationcity"],
        "schedule" => $cbItem["formatted_date"] . " (" . $cbItem["starttime"] . " - " . $cbItem["endtime"] . ")",
        "amount" => (float)$cbItem["totalamount"],
        "receipt" => $cbItem["receiptcode"],
        "status" => $cbItem["bookingstatus"],
        "sort_key" => $sortKey,
    ];
}
usort($recentActivities, function ($a, $b) {
    return $b["sort_key"] <=> $a["sort_key"];
});
$recentActivities = array_slice($recentActivities, 0, 10);

include "header.php";
include "navbar.php";
?>

<section class="section-dark">
    <div class="container">
        <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-4">
            <div>
                <h2 class="section-title mb-1">HELLO, <?php echo htmlspecialchars(strtoupper($userProfile["fullname"])); ?>!</h2>
                <p class="text-light-muted mb-0">Manage your player profile, active open plays, court reservations, and activity receipts.</p>
            </div>
            <div class="d-flex gap-2 mt-3 mt-md-0">
                <a href="openplays.php" class="btn btn-green btn-sm">
                    <i class="fas fa-users me-1"></i>Browse Open Plays
                </a>
                <a href="courtrental.php" class="btn btn-outline-green btn-sm">
                    <i class="fas fa-calendar-plus me-1"></i>Book a Court
                </a>
            </div>
        </div>

        <?php if ($successMsg !== ""): ?>
            <div class="alert alert-success" role="alert"><?php echo htmlspecialchars($successMsg); ?></div>
        <?php endif; ?>

        <?php if ($errorMsg !== ""): ?>
            <div class="alert alert-danger" role="alert"><?php echo htmlspecialchars($errorMsg); ?></div>
        <?php endif; ?>

        <div class="row g-3 mb-4">
            <div class="col-6 col-md-3">
                <div class="card sport-card h-100">
                    <div class="card-body">
                        <div class="text-light-muted small">Active Open Plays</div>
                        <div class="fs-3 fw-bold text-green mt-1"><?php echo count($upcomingOpenPlays); ?></div>
                    </div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="card sport-card h-100">
                    <div class="card-body">
                        <div class="text-light-muted small">Active Court Bookings</div>
                        <div class="fs-3 fw-bold text-green mt-1"><?php echo count($upcomingBookings); ?></div>
                    </div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="card sport-card h-100">
                    <div class="card-body">
                        <div class="text-light-muted small">Ranking Points</div>
                        <div class="fs-3 fw-bold text-white mt-1"><?php echo number_format($rankingPoints); ?></div>
                    </div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="card sport-card h-100">
                    <div class="card-body">
                        <div class="text-light-muted small">Wins / Matches</div>
                        <div class="fs-3 fw-bold text-white mt-1">
                            <?php echo $winsCount; ?> / <?php echo $matchesPlayed; ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="row g-4 mb-5">
            <div class="col-12 col-lg-4">
                <div class="card sport-card h-100">
                    <div class="card-body p-4">
                        <div class="d-flex align-items-center gap-3 mb-3">
                            <img src="<?php echo htmlspecialchars($avatarSrc); ?>"
                                 onerror="this.onerror=null;this.src='default-avatar.png';"
                                 alt="Avatar"
                                 class="rounded-circle border border-success"
                                 style="width: 64px; height: 64px; object-fit: cover;">
                            <div>
                                <h5 class="fw-bold text-white mb-1"><?php echo htmlspecialchars($userProfile["fullname"]); ?></h5>
                                <span class="badge bg-dark border border-success text-green"><?php echo htmlspecialchars($displayRole); ?></span>
                                <span class="badge bg-secondary ms-1"><?php echo htmlspecialchars($skillDisplay); ?></span>
                            </div>
                        </div>

                        <p class="small text-light-muted mb-1"><i class="fas fa-envelope text-green me-2"></i><?php echo htmlspecialchars($userProfile["email"]); ?></p>
                        <p class="small text-light-muted mb-1"><i class="fas fa-table-tennis-paddle-ball text-green me-2"></i>Preferred Sports: <strong class="text-white"><?php echo htmlspecialchars($sportsDisplay); ?></strong></p>
                        <p class="small text-light-muted mb-2"><i class="fas fa-calendar-check text-green me-2"></i>Member since <?php echo htmlspecialchars($memberSince); ?></p>
                        <?php if (isset($userProfile["bio"]) && $userProfile["bio"] !== ""): ?>
                            <p class="small text-light mb-3"><?php echo nl2br(htmlspecialchars($userProfile["bio"])); ?></p>
                        <?php endif; ?>

                        <hr class="border-secondary">
                        <h6 class="fw-bold text-white mb-3">Edit Profile</h6>

                        <form method="POST" action="playerdashboard.php" enctype="multipart/form-data" class="row g-3">
                            <input type="hidden" name="action" value="update_profile">

                            <div class="col-12">
                                <label for="fullname" class="form-label text-white small">Full Name *</label>
                                <input type="text" class="form-control form-control-sm bg-dark text-light border-secondary" id="fullname" name="fullname" value="<?php echo htmlspecialchars($userProfile["fullname"]); ?>" required>
                            </div>

                            <div class="col-12">
                                <label for="email" class="form-label text-white small">Email *</label>
                                <input type="email" class="form-control form-control-sm bg-dark text-light border-secondary" id="email" name="email" value="<?php echo htmlspecialchars($userProfile["email"]); ?>" required>
                            </div>

                            <div class="col-12">
                                <label for="avatar_file" class="form-label text-white small">Upload Profile Picture</label>
                                <input type="file" class="form-control form-control-sm bg-dark text-light border-secondary" id="avatar_file" name="avatar_file" accept="image/jpeg,image/png,image/webp">
                                <div class="form-text text-light-muted">JPG, PNG, or WEBP up to 2MB.</div>
                            </div>

                            <div class="col-6">
                                <label for="preferredsports" class="form-label text-white small">Preferred Sports</label>
                                <input type="text" class="form-control form-control-sm bg-dark text-light border-secondary" id="preferredsports" name="preferredsports" value="<?php echo htmlspecialchars($sportsDisplay); ?>">
                            </div>

                            <div class="col-6">
                                <label for="skilllevel" class="form-label text-white small">Skill Level</label>
                                <select class="form-select form-select-sm bg-dark text-light border-secondary" id="skilllevel" name="skilllevel">
                                    <?php foreach (["All Levels", "Beginner", "Intermediate", "Advanced"] as $sk): ?>
                                        <option value="<?php echo $sk; ?>" <?php echo ($skillDisplay === $sk) ? "selected" : ""; ?>><?php echo $sk; ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="col-12">
                                <label for="avatarpath" class="form-label text-white small">Avatar Image Path / URL</label>
                                <input type="text" class="form-control form-control-sm bg-dark text-light border-secondary" id="avatarpath" name="avatarpath" placeholder="default-avatar.png" value="<?php echo htmlspecialchars($avatarSrc); ?>">
                            </div>

                            <div class="col-12">
                                <label for="bio" class="form-label text-white small">Bio</label>
                                <textarea class="form-control form-control-sm bg-dark text-light border-secondary" id="bio" name="bio" rows="2" placeholder="Tell fellow players about your game..."><?php echo htmlspecialchars(isset($userProfile["bio"]) ? $userProfile["bio"] : ""); ?></textarea>
                            </div>

                            <div class="col-12">
                                <button type="submit" class="btn btn-green btn-sm w-100 py-2">
                                    <i class="fas fa-floppy-disk me-1"></i>Save Profile
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>

            <div class="col-12 col-lg-8">
                <div class="card sport-card mb-4">
                    <div class="card-body p-4">
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <div>
                                <h4 class="fw-bold text-white mb-0">My Active Open Plays</h4>
                                <div class="small text-light-muted">Finished playing? Log your game to earn +10 pts (or +15 pts if you won).</div>
                            </div>
                            <a href="openplays.php" class="btn btn-outline-green btn-sm">Find More</a>
                        </div>

                        <?php if (empty($upcomingOpenPlays)): ?>
                            <p class="text-light-muted small mb-0">You have no active joined open play games.</p>
                        <?php else: ?>
                            <div class="table-responsive">
                                <table class="table table-dark table-hover align-middle mb-0">
                                    <thead>
                                        <tr>
                                            <th>Session</th>
                                            <th>Venue & Court</th>
                                            <th>Schedule</th>
                                            <th>Slots / Paid</th>
                                            <th>Receipt</th>
                                            <th>Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($upcomingOpenPlays as $uop): ?>
                                            <tr>
                                                <td>
                                                    <a href="openplaydetails.php?id=<?php echo (int)$uop["sessionid"]; ?>" class="text-green fw-bold text-decoration-none">
                                                        <?php echo htmlspecialchars($uop["title"]); ?>
                                                    </a>
                                                    <div class="small text-light-muted"><?php echo htmlspecialchars($uop["sporttype"]); ?> • <?php echo htmlspecialchars($uop["skilllevel"]); ?></div>
                                                </td>
                                                <td class="small"><?php echo htmlspecialchars($uop["venuename"]); ?> — <?php echo htmlspecialchars($uop["courtname"]); ?></td>
                                                <td class="small">
                                                    <div><?php echo htmlspecialchars($uop["formatted_date"]); ?></div>
                                                    <div class="text-light-muted"><?php echo htmlspecialchars($uop["starttime"]); ?> - <?php echo htmlspecialchars($uop["endtime"]); ?></div>
                                                </td>
                                                <td class="small">
                                                    <strong><?php echo (int)$uop["slotsreserved"]; ?></strong> slot(s)<br>
                                                    <span class="text-green">P<?php echo number_format((float)$uop["amountpaid"], 2); ?></span>
                                                </td>
                                                <td><code><?php echo htmlspecialchars($uop["receiptcode"]); ?></code></td>
                                                <td>
                                                    <div class="d-flex flex-wrap gap-1">
                                                        <form method="POST" action="playerdashboard.php" class="d-inline">
                                                            <input type="hidden" name="action" value="complete_openplay">
                                                            <input type="hidden" name="participantid" value="<?php echo (int)$uop["participantid"]; ?>">
                                                            <input type="hidden" name="did_win" value="0">
                                                            <button type="submit" class="btn btn-outline-green btn-sm" title="Mark Done (+10 pts)" onclick="return confirm('Mark this game as Done (Played: +10 pts)?');">Done (+10)</button>
                                                        </form>
                                                        <form method="POST" action="playerdashboard.php" class="d-inline">
                                                            <input type="hidden" name="action" value="complete_openplay">
                                                            <input type="hidden" name="participantid" value="<?php echo (int)$uop["participantid"]; ?>">
                                                            <input type="hidden" name="did_win" value="1">
                                                            <button type="submit" class="btn btn-green btn-sm" title="Mark Done & Won (+15 pts)" onclick="return confirm('Mark this game as Done & Won (+15 pts, +1 Win)?');">Won (+15)</button>
                                                        </form>
                                                        <form method="POST" action="playerdashboard.php" class="d-inline">
                                                            <input type="hidden" name="action" value="leave_openplay">
                                                            <input type="hidden" name="participantid" value="<?php echo (int)$uop["participantid"]; ?>">
                                                            <button type="submit" class="btn btn-outline-danger btn-sm" onclick="return confirm('Leave this open play session?');">Leave</button>
                                                        </form>
                                                    </div>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="card sport-card">
                    <div class="card-body p-4">
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <h4 class="fw-bold text-white mb-0">My Active Court Reservations</h4>
                            <a href="courtrental.php" class="btn btn-outline-green btn-sm">Reserve Court</a>
                        </div>

                        <?php if (empty($upcomingBookings)): ?>
                            <p class="text-light-muted small mb-0">You have no active private court bookings.</p>
                        <?php else: ?>
                            <div class="table-responsive">
                                <table class="table table-dark table-hover align-middle mb-0">
                                    <thead>
                                        <tr>
                                            <th>Court & Venue</th>
                                            <th>Schedule</th>
                                            <th>Total</th>
                                            <th>Receipt</th>
                                            <th>Status</th>
                                            <th>Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($upcomingBookings as $ub): ?>
                                            <tr>
                                                <td>
                                                    <div class="fw-bold text-white"><?php echo htmlspecialchars($ub["courtname"]); ?></div>
                                                    <div class="small text-light-muted"><?php echo htmlspecialchars($ub["venuename"]); ?> (<?php echo htmlspecialchars($ub["locationcity"]); ?>)</div>
                                                </td>
                                                <td class="small">
                                                    <div><?php echo htmlspecialchars($ub["formatted_date"]); ?></div>
                                                    <div class="text-light-muted"><?php echo htmlspecialchars($ub["starttime"]); ?> - <?php echo htmlspecialchars($ub["endtime"]); ?></div>
                                                </td>
                                                <td class="small text-green fw-bold">P<?php echo number_format((float)$ub["totalamount"], 2); ?></td>
                                                <td><code><?php echo htmlspecialchars($ub["receiptcode"]); ?></code></td>
                                                <td><span class="badge bg-success"><?php echo htmlspecialchars($ub["bookingstatus"]); ?></span></td>
                                                <td>
                                                    <div class="d-flex gap-1">
                                                        <form method="POST" action="playerdashboard.php" class="d-inline">
                                                            <input type="hidden" name="action" value="complete_booking">
                                                            <input type="hidden" name="bookingid" value="<?php echo (int)$ub["bookingid"]; ?>">
                                                            <button type="submit" class="btn btn-outline-green btn-sm" onclick="return confirm('Mark this court booking as Done?');">Done</button>
                                                        </form>
                                                        <form method="POST" action="playerdashboard.php" class="d-inline">
                                                            <input type="hidden" name="action" value="cancel_booking">
                                                            <input type="hidden" name="bookingid" value="<?php echo (int)$ub["bookingid"]; ?>">
                                                            <button type="submit" class="btn btn-outline-danger btn-sm" onclick="return confirm('Cancel this court reservation?');">Cancel</button>
                                                        </form>
                                                    </div>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>

        <div class="card sport-card p-3 p-md-4">
            <div class="card-body">
                <h3 class="section-title mb-1">RECENT ACTIVITY & RECEIPTS</h3>
                <p class="text-light-muted small mb-4">Your latest open play participations, court bookings, and historical receipts.</p>

                <?php if (empty($recentActivities)): ?>
                    <p class="text-light-muted small mb-0">No recent activity found yet. Join an open play or reserve a court to see your history here.</p>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-dark table-hover align-middle mb-0">
                            <thead>
                                <tr>
                                    <th>Type</th>
                                    <th>Activity</th>
                                    <th>Venue & Court</th>
                                    <th>Schedule</th>
                                    <th>Amount</th>
                                    <th>Receipt</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($recentActivities as $act): ?>
                                    <tr>
                                        <td>
                                            <?php if ($act["type"] === "Open Play"): ?>
                                                <span class="badge bg-dark border border-success text-green">Open Play</span>
                                            <?php else: ?>
                                                <span class="badge bg-dark border border-info text-info">Court Rental</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="fw-bold text-white"><?php echo htmlspecialchars($act["title"]); ?></td>
                                        <td class="small"><?php echo htmlspecialchars($act["venue"]); ?></td>
                                        <td class="small"><?php echo htmlspecialchars($act["schedule"]); ?></td>
                                        <td class="small">P<?php echo number_format($act["amount"], 2); ?></td>
                                        <td><code><?php echo htmlspecialchars($act["receipt"]); ?></code></td>
                                        <td>
                                            <?php if ($act["status"] === "Cancelled"): ?>
                                                <span class="badge bg-danger">Cancelled</span>
                                            <?php elseif ($act["status"] === "Completed"): ?>
                                                <span class="badge bg-secondary">Completed</span>
                                            <?php else: ?>
                                                <span class="badge bg-success"><?php echo htmlspecialchars($act["status"]); ?></span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</section>

<?php include "footer.php"; ?>