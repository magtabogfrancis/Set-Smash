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

$sessionid = isset($_GET["id"]) ? (int)$_GET["id"] : 0;
if ($sessionid <= 0) {
    header("Location: openplays.php?err=" . urlencode("Invalid open play session ID."));
    exit();
}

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

function generate_simple_receipt($connect): string {
    $tables = [
        "dbo.courtbookings",
        "dbo.openplayparticipants",
    ];
    $maxNum = 0;

    foreach ($tables as $tbl) {
        $sql = "SELECT receiptcode FROM {$tbl} WHERE receiptcode IS NOT NULL";
        $stmt = sqlsrv_query($connect, $sql);
        if ($stmt !== false) {
            while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
                $code = "";
                if (isset($row["receiptcode"])) {
                    $code = trim((string)$row["receiptcode"]);
                }
                if (preg_match('/(\d+)$/', $code, $m)) {
                    $num = (int)$m[1];
                    if ($num > $maxNum) {
                        $maxNum = $num;
                    }
                }
            }
            sqlsrv_free_stmt($stmt);
        }
    }

    return str_pad((string)($maxNum + 1), 4, "0", STR_PAD_LEFT);
}

function parse_time_to_seconds(string $timeStr): ?int {
    $clean = trim($timeStr);
    if ($clean === "") {
        return null;
    }
    $ts = strtotime($clean);
    if ($ts === false) {
        return null;
    }
    return ((int)date("H", $ts) * 3600) + ((int)date("i", $ts) * 60) + (int)date("s", $ts);
}

// Check overlaps against other open play sessions and court rentals on the same court and date
function has_court_schedule_conflict($connect, int $courtid, string $date, string $startStr, string $endStr, int $excludeSessionId = 0): ?string {
    $newStart = parse_time_to_seconds($startStr);
    $newEnd = parse_time_to_seconds($endStr);

    if ($newStart === null || $newEnd === null) {
        return "Please enter valid Start Time and End Time values (e.g., 06:00 AM - 09:00 AM).";
    }
    if ($newEnd <= $newStart) {
        return "Schedule conflict: End Time must be later than Start Time.";
    }

    $safeDate = escape_sql_str($date);

    $opSql = "SELECT sessionid, title, starttime, endtime
              FROM dbo.openplaysessions
              WHERE courtid = $courtid
                AND sessiondate = '$safeDate'
                AND sessionstatus <> 'Cancelled'
                AND sessionid <> $excludeSessionId";
    $opStmt = sqlsrv_query($connect, $opSql);
    if ($opStmt === false) {
        die(print_r(sqlsrv_errors(), true));
    }
    while ($row = sqlsrv_fetch_array($opStmt, SQLSRV_FETCH_ASSOC)) {
        $exStart = parse_time_to_seconds((string)$row["starttime"]);
        $exEnd = parse_time_to_seconds((string)$row["endtime"]);
        if ($exStart !== null && $exEnd !== null && $newStart < $exEnd && $newEnd > $exStart) {
            sqlsrv_free_stmt($opStmt);
            return "Time conflict with Open Play \"" . $row["title"] . "\" (" . $row["starttime"] . " - " . $row["endtime"] . ") on this court.";
        }
    }
    sqlsrv_free_stmt($opStmt);

    $bkSql = "SELECT bookingid, starttime, endtime
              FROM dbo.courtbookings
              WHERE courtid = $courtid
                AND bookingdate = '$safeDate'
                AND bookingstatus IN ('Confirmed', 'Pending', 'Completed')";
    $bkStmt = sqlsrv_query($connect, $bkSql);
    if ($bkStmt === false) {
        die(print_r(sqlsrv_errors(), true));
    }
    while ($row = sqlsrv_fetch_array($bkStmt, SQLSRV_FETCH_ASSOC)) {
        $exStart = parse_time_to_seconds((string)$row["starttime"]);
        $exEnd = parse_time_to_seconds((string)$row["endtime"]);
        if ($exStart !== null && $exEnd !== null && $newStart < $exEnd && $newEnd > $exStart) {
            sqlsrv_free_stmt($bkStmt);
            return "Time conflict with an existing Court Rental (" . $row["starttime"] . " - " . $row["endtime"] . ") on this court.";
        }
    }
    sqlsrv_free_stmt($bkStmt);

    return null;
}

