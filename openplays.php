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

$pageTitle = "Open Plays | Set & Smash";
$errorMsg = "";
$successMsg = "";

$isLoggedIn = is_logged_in();
$userRole = current_user_role();
$isVenueManager = ($isLoggedIn && $userRole === "Manager");
$currentUserId = 0;
if ($isLoggedIn && isset($_SESSION["userid"])) {
    $currentUserId = (int)$_SESSION["userid"];
}

if (isset($_GET["msg"]) && trim($_GET["msg"]) !== "") {
    $successMsg = trim($_GET["msg"]);
}
if (isset($_GET["err"]) && trim($_GET["err"]) !== "") {
    $errorMsg = trim($_GET["err"]);
}

function escape_sql_str(string $val): string {
    return str_replace("'", "''", $val);
}

function resolve_or_create_venue($connect, string $venuename, int $managerId, string $city = "", string $address = ""): int {
    $cleanName = trim($venuename);
    $cleanCity = trim($city);
    $cleanAddress = trim($address);
    if ($cleanName === "") {
        return 0;
    }

    $safeName = escape_sql_str($cleanName);
    $findSql = "SELECT TOP 1 venueid FROM dbo.venues WHERE LOWER(LTRIM(RTRIM(venuename))) = LOWER('$safeName')";
    $findStmt = sqlsrv_query($connect, $findSql);
    if ($findStmt === false) {
        die(print_r(sqlsrv_errors(), true));
    }
    $existing = sqlsrv_fetch_array($findStmt, SQLSRV_FETCH_ASSOC);
    sqlsrv_free_stmt($findStmt);

    if ($existing) {
        $venueId = (int)$existing["venueid"];
        if ($cleanCity !== "" || $cleanAddress !== "") {
            $safeCity = escape_sql_str($cleanCity);
            $safeAddress = escape_sql_str($cleanAddress);
            $updSql = "UPDATE dbo.venues SET isactive = 1, locationcity = '$safeCity', addressline = '$safeAddress' WHERE venueid = $venueId";
            $actStmt = sqlsrv_query($connect, $updSql);
        } else {
            $actStmt = sqlsrv_query($connect, "UPDATE dbo.venues SET isactive = 1 WHERE venueid = $venueId");
        }
        if ($actStmt !== false) {
            sqlsrv_free_stmt($actStmt);
        }
        return $venueId;
    }

    $safeCity = escape_sql_str($cleanCity);
    $safeAddress = escape_sql_str($cleanAddress);

    $insSql = "INSERT INTO dbo.venues (
                   managerid, venuename, locationcity, addressline, description,
                   openingtime, closingtime, isfeatured, isactive, createdat
               )
               OUTPUT INSERTED.venueid AS new_id
               VALUES ($managerId, '$safeName', '$safeCity', '$safeAddress', 'Added via Open Plays', '06:00 AM', '10:00 PM', 0, 1, SYSDATETIME())";
    $insStmt = sqlsrv_query($connect, $insSql);
    if ($insStmt === false) {
        die(print_r(sqlsrv_errors(), true));
    }
    $idRow = sqlsrv_fetch_array($insStmt, SQLSRV_FETCH_ASSOC);
    sqlsrv_free_stmt($insStmt);

    $newVenueId = 0;
    if ($idRow && isset($idRow["new_id"])) {
        $newVenueId = (int)$idRow["new_id"];
    }
    return $newVenueId;
}

