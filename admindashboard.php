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
require_role(["Manager"]);

$currentUserId = 0;
if (isset($_SESSION["userid"])) {
    $currentUserId = (int)$_SESSION["userid"];
}

$pageTitle = "Venue Manager Dashboard | Set & Smash";
$successMsg = "";
$errorMsg = "";

if (isset($_GET["msg"]) && trim($_GET["msg"]) !== "") {
    $successMsg = trim($_GET["msg"]);
}
if (isset($_GET["err"]) && trim($_GET["err"]) !== "") {
    $errorMsg = trim($_GET["err"]);
}

function escape_sql_str(string $val): string {
    return str_replace("'", "''", $val);
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $action = "";
    if (isset($_POST["action"])) {
        $action = $_POST["action"];
    }

    // Block a court slot for maintenance or a private event
    if ($action === "block_slot") {
        $courtid = isset($_POST["courtid"]) ? (int)$_POST["courtid"] : 0;
        $blockdate = isset($_POST["blockdate"]) ? trim($_POST["blockdate"]) : "";
        $starttimeRaw = isset($_POST["starttime"]) ? trim($_POST["starttime"]) : "";
        $endtimeRaw = isset($_POST["endtime"]) ? trim($_POST["endtime"]) : "";
        $reason = isset($_POST["reason"]) ? trim($_POST["reason"]) : "Maintenance";

        $startTs = strtotime("1970-01-01 " . $starttimeRaw);
        $endTs = strtotime("1970-01-01 " . $endtimeRaw);

        if ($courtid <= 0 || $blockdate === "" || $startTs === false || $endTs === false) {
            $errorMsg = "Please select a court, date, start time, and end time.";
        } elseif ($endTs <= $startTs) {
            $errorMsg = "End time must be after start time.";
        } else {
            $vSql = "SELECT venueid, courtname FROM dbo.courts WHERE courtid = $courtid";
            $vStmt = sqlsrv_query($connect, $vSql);
            if ($vStmt === false) {
                die(print_r(sqlsrv_errors(), true));
            }
            $courtRow = sqlsrv_fetch_array($vStmt, SQLSRV_FETCH_ASSOC);
            sqlsrv_free_stmt($vStmt);

            if (!$courtRow) {
                $errorMsg = "Selected court was not found.";
            } else {
                $venueid = (int)$courtRow["venueid"];
                $cleanReason = ($reason !== "") ? $reason : "Maintenance";
                $formattedStart = date("h:i A", $startTs);
                $formattedEnd = date("h:i A", $endTs);

                $safeBlockDate = escape_sql_str($blockdate);
                $safeStart = escape_sql_str($formattedStart);
                $safeEnd = escape_sql_str($formattedEnd);
                $safeReason = escape_sql_str($cleanReason);

                $insSql = "INSERT INTO dbo.blockedslots (venueid, courtid, blockedbyuserid, blockdate, starttime, endtime, reason)
                           VALUES ($venueid, $courtid, $currentUserId, '$safeBlockDate', '$safeStart', '$safeEnd', '$safeReason')";
                $insStmt = sqlsrv_query($connect, $insSql);
                if ($insStmt === false) {
                    die(print_r(sqlsrv_errors(), true));
                }
                sqlsrv_free_stmt($insStmt);

                header("Location: admindashboard.php?msg=" . urlencode("Court time slot blocked."));
                exit();
            }
        }
    }

    // Remove a blocked slot
    elseif ($action === "unblock_slot") {
        $blockid = isset($_POST["blockid"]) ? (int)$_POST["blockid"] : 0;
        if ($blockid > 0) {
            $delSql = "DELETE FROM dbo.blockedslots WHERE blockid = $blockid";
            $delStmt = sqlsrv_query($connect, $delSql);
            if ($delStmt === false) {
                die(print_r(sqlsrv_errors(), true));
            }
            sqlsrv_free_stmt($delStmt);

            header("Location: admindashboard.php?msg=" . urlencode("Blocked slot removed."));
            exit();
        }
    }

    // Update open play session status
    elseif ($action === "update_session_status") {
        $sessionid = isset($_POST["sessionid"]) ? (int)$_POST["sessionid"] : 0;
        $newStatus = isset($_POST["new_status"]) ? trim($_POST["new_status"]) : "";
        if ($sessionid > 0 && in_array($newStatus, ["Open", "Completed", "Cancelled"], true)) {
            $safeStatus = escape_sql_str($newStatus);
            $updSql = "UPDATE dbo.openplaysessions SET sessionstatus = '$safeStatus' WHERE sessionid = $sessionid";
            $updStmt = sqlsrv_query($connect, $updSql);
            if ($updStmt === false) {
                die(print_r(sqlsrv_errors(), true));
            }
            sqlsrv_free_stmt($updStmt);

            header("Location: admindashboard.php?msg=" . urlencode("Open play session updated to {$newStatus}."));
            exit();
        }
    }

    // Update court booking status
    elseif ($action === "update_booking_status") {
        $bookingid = isset($_POST["bookingid"]) ? (int)$_POST["bookingid"] : 0;
        $newStatus = isset($_POST["new_status"]) ? trim($_POST["new_status"]) : "";
        if ($bookingid > 0 && in_array($newStatus, ["Confirmed", "Rejected", "Cancelled", "Completed"], true)) {
            $safeStatus = escape_sql_str($newStatus);
            $updSql = "UPDATE dbo.courtbookings SET bookingstatus = '$safeStatus' WHERE bookingid = $bookingid";
            $updStmt = sqlsrv_query($connect, $updSql);
            if ($updStmt === false) {
                die(print_r(sqlsrv_errors(), true));
            }
            sqlsrv_free_stmt($updStmt);

            header("Location: admindashboard.php?msg=" . urlencode("Booking updated to {$newStatus}."));
            exit();
        }
    }

    // Update user role or active status
    elseif ($action === "update_user") {
        $targetUserId = isset($_POST["target_userid"]) ? (int)$_POST["target_userid"] : 0;
        $newRole = isset($_POST["userrole"]) ? trim($_POST["userrole"]) : "Player";
        $newActive = (isset($_POST["isactive"]) && (int)$_POST["isactive"] === 1) ? 1 : 0;

        if ($targetUserId <= 0 || !in_array($newRole, ["Player", "Manager"], true)) {
            $errorMsg = "Invalid user update request.";
        } elseif ($targetUserId === $currentUserId && ($newRole !== "Manager" || $newActive !== 1)) {
            $errorMsg = "You cannot demote or deactivate your own active Venue Manager account.";
        } else {
            $safeRole = escape_sql_str($newRole);
            $updSql = "UPDATE dbo.users SET userrole = '$safeRole', isactive = $newActive WHERE userid = $targetUserId";
            $updStmt = sqlsrv_query($connect, $updSql);
            if ($updStmt === false) {
                die(print_r(sqlsrv_errors(), true));
            }
            sqlsrv_free_stmt($updStmt);

            header("Location: admindashboard.php?msg=" . urlencode("User account updated."));
            exit();
        }
    }
}