function get_session_with_counts($connect, int $sessionid) {
    $sql = "SELECT
                s.sessionid,
                s.venueid,
                s.courtid,
                s.createdbyuserid,
                s.title,
                s.sporttype,
                s.skilllevel,
                s.sessiondate,
                s.starttime,
                s.endtime,
                s.feeperslot,
                s.maxslots,
                s.sessionstatus,
                v.venuename,
                v.locationcity,
                v.addressline,
                v.managerid,
                c.courtname,
                u.fullname AS creatorname,
                COALESCE(p.taken_slots, 0) AS takenslots
            FROM dbo.openplaysessions s
            INNER JOIN dbo.venues v ON s.venueid = v.venueid
            INNER JOIN dbo.courts c ON s.courtid = c.courtid
            INNER JOIN dbo.users u ON s.createdbyuserid = u.userid
            LEFT JOIN (
                SELECT sessionid, SUM(slotsreserved) AS taken_slots
                FROM dbo.openplayparticipants
                WHERE participationstatus = 'Joined'
                GROUP BY sessionid
            ) p ON s.sessionid = p.sessionid
            WHERE s.sessionid = $sessionid";

    $stmt = sqlsrv_query($connect, $sql);
    if ($stmt === false) {
        die(print_r(sqlsrv_errors(), true));
    }
    $session = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC);
    sqlsrv_free_stmt($stmt);

    if ($session) {
        $session["takenslots"] = (int)$session["takenslots"];
        $session["maxslots"] = (int)$session["maxslots"];
        $session["availableslots"] = max(0, $session["maxslots"] - $session["takenslots"]);
    }
    return $session;
}

