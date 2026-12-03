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

$courtid = isset($_GET["id"]) ? (int)$_GET["id"] : 0;
if ($courtid <= 0) {
    header("Location: courtrental.php?err=" . urlencode("Invalid court rental ID."));
    exit();
}

$selectedDate = isset($_GET["date"]) ? trim((string)$_GET["date"]) : date("Y-m-d");
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $selectedDate)) {
    $selectedDate = date("Y-m-d");
}

$errorMsg = "";
$successMsg = "";

if (isset($_GET["msg"]) && trim((string)$_GET["msg"]) !== "") {
    $successMsg = trim((string)$_GET["msg"]);
}
if (isset($_GET["err"]) && trim((string)$_GET["err"]) !== "") {
    $errorMsg = trim((string)$_GET["err"]);
}

function escape_sql_str(string $val): string {
    return str_replace("'", "''", $val);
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

if (!function_exists("slots_overlap_slot")) {
    function slots_overlap_slot(string $recStart, string $recEnd, string $slotStart, string $slotEnd): bool {
        if (strcasecmp($recStart, $slotStart) === 0 && strcasecmp($recEnd, $slotEnd) === 0) {
            return true;
        }
        $recStartTs = strtotime("1970-01-01 " . $recStart);
        $recEndTs = strtotime("1970-01-01 " . $recEnd);
        $slotStartTs = strtotime("1970-01-01 " . $slotStart);
        $slotEndTs = strtotime("1970-01-01 " . $slotEnd);
        if ($recStartTs !== false && $recEndTs !== false && $slotStartTs !== false && $slotEndTs !== false) {
            return ($recStartTs < $slotEndTs && $recEndTs > $slotStartTs);
        }
        return false;
    }
}

function get_court_details($connect, int $courtid): ?array {
    $sql = "SELECT c.courtid, c.venueid, c.courtname, c.sporttype, c.hourlyrate, c.isactive,
                   v.venuename, v.locationcity, v.addressline, v.openingtime, v.closingtime
            FROM dbo.courts c
            INNER JOIN dbo.venues v ON c.venueid = v.venueid
            WHERE c.courtid = $courtid";
    $stmt = sqlsrv_query($connect, $sql);
    if ($stmt === false) {
        die(print_r(sqlsrv_errors(), true));
    }
    $row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC);
    sqlsrv_free_stmt($stmt);
    if ($row) {
        return $row;
    }
    return null;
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
            "UPDATE dbo.venues SET isactive = 1, locationcity = '$safePlace', addressline = '$safePlace' WHERE venueid = $venueId"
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
    return $newId;
}

$court = get_court_details($connect, $courtid);
if (!$court) {
    header("Location: courtrental.php?err=" . urlencode("Court rental not found."));
    exit();
}

