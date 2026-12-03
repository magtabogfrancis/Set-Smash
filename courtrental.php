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

$pageTitle = "Court Rental | Set & Smash";
$errorMsg = "";
$successMsg = "";

$isLoggedIn = is_logged_in();
$userRole = trim((string)current_user_role());
$isVenueManager = $isLoggedIn && (
    strcasecmp($userRole, "Manager") === 0 ||
    strcasecmp($userRole, "Admin") === 0 ||
    strcasecmp($userRole, "Venue Manager") === 0
);

if (isset($_GET["msg"]) && trim($_GET["msg"]) !== "") {
    $successMsg = trim($_GET["msg"]);
}
if (isset($_GET["err"]) && trim($_GET["err"]) !== "") {
    $errorMsg = trim($_GET["err"]);
}

function escape_sql_str(string $val): string {
    return str_replace("'", "''", $val);
}

// Next sequential receipt code for court bookings
function generate_simple_receipt($connect): string {
    $maxNum = 0;
    $sql = "SELECT receiptcode FROM dbo.courtbookings WHERE receiptcode IS NOT NULL";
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

    return str_pad((string)($maxNum + 1), 4, "0", STR_PAD_LEFT);
}

// Standard 1-hour court slots
$timeSlots = [
    ["start" => "06:00 AM", "end" => "07:00 AM", "label" => "6:00 AM - 7:00 AM"],
    ["start" => "07:00 AM", "end" => "08:00 AM", "label" => "7:00 AM - 8:00 AM"],
    ["start" => "08:00 AM", "end" => "09:00 AM", "label" => "8:00 AM - 9:00 AM"],
    ["start" => "09:00 AM", "end" => "10:00 AM", "label" => "9:00 AM - 10:00 AM"],
    ["start" => "10:00 AM", "end" => "11:00 AM", "label" => "10:00 AM - 11:00 AM"],
    ["start" => "11:00 AM", "end" => "12:00 PM", "label" => "11:00 AM - 12:00 PM"],
    ["start" => "01:00 PM", "end" => "02:00 PM", "label" => "1:00 PM - 2:00 PM"],
    ["start" => "02:00 PM", "end" => "03:00 PM", "label" => "2:00 PM - 3:00 PM"],
    ["start" => "03:00 PM", "end" => "04:00 PM", "label" => "3:00 PM - 4:00 PM"],
    ["start" => "04:00 PM", "end" => "05:00 PM", "label" => "4:00 PM - 5:00 PM"],
    ["start" => "05:00 PM", "end" => "06:00 PM", "label" => "5:00 PM - 6:00 PM"],
    ["start" => "06:00 PM", "end" => "07:00 PM", "label" => "6:00 PM - 7:00 PM"],
    ["start" => "07:00 PM", "end" => "08:00 PM", "label" => "7:00 PM - 8:00 PM"],
    ["start" => "08:00 PM", "end" => "09:00 PM", "label" => "8:00 PM - 9:00 PM"],
    ["start" => "09:00 PM", "end" => "10:00 PM", "label" => "9:00 PM - 10:00 PM"],
];

function parse_slot_index(string $starttime, string $endtime, array $timeSlots): ?array {
    $startIdx = null;
    $endIdx = null;
    foreach ($timeSlots as $i => $slot) {
        if (strcasecmp($slot["start"], trim($starttime)) === 0) {
            $startIdx = $i;
        }
        if (strcasecmp($slot["end"], trim($endtime)) === 0) {
            $endIdx = $i;
        }
    }
    if ($startIdx === null || $endIdx === null || $endIdx < $startIdx) {
        return null;
    }
    return ["start_idx" => $startIdx, "end_idx" => $endIdx, "hours" => ($endIdx - $startIdx + 1)];
}

function slots_overlap_range(string $recStart, string $recEnd, int $reqStartIdx, int $reqEndIdx, array $timeSlots): bool {
    for ($i = $reqStartIdx; $i <= $reqEndIdx; $i++) {
        $s = $timeSlots[$i]["start"];
        $e = $timeSlots[$i]["end"];
        if (strcasecmp($recStart, $s) === 0 && strcasecmp($recEnd, $e) === 0) {
            return true;
        }
        $recStartTs = strtotime("1970-01-01 " . $recStart);
        $recEndTs = strtotime("1970-01-01 " . $recEnd);
        $slotStartTs = strtotime("1970-01-01 " . $s);
        $slotEndTs = strtotime("1970-01-01 " . $e);
        if ($recStartTs !== false && $recEndTs !== false && $slotStartTs !== false && $slotEndTs !== false) {
            if ($recStartTs < $slotEndTs && $recEndTs > $slotStartTs) {
                return true;
            }
        }
    }
    return false;
}