function sync_session_status($connect, int $sessionid, bool $allowUncancel = false): void {
    $checkSql = "SELECT s.maxslots, s.sessionstatus, COALESCE(p.taken_slots, 0) AS takenslots
                 FROM dbo.openplaysessions s
                 LEFT JOIN (
                     SELECT sessionid, SUM(slotsreserved) AS taken_slots
                     FROM dbo.openplayparticipants
                     WHERE participationstatus = 'Joined'
                     GROUP BY sessionid
                 ) p ON s.sessionid = p.sessionid
                 WHERE s.sessionid = $sessionid";
    $checkStmt = sqlsrv_query($connect, $checkSql);
    if ($checkStmt === false) {
        die(print_r(sqlsrv_errors(), true));
    }
    $row = sqlsrv_fetch_array($checkStmt, SQLSRV_FETCH_ASSOC);
    sqlsrv_free_stmt($checkStmt);

    if (!$row) {
        return;
    }
    if ($row["sessionstatus"] === "Cancelled" && !$allowUncancel) {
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

$session = get_session_with_counts($connect, $sessionid);
if (!$session) {
    header("Location: openplays.php?err=" . urlencode("Open play session not found."));
    exit();
}

$currentUserId = 0;
if (is_logged_in() && isset($_SESSION["userid"])) {
    $currentUserId = (int)$_SESSION["userid"];
}
$currentRole = current_user_role();
$isVenueManager = is_logged_in() && ($currentRole === "Manager");
$canManage = $isVenueManager;

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    require_login();
    $action = "";
    if (isset($_POST["action"])) {
        $action = $_POST["action"];
    }

    // Join session slots (players only)
    if ($action === "join_game") {
        if ($isVenueManager) {
            $errorMsg = "Venue Managers manage open play sessions and cannot join as players.";
        } else {
            $slotsToJoin = isset($_POST["slotsreserved"]) ? (int)$_POST["slotsreserved"] : 1;
            $session = get_session_with_counts($connect, $sessionid);

            if ($session["sessionstatus"] === "Cancelled") {
                $errorMsg = "This session has been cancelled and cannot be joined.";
            } elseif ($session["sessionstatus"] === "Full" || $session["availableslots"] <= 0) {
                $errorMsg = "This open play session has already reached maximum capacity.";
            } elseif ($slotsToJoin < 1) {
                $errorMsg = "You must reserve at least 1 slot.";
            } elseif ($slotsToJoin > $session["availableslots"]) {
                $errorMsg = "Only " . $session["availableslots"] . " slot(s) remaining in this session.";
            } else {
                $dupSql = "SELECT participantid
                           FROM dbo.openplayparticipants
                           WHERE sessionid = $sessionid AND userid = $currentUserId AND participationstatus = 'Joined'";
                $dupStmt = sqlsrv_query($connect, $dupSql);
                if ($dupStmt === false) {
                    die(print_r(sqlsrv_errors(), true));
                }
                $dupRow = sqlsrv_fetch_array($dupStmt, SQLSRV_FETCH_ASSOC);
                sqlsrv_free_stmt($dupStmt);

                if ($dupRow) {
                    $errorMsg = "You have already joined this open play session.";
                } else {
                    $playerFullName = "";
                    if (isset($_SESSION["fullname"]) && trim((string)$_SESSION["fullname"]) !== "") {
                        $playerFullName = trim((string)$_SESSION["fullname"]);
                    } else {
                        $uSql = "SELECT fullname FROM dbo.users WHERE userid = $currentUserId";
                        $uStmt = sqlsrv_query($connect, $uSql);
                        if ($uStmt !== false) {
                            $uRow = sqlsrv_fetch_array($uStmt, SQLSRV_FETCH_ASSOC);
                            if ($uRow && isset($uRow["fullname"])) {
                                $playerFullName = trim((string)$uRow["fullname"]);
                            }
                            sqlsrv_free_stmt($uStmt);
                        }
                    }

                    $amountPaid = (float)$session["feeperslot"] * $slotsToJoin;
                    $receiptCode = generate_simple_receipt($connect);
                    $safeReceipt = escape_sql_str($receiptCode);
                    $safePlayerName = escape_sql_str($playerFullName);

                    $prevSql = "SELECT participantid
                                FROM dbo.openplayparticipants
                                WHERE sessionid = $sessionid AND userid = $currentUserId";
                    $prevStmt = sqlsrv_query($connect, $prevSql);
                    if ($prevStmt === false) {
                        die(print_r(sqlsrv_errors(), true));
                    }
                    $prevRow = sqlsrv_fetch_array($prevStmt, SQLSRV_FETCH_ASSOC);
                    sqlsrv_free_stmt($prevStmt);

                    if ($prevRow) {
                        $prevPartId = (int)$prevRow["participantid"];
                        $joinSql = "UPDATE dbo.openplayparticipants
                                    SET fullname = '$safePlayerName', slotsreserved = $slotsToJoin, amountpaid = $amountPaid,
                                        receiptcode = '$safeReceipt', participationstatus = 'Joined', joinedat = SYSDATETIME()
                                    WHERE participantid = $prevPartId";
                        $joinStmt = sqlsrv_query($connect, $joinSql);
                    } else {
                        $joinSql = "INSERT INTO dbo.openplayparticipants (
                                        sessionid, userid, fullname, slotsreserved, amountpaid, receiptcode, participationstatus, joinedat
                                    ) VALUES ($sessionid, $currentUserId, '$safePlayerName', $slotsToJoin, $amountPaid, '$safeReceipt', 'Joined', SYSDATETIME())";
                        $joinStmt = sqlsrv_query($connect, $joinSql);
                    }

                    if ($joinStmt === false) {
                        die(print_r(sqlsrv_errors(), true));
                    }
                    sqlsrv_free_stmt($joinStmt);

                    sync_session_status($connect, $sessionid);
                    header("Location: openplaydetails.php?id=" . $sessionid . "&msg=" . urlencode("Joined session! Receipt: " . $receiptCode));
                    exit();
                }
            }
        }
    }

    // Leave a joined session (players only)
    elseif ($action === "leave_game") {
        if ($isVenueManager) {
            $errorMsg = "Venue Managers do not join or leave open plays as players.";
        } else {
            $leaveSql = "UPDATE dbo.openplayparticipants
                         SET participationstatus = 'Cancelled'
                         WHERE sessionid = $sessionid AND userid = $currentUserId AND participationstatus = 'Joined'";
            $leaveStmt = sqlsrv_query($connect, $leaveSql);
            if ($leaveStmt === false) {
                die(print_r(sqlsrv_errors(), true));
            }
            $rowsAffected = sqlsrv_rows_affected($leaveStmt);
            sqlsrv_free_stmt($leaveStmt);

            if ($rowsAffected > 0) {
                sync_session_status($connect, $sessionid);
                header("Location: openplaydetails.php?id=" . $sessionid . "&msg=" . urlencode("You have left this open play session."));
                exit();
            } else {
                $errorMsg = "You do not have an active joined spot in this session.";
            }
        }
    }

    // Edit session details (managers only)
    elseif ($action === "edit_session") {
        if (!$canManage) {
            $errorMsg = "Only Venue Managers can edit open play sessions.";
        } else {
            $editTitle = isset($_POST["title"]) ? trim($_POST["title"]) : "";
            $editLocation = isset($_POST["edit_location"]) ? trim($_POST["edit_location"]) : "";
            $editSport = isset($_POST["sporttype"]) ? trim($_POST["sporttype"]) : "";
            $editSkill = isset($_POST["skilllevel"]) ? trim($_POST["skilllevel"]) : "All Levels";
            $editDate = isset($_POST["sessiondate"]) ? trim($_POST["sessiondate"]) : "";
            $editStart = isset($_POST["starttime"]) ? trim($_POST["starttime"]) : "";
            $editEnd = isset($_POST["endtime"]) ? trim($_POST["endtime"]) : "";
            $editFee = isset($_POST["feeperslot"]) ? trim($_POST["feeperslot"]) : "0";
            $editMax = isset($_POST["maxslots"]) ? (int)$_POST["maxslots"] : 0;

            $allowedSkills = ["Beginner", "Intermediate", "Advanced", "All Levels"];

            if ($editTitle === "" || $editLocation === "" || $editSport === "" || $editDate === "" || $editStart === "" || $editEnd === "") {
                $errorMsg = "Please fill in all required session fields, including location.";
            } elseif (!in_array($editSkill, $allowedSkills, true)) {
                $errorMsg = "Invalid skill level selected.";
            } elseif (!is_numeric($editFee) || (float)$editFee < 0) {
                $errorMsg = "Fee per slot must be 0 or greater.";
            } elseif ($editMax < (int)$session["takenslots"]) {
                $errorMsg = "Max slots cannot be lower than already joined slots (" . (int)$session["takenslots"] . ").";
            } else {
                $conflictError = has_court_schedule_conflict(
                    $connect,
                    (int)$session["courtid"],
                    $editDate,
                    $editStart,
                    $editEnd,
                    $sessionid
                );

                if ($conflictError !== null) {
                    $errorMsg = $conflictError;
                } else {
                    $venueId = (int)$session["venueid"];
                    $safeEditLoc = escape_sql_str($editLocation);
                    $updVenueSql = "UPDATE dbo.venues SET locationcity = '$safeEditLoc', addressline = '$safeEditLoc' WHERE venueid = $venueId";
                    $updVenueStmt = sqlsrv_query($connect, $updVenueSql);
                    if ($updVenueStmt === false) {
                        die(print_r(sqlsrv_errors(), true));
                    }
                    sqlsrv_free_stmt($updVenueStmt);

                    $safeTitle = escape_sql_str($editTitle);
                    $safeSport = escape_sql_str($editSport);
                    $safeSkill = escape_sql_str($editSkill);
                    $safeDate = escape_sql_str($editDate);
                    $safeStart = escape_sql_str($editStart);
                    $safeEnd = escape_sql_str($editEnd);
                    $feeVal = (float)$editFee;

                    $updSql = "UPDATE dbo.openplaysessions
                               SET title = '$safeTitle', sporttype = '$safeSport', skilllevel = '$safeSkill', sessiondate = '$safeDate',
                                   starttime = '$safeStart', endtime = '$safeEnd', feeperslot = $feeVal, maxslots = $editMax
                               WHERE sessionid = $sessionid";
                    $updStmt = sqlsrv_query($connect, $updSql);
                    if ($updStmt === false) {
                        die(print_r(sqlsrv_errors(), true));
                    }
                    sqlsrv_free_stmt($updStmt);

                    sync_session_status($connect, $sessionid);
                    header("Location: openplaydetails.php?id=" . $sessionid . "&msg=" . urlencode("Open play session updated!"));
                    exit();
                }
            }
        }
    }

    // Cancel session (managers only)
    elseif ($action === "cancel_session") {
        if (!$canManage) {
            $errorMsg = "Only Venue Managers can cancel open play sessions.";
        } else {
            $cancelSql = "UPDATE dbo.openplaysessions SET sessionstatus = 'Cancelled' WHERE sessionid = $sessionid";
            $cancelStmt = sqlsrv_query($connect, $cancelSql);
            if ($cancelStmt === false) {
                die(print_r(sqlsrv_errors(), true));
            }
            sqlsrv_free_stmt($cancelStmt);

            header("Location: openplaydetails.php?id=" . $sessionid . "&msg=" . urlencode("Open play session has been cancelled."));
            exit();
        }
    }

    // Reopen a cancelled session after checking for schedule conflicts (managers only)
    elseif ($action === "uncancel_session") {
        if (!$canManage) {
            $errorMsg = "Only Venue Managers can reopen open play sessions.";
        } else {
            $dateForCheck = ($session["sessiondate"] instanceof DateTime)
                ? $session["sessiondate"]->format("Y-m-d")
                : (string)$session["sessiondate"];

            $conflictError = has_court_schedule_conflict(
                $connect,
                (int)$session["courtid"],
                $dateForCheck,
                (string)$session["starttime"],
                (string)$session["endtime"],
                $sessionid
            );

            if ($conflictError !== null) {
                $errorMsg = "Cannot reopen session: " . $conflictError;
            } else {
                $uncancelSql = "UPDATE dbo.openplaysessions SET sessionstatus = 'Open' WHERE sessionid = $sessionid";
                $uncancelStmt = sqlsrv_query($connect, $uncancelSql);
                if ($uncancelStmt === false) {
                    die(print_r(sqlsrv_errors(), true));
                }
                sqlsrv_free_stmt($uncancelStmt);

                sync_session_status($connect, $sessionid, true);
                header("Location: openplaydetails.php?id=" . $sessionid . "&msg=" . urlencode("Open play session has been reopened."));
                exit();
            }
        }
    }

    // Permanently delete session and its participant rows (managers only)
    elseif ($action === "delete_session") {
        if (!$canManage) {
            $errorMsg = "Only Venue Managers can remove open play sessions.";
        } else {
            $delPartSql = "DELETE FROM dbo.openplayparticipants WHERE sessionid = $sessionid";
            $delPartStmt = sqlsrv_query($connect, $delPartSql);
            if ($delPartStmt === false) {
                die(print_r(sqlsrv_errors(), true));
            }
            sqlsrv_free_stmt($delPartStmt);

            $delSessionSql = "DELETE FROM dbo.openplaysessions WHERE sessionid = $sessionid";
            $delSessionStmt = sqlsrv_query($connect, $delSessionSql);
            if ($delSessionStmt === false) {
                die(print_r(sqlsrv_errors(), true));
            }
            sqlsrv_free_stmt($delSessionStmt);

            header("Location: openplays.php?msg=" . urlencode("Open play session removed successfully."));
            exit();
        }
    }
}