// Dashboard summary counts and revenue
$stats = [
    "users" => 0,
    "courts" => 0,
    "sessions" => 0,
    "bookings" => 0,
    "revenue" => 0.0
];

$statQueries = [
    "users" => "SELECT COUNT(*) AS val FROM dbo.users WHERE isactive = 1",
    "courts" => "SELECT COUNT(*) AS val FROM dbo.courts WHERE isactive = 1",
    "sessions" => "SELECT COUNT(*) AS val FROM dbo.openplaysessions WHERE sessionstatus IN ('Open', 'Full')",
    "bookings" => "SELECT COUNT(*) AS val FROM dbo.courtbookings WHERE bookingstatus IN ('Pending', 'Confirmed', 'Completed')",
    "revenue" => "SELECT COALESCE(SUM(totalamount), 0) AS val FROM dbo.courtbookings WHERE bookingstatus IN ('Confirmed', 'Completed')"
];

foreach ($statQueries as $key => $q) {
    $st = sqlsrv_query($connect, $q);
    if ($st !== false) {
        $r = sqlsrv_fetch_array($st, SQLSRV_FETCH_ASSOC);
        $rawVal = 0;
        if ($r && isset($r["val"])) {
            $rawVal = $r["val"];
        }
        $stats[$key] = ($key === "revenue") ? (float)$rawVal : (int)$rawVal;
        sqlsrv_free_stmt($st);
    }
}

