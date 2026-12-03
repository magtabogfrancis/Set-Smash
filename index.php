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

$pageTitle = "Set & Smash | Smasher Sports Hub";
$isLoggedIn = is_logged_in();
$isVenueManager = ($isLoggedIn && current_user_role() === "Manager");

// Load up to 3 upcoming open play sessions
$upcomingSessions = [];
$opSql = "SELECT TOP 3
                 s.sessionid, s.title, s.sporttype, s.skilllevel, s.sessiondate,
                 s.starttime, s.endtime, s.feeperslot, s.maxslots, s.sessionstatus,
                 v.venuename, c.courtname,
                 COALESCE(p.taken_slots, 0) AS takenslots
          FROM dbo.openplaysessions s
          INNER JOIN dbo.venues v ON s.venueid = v.venueid
          INNER JOIN dbo.courts c ON s.courtid = c.courtid
          LEFT JOIN (
              SELECT sessionid, SUM(slotsreserved) AS taken_slots
              FROM dbo.openplayparticipants
              WHERE participationstatus IN ('Joined', 'Completed')
              GROUP BY sessionid
          ) p ON s.sessionid = p.sessionid
          WHERE s.sessionstatus IN ('Open', 'Full')
          ORDER BY s.sessiondate ASC, s.sessionid DESC";
$opStmt = sqlsrv_query($connect, $opSql);
if ($opStmt !== false) {
    while ($row = sqlsrv_fetch_array($opStmt, SQLSRV_FETCH_ASSOC)) {
        $taken = (int)$row["takenslots"];
        $max = (int)$row["maxslots"];
        $row["availableslots"] = max(0, $max - $taken);
        $row["formatted_date"] = ($row["sessiondate"] instanceof DateTime)
            ? $row["sessiondate"]->format("M d, Y")
            : (string)$row["sessiondate"];
        $upcomingSessions[] = $row;
    }
    sqlsrv_free_stmt($opStmt);
}

// Load up to 3 active court rentals
$featuredVenues = [];
$vSql = "SELECT TOP 3
                c.courtid, c.courtname, c.sporttype, c.hourlyrate,
                v.venueid, v.venuename, v.locationcity, v.openingtime, v.closingtime
         FROM dbo.courts c
         INNER JOIN dbo.venues v ON c.venueid = v.venueid
         WHERE c.isactive = 1 AND v.isactive = 1
         ORDER BY v.isfeatured DESC, c.courtid ASC";
$vStmt = sqlsrv_query($connect, $vSql);
if ($vStmt !== false) {
    while ($vRow = sqlsrv_fetch_array($vStmt, SQLSRV_FETCH_ASSOC)) {
        $featuredVenues[] = $vRow;
    }
    sqlsrv_free_stmt($vStmt);
}

include "header.php";
include "navbar.php";
?>

<header class="simple-hero" id="home">
    <div class="container">
        <h1 class="simple-hero-title">
            RALLY MORE. <span class="muted-phrase">WAIT LESS.</span><br>
            <span class="muted-phrase">SMASH</span> TOGETHER.
        </h1>

        <div class="d-flex flex-wrap justify-content-center gap-3">
            <a href="openplays.php" class="btn btn-hero-sage">FIND AN OPEN PLAY</a>
            <a href="courtrental.php" class="btn btn-hero-outline">BOOK A COURT</a>
        </div>
    </div>
</header>

<main class="simple-board">
    <div class="container">
        <div class="row g-4">

            <div class="col-12 col-lg-6">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h2 class="simple-board-heading mb-0">Upcoming Open Plays</h2>
                    <a href="openplays.php" class="small text-green text-decoration-none fw-semibold">View All →</a>
                </div>

                <?php if (empty($upcomingSessions)): ?>
                    <div class="simple-card">
                        <p class="simple-card-line mb-2">No upcoming open play sessions posted yet.</p>
                        <a href="openplays.php" class="btn btn-green btn-sm">Browse Open Plays</a>
                    </div>
                <?php else: ?>
                    <div class="d-flex flex-column gap-3">
                        <?php foreach ($upcomingSessions as $s): ?>
                            <div class="simple-card d-flex justify-content-between align-items-center gap-3">
                                <div class="min-w-0">
                                    <div class="fw-bold text-white text-truncate mb-1">
                                        <?php echo htmlspecialchars($s["title"]); ?>
                                    </div>
                                    <div class="simple-card-line">
                                        <i class="fas fa-clock"></i>
                                        <?php echo htmlspecialchars($s["formatted_date"] . " • " . $s["starttime"] . " - " . $s["endtime"]); ?>
                                    </div>
                                    <div class="simple-card-line text-truncate">
                                        <i class="fas fa-location-dot"></i>
                                        <?php echo htmlspecialchars($s["venuename"] . " — " . $s["courtname"]); ?>
                                    </div>
                                    <div class="simple-card-line">
                                        <i class="fas fa-users"></i>
                                        <?php echo (int)$s["availableslots"]; ?> of <?php echo (int)$s["maxslots"]; ?> slots open • ₱<?php echo number_format((float)$s["feeperslot"], 2); ?>
                                    </div>
                                </div>
                                <a href="openplaydetails.php?id=<?php echo (int)$s["sessionid"]; ?>" class="btn btn-green btn-sm px-3 flex-shrink-0">
                                    <?php echo $isVenueManager ? "Manage" : "Join"; ?>
                                </a>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>

            <div class="col-12 col-lg-6">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h2 class="simple-board-heading mb-0">Featured Court Venues</h2>
                    <a href="courtrental.php" class="small text-green text-decoration-none fw-semibold">View All →</a>
                </div>

                <?php if (empty($featuredVenues)): ?>
                    <div class="simple-card">
                        <p class="simple-card-line mb-2">No active court venues listed yet.</p>
                        <a href="courtrental.php" class="btn btn-green btn-sm">Go to Court Rental</a>
                    </div>
                <?php else: ?>
                    <div class="d-flex flex-column gap-3">
                        <?php foreach ($featuredVenues as $v): ?>
                            <div class="simple-card d-flex justify-content-between align-items-center gap-3">
                                <div class="min-w-0">
                                    <div class="fw-bold text-white text-truncate mb-1">
                                        <?php echo htmlspecialchars($v["venuename"] . " — " . $v["courtname"]); ?>
                                    </div>
                                    <div class="simple-card-line text-truncate">
                                        <i class="fas fa-location-dot"></i>
                                        <?php echo htmlspecialchars($v["locationcity"] . " • " . $v["sporttype"]); ?>
                                    </div>
                                    <div class="simple-card-line">
                                        <i class="fas fa-clock"></i>
                                        <?php echo htmlspecialchars($v["openingtime"] . " - " . $v["closingtime"]); ?> • ₱<?php echo number_format((float)$v["hourlyrate"], 0); ?>/hr
                                    </div>
                                </div>
                                <a href="<?php echo $isVenueManager ? 'courtrentaldetails.php?id=' . (int)$v["courtid"] : 'courtrental.php?venue=' . (int)$v["venueid"]; ?>" class="btn btn-green btn-sm px-3 flex-shrink-0">
                                    <?php echo $isVenueManager ? "Manage" : "Book Now"; ?>
                                </a>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>

        </div>
    </div>
</main>

<?php include "footer.php"; ?>