// Resolve courtid for openplaysessions without listing unrented courts on courtrental.php
function ensure_court_for_openplay($connect, int $venueid, string $courtname, string $sporttype, float $defaultRate = 0.0): int {
    $cleanCourt = trim($courtname);
    if ($venueid <= 0 || $cleanCourt === "") {
        return 0;
    }

    $safeCourt = escape_sql_str($cleanCourt);
    $findSql = "SELECT TOP 1 courtid, isactive
                FROM dbo.courts
                WHERE venueid = $venueid AND LOWER(LTRIM(RTRIM(courtname))) = LOWER('$safeCourt')";
    $findStmt = sqlsrv_query($connect, $findSql);
    if ($findStmt === false) {
        die(print_r(sqlsrv_errors(), true));
    }
    $existing = sqlsrv_fetch_array($findStmt, SQLSRV_FETCH_ASSOC);
    sqlsrv_free_stmt($findStmt);

    if ($existing) {
        return (int)$existing["courtid"];
    }

    $safeSport = escape_sql_str(trim($sporttype));

    $insCourtSql = "INSERT INTO dbo.courts (venueid, courtname, sporttype, hourlyrate, isactive)
                    OUTPUT INSERTED.courtid AS new_id
                    VALUES ($venueid, '$safeCourt', '$safeSport', $defaultRate, 0)";
    $insCourtStmt = sqlsrv_query($connect, $insCourtSql);
    if ($insCourtStmt === false) {
        die(print_r(sqlsrv_errors(), true));
    }
    $idRow = sqlsrv_fetch_array($insCourtStmt, SQLSRV_FETCH_ASSOC);
    sqlsrv_free_stmt($insCourtStmt);

    $newCourtId = 0;
    if ($idRow && isset($idRow["new_id"])) {
        $newCourtId = (int)$idRow["new_id"];
    }
    return $newCourtId;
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

// Check overlaps against other open play sessions and blocked slots on the same court and date
function has_court_schedule_conflict($connect, int $venueid, int $courtid, string $date, string $startStr, string $endStr, int $excludeSessionId = 0): ?string {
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

    $blSql = "SELECT blockid, starttime, endtime, reason
              FROM dbo.blockedslots
              WHERE blockdate = '$safeDate'
                AND venueid = $venueid
                AND (courtid = $courtid OR courtid IS NULL)";
    $blStmt = sqlsrv_query($connect, $blSql);
    if ($blStmt === false) {
        die(print_r(sqlsrv_errors(), true));
    }
    while ($row = sqlsrv_fetch_array($blStmt, SQLSRV_FETCH_ASSOC)) {
        $exStart = parse_time_to_seconds((string)$row["starttime"]);
        $exEnd = parse_time_to_seconds((string)$row["endtime"]);
        if ($exStart !== null && $exEnd !== null && $newStart < $exEnd && $newEnd > $exStart) {
            sqlsrv_free_stmt($blStmt);
            $reasonText = "Blocked";
            if (isset($row["reason"]) && trim((string)$row["reason"]) !== "") {
                $reasonText = trim((string)$row["reason"]);
            }
            return "Time conflict: court is blocked (" . $reasonText . ", " . $row["starttime"] . " - " . $row["endtime"] . ").";
        }
    }
    sqlsrv_free_stmt($blStmt);

    return null;
}

// Keep sessionstatus in sync with reserved slots unless Cancelled or Completed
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

$venues = [];
$venueSql = "SELECT venueid, venuename, locationcity FROM dbo.venues WHERE isactive = 1 ORDER BY venuename ASC";
$venueStmt = sqlsrv_query($connect, $venueSql);
if ($venueStmt === false) {
    die(print_r(sqlsrv_errors(), true));
}
while ($row = sqlsrv_fetch_array($venueStmt, SQLSRV_FETCH_ASSOC)) {
    $venues[] = $row;
}
sqlsrv_free_stmt($venueStmt);

$courtNameSuggestions = [];
$cNameSql = "SELECT DISTINCT courtname FROM dbo.courts WHERE courtname IS NOT NULL AND LTRIM(RTRIM(courtname)) <> '' ORDER BY courtname ASC";
$cNameStmt = sqlsrv_query($connect, $cNameSql);
if ($cNameStmt !== false) {
    while ($cnRow = sqlsrv_fetch_array($cNameStmt, SQLSRV_FETCH_ASSOC)) {
        $courtNameSuggestions[] = trim((string)$cnRow["courtname"]);
    }
    sqlsrv_free_stmt($cNameStmt);
}

$title = "";
$sporttype = "";
$skilllevel = "All Levels";
$venuename = "";
$location = "";
$courtname = "";
$sessiondate = date("Y-m-d");
$starttime = "";
$endtime = "";
$feeperslot = "";
$maxslots = "";

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    require_login();
    $action = "";
    if (isset($_POST["action"])) {
        $action = $_POST["action"];
    }

    // Create a new open play session independently of court rental listings (Venue Managers only)
    if ($action === "create_session") {
        require_role(["Manager"]);

        $title = isset($_POST["title"]) ? trim($_POST["title"]) : "";
        $sporttype = isset($_POST["sporttype"]) ? trim($_POST["sporttype"]) : "";
        $skilllevel = isset($_POST["skilllevel"]) ? trim($_POST["skilllevel"]) : "All Levels";
        $venuename = isset($_POST["venuename"]) ? trim($_POST["venuename"]) : "";
        $location = isset($_POST["location"]) ? trim($_POST["location"]) : "";
        $courtname = isset($_POST["courtname"]) ? trim($_POST["courtname"]) : "";
        $sessiondate = isset($_POST["sessiondate"]) ? trim($_POST["sessiondate"]) : "";
        $starttime = isset($_POST["starttime"]) ? trim($_POST["starttime"]) : "";
        $endtime = isset($_POST["endtime"]) ? trim($_POST["endtime"]) : "";
        $feeperslot = isset($_POST["feeperslot"]) ? trim($_POST["feeperslot"]) : "";
        $maxslots = isset($_POST["maxslots"]) ? (int)$_POST["maxslots"] : 0;
        $createdbyuserid = (int)$_SESSION["userid"];

        $allowedSkills = ["Beginner", "Intermediate", "Advanced", "All Levels"];

        if ($title === "" || $sporttype === "" || $venuename === "" || $location === "" || $courtname === "" || $sessiondate === "" || $starttime === "" || $endtime === "") {
            $errorMsg = "Please complete all required session fields, including venue, location, and court name.";
        } elseif (!in_array($skilllevel, $allowedSkills, true)) {
            $errorMsg = "Invalid skill level selected.";
        } elseif ($feeperslot === "" || !is_numeric($feeperslot) || (float)$feeperslot < 0) {
            $errorMsg = "Fee per slot must be 0 or a positive number.";
        } elseif ($maxslots < 1) {
            $errorMsg = "Maximum slots must be at least 1.";
        } else {
            $venueid = resolve_or_create_venue($connect, $venuename, $createdbyuserid, $location, $location);
            $resolvedCourtId = 0;
            if ($venueid > 0) {
                $resolvedCourtId = ensure_court_for_openplay($connect, $venueid, $courtname, $sporttype);
            }

            if ($venueid <= 0 || $resolvedCourtId <= 0) {
                $errorMsg = "Unable to resolve or create venue/court for this session.";
            } else {
                $conflictError = has_court_schedule_conflict($connect, $venueid, $resolvedCourtId, $sessiondate, $starttime, $endtime);
                if ($conflictError !== null) {
                    $errorMsg = $conflictError;
                } else {
                    $safeTitle = escape_sql_str($title);
                    $safeSport = escape_sql_str($sporttype);
                    $safeSkill = escape_sql_str($skilllevel);
                    $safeDate = escape_sql_str($sessiondate);
                    $safeStart = escape_sql_str($starttime);
                    $safeEnd = escape_sql_str($endtime);
                    $feeVal = (float)$feeperslot;

                    $insertSql = "INSERT INTO dbo.openplaysessions (
                        venueid, courtid, createdbyuserid, title, sporttype, skilllevel,
                        sessiondate, starttime, endtime, feeperslot, maxslots, sessionstatus
                    ) VALUES (
                        $venueid, $resolvedCourtId, $createdbyuserid, '$safeTitle', '$safeSport', '$safeSkill',
                        '$safeDate', '$safeStart', '$safeEnd', $feeVal, $maxslots, 'Open'
                    )";

                    $insertStmt = sqlsrv_query($connect, $insertSql);
                    if ($insertStmt === false) {
                        die(print_r(sqlsrv_errors(), true));
                    }
                    sqlsrv_free_stmt($insertStmt);

                    header("Location: openplays.php?msg=" . urlencode("Open play session created successfully!"));
                    exit();
                }
            }
        }
    }

    // Leave a joined open play session (Players only)
    elseif ($action === "leave_openplay") {
        if ($isVenueManager) {
            $errorMsg = "Venue Managers manage sessions from the session details or admin dashboard.";
        } else {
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
                    $errorMsg = "Session participation could not be cancelled or is already closed.";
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
                    header("Location: openplays.php?msg=" . urlencode("You have left the open play session."));
                    exit();
                }
            }
        }
    }
}