$currentUserId = 0;
if (is_logged_in() && isset($_SESSION["userid"])) {
    $currentUserId = (int)$_SESSION["userid"];
}
$currentRole = current_user_role();
$isVenueManager = is_logged_in() && ($currentRole === "Manager");

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    require_login();
    $action = "";
    if (isset($_POST["action"])) {
        $action = $_POST["action"];
    }

    // Edit court rental info and hourly rate (managers only)
    if ($action === "edit_court_rental") {
        if (!$isVenueManager) {
            $errorMsg = "Only Venue Managers can edit court rental details.";
        } else {
            $editCourtName = isset($_POST["courtname"]) ? trim((string)$_POST["courtname"]) : "";
            $editVenueName = isset($_POST["venuename"]) ? trim((string)$_POST["venuename"]) : "";
            $editPlaceName = isset($_POST["placename"]) ? trim((string)$_POST["placename"]) : "";
            $editSport = isset($_POST["sporttype"]) ? trim((string)$_POST["sporttype"]) : "";
            $editDate = isset($_POST["rentaldate"]) ? trim((string)$_POST["rentaldate"]) : $selectedDate;
            $editRateStr = isset($_POST["hourlyrate"]) ? trim((string)$_POST["hourlyrate"]) : "0";
            $editRate = (float)$editRateStr;

            if ($editCourtName === "" || $editVenueName === "" || $editPlaceName === "" || $editSport === "") {
                $errorMsg = "Please fill in all required court rental fields.";
            } elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $editDate)) {
                $errorMsg = "Please enter a valid date.";
            } elseif (!is_numeric($editRateStr) || $editRate < 0) {
                $errorMsg = "Hourly rate must be 0 or greater.";
            } else {
                $venueErr = "";
                $newVenueId = resolve_or_create_venue_with_place($connect, $editVenueName, $editPlaceName, $currentUserId, $venueErr);
                if ($newVenueId <= 0) {
                    $errorMsg = ($venueErr !== "") ? $venueErr : "Unable to update venue and location.";
                } else {
                    $safeCourtName = escape_sql_str($editCourtName);
                    $safeSport = escape_sql_str($editSport);
                    $updSql = "UPDATE dbo.courts
                               SET venueid = $newVenueId, courtname = '$safeCourtName', sporttype = '$safeSport', hourlyrate = $editRate
                               WHERE courtid = $courtid";
                    $updStmt = sqlsrv_query($connect, $updSql);
                    if ($updStmt === false) {
                        die(print_r(sqlsrv_errors(), true));
                    }
                    sqlsrv_free_stmt($updStmt);

                    header("Location: courtrentaldetails.php?id=" . $courtid . "&date=" . urlencode($editDate) . "&msg=" . urlencode("Court rental details updated!"));
                    exit();
                }
            }
        }
    }

    // Enable or disable court availability (managers only)
    elseif ($action === "toggle_court_active") {
        if (!$isVenueManager) {
            $errorMsg = "Only Venue Managers can change court status.";
        } else {
            $rawActive = isset($_POST["isactive"]) ? (int)$_POST["isactive"] : 1;
            $newActive = ($rawActive === 1) ? 1 : 0;
            $updSql = "UPDATE dbo.courts SET isactive = $newActive WHERE courtid = $courtid";
            $updStmt = sqlsrv_query($connect, $updSql);
            if ($updStmt === false) {
                die(print_r(sqlsrv_errors(), true));
            }
            sqlsrv_free_stmt($updStmt);

            $msgText = ($newActive === 1) ? "Court rental enabled." : "Court rental cancelled.";
            header("Location: courtrentaldetails.php?id=" . $courtid . "&date=" . urlencode($selectedDate) . "&msg=" . urlencode($msgText));
            exit();
        }
    }

    // Remove court and its dependent records (managers only)
    elseif ($action === "delete_court_rental") {
        if (!$isVenueManager) {
            $errorMsg = "Only Venue Managers can remove court rentals.";
        } else {
            $delPartSql = "DELETE p
                           FROM dbo.openplayparticipants p
                           INNER JOIN dbo.openplaysessions s ON p.sessionid = s.sessionid
                           WHERE s.courtid = $courtid";
            $delPartStmt = sqlsrv_query($connect, $delPartSql);
            if ($delPartStmt !== false) {
                sqlsrv_free_stmt($delPartStmt);
            }

            $delOpSql = "DELETE FROM dbo.openplaysessions WHERE courtid = $courtid";
            $delOpStmt = sqlsrv_query($connect, $delOpSql);
            if ($delOpStmt !== false) {
                sqlsrv_free_stmt($delOpStmt);
            }

            $delBkSql = "DELETE FROM dbo.courtbookings WHERE courtid = $courtid";
            $delBkStmt = sqlsrv_query($connect, $delBkSql);
            if ($delBkStmt !== false) {
                sqlsrv_free_stmt($delBkStmt);
            }

            $delBlSql = "DELETE FROM dbo.blockedslots WHERE courtid = $courtid";
            $delBlStmt = sqlsrv_query($connect, $delBlSql);
            if ($delBlStmt !== false) {
                sqlsrv_free_stmt($delBlStmt);
            }

            $delCourtSql = "DELETE FROM dbo.courts WHERE courtid = $courtid";
            $delCourtStmt = sqlsrv_query($connect, $delCourtSql);
            if ($delCourtStmt === false) {
                die(print_r(sqlsrv_errors(), true));
            }
            sqlsrv_free_stmt($delCourtStmt);

            header("Location: courtrental.php?date=" . urlencode($selectedDate) . "&msg=" . urlencode("Court rental removed successfully."));
            exit();
        }
    }
}

$court = get_court_details($connect, $courtid);
$pageTitle = htmlspecialchars($court["courtname"]) . " | Set & Smash";
$safeSelectedDate = escape_sql_str($selectedDate);
$courtVenueId = (int)$court["venueid"];

// Active court bookings on selected date
$bookings = [];
$bkSql = "SELECT cb.bookingid, cb.starttime, cb.endtime, cb.totalamount, cb.bookingstatus, cb.receiptcode,
                 COALESCE(cb.fullname, u.fullname) AS playername
          FROM dbo.courtbookings cb
          INNER JOIN dbo.users u ON cb.userid = u.userid
          WHERE cb.courtid = $courtid AND cb.bookingdate = '$safeSelectedDate' AND cb.bookingstatus NOT IN ('Cancelled', 'Rejected')
          ORDER BY cb.bookingid ASC";