function resolve_or_create_venue_with_place($connect, string $venuename, string $placename, int $managerId, string &$errOut = ""): int {
    $cleanVenue = trim($venuename);
    $cleanPlace = trim($placename);
    if ($cleanVenue === "" || $cleanPlace === "") {
        $errOut = "Venue name and location/place are required.";
        return 0;
    }

    $safeVenue = escape_sql_str($cleanVenue);
    $findSql = "SELECT TOP 1 venueid FROM dbo.venues WHERE LOWER(LTRIM(RTRIM(venuename))) = LOWER('$safeVenue')";
    $findStmt = sqlsrv_query($connect, $findSql);
    if ($findStmt === false) {
        $errOut = "Database error checking venue: " . print_r(sqlsrv_errors(), true);
        return 0;
    }
    $existing = sqlsrv_fetch_array($findStmt, SQLSRV_FETCH_ASSOC);
    sqlsrv_free_stmt($findStmt);

    if ($existing) {
        $venueId = (int)$existing["venueid"];
        $safePlace = escape_sql_str($cleanPlace);
        $updStmt = sqlsrv_query(
            $connect,
            "UPDATE dbo.venues SET isactive = 1, locationcity = '$safePlace' WHERE venueid = $venueId"
        );
        if ($updStmt !== false) {
            sqlsrv_free_stmt($updStmt);
        }
        return $venueId;
    }

    $safePlace = escape_sql_str($cleanPlace);
    $insSql = "INSERT INTO dbo.venues (
                   managerid, venuename, locationcity, addressline, description,
                   openingtime, closingtime, isfeatured, isactive, createdat
               )
               OUTPUT INSERTED.venueid AS new_id
               VALUES ($managerId, '$safeVenue', '$safePlace', '$safePlace', 'Added via Court Rental', '05:00 AM', '10:00 PM', 0, 1, SYSDATETIME())";
    $insStmt = sqlsrv_query($connect, $insSql);
    if ($insStmt === false) {
        $errOut = "Database error creating venue: " . print_r(sqlsrv_errors(), true);
        return 0;
    }

    $idRow = sqlsrv_fetch_array($insStmt, SQLSRV_FETCH_ASSOC);
    sqlsrv_free_stmt($insStmt);

    $newId = 0;
    if ($idRow && isset($idRow["new_id"])) {
        $newId = (int)$idRow["new_id"];
    }
    if ($newId <= 0) {
        $errOut = "Venue was inserted, but no new venue ID was returned.";
    }
    return $newId;
}

$currentUserId = 0;
if ($isLoggedIn && isset($_SESSION["userid"])) {
    $currentUserId = (int)$_SESSION["userid"];
}

$search = isset($_GET["search"]) ? trim($_GET["search"]) : "";
$filterSport = isset($_GET["sport"]) ? trim($_GET["sport"]) : "";
$filterVenue = isset($_GET["venue"]) ? (int)$_GET["venue"] : 0;
$selectedDate = isset($_GET["date"]) ? trim($_GET["date"]) : date("Y-m-d");
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $selectedDate)) {
    $selectedDate = date("Y-m-d");
}