$session = get_session_with_counts($connect, $sessionid);
$pageTitle = htmlspecialchars($session["title"]) . " | Set & Smash";

$userParticipation = null;
if (is_logged_in() && !$isVenueManager) {
    $myPartSql = "SELECT participantid, slotsreserved, amountpaid, receiptcode, participationstatus
                  FROM dbo.openplayparticipants
                  WHERE sessionid = $sessionid AND userid = $currentUserId AND participationstatus = 'Joined'";
    $myPartStmt = sqlsrv_query($connect, $myPartSql);
    if ($myPartStmt === false) {
        die(print_r(sqlsrv_errors(), true));
    }
    $userParticipation = sqlsrv_fetch_array($myPartStmt, SQLSRV_FETCH_ASSOC);
    sqlsrv_free_stmt($myPartStmt);
}

$participants = [];
$rosterSql = "SELECT p.participantid, p.userid, p.slotsreserved, p.amountpaid, p.receiptcode, p.joinedat,
                     COALESCE(p.fullname, u.fullname) AS fullname, u.skilllevel
              FROM dbo.openplayparticipants p
              INNER JOIN dbo.users u ON p.userid = u.userid
              WHERE p.sessionid = $sessionid AND p.participationstatus = 'Joined'
              ORDER BY p.joinedat ASC";