$bkStmt = sqlsrv_query($connect, $bkSql);
if ($bkStmt !== false) {
    while ($bRow = sqlsrv_fetch_array($bkStmt, SQLSRV_FETCH_ASSOC)) {
        $bookings[] = $bRow;
    }
    sqlsrv_free_stmt($bkStmt);
}

// Blocked slots on selected date
$blocks = [];
$blSql = "SELECT blockid, starttime, endtime, reason
          FROM dbo.blockedslots
          WHERE blockdate = '$safeSelectedDate' AND venueid = $courtVenueId AND (courtid = $courtid OR courtid IS NULL)
          ORDER BY blockid ASC";
$blStmt = sqlsrv_query($connect, $blSql);
if ($blStmt !== false) {
    while ($blRow = sqlsrv_fetch_array($blStmt, SQLSRV_FETCH_ASSOC)) {
        $blocks[] = $blRow;
    }
    sqlsrv_free_stmt($blStmt);
}

// Compute slot status from blocked slots and court bookings only
$slotStates = [];
foreach ($timeSlots as $ts) {
    $state = "OPEN";
    foreach ($blocks as $blk) {
        if ((int)$blk["venueid"] === $courtVenueId && ($blk["courtid"] === null || (int)$blk["courtid"] === $courtid)) {
            if (slots_overlap_slot((string)$blk["starttime"], (string)$blk["endtime"], $ts["start"], $ts["end"])) {
                $state = "BLOCKED";
                break;
            }
        }
    }
    if ($state === "OPEN") {
        foreach ($bookings as $bk) {
            if (slots_overlap_slot((string)$bk["starttime"], (string)$bk["endtime"], $ts["start"], $ts["end"])) {
                $state = "BOOKED";
                break;
            }
        }
    }
    $slotStates[] = [
        "label" => $ts["label"],
        "state" => $state,
    ];
}

include "header.php";
include "navbar.php";
?>