$courts = [];
$courtSql = "SELECT c.courtid, c.courtname, c.sporttype, c.hourlyrate, c.isactive, v.venuename
             FROM dbo.courts c
             INNER JOIN dbo.venues v ON c.venueid = v.venueid
             WHERE c.isactive = 1 AND v.isactive = 1
             ORDER BY v.venuename ASC, c.courtname ASC";
$courtStmt = sqlsrv_query($connect, $courtSql);
if ($courtStmt !== false) {
    while ($cRow = sqlsrv_fetch_array($courtStmt, SQLSRV_FETCH_ASSOC)) {
        $courts[] = $cRow;
    }
    sqlsrv_free_stmt($courtStmt);
}

$blockedSlots = [];
$blkSql = "SELECT b.blockid, b.blockdate, b.starttime, b.endtime, b.reason, c.courtname, v.venuename
           FROM dbo.blockedslots b
           INNER JOIN dbo.courts c ON b.courtid = c.courtid
           INNER JOIN dbo.venues v ON b.venueid = v.venueid
           ORDER BY b.blockdate DESC, b.starttime ASC";
$blkStmt = sqlsrv_query($connect, $blkSql);
if ($blkStmt !== false) {
    while ($bRow = sqlsrv_fetch_array($blkStmt, SQLSRV_FETCH_ASSOC)) {
        $bRow["formatted_date"] = ($bRow["blockdate"] instanceof DateTime)
            ? $bRow["blockdate"]->format("M d, Y")
            : (string)$bRow["blockdate"];
        $blockedSlots[] = $bRow;
    }
    sqlsrv_free_stmt($blkStmt);
}

$sessions = [];
$sesSql = "SELECT s.sessionid, s.title, s.sporttype, s.sessiondate, s.starttime, s.endtime,
                  s.maxslots, s.sessionstatus, v.venuename, c.courtname, u.fullname AS hostname,
                  COALESCE(p.taken_slots, 0) AS takenslots
           FROM dbo.openplaysessions s
           INNER JOIN dbo.venues v ON s.venueid = v.venueid
           INNER JOIN dbo.courts c ON s.courtid = c.courtid
           INNER JOIN dbo.users u ON s.createdbyuserid = u.userid
           LEFT JOIN (
               SELECT sessionid, SUM(slotsreserved) AS taken_slots
               FROM dbo.openplayparticipants
               WHERE participationstatus IN ('Joined', 'Completed')
               GROUP BY sessionid
           ) p ON s.sessionid = p.sessionid
           ORDER BY s.sessiondate DESC, s.sessionid DESC";
$sesStmt = sqlsrv_query($connect, $sesSql);
if ($sesStmt !== false) {
    while ($sRow = sqlsrv_fetch_array($sesStmt, SQLSRV_FETCH_ASSOC)) {
        $sRow["formatted_date"] = ($sRow["sessiondate"] instanceof DateTime)
            ? $sRow["sessiondate"]->format("M d, Y")
            : (string)$sRow["sessiondate"];
        $sessions[] = $sRow;
    }
    sqlsrv_free_stmt($sesStmt);
}

// Court bookings and renters list
$bookingFilter = "all";
if (isset($_GET["bk_status"]) && trim($_GET["bk_status"]) !== "") {
    $bookingFilter = trim($_GET["bk_status"]);
}

