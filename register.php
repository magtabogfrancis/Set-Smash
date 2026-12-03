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

$pageTitle = "Register | Set & Smash";
$errorMsg = "";
$successMsg = "";

$fullname = "";
$email = "";
$userrole = "Player";
$preferredsports = "";
$skilllevel = "All Levels";
$bio = "";

function handle_avatar_upload(string $fieldName, string &$errOut): ?string {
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
    $mime = $finfo ? finfo_file($finfo, $file["tmp_name"]) : "";
    if ($finfo) {
        finfo_close($finfo);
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

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $fullname = trim($_POST["fullname"] ?? "");
    $email = strtolower(trim($_POST["email"] ?? ""));
    $password = $_POST["password"] ?? "";
    $confirmPassword = $_POST["confirm_password"] ?? "";
    $userrole = trim($_POST["userrole"] ?? "Player");
    $preferredsports = trim($_POST["preferredsports"] ?? "");
    $skilllevel = trim($_POST["skilllevel"] ?? "All Levels");
    $bio = trim($_POST["bio"] ?? "");

    $allowedRoles = ["Player", "Manager"];
    $allowedSkills = ["Beginner", "Intermediate", "Advanced", "All Levels"];

    if ($fullname === "" || $email === "" || $password === "" || $confirmPassword === "") {
        $errorMsg = "Please fill in all required fields.";
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errorMsg = "Please enter a valid email address.";
    } elseif (strlen($password) < 6) {
        $errorMsg = "Password must be at least 6 characters long.";
    } elseif ($password !== $confirmPassword) {
        $errorMsg = "Passwords do not match.";
    } elseif (!in_array($userrole, $allowedRoles, true)) {
        $errorMsg = "Invalid account role selected.";
    } elseif (!in_array($skilllevel, $allowedSkills, true)) {
        $errorMsg = "Invalid skill level selected.";
    } else {
        $checkSql = "SELECT userid FROM dbo.users WHERE email = ?";
        $checkStmt = sqlsrv_query($connect, $checkSql, [$email]);

        if ($checkStmt === false) {
            die(print_r(sqlsrv_errors(), true));
        }

        $existingUser = sqlsrv_fetch_array($checkStmt, SQLSRV_FETCH_ASSOC);
        sqlsrv_free_stmt($checkStmt);

        if ($existingUser) {
            $errorMsg = "An account with that email already exists. Please log in instead.";
        } else {
            $uploadErr = "";
            $uploadedAvatar = handle_avatar_upload("avatar", $uploadErr);

            if ($uploadErr !== "") {
                $errorMsg = $uploadErr;
            } else {
                $passwordHash = password_hash($password, PASSWORD_DEFAULT);
                $avatarPath = $uploadedAvatar ?? "default-avatar.png";

                $insertSql = "INSERT INTO dbo.users (
                    fullname, email, passwordhash, userrole, avatarpath,
                    preferredsports, skilllevel, bio, rankingpoints, matchesplayed, wins, isactive
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, 0, 0, 1)";

                $params = [
                    $fullname,
                    $email,
                    $passwordHash,
                    $userrole,
                    $avatarPath,
                    $preferredsports !== "" ? $preferredsports : null,
                    $skilllevel,
                    $bio !== "" ? $bio : null
                ];

                $insertStmt = sqlsrv_query($connect, $insertSql, $params);

                if ($insertStmt === false) {
                    die(print_r(sqlsrv_errors(), true));
                }

                sqlsrv_free_stmt($insertStmt);
                $successMsg = "Account created successfully! You can now log in.";

                $fullname = "";
                $email = "";
                $userrole = "Player";
                $preferredsports = "";
                $skilllevel = "All Levels";
                $bio = "";
            }
        }
    }
}

include "header.php";
include "navbar.php";
?>