<section class="section-dark">
    <div class="container">
        <div class="mb-3">
            <a href="courtrental.php?date=<?php echo urlencode($selectedDate); ?>" class="btn btn-outline-green btn-sm">
                <i class="fas fa-arrow-left me-1"></i>Back to Court Rental
            </a>
        </div>

        <?php if ($successMsg !== ""): ?>
            <div class="alert alert-success" role="alert"><?php echo htmlspecialchars($successMsg); ?></div>
        <?php endif; ?>

        <?php if ($errorMsg !== ""): ?>
            <div class="alert alert-danger" role="alert"><?php echo htmlspecialchars($errorMsg); ?></div>
        <?php endif; ?>

        <div class="row g-4">
            <div class="col-12 col-lg-7">
                <div class="card sport-card mb-4">
                    <div class="card-body p-4">
                        <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                            <span class="badge bg-dark border border-success text-green">
                                <?php echo htmlspecialchars($court["sporttype"]); ?>
                            </span>
                            <span class="price-badge">P<?php echo number_format((float)$court["hourlyrate"], 2); ?> / hr</span>
                        </div>

                        <h2 class="fw-bold text-white mt-2 mb-3"><?php echo htmlspecialchars($court["courtname"]); ?></h2>

                        <p class="text-light-muted mb-2">
                            <i class="fas fa-location-dot text-green me-2"></i>
                            <strong class="text-white"><?php echo htmlspecialchars($court["venuename"]); ?></strong> — <?php echo htmlspecialchars($court["locationcity"]); ?>
                        </p>
                        <p class="text-light-muted mb-2">
                            <i class="fas fa-clock text-green me-2"></i>
                            Hours: <?php echo htmlspecialchars($court["openingtime"]); ?> - <?php echo htmlspecialchars($court["closingtime"]); ?> | Date: <strong class="text-white"><?php echo htmlspecialchars($selectedDate); ?></strong>
                        </p>
                        <p class="text-light-muted mb-4">
                            <i class="fas fa-circle-info text-green me-2"></i>
                            Status: <strong class="text-white"><?php echo ((int)$court["isactive"] === 1) ? "Active" : "Cancelled"; ?></strong>
                        </p>
                    </div>
                </div>

                <?php if ($isVenueManager): ?>
                    <div class="card sport-card">
                        <div class="card-body p-4">
                            <h4 class="fw-bold text-white mb-3">Manage Court Rental</h4>

                            <form method="POST" action="courtrentaldetails.php?id=<?php echo $courtid; ?>&date=<?php echo urlencode($selectedDate); ?>" class="row g-3 mb-4">
                                <input type="hidden" name="action" value="edit_court_rental">

                                <div class="col-12 col-md-4">
                                    <label for="edit_courtname" class="form-label text-white small">Court Name *</label>
                                    <input type="text" class="form-control bg-dark text-light border-secondary" id="edit_courtname" name="courtname" value="<?php echo htmlspecialchars($court["courtname"]); ?>" required>
                                </div>

                                <div class="col-12 col-md-4">
                                    <label for="edit_venuename" class="form-label text-white small">Venue Name *</label>
                                    <input type="text" class="form-control bg-dark text-light border-secondary" id="edit_venuename" name="venuename" value="<?php echo htmlspecialchars($court["venuename"]); ?>" required>
                                </div>

                                <div class="col-12 col-md-4">
                                    <label for="edit_placename" class="form-label text-white small">Location / Place *</label>
                                    <input type="text" class="form-control bg-dark text-light border-secondary" id="edit_placename" name="placename" value="<?php echo htmlspecialchars($court["locationcity"]); ?>" required>
                                </div>

                                <div class="col-12 col-md-4">
                                    <label for="edit_sporttype" class="form-label text-white small">Sport Type *</label>
                                    <input type="text" class="form-control bg-dark text-light border-secondary" id="edit_sporttype" name="sporttype" value="<?php echo htmlspecialchars($court["sporttype"]); ?>" required>
                                </div>

                                <div class="col-6 col-md-4">
                                    <label for="edit_rentaldate" class="form-label text-white small">Date *</label>
                                    <input type="date" class="form-control bg-dark text-light border-secondary" id="edit_rentaldate" name="rentaldate" value="<?php echo htmlspecialchars($selectedDate); ?>" required>
                                </div>

                                <div class="col-6 col-md-4">
                                    <label for="edit_hourlyrate" class="form-label text-white small">Hourly Rate (PHP) *</label>
                                    <input type="number" step="0.01" min="0" class="form-control bg-dark text-light border-secondary" id="edit_hourlyrate" name="hourlyrate" value="<?php echo htmlspecialchars((string)$court["hourlyrate"]); ?>" required>
                                </div>

                                <div class="col-12">
                                    <button type="submit" class="btn btn-green">Save Changes</button>
                                </div>
                            </form>

                            <?php $currentlyActive = ((int)$court["isactive"] === 1); ?>
                            <div class="d-flex flex-wrap gap-2">
                                <form method="POST" action="courtrentaldetails.php?id=<?php echo $courtid; ?>&date=<?php echo urlencode($selectedDate); ?>" class="d-inline">
                                    <input type="hidden" name="action" value="toggle_court_active">
                                    <input type="hidden" name="isactive" value="<?php echo $currentlyActive ? 0 : 1; ?>">
                                    <button type="submit" class="btn btn-outline-warning" onclick="return confirm('<?php echo $currentlyActive ? 'Are you sure you want to cancel this court rental?' : 'Enable this court rental?'; ?>');">
                                        <i class="fas fa-ban me-1"></i><?php echo $currentlyActive ? "Cancel Court Rental" : "Enable Court Rental"; ?>
                                    </button>
                                </form>

                                <form method="POST" action="courtrentaldetails.php?id=<?php echo $courtid; ?>&date=<?php echo urlencode($selectedDate); ?>" class="d-inline">
                                    <input type="hidden" name="action" value="delete_court_rental">
                                    <button type="submit" class="btn btn-outline-danger" onclick="return confirm('Permanently remove this court rental and its booking records?');">
                                        <i class="fas fa-trash me-1"></i>Remove Court Rental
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
                        <h4 class="fw-bold text-white mb-3">Hourly Slots (<?php echo htmlspecialchars($selectedDate); ?>)</h4>

                        <div class="row g-2 mb-4">
                            <?php foreach ($slotStates as $st): ?>
                                <div class="col-6">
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

                        <h5 class="fw-bold text-white mb-2">Active Bookings on Date</h5>
                        <?php if (empty($bookings)): ?>
                            <p class="text-light-muted small mb-0">No active bookings for this court on <?php echo htmlspecialchars($selectedDate); ?>.</p>
                        <?php else: ?>
                            <div class="table-responsive">
                                <table class="table table-dark table-hover align-middle mb-0">
                                    <thead>
                                        <tr>
                                            <th>Player</th>
                                            <th>Time</th>
                                            <th>Total</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($bookings as $bk): ?>
                                            <tr>
                                                <td><?php echo htmlspecialchars($bk["playername"]); ?></td>
                                                <td class="small"><?php echo htmlspecialchars($bk["starttime"] . " - " . $bk["endtime"]); ?></td>
                                                <td class="small text-green">P<?php echo number_format((float)$bk["totalamount"], 2); ?></td>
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