$bookings = [];
$bkSql = "SELECT cb.bookingid, cb.bookingdate, cb.starttime, cb.endtime, cb.totalamount,
                 cb.bookingstatus, cb.receiptcode, c.courtname, c.sporttype,
                 v.venuename, v.locationcity, u.fullname AS playername, u.email AS playeremail
          FROM dbo.courtbookings cb
          INNER JOIN dbo.courts c ON cb.courtid = c.courtid
          INNER JOIN dbo.venues v ON c.venueid = v.venueid
          INNER JOIN dbo.users u ON cb.userid = u.userid";
if ($bookingFilter === "active") {
    $bkSql .= " WHERE cb.bookingstatus IN ('Confirmed', 'Pending')";
} elseif ($bookingFilter === "completed") {
    $bkSql .= " WHERE cb.bookingstatus = 'Completed'";
} elseif ($bookingFilter === "cancelled") {
    $bkSql .= " WHERE cb.bookingstatus IN ('Cancelled', 'Rejected')";
}
$bkSql .= " ORDER BY cb.bookingdate DESC, cb.bookingid DESC";

$bkStmt = sqlsrv_query($connect, $bkSql);
if ($bkStmt !== false) {
    while ($bkRow = sqlsrv_fetch_array($bkStmt, SQLSRV_FETCH_ASSOC)) {
        $bkRow["formatted_date"] = ($bkRow["bookingdate"] instanceof DateTime)
            ? $bkRow["bookingdate"]->format("M d, Y")
            : (string)$bkRow["bookingdate"];
        $bookings[] = $bkRow;
    }
    sqlsrv_free_stmt($bkStmt);
}

$users = [];
$usrSql = "SELECT userid, fullname, email, userrole, rankingpoints, isactive
           FROM dbo.users
           ORDER BY userid ASC";
$usrStmt = sqlsrv_query($connect, $usrSql);
if ($usrStmt !== false) {
    while ($uRow = sqlsrv_fetch_array($usrStmt, SQLSRV_FETCH_ASSOC)) {
        $users[] = $uRow;
    }
    sqlsrv_free_stmt($usrStmt);
}

include "header.php";
include "navbar.php";
?>