$search = isset($_GET["search"]) ? trim($_GET["search"]) : "";
$filterSport = isset($_GET["sport"]) ? trim($_GET["sport"]) : "";
$filterSkill = isset($_GET["skill"]) ? trim($_GET["skill"]) : "";
$filterVenue = isset($_GET["venue"]) ? (int)$_GET["venue"] : 0;
$filterDate = isset($_GET["date"]) ? trim($_GET["date"]) : "";
$filterStatus = isset($_GET["status"]) ? trim($_GET["status"]) : "";

$sportsList = [];
$sportsSql = "SELECT DISTINCT sporttype FROM dbo.openplaysessions WHERE sporttype IS NOT NULL AND sporttype <> '' ORDER BY sporttype ASC";
$sportsStmt = sqlsrv_query($connect, $sportsSql);
if ($sportsStmt === false) {
    die(print_r(sqlsrv_errors(), true));
}
while ($sRow = sqlsrv_fetch_array($sportsStmt, SQLSRV_FETCH_ASSOC)) {
    $sportsList[] = $sRow["sporttype"];
}
sqlsrv_free_stmt($sportsStmt);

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
        WHERE 1 = 1";

if ($search !== "") {
    $safeSearch = escape_sql_str($search);
    $sql .= " AND (s.title LIKE '%$safeSearch%' OR v.venuename LIKE '%$safeSearch%' OR v.locationcity LIKE '%$safeSearch%' OR c.courtname LIKE '%$safeSearch%')";
}