$newCourtName = "";
$newVenueName = "";
$newPlaceName = "";
$newSportType = "Pickleball";
$newCourtDate = $selectedDate;
$newHourlyRate = "200";

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    require_login();
    $action = "";
    if (isset($_POST["action"])) {
        $action = $_POST["action"];
    }

    // Add a new court rental (Venue Managers only)
    if ($action === "add_court_rental") {
        if (!$isVenueManager) {
            $errorMsg = "Only Venue Managers can add court rentals.";
        } else {
            $newCourtName = isset($_POST["courtname"]) ? trim($_POST["courtname"]) : "";
            $newVenueName = isset($_POST["venuename"]) ? trim($_POST["venuename"]) : "";
            $newPlaceName = isset($_POST["placename"]) ? trim($_POST["placename"]) : "";
            $newSportType = isset($_POST["sporttype"]) ? trim($_POST["sporttype"]) : "Pickleball";
            $newCourtDate = isset($_POST["courtdate"]) ? trim($_POST["courtdate"]) : $selectedDate;
            $newHourlyRate = isset($_POST["hourlyrate"]) ? trim($_POST["hourlyrate"]) : "0";
            $hourlyRateVal = (float)$newHourlyRate;

            if ($newCourtName === "" || $newVenueName === "" || $newPlaceName === "" || $newSportType === "" || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $newCourtDate)) {
                $errorMsg = "Please enter the court name, venue name, location/place, sport type, and date.";
            } elseif (!is_numeric($newHourlyRate) || $hourlyRateVal < 0) {
                $errorMsg = "Hourly rate must be 0 or a positive number.";
            } else {
                $venueErr = "";
                $venueid = resolve_or_create_venue_with_place($connect, $newVenueName, $newPlaceName, $currentUserId, $venueErr);
                if ($venueid <= 0) {
                    $errorMsg = ($venueErr !== "") ? $venueErr : "Unable to resolve or create the venue and location.";
                } else {
                    $safeCourt = escape_sql_str($newCourtName);
                    $safeSport = escape_sql_str($newSportType);
                    $insSql = "INSERT INTO dbo.courts (venueid, courtname, sporttype, hourlyrate, isactive)
                               VALUES ($venueid, '$safeCourt', '$safeSport', $hourlyRateVal, 1)";
                    $insStmt = sqlsrv_query($connect, $insSql);
                    if ($insStmt === false) {
                        die(print_r(sqlsrv_errors(), true));
                    }
                    sqlsrv_free_stmt($insStmt);

                    header("Location: courtrental.php?date=" . urlencode($newCourtDate) . "&msg=" . urlencode("New court rental added!"));
                    exit();
                }
            }
        }
    }

    // Book court slots inside a transaction after checking blocked slots and existing court bookings
    elseif ($action === "book_court") {
        if ($isVenueManager) {
            $errorMsg = "Venue Managers manage courts and schedules rather than booking rental slots.";
        } else {
            $courtid = isset($_POST["courtid"]) ? (int)$_POST["courtid"] : 0;
            $bookingdate = isset($_POST["bookingdate"]) ? trim($_POST["bookingdate"]) : "";
            $starttime = isset($_POST["starttime"]) ? trim($_POST["starttime"]) : "";
            $endtime = isset($_POST["endtime"]) ? trim($_POST["endtime"]) : "";

            $dateValid = (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $bookingdate);
            $parsedRange = parse_slot_index($starttime, $endtime, $timeSlots);

            if ($courtid <= 0 || !$dateValid || $parsedRange === null) {
                $errorMsg = "Please select a valid court, date, and start/end time slot.";
            } else {
                $reqStartIdx = $parsedRange["start_idx"];
                $reqEndIdx = $parsedRange["end_idx"];
                $hours = $parsedRange["hours"];

                if (sqlsrv_begin_transaction($connect) === false) {
                    die(print_r(sqlsrv_errors(), true));
                }

                $txFailed = false;
                $txError = "";

                $courtSql = "SELECT c.courtid, c.venueid, c.courtname, c.hourlyrate, v.venuename
                             FROM dbo.courts c
                             INNER JOIN dbo.venues v ON c.venueid = v.venueid
                             WHERE c.courtid = $courtid AND c.isactive = 1 AND v.isactive = 1";
                $courtStmt = sqlsrv_query($connect, $courtSql);
                if ($courtStmt === false) {
                    $txFailed = true;
                    $txError = print_r(sqlsrv_errors(), true);
                } else {
                    $courtInfo = sqlsrv_fetch_array($courtStmt, SQLSRV_FETCH_ASSOC);
                    sqlsrv_free_stmt($courtStmt);

                    if (!$courtInfo) {
                        $txFailed = true;
                        $txError = "Selected court or venue is inactive or does not exist.";
                    } else {
                        $venueid = (int)$courtInfo["venueid"];
                        $hourlyRate = (float)$courtInfo["hourlyrate"];
                        $safeBookingDate = escape_sql_str($bookingdate);

                        $blkSql = "SELECT starttime, endtime
                                   FROM dbo.blockedslots
                                   WHERE blockdate = '$safeBookingDate'
                                     AND venueid = $venueid
                                     AND (courtid = $courtid OR courtid IS NULL)";
                        $blkStmt = sqlsrv_query($connect, $blkSql);
                        if ($blkStmt === false) {
                            $txFailed = true;
                            $txError = print_r(sqlsrv_errors(), true);
                        } else {
                            while ($blkRow = sqlsrv_fetch_array($blkStmt, SQLSRV_FETCH_ASSOC)) {
                                if (slots_overlap_range((string)$blkRow["starttime"], (string)$blkRow["endtime"], $reqStartIdx, $reqEndIdx, $timeSlots)) {
                                    $txFailed = true;
                                    $txError = "One or more selected time slots are blocked for maintenance or venue schedule.";
                                    break;
                                }
                            }
                            sqlsrv_free_stmt($blkStmt);
                        }

                        if (!$txFailed) {
                            $chkSql = "SELECT starttime, endtime
                                       FROM dbo.courtbookings WITH (UPDLOCK, HOLDLOCK)
                                       WHERE courtid = $courtid
                                         AND bookingdate = '$safeBookingDate'
                                         AND bookingstatus NOT IN ('Cancelled', 'Rejected', 'Completed')";
                            $chkStmt = sqlsrv_query($connect, $chkSql);
                            if ($chkStmt === false) {
                                $txFailed = true;
                                $txError = print_r(sqlsrv_errors(), true);
                            } else {
                                while ($bkRow = sqlsrv_fetch_array($chkStmt, SQLSRV_FETCH_ASSOC)) {
                                    if (slots_overlap_range((string)$bkRow["starttime"], (string)$bkRow["endtime"], $reqStartIdx, $reqEndIdx, $timeSlots)) {
                                        $txFailed = true;
                                        $txError = "One or more selected time slots are already booked on " . $bookingdate . ".";
                                        break;
                                    }
                                }
                                sqlsrv_free_stmt($chkStmt);
                            }
                        }

                        if (!$txFailed) {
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

                            $totalAmount = round($hourlyRate * $hours, 2);
                            $receiptCode = generate_simple_receipt($connect);
                            $safeStartSlot = escape_sql_str($timeSlots[$reqStartIdx]["start"]);
                            $safeEndSlot = escape_sql_str($timeSlots[$reqEndIdx]["end"]);
                            $safeReceipt = escape_sql_str($receiptCode);
                            $safePlayerName = escape_sql_str($playerFullName);

                            $insSql = "INSERT INTO dbo.courtbookings (
                                            userid, fullname, courtid, bookingdate, starttime, endtime,
                                            totalamount, bookingstatus, receiptcode, createdat
                                        ) VALUES (
                                            $currentUserId, '$safePlayerName', $courtid, '$safeBookingDate', '$safeStartSlot', '$safeEndSlot',
                                            $totalAmount, 'Confirmed', '$safeReceipt', SYSDATETIME()
                                        )";
                            $insStmt = sqlsrv_query($connect, $insSql);
                            if ($insStmt === false) {
                                $txFailed = true;
                                $txError = print_r(sqlsrv_errors(), true);
                            } else {
                                sqlsrv_free_stmt($insStmt);
                            }
                        }
                    }
                }

                if ($txFailed) {
                    sqlsrv_rollback($connect);
                    $errorMsg = $txError;
                } else {
                    if (sqlsrv_commit($connect) === false) {
                        die(print_r(sqlsrv_errors(), true));
                    }
                    header("Location: courtrental.php?date=" . urlencode($bookingdate) . "&msg=" . urlencode("Court booked! Receipt: " . $receiptCode));
                    exit();
                }
            }
        }
    }

    // Cancel a player's own active booking
    elseif ($action === "cancel_booking") {
        if ($isVenueManager) {
            $errorMsg = "Venue Managers manage bookings from the Venue Manager Dashboard.";
        } else {
            $bookingid = isset($_POST["bookingid"]) ? (int)$_POST["bookingid"] : 0;
            if ($bookingid <= 0) {
                $errorMsg = "Invalid booking ID.";
            } else {
                if (sqlsrv_begin_transaction($connect) === false) {
                    die(print_r(sqlsrv_errors(), true));
                }
                $updSql = "UPDATE dbo.courtbookings
                           SET bookingstatus = 'Cancelled'
                           WHERE bookingid = $bookingid AND userid = $currentUserId AND bookingstatus NOT IN ('Cancelled', 'Rejected', 'Completed')";
                $updStmt = sqlsrv_query($connect, $updSql);
                if ($updStmt === false) {
                    sqlsrv_rollback($connect);
                    die(print_r(sqlsrv_errors(), true));
                }
                $affected = sqlsrv_rows_affected($updStmt);
                sqlsrv_free_stmt($updStmt);

                if ($affected > 0) {
                    sqlsrv_commit($connect);
                    header("Location: courtrental.php?msg=" . urlencode("Court reservation cancelled."));
                    exit();
                } else {
                    sqlsrv_rollback($connect);
                    $errorMsg = "Booking could not be cancelled or is already closed.";
                }
            }
        }
    }
}