<section class="section-dark">
    <div class="container">
        <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-4">
            <div>
                <span class="hero-badge mb-2"><i class="fas fa-shield-halved me-1"></i>VENUE MANAGEMENT</span>
                <h2 class="section-title mb-1">VENUE MANAGER DASHBOARD</h2>
                <p class="text-light-muted mb-0">Website statistics, court renters, time slot blocking, open plays, and users.</p>
            </div>
            <div class="d-flex gap-2 mt-3 mt-md-0">
                <a href="openplays.php" class="btn btn-green btn-sm"><i class="fas fa-plus me-1"></i>Create Open Play</a>
                <a href="courtrental.php" class="btn btn-outline-green btn-sm">Court Schedule</a>
            </div>
        </div>

        <?php if ($successMsg !== ""): ?>
            <div class="alert alert-success" role="alert"><?php echo htmlspecialchars($successMsg); ?></div>
        <?php endif; ?>
        <?php if ($errorMsg !== ""): ?>
            <div class="alert alert-danger" role="alert"><?php echo htmlspecialchars($errorMsg); ?></div>
        <?php endif; ?>

        <div class="row g-3 mb-4">
            <div class="col-6 col-lg">
                <div class="card sport-card h-100">
                    <div class="card-body">
                        <div class="small text-light-muted">Active Users</div>
                        <div class="fs-3 fw-bold text-green mt-1"><?php echo $stats["users"]; ?></div>
                    </div>
                </div>
            </div>
            <div class="col-6 col-lg">
                <div class="card sport-card h-100">
                    <div class="card-body">
                        <div class="small text-light-muted">Active Courts</div>
                        <div class="fs-3 fw-bold text-green mt-1"><?php echo $stats["courts"]; ?></div>
                    </div>
                </div>
            </div>
            <div class="col-6 col-lg">
                <div class="card sport-card h-100">
                    <div class="card-body">
                        <div class="small text-light-muted">Active Open Plays</div>
                        <div class="fs-3 fw-bold text-white mt-1"><?php echo $stats["sessions"]; ?></div>
                    </div>
                </div>
            </div>
            <div class="col-6 col-lg">
                <div class="card sport-card h-100">
                    <div class="card-body">
                        <div class="small text-light-muted">Court Bookings</div>
                        <div class="fs-3 fw-bold text-white mt-1"><?php echo $stats["bookings"]; ?></div>
                    </div>
                </div>
            </div>
            <div class="col-12 col-lg">
                <div class="card sport-card h-100">
                    <div class="card-body">
                        <div class="small text-light-muted">Booking Total</div>
                        <div class="fs-3 fw-bold text-green mt-1">P<?php echo number_format($stats["revenue"], 2); ?></div>
                    </div>
                </div>
            </div>
        </div>

        <div class="card sport-card mb-4">
            <div class="card-body p-4">
                <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-2 mb-3">
                    <div>
                        <h4 class="fw-bold text-white mb-1">Court Renters & Bookings</h4>
                        <p class="small text-light-muted mb-0">See who rented each court, their schedule, receipt code, and booking status.</p>
                    </div>
                    <div class="d-flex flex-wrap gap-1">
                        <a href="admindashboard.php?bk_status=all" class="btn btn-sm <?php echo ($bookingFilter === 'all') ? 'btn-green' : 'btn-outline-green'; ?>">All</a>
                        <a href="admindashboard.php?bk_status=active" class="btn btn-sm <?php echo ($bookingFilter === 'active') ? 'btn-green' : 'btn-outline-green'; ?>">Active</a>
                        <a href="admindashboard.php?bk_status=completed" class="btn btn-sm <?php echo ($bookingFilter === 'completed') ? 'btn-green' : 'btn-outline-green'; ?>">Completed</a>
                        <a href="admindashboard.php?bk_status=cancelled" class="btn btn-sm <?php echo ($bookingFilter === 'cancelled') ? 'btn-green' : 'btn-outline-green'; ?>">Cancelled</a>
                    </div>
                </div>

                <?php if (empty($bookings)): ?>
                    <p class="small text-light-muted mb-0">No court bookings found.</p>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-dark table-hover align-middle mb-0">
                            <thead>
                                <tr>
                                    <th>Renter</th>
                                    <th>Venue & Court</th>
                                    <th>Schedule</th>
                                    <th>Amount</th>
                                    <th>Receipt</th>
                                    <th>Status</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($bookings as $bk): ?>
                                    <?php $st = $bk["bookingstatus"]; ?>
                                    <tr>
                                        <td>
                                            <div class="fw-bold text-white"><?php echo htmlspecialchars($bk["playername"]); ?></div>
                                            <div class="small text-light-muted"><?php echo htmlspecialchars($bk["playeremail"]); ?></div>
                                        </td>
                                        <td>
                                            <div class="small text-white"><?php echo htmlspecialchars($bk["venuename"] . " — " . $bk["courtname"]); ?></div>
                                            <div class="small text-light-muted"><?php echo htmlspecialchars($bk["sporttype"] . " • " . $bk["locationcity"]); ?></div>
                                        </td>
                                        <td class="small"><?php echo htmlspecialchars($bk["formatted_date"] . " (" . $bk["starttime"] . " - " . $bk["endtime"] . ")"); ?></td>
                                        <td class="small fw-bold text-green">P<?php echo number_format((float)$bk["totalamount"], 2); ?></td>
                                        <td><code><?php echo htmlspecialchars($bk["receiptcode"]); ?></code></td>
                                        <td>
                                            <?php if ($st === "Pending"): ?>
                                                <span class="badge bg-warning text-dark">Pending</span>
                                            <?php elseif ($st === "Rejected" || $st === "Cancelled"): ?>
                                                <span class="badge bg-danger"><?php echo htmlspecialchars($st); ?></span>
                                            <?php elseif ($st === "Completed"): ?>
                                                <span class="badge bg-secondary">Completed</span>
                                            <?php else: ?>
                                                <span class="badge bg-success"><?php echo htmlspecialchars($st); ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <div class="d-flex flex-wrap gap-1">
                                                <?php if ($st === "Pending"): ?>
                                                    <form method="POST" action="admindashboard.php" class="d-inline">
                                                        <input type="hidden" name="action" value="update_booking_status">
                                                        <input type="hidden" name="bookingid" value="<?php echo (int)$bk["bookingid"]; ?>">
                                                        <input type="hidden" name="new_status" value="Confirmed">
                                                        <button type="submit" class="btn btn-green btn-sm">Approve</button>
                                                    </form>
                                                    <form method="POST" action="admindashboard.php" class="d-inline">
                                                        <input type="hidden" name="action" value="update_booking_status">
                                                        <input type="hidden" name="bookingid" value="<?php echo (int)$bk["bookingid"]; ?>">
                                                        <input type="hidden" name="new_status" value="Rejected">
                                                        <button type="submit" class="btn btn-outline-danger btn-sm" onclick="return confirm('Reject this booking?');">Reject</button>
                                                    </form>
                                                <?php elseif ($st === "Confirmed"): ?>
                                                    <form method="POST" action="admindashboard.php" class="d-inline">
                                                        <input type="hidden" name="action" value="update_booking_status">
                                                        <input type="hidden" name="bookingid" value="<?php echo (int)$bk["bookingid"]; ?>">
                                                        <input type="hidden" name="new_status" value="Completed">
                                                        <button type="submit" class="btn btn-outline-green btn-sm">Complete</button>
                                                    </form>
                                                    <form method="POST" action="admindashboard.php" class="d-inline">
                                                        <input type="hidden" name="action" value="update_booking_status">
                                                        <input type="hidden" name="bookingid" value="<?php echo (int)$bk["bookingid"]; ?>">
                                                        <input type="hidden" name="new_status" value="Cancelled">
                                                        <button type="submit" class="btn btn-outline-danger btn-sm" onclick="return confirm('Cancel this confirmed booking?');">Cancel</button>
                                                    </form>
                                                <?php else: ?>
                                                    <span class="text-light-muted small">—</span>
                                                <?php endif; ?>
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

        <div class="card sport-card mb-4">
            <div class="card-body p-4">
                <h4 class="fw-bold text-white mb-1">Block a Time Slot</h4>
                <p class="small text-light-muted mb-3">Block specific court hours for maintenance, tournaments, or private venue events.</p>

                <form method="POST" action="admindashboard.php" class="row g-3 align-items-end mb-3">
                    <input type="hidden" name="action" value="block_slot">
                    <div class="col-12 col-md-3">
                        <label for="courtid" class="form-label text-white small">Court</label>
                        <select class="form-select bg-dark text-light border-secondary" id="courtid" name="courtid" required>
                            <option value="">Select Court...</option>
                            <?php foreach ($courts as $ct): ?>
                                <option value="<?php echo (int)$ct["courtid"]; ?>">
                                    <?php echo htmlspecialchars($ct["venuename"] . " — " . $ct["courtname"]); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-6 col-md-2">
                        <label for="blockdate" class="form-label text-white small">Date</label>
                        <input type="date" class="form-control bg-dark text-light border-secondary" id="blockdate" name="blockdate" value="<?php echo date('Y-m-d'); ?>" required>
                    </div>
                    <div class="col-6 col-md-2">
                        <label for="starttime" class="form-label text-white small">Start</label>
                        <select class="form-select bg-dark text-light border-secondary" id="starttime" name="starttime" required>
                            <?php for ($h = 5; $h <= 21; $h++): $t = sprintf("%02d:00", $h); ?>
                                <option value="<?php echo $t; ?>"><?php echo date("h:i A", strtotime($t)); ?></option>
                            <?php endfor; ?>
                        </select>
                    </div>
                    <div class="col-6 col-md-2">
                        <label for="endtime" class="form-label text-white small">End</label>
                        <select class="form-select bg-dark text-light border-secondary" id="endtime" name="endtime" required>
                            <?php for ($h = 6; $h <= 22; $h++): $t = sprintf("%02d:00", $h); ?>
                                <option value="<?php echo $t; ?>"><?php echo date("h:i A", strtotime($t)); ?></option>
                            <?php endfor; ?>
                        </select>
                    </div>
                    <div class="col-6 col-md-2">
                        <label for="reason" class="form-label text-white small">Reason</label>
                        <input type="text" class="form-control bg-dark text-light border-secondary" id="reason" name="reason" value="Maintenance">
                    </div>
                    <div class="col-12 col-md-1">
                        <button type="submit" class="btn btn-green w-100">Block</button>
                    </div>
                </form>

                <?php if (!empty($blockedSlots)): ?>
                    <div class="table-responsive">
                        <table class="table table-dark table-hover align-middle mb-0">
                            <thead>
                                <tr>
                                    <th>Venue & Court</th>
                                    <th>Date</th>
                                    <th>Time</th>
                                    <th>Reason</th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($blockedSlots as $bs): ?>
                                    <tr>
                                        <td class="fw-bold text-white"><?php echo htmlspecialchars($bs["venuename"] . " — " . $bs["courtname"]); ?></td>
                                        <td class="small"><?php echo htmlspecialchars($bs["formatted_date"]); ?></td>
                                        <td class="small"><?php echo htmlspecialchars($bs["starttime"] . " - " . $bs["endtime"]); ?></td>
                                        <td><span class="badge bg-secondary"><?php echo htmlspecialchars($bs["reason"]); ?></span></td>
                                        <td>
                                            <form method="POST" action="admindashboard.php" class="d-inline">
                                                <input type="hidden" name="action" value="unblock_slot">
                                                <input type="hidden" name="blockid" value="<?php echo (int)$bs["blockid"]; ?>">
                                                <button type="submit" class="btn btn-outline-danger btn-sm" onclick="return confirm('Unblock this slot?');">Unblock</button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="card sport-card mb-4">
            <div class="card-body p-4">
                <h4 class="fw-bold text-white mb-3">Open Play Management</h4>
                <?php if (empty($sessions)): ?>
                    <p class="small text-light-muted mb-0">No open play sessions found.</p>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-dark table-hover align-middle mb-0">
                            <thead>
                                <tr>
                                    <th>Session</th>
                                    <th>Venue & Court</th>
                                    <th>Schedule</th>
                                    <th>Host</th>
                                    <th>Slots</th>
                                    <th>Status</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($sessions as $ses): ?>
                                    <tr>
                                        <td>
                                            <a href="openplaydetails.php?id=<?php echo (int)$ses["sessionid"]; ?>" class="fw-bold text-green text-decoration-none">
                                                <?php echo htmlspecialchars($ses["title"]); ?>
                                            </a>
                                            <div class="small text-light-muted"><?php echo htmlspecialchars($ses["sporttype"]); ?></div>
                                        </td>
                                        <td class="small"><?php echo htmlspecialchars($ses["venuename"] . " — " . $ses["courtname"]); ?></td>
                                        <td class="small"><?php echo htmlspecialchars($ses["formatted_date"] . " (" . $ses["starttime"] . " - " . $ses["endtime"] . ")"); ?></td>
                                        <td class="small"><?php echo htmlspecialchars($ses["hostname"]); ?></td>
                                        <td class="small"><?php echo (int)$ses["takenslots"] . " / " . (int)$ses["maxslots"]; ?></td>
                                        <td>
                                            <?php if ($ses["sessionstatus"] === "Cancelled"): ?>
                                                <span class="badge bg-danger">Cancelled</span>
                                            <?php elseif ($ses["sessionstatus"] === "Completed"): ?>
                                                <span class="badge bg-secondary">Completed</span>
                                            <?php else: ?>
                                                <span class="badge bg-success"><?php echo htmlspecialchars($ses["sessionstatus"]); ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <div class="d-flex flex-wrap gap-1">
                                                <?php if ($ses["sessionstatus"] !== "Completed"): ?>
                                                    <form method="POST" action="admindashboard.php" class="d-inline">
                                                        <input type="hidden" name="action" value="update_session_status">
                                                        <input type="hidden" name="sessionid" value="<?php echo (int)$ses["sessionid"]; ?>">
                                                        <input type="hidden" name="new_status" value="Completed">
                                                        <button type="submit" class="btn btn-outline-green btn-sm">Complete</button>
                                                    </form>
                                                <?php endif; ?>
                                                <?php if ($ses["sessionstatus"] !== "Cancelled"): ?>
                                                    <form method="POST" action="admindashboard.php" class="d-inline">
                                                        <input type="hidden" name="action" value="update_session_status">
                                                        <input type="hidden" name="sessionid" value="<?php echo (int)$ses["sessionid"]; ?>">
                                                        <input type="hidden" name="new_status" value="Cancelled">
                                                        <button type="submit" class="btn btn-outline-danger btn-sm" onclick="return confirm('Cancel this open play session?');">Cancel</button>
                                                    </form>
                                                <?php endif; ?>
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
                <h4 class="fw-bold text-white mb-3">User Management</h4>
                <div class="table-responsive">
                    <table class="table table-dark table-hover align-middle mb-0">
                        <thead>
                            <tr>
                                <th>ID</th>
                                <th>Name</th>
                                <th>Email</th>
                                <th>Points</th>
                                <th>Account Type</th>
                                <th>Status</th>
                                <th>Save</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($users as $usr): ?>
                                <?php
                                    $formId = "userForm_" . (int)$usr["userid"];
                                    $usrRole = "Player";
                                    if (isset($usr["userrole"]) && $usr["userrole"] !== "") {
                                        $usrRole = $usr["userrole"];
                                    }
                                ?>
                                <tr>
                                    <td class="small">#<?php echo (int)$usr["userid"]; ?></td>
                                    <td class="fw-bold text-white"><?php echo htmlspecialchars($usr["fullname"]); ?></td>
                                    <td class="small"><?php echo htmlspecialchars($usr["email"]); ?></td>
                                    <td class="small fw-bold text-green"><?php echo number_format((int)$usr["rankingpoints"]); ?> pts</td>
                                    <td>
                                        <form id="<?php echo $formId; ?>" method="POST" action="admindashboard.php" class="d-none">
                                            <input type="hidden" name="action" value="update_user">
                                            <input type="hidden" name="target_userid" value="<?php echo (int)$usr["userid"]; ?>">
                                        </form>
                                        <select name="userrole" form="<?php echo $formId; ?>" class="form-select form-select-sm bg-dark text-light border-secondary" style="width: 150px;">
                                            <option value="Player" <?php echo ($usrRole === "Player") ? "selected" : ""; ?>>Player</option>
                                            <option value="Manager" <?php echo ($usrRole === "Manager") ? "selected" : ""; ?>>Venue Manager</option>
                                        </select>
                                    </td>
                                    <td>
                                        <select name="isactive" form="<?php echo $formId; ?>" class="form-select form-select-sm bg-dark text-light border-secondary" style="width: 115px;">
                                            <option value="1" <?php echo ((int)$usr["isactive"] === 1) ? "selected" : ""; ?>>Active</option>
                                            <option value="0" <?php echo ((int)$usr["isactive"] === 0) ? "selected" : ""; ?>>Inactive</option>
                                        </select>
                                    </td>
                                    <td>
                                        <button type="submit" form="<?php echo $formId; ?>" class="btn btn-green btn-sm">Update</button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</section>

<?php include "footer.php"; ?>