if ($filterSport !== "") {
    $safeFilterSport = escape_sql_str($filterSport);
    $sql .= " AND s.sporttype = '$safeFilterSport'";
}

if ($filterSkill !== "") {
    $safeFilterSkill = escape_sql_str($filterSkill);
    $sql .= " AND s.skilllevel = '$safeFilterSkill'";
}

if ($filterVenue > 0) {
    $sql .= " AND s.venueid = $filterVenue";
}

if ($filterDate !== "") {
    $safeFilterDate = escape_sql_str($filterDate);
    $sql .= " AND s.sessiondate = '$safeFilterDate'";
}

if ($filterStatus !== "") {
    $safeFilterStatus = escape_sql_str($filterStatus);
    $sql .= " AND s.sessionstatus = '$safeFilterStatus'";
}

$sql .= " ORDER BY s.sessiondate ASC, s.sessionid DESC";

$stmt = sqlsrv_query($connect, $sql);
if ($stmt === false) {
    die(print_r(sqlsrv_errors(), true));
}

$sessions = [];
while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
    $taken = (int)$row["takenslots"];
    $max = (int)$row["maxslots"];
    $row["takenslots"] = $taken;
    $row["availableslots"] = max(0, $max - $taken);

    if ($row["sessiondate"] instanceof DateTime) {
        $row["formatted_date"] = $row["sessiondate"]->format("M d, Y");
    } else {
        $row["formatted_date"] = (string)$row["sessiondate"];
    }

    $sessions[] = $row;
}
sqlsrv_free_stmt($stmt);