$venues = [];
$vSql = "SELECT venueid, venuename, locationcity, addressline, openingtime, closingtime
         FROM dbo.venues
         WHERE isactive = 1
         ORDER BY venuename ASC";
$vStmt = sqlsrv_query($connect, $vSql);
if ($vStmt === false) {
    die(print_r(sqlsrv_errors(), true));
}
while ($vRow = sqlsrv_fetch_array($vStmt, SQLSRV_FETCH_ASSOC)) {
    $venues[] = $vRow;
}
sqlsrv_free_stmt($vStmt);

$sports = [];
$spSql = "SELECT DISTINCT sporttype FROM dbo.courts WHERE isactive = 1 AND sporttype <> '' ORDER BY sporttype ASC";
$spStmt = sqlsrv_query($connect, $spSql);
if ($spStmt === false) {
    die(print_r(sqlsrv_errors(), true));
}
while ($spRow = sqlsrv_fetch_array($spStmt, SQLSRV_FETCH_ASSOC)) {
    $sports[] = $spRow["sporttype"];
}
sqlsrv_free_stmt($spStmt);

$cSql = "SELECT c.courtid, c.venueid, c.courtname, c.sporttype, c.hourlyrate,
                v.venuename, v.locationcity, v.addressline, v.openingtime, v.closingtime
         FROM dbo.courts c
         INNER JOIN dbo.venues v ON c.venueid = v.venueid
         WHERE c.isactive = 1 AND v.isactive = 1";

