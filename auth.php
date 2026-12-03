<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

function is_logged_in() {
    return isset($_SESSION["userid"]) && !empty($_SESSION["userid"]);
}

function current_user_role() {
    return isset($_SESSION["userrole"]) ? trim((string)$_SESSION["userrole"]) : "";
}

function current_user_name() {
    return isset($_SESSION["fullname"]) ? (string)$_SESSION["fullname"] : "";
}

function is_admin() {
    if (!is_logged_in()) {
        return false;
    }
    $role = current_user_role();
    return strcasecmp($role, "Admin") === 0
        || strcasecmp($role, "Manager") === 0
        || strcasecmp($role, "Venue Manager") === 0;
}

function is_venue_manager() {
    return is_admin();
}

function require_login() {
    if (!is_logged_in()) {
        header("Location: login.php?error=" . urlencode("Please log in first to access that page."));
        exit();
    }
}

function require_role($allowedRoles = []) {
    require_login();
    $role = current_user_role();

    $allowed = false;
    foreach ((array)$allowedRoles as $allowedRole) {
        $target = trim((string)$allowedRole);
        if (strcasecmp($role, $target) === 0) {
            $allowed = true;
            break;
        }
        if (
            (strcasecmp($target, "Manager") === 0 || strcasecmp($target, "Admin") === 0 || strcasecmp($target, "Venue Manager") === 0)
            && is_admin()
        ) {
            $allowed = true;
            break;
        }
    }

    if (!$allowed) {
        $fallbackPage = is_admin() ? "admindashboard.php" : "playerdashboard.php";
        header("Location: " . $fallbackPage . "?err=" . urlencode("You do not have permission to access that page."));
        exit();
    }
}