<section class="section-dark">
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-12 col-md-8 col-lg-6">
                <div class="card sport-card p-3 p-md-4">
                    <div class="card-body">
                        <h2 class="section-title text-center mb-1">CREATE ACCOUNT</h2>
                        <p class="text-center text-light-muted small mb-4">
                            Join Set & Smash to book courts, join open plays, and track rankings.
                        </p>

                        <?php if ($errorMsg !== ""): ?>
                            <div class="alert alert-danger" role="alert">
                                <?php echo htmlspecialchars($errorMsg); ?>
                            </div>
                        <?php endif; ?>

                        <?php if ($successMsg !== ""): ?>
                            <div class="alert alert-success" role="alert">
                                <?php echo htmlspecialchars($successMsg); ?>
                                <a href="login.php" class="alert-link ms-1">Go to Login</a>
                            </div>
                        <?php endif; ?>

                        <form method="POST" action="register.php" enctype="multipart/form-data">
                            <div class="mb-3">
                                <label for="fullname" class="form-label text-white">Full Name *</label>
                                <input type="text" class="form-control bg-dark text-light border-secondary" id="fullname" name="fullname" value="<?php echo htmlspecialchars($fullname); ?>" required>
                            </div>

                            <div class="mb-3">
                                <label for="email" class="form-label text-white">Email Address *</label>
                                <input type="email" class="form-control bg-dark text-light border-secondary" id="email" name="email" value="<?php echo htmlspecialchars($email); ?>" required>
                            </div>

                            <div class="mb-3">
                                <label for="avatar" class="form-label text-white">Profile Picture (Optional)</label>
                                <input type="file" class="form-control bg-dark text-light border-secondary" id="avatar" name="avatar" accept="image/jpeg,image/png,image/webp">
                                <div class="form-text text-light-muted">JPG, PNG, or WEBP up to 2MB.</div>
                            </div>

                            <div class="row g-3 mb-3">
                                <div class="col-12 col-md-6">
                                    <label for="password" class="form-label text-white">Password *</label>
                                    <input type="password" class="form-control bg-dark text-light border-secondary" id="password" name="password" required>
                                </div>
                                <div class="col-12 col-md-6">
                                    <label for="confirm_password" class="form-label text-white">Confirm Password *</label>
                                    <input type="password" class="form-control bg-dark text-light border-secondary" id="confirm_password" name="confirm_password" required>
                                </div>
                            </div>

                            <div class="row g-3 mb-3">
                                <div class="col-12 col-md-6">
                                    <label for="userrole" class="form-label text-white">Account Type *</label>
                                    <select class="form-select bg-dark text-light border-secondary" id="userrole" name="userrole">
                                        <option value="Player" <?php echo ($userrole === "Player") ? "selected" : ""; ?>>Player</option>
                                        <option value="Manager" <?php echo ($userrole === "Manager") ? "selected" : ""; ?>>Venue Manager</option>
                                    </select>
                                </div>
                                <div class="col-12 col-md-6">
                                    <label for="skilllevel" class="form-label text-white">Skill Level</label>
                                    <select class="form-select bg-dark text-light border-secondary" id="skilllevel" name="skilllevel">
                                        <option value="All Levels" <?php echo ($skilllevel === "All Levels") ? "selected" : ""; ?>>All Levels</option>
                                        <option value="Beginner" <?php echo ($skilllevel === "Beginner") ? "selected" : ""; ?>>Beginner</option>
                                        <option value="Intermediate" <?php echo ($skilllevel === "Intermediate") ? "selected" : ""; ?>>Intermediate</option>
                                        <option value="Advanced" <?php echo ($skilllevel === "Advanced") ? "selected" : ""; ?>>Advanced</option>
                                    </select>
                                </div>
                            </div>

                            <div class="mb-3">
                                <label for="preferredsports" class="form-label text-white">Preferred Sports</label>
                                <input type="text" class="form-control bg-dark text-light border-secondary" id="preferredsports" name="preferredsports" placeholder="e.g., Pickleball, Badminton" value="<?php echo htmlspecialchars($preferredsports); ?>">
                            </div>

                            <div class="mb-4">
                                <label for="bio" class="form-label text-white">Short Bio</label>
                                <textarea class="form-control bg-dark text-light border-secondary" id="bio" name="bio" rows="2" placeholder="Tell fellow players about your game..."><?php echo htmlspecialchars($bio); ?></textarea>
                            </div>

                            <button type="submit" class="btn btn-green w-100 py-2">Register Account</button>
                        </form>

                        <p class="text-center text-light-muted small mt-3 mb-0">
                            Already have an account? <a href="login.php" class="text-green fw-bold">Log in here</a>
                        </p>
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>

<?php include "footer.php"; ?>