if ($search !== "") {
    $safeSearch = escape_sql_str($search);
    $cSql .= " AND (c.courtname LIKE '%$safeSearch%' OR v.venuename LIKE '%$safeSearch%' OR v.locationcity LIKE '%$safeSearch%' OR c.sporttype LIKE '%$safeSearch%')";
}
if ($filterSport !== "") {
    $safeFilterSport = escape_sql_str($filterSport);
    $cSql .= " AND c.sporttype = '$safeFilterSport'";
}
if ($filterVenue > 0) {
    $cSql .= " AND c.venueid = $filterVenue";
}
$cSql .= " ORDER BY v.venuename ASC, c.courtname ASC";

$cStmt = sqlsrv_query($connect, $cSql);
if ($cStmt === false) {
    die(print_r(sqlsrv_errors(), true));
}
$courts = [];
while ($row = sqlsrv_fetch_array($cStmt, SQLSRV_FETCH_ASSOC)) {
    $courts[] = $row;
}
sqlsrv_free_stmt($cStmt);

// Load court bookings and blocked slots for the selected date
$safeSelectedDate = escape_sql_str($selectedDate);

$bookingsByCourt = [];
$bkSql = "SELECT courtid, starttime, endtime
          FROM dbo.courtbookings
          WHERE bookingdate = '$safeSelectedDate' AND bookingstatus NOT IN ('Cancelled', 'Rejected', 'Completed')";
$bkStmt = sqlsrv_query($connect, $bkSql);
if ($bkStmt === false) {
    die(print_r(sqlsrv_errors(), true));
}
while ($bRow = sqlsrv_fetch_array($bkStmt, SQLSRV_FETCH_ASSOC)) {
    $bookingsByCourt[(int)$bRow["courtid"]][] = $bRow;
}
sqlsrv_free_stmt($bkStmt);

$blocksList = [];
$blSql = "SELECT venueid, courtid, starttime, endtime, reason
          FROM dbo.blockedslots
          WHERE blockdate = '$safeSelectedDate'";
$blStmt = sqlsrv_query($connect, $blSql);
if ($blStmt === false) {
    die(print_r(sqlsrv_errors(), true));
}
while ($blRow = sqlsrv_fetch_array($blStmt, SQLSRV_FETCH_ASSOC)) {
    $blocksList[] = $blRow;
}
sqlsrv_free_stmt($blStmt);

$myBookings = [];
if ($isLoggedIn && !$isVenueManager) {
    $mySql = "SELECT cb.bookingid, cb.courtid, cb.bookingdate, cb.starttime, cb.endtime,
                     cb.totalamount, cb.bookingstatus, cb.receiptcode,
                     c.courtname, v.venuename
              FROM dbo.courtbookings cb
              INNER JOIN dbo.courts c ON cb.courtid = c.courtid
              INNER JOIN dbo.venues v ON c.venueid = v.venueid
              WHERE cb.userid = $currentUserId
              ORDER BY cb.bookingdate DESC, cb.bookingid DESC";
    $myStmt = sqlsrv_query($connect, $mySql);
    if ($myStmt === false) {
        die(print_r(sqlsrv_errors(), true));
    }
    while ($mRow = sqlsrv_fetch_array($myStmt, SQLSRV_FETCH_ASSOC)) {
        $mRow["formatted_date"] = ($mRow["bookingdate"] instanceof DateTime)
            ? $mRow["bookingdate"]->format("M d, Y")
            : (string)$mRow["bookingdate"];
        $myBookings[] = $mRow;
    }
    sqlsrv_free_stmt($myStmt);
}

include "header.php";
include "navbar.php";
?>