$myOpenPlays = [];
if ($isLoggedIn && !$isVenueManager) {
    $myOpSql = "SELECT p.participantid, p.sessionid, p.slotsreserved, p.amountpaid,
                       p.receiptcode, p.participationstatus,
                       s.title, s.sporttype, s.sessiondate, s.starttime, s.endtime, s.sessionstatus,
                       v.venuename, c.courtname
                FROM dbo.openplayparticipants p
                INNER JOIN dbo.openplaysessions s ON p.sessionid = s.sessionid
                INNER JOIN dbo.venues v ON s.venueid = v.venueid
                INNER JOIN dbo.courts c ON s.courtid = c.courtid
                WHERE p.userid = $currentUserId
                ORDER BY s.sessiondate DESC, p.participantid DESC";
    $myOpStmt = sqlsrv_query($connect, $myOpSql);
    if ($myOpStmt === false) {
        die(print_r(sqlsrv_errors(), true));
    }
    while ($mRow = sqlsrv_fetch_array($myOpStmt, SQLSRV_FETCH_ASSOC)) {
        $mRow["formatted_date"] = ($mRow["sessiondate"] instanceof DateTime)
            ? $mRow["sessiondate"]->format("M d, Y")
            : (string)$mRow["sessiondate"];
        $myOpenPlays[] = $mRow;
    }
    sqlsrv_free_stmt($myOpStmt);
}

include "header.php";
include "navbar.php";
?>