$rosterStmt = sqlsrv_query($connect, $rosterSql);
if ($rosterStmt === false) {
    die(print_r(sqlsrv_errors(), true));
}
while ($pRow = sqlsrv_fetch_array($rosterStmt, SQLSRV_FETCH_ASSOC)) {
    $participants[] = $pRow;
}
sqlsrv_free_stmt($rosterStmt);

$formattedDate = ($session["sessiondate"] instanceof DateTime)
    ? $session["sessiondate"]->format("Y-m-d")
    : (string)$session["sessiondate"];

$displayDate = ($session["sessiondate"] instanceof DateTime)
    ? $session["sessiondate"]->format("M d, Y")
    : (string)$session["sessiondate"];

$editLocationVal = "";
if (isset($session["locationcity"])) {
    $editLocationVal = (string)$session["locationcity"];
}

include "header.php";
include "navbar.php";
?>

<section class="section-dark">
    <div class="container">
        <div class="mb-3">
            <a href="openplays.php" class="btn btn-outline-green btn-sm">
                <i class="fas fa-arrow-left me-1"></i>Back to Open Plays
            </a>
        </div>

        <?php if ($successMsg !== ""): ?>
            <div class="alert alert-success" role="alert">
                <?php echo htmlspecialchars($successMsg); ?>
            </div>
        <?php endif; ?>

        <?php if ($errorMsg !== ""): ?>
            <div class="alert alert-danger" role="alert">
                <?php echo htmlspecialchars($errorMsg); ?>
            </div>
        <?php endif; ?>

        <div class="row g-4">
            <div class="col-12 col-lg-7">
                <div class="card sport-card mb-4">
                    <div class="card-body p-4">
                        <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                            <span class="badge bg-dark border border-success text-green">
                                <?php echo htmlspecialchars($session["sporttype"]); ?> • <?php echo htmlspecialchars($session["skilllevel"]); ?>
                            </span>
                            <span class="price-badge">P<?php echo number_format((float)$session["feeperslot"], 2); ?> / slot</span>
                        </div>

                        <h2 class="fw-bold text-white mt-2 mb-3"><?php echo htmlspecialchars($session["title"]); ?></h2>

                        <p class="text-light-muted mb-2">
                            <i class="fas fa-location-dot text-green me-2"></i>
                            <strong class="text-white"><?php echo htmlspecialchars($session["venuename"]); ?></strong> — <?php echo htmlspecialchars($session["courtname"]); ?>
                        </p>
                        <p class="text-light-muted mb-2">
                            <i class="fas fa-map-pin text-green me-2"></i>
                            <?php echo htmlspecialchars($session["addressline"]); ?>, <?php echo htmlspecialchars($session["locationcity"]); ?>
                        </p>
                        <p class="text-light-muted mb-2">
                            <i class="fas fa-calendar-day text-green me-2"></i>
                            <?php echo htmlspecialchars($displayDate); ?>  | 
                            <i class="fas fa-clock text-green me-1"></i>
                            <?php echo htmlspecialchars($session["starttime"]); ?> - <?php echo htmlspecialchars($session["endtime"]); ?>
                        </p>
                        <p class="text-light-muted mb-2">
                            <i class="fas fa-user text-green me-2"></i>
                            Hosted by <strong class="text-white"><?php echo htmlspecialchars($session["creatorname"]); ?></strong>
                        </p>
                        <p class="text-light-muted mb-4">
                            <i class="fas fa-users text-green me-2"></i>
                            Slots Taken: <strong class="text-white"><?php echo (int)$session["takenslots"]; ?> / <?php echo (int)$session["maxslots"]; ?></strong>
                            (<strong class="text-green"><?php echo (int)$session["availableslots"]; ?></strong> available)
                             | 
                            Status: <strong class="text-white"><?php echo htmlspecialchars($session["sessionstatus"]); ?></strong>
                        </p>

                        <?php if (!is_logged_in()): ?>
                            <div class="alert alert-info mb-0">
                                Please <a href="login.php" class="alert-link">log in</a> as a player to join this open play session.
                            </div>
                        <?php elseif ($userParticipation): ?>
                            <div class="alert alert-success">
                                You are <strong>Joined</strong> in this session (<strong><?php echo (int)$userParticipation["slotsreserved"]; ?></strong> slot(s), Receipt: <code><?php echo htmlspecialchars($userParticipation["receiptcode"]); ?></code>).
                            </div>
                            <form method="POST" action="openplaydetails.php?id=<?php echo $sessionid; ?>">
                                <input type="hidden" name="action" value="leave_game">
                                <button type="submit" class="btn btn-outline-danger" onclick="return confirm('Leave this open play session?');">
                                    <i class="fas fa-right-from-bracket me-1"></i>Leave Game
                                </button>
                            </form>
                        <?php elseif ($session["sessionstatus"] === "Cancelled"): ?>
                            <div class="alert alert-danger mb-0">
                                This open play session has been cancelled.
                            </div>
                        <?php elseif ($session["availableslots"] <= 0 || $session["sessionstatus"] === "Full"): ?>
                            <div class="alert alert-warning mb-0">
                                This session has reached maximum capacity (<?php echo (int)$session["maxslots"]; ?> / <?php echo (int)$session["maxslots"]; ?> slots).
                            </div>
                        <?php else: ?>
                            <form method="POST" action="openplaydetails.php?id=<?php echo $sessionid; ?>" class="row g-3 align-items-end">
                                <input type="hidden" name="action" value="join_game">
                                <div class="col-12 col-sm-5">
                                    <label for="slotsreserved" class="form-label text-white small">Slots to Reserve (Max <?php echo (int)$session["availableslots"]; ?>)</label>
                                    <input type="number" class="form-control bg-dark text-light border-secondary" id="slotsreserved" name="slotsreserved" min="1" max="<?php echo (int)$session["availableslots"]; ?>" value="1" required>
                                </div>
                                <div class="col-12 col-sm-7">
                                    <button type="submit" class="btn btn-green w-100 py-2">
                                        <i class="fas fa-user-plus me-2"></i>Join Open Play
                                    </button>
                                </div>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>

                <?php if ($canManage): ?>
                    <div class="card sport-card">
                        <div class="card-body p-4">
                            <h4 class="fw-bold text-white mb-3">Manage Session</h4>

                            <form method="POST" action="openplaydetails.php?id=<?php echo $sessionid; ?>" class="row g-3 mb-4">
                                <input type="hidden" name="action" value="edit_session">

                                <div class="col-12 col-md-6">
                                    <label for="edit_title" class="form-label text-white small">Title *</label>
                                    <input type="text" class="form-control bg-dark text-light border-secondary" id="edit_title" name="title" value="<?php echo htmlspecialchars($session["title"]); ?>" required>
                                </div>

                                <div class="col-12 col-md-6">
                                    <label for="edit_location" class="form-label text-white small">Location *</label>
                                    <input type="text" class="form-control bg-dark text-light border-secondary" id="edit_location" name="edit_location" placeholder="e.g., Dasmariñas, Cavite" value="<?php echo htmlspecialchars($editLocationVal); ?>" required>
                                </div>

                                <div class="col-6 col-md-6">
                                    <label for="edit_sport" class="form-label text-white small">Sport *</label>
                                    <input type="text" class="form-control bg-dark text-light border-secondary" id="edit_sport" name="sporttype" value="<?php echo htmlspecialchars($session["sporttype"]); ?>" required>
                                </div>

                                <div class="col-6 col-md-6">
                                    <label for="edit_skill" class="form-label text-white small">Skill Level *</label>
                                    <select class="form-select bg-dark text-light border-secondary" id="edit_skill" name="skilllevel">
                                        <?php foreach (["All Levels", "Beginner", "Intermediate", "Advanced"] as $sk): ?>
                                            <option value="<?php echo $sk; ?>" <?php echo ($session["skilllevel"] === $sk) ? "selected" : ""; ?>><?php echo $sk; ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>

                                <div class="col-12 col-md-4">
                                    <label for="edit_date" class="form-label text-white small">Session Date *</label>
                                    <input type="date" class="form-control bg-dark text-light border-secondary" id="edit_date" name="sessiondate" value="<?php echo htmlspecialchars($formattedDate); ?>" required>
                                </div>

                                <div class="col-6 col-md-4">
                                    <label for="edit_start" class="form-label text-white small">Start Time *</label>
                                    <input type="text" class="form-control bg-dark text-light border-secondary" id="edit_start" name="starttime" value="<?php echo htmlspecialchars($session["starttime"]); ?>" required>
                                </div>

                                <div class="col-6 col-md-4">
                                    <label for="edit_end" class="form-label text-white small">End Time *</label>
                                    <input type="text" class="form-control bg-dark text-light border-secondary" id="edit_end" name="endtime" value="<?php echo htmlspecialchars($session["endtime"]); ?>" required>
                                </div>

                                <div class="col-6 col-md-6">
                                    <label for="edit_fee" class="form-label text-white small">Fee Per Slot (PHP) *</label>
                                    <input type="number" step="0.01" min="0" class="form-control bg-dark text-light border-secondary" id="edit_fee" name="feeperslot" value="<?php echo htmlspecialchars((string)$session["feeperslot"]); ?>" required>
                                </div>

                                <div class="col-6 col-md-6">
                                    <label for="edit_max" class="form-label text-white small">Max Slots *</label>
                                    <input type="number" min="<?php echo max(1, (int)$session["takenslots"]); ?>" class="form-control bg-dark text-light border-secondary" id="edit_max" name="maxslots" value="<?php echo (int)$session["maxslots"]; ?>" required>
                                </div>

                                <div class="col-12">
                                    <button type="submit" class="btn btn-green">Save Changes</button>
                                </div>
                            </form>

                            <div class="d-flex flex-wrap gap-2">
                                <?php if ($session["sessionstatus"] !== "Cancelled"): ?>
                                    <form method="POST" action="openplaydetails.php?id=<?php echo $sessionid; ?>" class="d-inline">
                                        <input type="hidden" name="action" value="cancel_session">
                                        <button type="submit" class="btn btn-outline-warning" onclick="return confirm('Are you sure you want to cancel this open play session?');">
                                            <i class="fas fa-ban me-1"></i>Cancel Open Play Session
                                        </button>
                                    </form>
                                <?php else: ?>
                                    <form method="POST" action="openplaydetails.php?id=<?php echo $sessionid; ?>" class="d-inline">
                                        <input type="hidden" name="action" value="uncancel_session">
                                        <button type="submit" class="btn btn-outline-success" onclick="return confirm('Reopen this open play session?');">
                                            <i class="fas fa-rotate-left me-1"></i>Reopen Open Play Session
                                        </button>
                                    </form>
                                <?php endif; ?>

                                <form method="POST" action="openplaydetails.php?id=<?php echo $sessionid; ?>" class="d-inline">
                                    <input type="hidden" name="action" value="delete_session">
                                    <button type="submit" class="btn btn-outline-danger" onclick="return confirm('Permanently remove this open play session and its participant records?');">
                                        <i class="fas fa-trash me-1"></i>Remove Open Play Session
                                    </button>
                                </form>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>
            </div>

            <div class="col-12 col-lg-5">
                <div class="card sport-card">
                    <div class="card-body p-4">
                        <h4 class="fw-bold text-white mb-3">
                            Joined Players (<?php echo (int)$session["takenslots"]; ?> / <?php echo (int)$session["maxslots"]; ?> slots)
                        </h4>

                        <?php if (empty($participants)): ?>
                            <p class="text-light-muted small mb-0">No players have joined this session yet.</p>
                        <?php else: ?>
                            <div class="table-responsive">
                                <table class="table table-dark table-hover align-middle mb-0">
                                    <thead>
                                        <tr>
                                            <th>Player</th>
                                            <th>Skill</th>
                                            <th>Slots</th>
                                            <th>Paid</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($participants as $pt): ?>
                                            <?php
                                                $ptSkill = "All Levels";
                                                if (isset($pt["skilllevel"]) && $pt["skilllevel"] !== "") {
                                                    $ptSkill = $pt["skilllevel"];
                                                }
                                            ?>
                                            <tr>
                                                <td><?php echo htmlspecialchars($pt["fullname"]); ?></td>
                                                <td><span class="badge bg-secondary"><?php echo htmlspecialchars($ptSkill); ?></span></td>
                                                <td><?php echo (int)$pt["slotsreserved"]; ?></td>
                                                <td>P<?php echo number_format((float)$pt["amountpaid"], 2); ?></td>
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
    </div>
</section>

<?php include "footer.php"; ?>