<section class="section-dark">
    <div class="container">
        <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-4">
            <div>
                <h2 class="section-title mb-1">COURT RENTAL & TIME SLOTS</h2>
                <p class="text-light-muted mb-0">
                    <?php if ($isVenueManager): ?>
                        View live court slot status by date, add new court rentals, or manage schedules.
                    <?php else: ?>
                        Check live hourly availability by date, compare court rates, and book available court slots.
                    <?php endif; ?>
                </p>
            </div>
            <?php if ($isVenueManager): ?>
                <a href="#add-court-rental" class="btn btn-green mt-3 mt-md-0">
                    <i class="fas fa-plus me-2"></i>Add Court Rental
                </a>
            <?php elseif (!$isLoggedIn): ?>
                <a href="login.php" class="btn btn-outline-green mt-3 mt-md-0">
                    <i class="fas fa-right-to-bracket me-2"></i>Login to Book a Court
                </a>
            <?php endif; ?>
        </div>

        <?php if ($successMsg !== ""): ?>
            <div class="alert alert-success" role="alert"><?php echo htmlspecialchars($successMsg); ?></div>
        <?php endif; ?>

        <?php if ($errorMsg !== ""): ?>
            <div class="alert alert-danger" role="alert"><?php echo htmlspecialchars($errorMsg); ?></div>
        <?php endif; ?>

        <div class="card sport-card mb-4">
            <div class="card-body">
                <form method="GET" action="courtrental.php" class="row g-3 align-items-end">
                    <div class="col-12 col-md-4">
                        <label for="search" class="form-label text-white small">Search Venue, Court, or City</label>
                        <input type="text" class="form-control bg-dark text-light border-secondary" id="search" name="search" placeholder="e.g., The Picklezone Leisure Hub, Dasmariñas, Court 1" value="<?php echo htmlspecialchars($search); ?>">
                    </div>

                    <div class="col-6 col-md-2">
                        <label for="sport" class="form-label text-white small">Sport</label>
                        <select class="form-select bg-dark text-light border-secondary" id="sport" name="sport">
                            <option value="">All Sports</option>
                            <?php foreach ($sports as $sp): ?>
                                <option value="<?php echo htmlspecialchars($sp); ?>" <?php echo ($filterSport === $sp) ? "selected" : ""; ?>>
                                    <?php echo htmlspecialchars($sp); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="col-6 col-md-3">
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

                    <div class="col-12 col-md-3">
                        <label for="date" class="form-label text-white small">Booking Date *</label>
                        <input type="date" class="form-control bg-dark text-light border-secondary" id="date" name="date" value="<?php echo htmlspecialchars($selectedDate); ?>" required>
                    </div>

                    <div class="col-12 d-flex gap-2">
                        <button type="submit" class="btn btn-green">
                            <i class="fas fa-magnifying-glass me-1"></i>Check Availability
                        </button>
                        <a href="courtrental.php" class="btn btn-outline-green">Reset</a>
                    </div>
                </form>
            </div>
        </div>

        <?php if (empty($courts)): ?>
            <div class="card sport-card mb-5">
                <div class="card-body text-center py-5">
                    <h5 class="text-white fw-bold mb-2">No Active Courts Found</h5>
                    <p class="text-light-muted mb-3">Try adjusting your search or filter criteria.</p>
                    <a href="courtrental.php" class="btn btn-outline-green btn-sm">Show All Courts</a>
                </div>
            </div>
        <?php else: ?>
            <div class="row g-4 mb-5">
                <?php foreach ($courts as $c): ?>
                    <?php
                        $cid = (int)$c["courtid"];
                        $vid = (int)$c["venueid"];
                        $rate = (float)$c["hourlyrate"];
                        $cBookings = [];
                        if (isset($bookingsByCourt[$cid])) {
                            $cBookings = $bookingsByCourt[$cid];
                        }

                        $slotStates = [];
                        $openSlots = [];
                        foreach ($timeSlots as $idx => $ts) {
                            $state = "OPEN";
                            foreach ($blocksList as $blk) {
                                if ((int)$blk["venueid"] === $vid && ($blk["courtid"] === null || (int)$blk["courtid"] === $cid)) {
                                    if (slots_overlap_range((string)$blk["starttime"], (string)$blk["endtime"], $idx, $idx, $timeSlots)) {
                                        $state = "BLOCKED";
                                        break;
                                    }
                                }
                            }
                            if ($state === "OPEN") {
                                foreach ($cBookings as $bk) {
                                    if (slots_overlap_range((string)$bk["starttime"], (string)$bk["endtime"], $idx, $idx, $timeSlots)) {
                                        $state = "BOOKED";
                                        break;
                                    }
                                }
                            }
                            $slotStates[] = [
                                "label" => $ts["label"],
                                "start" => $ts["start"],
                                "end" => $ts["end"],
                                "state" => $state,
                            ];
                            if ($state === "OPEN") {
                                $openSlots[] = $ts;
                            }
                        }
                    ?>
                    <div class="col-12 col-lg-6">
                        <div class="card sport-card h-100">
                            <div class="card-body p-4 d-flex flex-column">
                                <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                                    <span class="badge bg-dark border border-success text-green">
                                        <?php echo htmlspecialchars($c["sporttype"]); ?>
                                    </span>
                                    <span class="price-badge">P<?php echo number_format($rate, 2); ?> / hr</span>
                                </div>

                                <h4 class="fw-bold text-white mt-1 mb-1"><?php echo htmlspecialchars($c["courtname"]); ?></h4>
                                <p class="small text-light-muted mb-1">
                                    <i class="fas fa-location-dot text-green me-2"></i>
                                    <strong class="text-white"><?php echo htmlspecialchars($c["venuename"]); ?></strong> — <?php echo htmlspecialchars($c["locationcity"]); ?>
                                </p>
                                <p class="small text-light-muted mb-3">
                                    <i class="fas fa-clock text-green me-2"></i>
                                    Hours: <?php echo htmlspecialchars($c["openingtime"]); ?> - <?php echo htmlspecialchars($c["closingtime"]); ?> | Date: <strong class="text-white"><?php echo htmlspecialchars($selectedDate); ?></strong>
                                </p>

                                <div class="row g-2 mb-3">
                                    <?php foreach ($slotStates as $st): ?>
                                        <div class="col-6 col-sm-4">
                                            <div class="p-2 rounded border border-secondary bg-dark d-flex justify-content-between align-items-center small">
                                                <span class="text-light"><?php echo htmlspecialchars($st["label"]); ?></span>
                                                <?php if ($st["state"] === "OPEN"): ?>
                                                    <span class="badge bg-success">OPEN</span>
                                                <?php elseif ($st["state"] === "BOOKED"): ?>
                                                    <span class="badge bg-danger">BOOKED</span>
                                                <?php else: ?>
                                                    <span class="badge bg-warning text-dark">BLOCKED</span>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>

                                <div class="mt-auto pt-2 border-top border-secondary">
                                    <?php if (!$isLoggedIn): ?>
                                        <a href="login.php" class="btn btn-outline-green w-100">Login to Book This Court</a>
                                    <?php elseif ($isVenueManager): ?>
                                        <a href="courtrentaldetails.php?id=<?php echo $cid; ?>&date=<?php echo urlencode($selectedDate); ?>" class="btn btn-green w-100">
                                            View & Manage
                                        </a>
                                    <?php elseif (empty($openSlots)): ?>
                                        <div class="alert alert-secondary py-2 mb-0 small">No open slots available on <?php echo htmlspecialchars($selectedDate); ?>.</div>
                                    <?php else: ?>
                                        <form method="POST" action="courtrental.php?date=<?php echo urlencode($selectedDate); ?>" class="row g-2 align-items-end">
                                            <input type="hidden" name="action" value="book_court">
                                            <input type="hidden" name="courtid" value="<?php echo $cid; ?>">
                                            <input type="hidden" name="bookingdate" value="<?php echo htmlspecialchars($selectedDate); ?>">

                                            <div class="col-6 col-sm-4">
                                                <label class="form-label text-white small mb-1">Start</label>
                                                <select name="starttime" class="form-select form-select-sm bg-dark text-light border-secondary" required>
                                                    <?php foreach ($openSlots as $os): ?>
                                                        <option value="<?php echo htmlspecialchars($os["start"]); ?>"><?php echo htmlspecialchars($os["start"]); ?></option>
                                                    <?php endforeach; ?>
                                                </select>
                                            </div>

                                            <div class="col-6 col-sm-4">
                                                <label class="form-label text-white small mb-1">End</label>
                                                <select name="endtime" class="form-select form-select-sm bg-dark text-light border-secondary" required>
                                                    <?php foreach ($openSlots as $os): ?>
                                                        <option value="<?php echo htmlspecialchars($os["end"]); ?>"><?php echo htmlspecialchars($os["end"]); ?></option>
                                                    <?php endforeach; ?>
                                                </select>
                                            </div>

                                            <div class="col-12 col-sm-4">
                                                <button type="submit" class="btn btn-green btn-sm w-100 py-2">
                                                    <i class="fas fa-calendar-check me-1"></i>Book Slot
                                                </button>
                                            </div>
                                        </form>
                                    <?php endif; ?>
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
                    <h3 class="section-title mb-1">MY COURT RESERVATIONS</h3>
                    <p class="text-light-muted small mb-4">View your receipts, booking status, or cancel an upcoming reservation.</p>

                    <?php if (empty($myBookings)): ?>
                        <p class="text-light-muted small mb-0">You have no court bookings yet.</p>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-dark table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th>Receipt</th>
                                        <th>Venue & Court</th>
                                        <th>Date</th>
                                        <th>Time Slot</th>
                                        <th>Total</th>
                                        <th>Status</th>
                                        <th>Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($myBookings as $mb): ?>
                                        <tr>
                                            <td><code><?php echo htmlspecialchars($mb["receiptcode"]); ?></code></td>
                                            <td><?php echo htmlspecialchars($mb["venuename"]); ?> — <?php echo htmlspecialchars($mb["courtname"]); ?></td>
                                            <td><?php echo htmlspecialchars($mb["formatted_date"]); ?></td>
                                            <td><?php echo htmlspecialchars($mb["starttime"]); ?> - <?php echo htmlspecialchars($mb["endtime"]); ?></td>
                                            <td>P<?php echo number_format((float)$mb["totalamount"], 2); ?></td>
                                            <td>
                                                <?php if ($mb["bookingstatus"] === "Cancelled" || $mb["bookingstatus"] === "Rejected"): ?>
                                                    <span class="badge bg-danger"><?php echo htmlspecialchars($mb["bookingstatus"]); ?></span>
                                                <?php elseif ($mb["bookingstatus"] === "Completed"): ?>
                                                    <span class="badge bg-secondary">Completed</span>
                                                <?php else: ?>
                                                    <span class="badge bg-success"><?php echo htmlspecialchars($mb["bookingstatus"]); ?></span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php if (!in_array($mb["bookingstatus"], ["Cancelled", "Rejected", "Completed"], true)): ?>
                                                    <form method="POST" action="courtrental.php?date=<?php echo urlencode($selectedDate); ?>" class="d-inline">
                                                        <input type="hidden" name="action" value="cancel_booking">
                                                        <input type="hidden" name="bookingid" value="<?php echo (int)$mb["bookingid"]; ?>">
                                                        <button type="submit" class="btn btn-outline-danger btn-sm" onclick="return confirm('Cancel this court reservation?');">
                                                            Cancel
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
            <div id="add-court-rental" class="card sport-card p-3 p-md-4">
                <div class="card-body">
                    <h3 class="section-title mb-1">ADD NEW COURT RENTAL</h3>
                    <p class="text-light-muted small mb-4">Add a new court rental with its venue name and location/place.</p>

                    <form method="POST" action="courtrental.php?date=<?php echo urlencode($selectedDate); ?>" class="row g-3">
                        <input type="hidden" name="action" value="add_court_rental">

                        <div class="col-12 col-md-4">
                            <label for="courtname" class="form-label text-white">Court Name *</label>
                            <input type="text" class="form-control bg-dark text-light border-secondary" id="courtname" name="courtname" placeholder="e.g., Court 1, Center Court" value="<?php echo htmlspecialchars($newCourtName); ?>" required>
                        </div>

                        <div class="col-12 col-md-4">
                            <label for="venuename" class="form-label text-white">Venue Name *</label>
                            <input type="text" class="form-control bg-dark text-light border-secondary" id="venuename" name="venuename" placeholder="e.g., The Picklezone Leisure Hub" value="<?php echo htmlspecialchars($newVenueName); ?>" required>
                        </div>

                        <div class="col-12 col-md-4">
                            <label for="placename" class="form-label text-white">Location / Place *</label>
                            <input type="text" class="form-control bg-dark text-light border-secondary" id="placename" name="placename" placeholder="e.g., Dasmariñas, Cavite" value="<?php echo htmlspecialchars($newPlaceName); ?>" required>
                        </div>

                        <div class="col-12 col-md-4">
                            <label for="sporttype" class="form-label text-white">Sport Type *</label>
                            <input type="text" class="form-control bg-dark text-light border-secondary" id="sporttype" name="sporttype" placeholder="e.g., Pickleball" value="<?php echo htmlspecialchars($newSportType); ?>" required>
                        </div>

                        <div class="col-12 col-md-4">
                            <label for="courtdate" class="form-label text-white">Date *</label>
                            <input type="date" class="form-control bg-dark text-light border-secondary" id="courtdate" name="courtdate" value="<?php echo htmlspecialchars($newCourtDate); ?>" required>
                        </div>

                        <div class="col-12 col-md-4">
                            <label for="hourlyrate" class="form-label text-white">Hourly Rate (PHP) *</label>
                            <input type="number" step="0.01" min="0" class="form-control bg-dark text-light border-secondary" id="hourlyrate" name="hourlyrate" value="<?php echo htmlspecialchars($newHourlyRate); ?>" required>
                        </div>

                        <div class="col-12 mt-3">
                            <button type="submit" class="btn btn-green px-4 py-2">
                                <i class="fas fa-plus me-2"></i>Add Court Rental
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        <?php endif; ?>
    </div>
</section>

<?php include "footer.php"; ?>