<section class="section-dark">
    <div class="container">
        <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-4">
            <div>
                <h2 class="section-title mb-1">OPEN PLAY SESSIONS</h2>
                <p class="text-light-muted mb-0">
                    <?php if ($isVenueManager): ?>
                        Browse live sessions, filter by sport or skill, or host a new open play session.
                    <?php else: ?>
                        Browse live sessions, filter by sport or skill, and join available open play games.
                    <?php endif; ?>
                </p>
            </div>
            <?php if ($isVenueManager): ?>
                <a href="#create-open-play" class="btn btn-green mt-3 mt-md-0">
                    <i class="fas fa-plus me-2"></i>Host Open Play
                </a>
            <?php elseif (!$isLoggedIn): ?>
                <a href="login.php" class="btn btn-outline-green mt-3 mt-md-0">
                    <i class="fas fa-right-to-bracket me-2"></i>Login to Join
                </a>
            <?php endif; ?>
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

        <div class="card sport-card mb-4">
            <div class="card-body">
                <form method="GET" action="openplays.php" class="row g-3 align-items-end">
                    <div class="col-12 col-md-4">
                        <label for="search" class="form-label text-white small">Search Title, Venue, or City</label>
                        <input type="text" class="form-control bg-dark text-light border-secondary" id="search" name="search" placeholder="e.g., Pickle 211, Picklezone, ALAB" value="<?php echo htmlspecialchars($search); ?>">
                    </div>

                    <div class="col-6 col-md-2">
                        <label for="sport" class="form-label text-white small">Sport</label>
                        <select class="form-select bg-dark text-light border-secondary" id="sport" name="sport">
                            <option value="">All Sports</option>
                            <?php foreach ($sportsList as $sp): ?>
                                <option value="<?php echo htmlspecialchars($sp); ?>" <?php echo ($filterSport === $sp) ? "selected" : ""; ?>>
                                    <?php echo htmlspecialchars($sp); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="col-6 col-md-2">
                        <label for="skill" class="form-label text-white small">Skill Level</label>
                        <select class="form-select bg-dark text-light border-secondary" id="skill" name="skill">
                            <option value="">All Levels</option>
                            <?php foreach (["Beginner", "Intermediate", "Advanced", "All Levels"] as $sk): ?>
                                <option value="<?php echo $sk; ?>" <?php echo ($filterSkill === $sk) ? "selected" : ""; ?>>
                                    <?php echo $sk; ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="col-6 col-md-2">
                        <label for="venue" class="form-label text-white small">Venue</label>
                        <select class="form-select bg-dark text-light border-secondary" id="venue" name="venue">
                            <option value="0">All Venues</option>
                            <?php foreach ($venues as $v): ?>
                                <option value="<?php echo (int)$v["venueid"]; ?>" <?php echo ($filterVenue === (int)$v["venueid"]) ? "selected" : ""; ?>>
                                    <?php echo htmlspecialchars($v["venuename"]); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="col-6 col-md-2">
                        <label for="status" class="form-label text-white small">Status</label>
                        <select class="form-select bg-dark text-light border-secondary" id="status" name="status">
                            <option value="">Any Status</option>
                            <option value="Open" <?php echo ($filterStatus === "Open") ? "selected" : ""; ?>>Open</option>
                            <option value="Full" <?php echo ($filterStatus === "Full") ? "selected" : ""; ?>>Full</option>
                            <option value="Cancelled" <?php echo ($filterStatus === "Cancelled") ? "selected" : ""; ?>>Cancelled</option>
                        </select>
                    </div>

                    <div class="col-12 col-md-3">
                        <label for="date" class="form-label text-white small">Session Date</label>
                        <input type="date" class="form-control bg-dark text-light border-secondary" id="date" name="date" value="<?php echo htmlspecialchars($filterDate); ?>">
                    </div>

                    <div class="col-12 col-md-9 d-flex gap-2">
                        <button type="submit" class="btn btn-green">
                            <i class="fas fa-filter me-1"></i>Apply Filters
                        </button>
                        <a href="openplays.php" class="btn btn-outline-green">Reset</a>
                    </div>
                </form>
            </div>
        </div>

        <?php if (empty($sessions)): ?>
            <div class="card sport-card mb-5">
                <div class="card-body text-center py-5">
                    <h5 class="text-white fw-bold mb-2">No Open Play Sessions Found</h5>
                    <p class="text-light-muted mb-3">Try clearing your search or filters to see available open play games.</p>
                    <a href="openplays.php" class="btn btn-outline-green btn-sm">Show All Sessions</a>
                </div>
            </div>
        <?php else: ?>
            <div class="row g-4 mb-5">
                <?php foreach ($sessions as $s): ?>
                    <?php
                        $isCancelled = ($s["sessionstatus"] === "Cancelled");
                        $isFull = ((int)$s["availableslots"] <= 0) || ($s["sessionstatus"] === "Full");
                    ?>
                    <div class="col-12 col-md-6 col-lg-4">
                        <div class="card sport-card h-100">
                            <div class="card-body d-flex flex-column">
                                <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                                    <span class="badge bg-dark border border-success text-green">
                                        <?php echo htmlspecialchars($s["sporttype"]); ?> • <?php echo htmlspecialchars($s["skilllevel"]); ?>
                                    </span>
                                    <span class="price-badge">P<?php echo number_format((float)$s["feeperslot"], 2); ?></span>
                                </div>

                                <h5 class="card-title fw-bold text-white mt-2 mb-2">
                                    <?php echo htmlspecialchars($s["title"]); ?>
                                </h5>

                                <p class="small text-light-muted mb-1">
                                    <i class="fas fa-location-dot text-green me-2"></i>
                                    <?php echo htmlspecialchars($s["venuename"]); ?> — <?php echo htmlspecialchars($s["courtname"]); ?>
                                    <?php if (isset($s["locationcity"]) && $s["locationcity"] !== ""): ?>
                                        <span class="text-light-muted"> (<?php echo htmlspecialchars($s["locationcity"]); ?>)</span>
                                    <?php endif; ?>
                                </p>
                                <p class="small text-light-muted mb-1">
                                    <i class="fas fa-calendar-day text-green me-2"></i>
                                    <?php echo htmlspecialchars($s["formatted_date"]); ?>
                                </p>
                                <p class="small text-light-muted mb-1">
                                    <i class="fas fa-clock text-green me-2"></i>
                                    <?php echo htmlspecialchars($s["starttime"]); ?> - <?php echo htmlspecialchars($s["endtime"]); ?>
                                </p>
                                <p class="small text-light-muted mb-3">
                                    <i class="fas fa-users text-green me-2"></i>
                                    Slots Taken: <strong class="text-white"><?php echo (int)$s["takenslots"]; ?> / <?php echo (int)$s["maxslots"]; ?></strong>
                                    (<?php echo (int)$s["availableslots"]; ?> left)
                                </p>

                                <div class="mb-3">
                                    <?php if ($isCancelled): ?>
                                        <span class="badge bg-danger">Cancelled</span>
                                    <?php elseif ($isFull): ?>
                                        <span class="badge bg-warning text-dark">Full</span>
                                    <?php else: ?>
                                        <span class="badge bg-success"><?php echo htmlspecialchars($s["sessionstatus"]); ?></span>
                                    <?php endif; ?>
                                    <span class="small text-light-muted ms-2">Host: <?php echo htmlspecialchars($s["creatorname"]); ?></span>
                                </div>

                                <div class="mt-auto d-flex gap-2">
                                    <a href="openplaydetails.php?id=<?php echo (int)$s["sessionid"]; ?>" class="btn btn-green w-100">
                                        <?php echo $isVenueManager ? "View & Manage" : "View & Join Game"; ?>
                                    </a>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <?php if ($isLoggedIn && !$isVenueManager): ?>
            <div class="card sport-card p-3 p-md-4 mb-5">
                <div class="card-body">
                    <h3 class="section-title mb-1">MY OPEN PLAY SESSIONS</h3>
                    <p class="text-light-muted small mb-4">View your receipts, participation status, or leave an upcoming open play session.</p>

                    <?php if (empty($myOpenPlays)): ?>
                        <p class="text-light-muted small mb-0">You have not joined any open play sessions yet.</p>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-dark table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th>Receipt</th>
                                        <th>Session & Venue</th>
                                        <th>Date</th>
                                        <th>Time Slot</th>
                                        <th>Slots / Total</th>
                                        <th>Status</th>
                                        <th>Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($myOpenPlays as $mop): ?>
                                        <?php
                                            $displayStatus = ($mop["sessionstatus"] === "Cancelled")
                                                ? "Cancelled"
                                                : $mop["participationstatus"];
                                        ?>
                                        <tr>
                                            <td><code><?php echo htmlspecialchars($mop["receiptcode"]); ?></code></td>
                                            <td>
                                                <a href="openplaydetails.php?id=<?php echo (int)$mop["sessionid"]; ?>" class="fw-bold text-green text-decoration-none">
                                                    <?php echo htmlspecialchars($mop["title"]); ?>
                                                </a>
                                                <div class="small text-light-muted">
                                                    <?php echo htmlspecialchars($mop["venuename"]); ?> — <?php echo htmlspecialchars($mop["courtname"]); ?>
                                                </div>
                                            </td>
                                            <td><?php echo htmlspecialchars($mop["formatted_date"]); ?></td>
                                            <td><?php echo htmlspecialchars($mop["starttime"]); ?> - <?php echo htmlspecialchars($mop["endtime"]); ?></td>
                                            <td>
                                                <?php echo (int)$mop["slotsreserved"]; ?> slot(s) • P<?php echo number_format((float)$mop["amountpaid"], 2); ?>
                                            </td>
                                            <td>
                                                <?php if ($displayStatus === "Cancelled"): ?>
                                                    <span class="badge bg-danger">Cancelled</span>
                                                <?php elseif ($displayStatus === "Completed"): ?>
                                                    <span class="badge bg-secondary">Completed</span>
                                                <?php else: ?>
                                                    <span class="badge bg-success"><?php echo htmlspecialchars($displayStatus); ?></span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php if ($displayStatus === "Joined"): ?>
                                                    <form method="POST" action="openplays.php" class="d-inline">
                                                        <input type="hidden" name="action" value="leave_openplay">
                                                        <input type="hidden" name="participantid" value="<?php echo (int)$mop["participantid"]; ?>">
                                                        <button type="submit" class="btn btn-outline-danger btn-sm" onclick="return confirm('Leave this open play session?');">
                                                            Leave
                                                        </button>
                                                    </form>
                                                <?php else: ?>
                                                    <span class="text-light-muted small">—</span>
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
        <?php endif; ?>

        <?php if ($isVenueManager): ?>
            <div id="create-open-play" class="card sport-card p-3 p-md-4">
                <div class="card-body">
                    <h3 class="section-title mb-1">CREATE OPEN PLAY SESSION</h3>
                    <p class="text-light-muted small mb-4">Post a new open play game at an existing or newly typed venue, location, and court.</p>

                    <form method="POST" action="openplays.php" class="row g-3">
                        <input type="hidden" name="action" value="create_session">

                        <div class="col-12 col-md-6">
                            <label for="title" class="form-label text-white">Session Title *</label>
                            <input type="text" class="form-control bg-dark text-light border-secondary" id="title" name="title" value="<?php echo htmlspecialchars($title); ?>" required>
                        </div>

                        <div class="col-12 col-md-3">
                            <label for="sporttype" class="form-label text-white">Sport Type *</label>
                            <input type="text" class="form-control bg-dark text-light border-secondary" id="sporttype" name="sporttype" placeholder="e.g., Pickleball, Badminton" value="<?php echo htmlspecialchars($sporttype); ?>" required>
                        </div>

                        <div class="col-12 col-md-3">
                            <label for="skilllevel" class="form-label text-white">Skill Level *</label>
                            <select class="form-select bg-dark text-light border-secondary" id="skilllevel" name="skilllevel">
                                <?php foreach (["All Levels", "Beginner", "Intermediate", "Advanced"] as $sk): ?>
                                    <option value="<?php echo $sk; ?>" <?php echo ($skilllevel === $sk) ? "selected" : ""; ?>><?php echo $sk; ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-12 col-md-4">
                            <label for="venuename" class="form-label text-white">Venue Name *</label>
                            <input type="text" class="form-control bg-dark text-light border-secondary" id="venuename" name="venuename" placeholder="Type any venue name (e.g., The Pickle Yard, Play and Pickle Imus)" value="<?php echo htmlspecialchars($venuename); ?>" required>
                        </div>

                        <div class="col-12 col-md-4">
                            <label for="location" class="form-label text-white">Location *</label>
                            <input type="text" class="form-control bg-dark text-light border-secondary" id="location" name="location" placeholder="e.g., Dasmariñas, Cavite" value="<?php echo htmlspecialchars($location); ?>" required>
                        </div>

                        <div class="col-12 col-md-4">
                            <label for="courtname" class="form-label text-white">Court Name *</label>
                            <input type="text" list="courtNameOptions" class="form-control bg-dark text-light border-secondary" id="courtname" name="courtname" placeholder="e.g., Court 1, Court 2" value="<?php echo htmlspecialchars($courtname); ?>" required>
                            <datalist id="courtNameOptions">
                                <?php foreach ($courtNameSuggestions as $cn): ?>
                                    <option value="<?php echo htmlspecialchars($cn); ?>">
                                <?php endforeach; ?>
                            </datalist>
                        </div>

                        <div class="col-12 col-md-4">
                            <label for="sessiondate" class="form-label text-white">Session Date *</label>
                            <input type="date" class="form-control bg-dark text-light border-secondary" id="sessiondate" name="sessiondate" value="<?php echo htmlspecialchars($sessiondate); ?>" required>
                        </div>

                        <div class="col-6 col-md-4">
                            <label for="starttime" class="form-label text-white">Start Time *</label>
                            <input type="text" class="form-control bg-dark text-light border-secondary" id="starttime" name="starttime" value="<?php echo htmlspecialchars($starttime); ?>" required>
                        </div>

                        <div class="col-6 col-md-4">
                            <label for="endtime" class="form-label text-white">End Time *</label>
                            <input type="text" class="form-control bg-dark text-light border-secondary" id="endtime" name="endtime" value="<?php echo htmlspecialchars($endtime); ?>" required>
                        </div>

                        <div class="col-6 col-md-6">
                            <label for="feeperslot" class="form-label text-white">Fee Per Slot (PHP) *</label>
                            <input type="number" step="0.01" min="0" class="form-control bg-dark text-light border-secondary" id="feeperslot" name="feeperslot" value="<?php echo htmlspecialchars($feeperslot); ?>" required>
                        </div>

                        <div class="col-6 col-md-6">
                            <label for="maxslots" class="form-label text-white">Max Slots *</label>
                            <input type="number" min="1" class="form-control bg-dark text-light border-secondary" id="maxslots" name="maxslots" value="<?php echo (int)$maxslots; ?>" required>
                        </div>

                        <div class="col-12 mt-3">
                            <button type="submit" class="btn btn-green px-4 py-2">
                                <i class="fas fa-check me-2"></i>Publish Open Play
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        <?php endif; ?>
    </div>
</section>

<?php include "footer.php"; ?>