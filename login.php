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

$pageTitle = "Login | Set & Smash";
$errorMsg = isset($_GET["error"]) ? trim($_GET["error"]) : "";
$infoMsg = isset($_GET["message"]) ? trim($_GET["message"]) : "";
$email = "";

if (is_logged_in()) {
    if (is_admin()) {
        header("Location: admindashboard.php");
    } else {
        header("Location: playerdashboard.php");
    }
    exit();
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $email = strtolower(trim($_POST["email"] ?? ""));
    $password = $_POST["password"] ?? "";

    if ($email === "" || $password === "") {
        $errorMsg = "Please enter both your email address and password.";
    } else {
        $sql = "SELECT userid, fullname, email, passwordhash, userrole, avatarpath, isactive
                FROM dbo.users
                WHERE LOWER(LTRIM(RTRIM(email))) = ?";
        $stmt = sqlsrv_query($connect, $sql, [$email]);

        if ($stmt === false) {
            die(print_r(sqlsrv_errors(), true));
        }

        $user = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC);
        sqlsrv_free_stmt($stmt);

        if (!$user || !password_verify($password, (string)($user["passwordhash"] ?? ""))) {
            $errorMsg = "Invalid email or password.";
        } elseif ((int)($user["isactive"] ?? 0) !== 1) {
            $errorMsg = "This account is currently inactive. Please contact an administrator.";
        } else {
            session_regenerate_id(true);
            $_SESSION["userid"] = $user["userid"];
            $_SESSION["fullname"] = $user["fullname"];
            $_SESSION["email"] = $user["email"];
            $_SESSION["userrole"] = $user["userrole"];
            $_SESSION["avatarpath"] = $user["avatarpath"];

            if (is_admin()) {
                header("Location: admindashboard.php");
            } else {
                header("Location: playerdashboard.php");
            }
            exit();
        }
    }
}

include "header.php";
include "navbar.php";
?>

<section class="section-dark">
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-12 col-md-6 col-lg-5">
                <div class="card sport-card p-3 p-md-4">
                    <div class="card-body">
                        <h2 class="section-title text-center mb-1">MEMBER LOGIN</h2>
                        <p class="text-center text-light-muted small mb-4">
                            Sign in to your Set & Smash account.
                        </p>

                        <?php if ($infoMsg !== ""): ?>
                            <div class="alert alert-info" role="alert">
                                <?php echo htmlspecialchars($infoMsg); ?>
                            </div>
                        <?php endif; ?>

                        <?php if ($errorMsg !== ""): ?>
                            <div class="alert alert-danger" role="alert">
                                <?php echo htmlspecialchars($errorMsg); ?>
                            </div>
                        <?php endif; ?>

                        <form method="POST" action="login.php">
                            <div class="mb-3">
                                <label for="email" class="form-label text-white">Email Address</label>
                                <input type="email" class="form-control bg-dark text-light border-secondary" id="email" name="email" value="<?php echo htmlspecialchars($email); ?>" required>
                            </div>

                            <div class="mb-4">
                                <label for="password" class="form-label text-white">Password</label>
                                <input type="password" class="form-control bg-dark text-light border-secondary" id="password" name="password" required>
                            </div>

                            <button type="submit" class="btn btn-green w-100 py-2">Login</button>
                        </form>

                        <p class="text-center text-light-muted small mt-3 mb-0">
                            New to Set & Smash? <a href="register.php" class="text-green fw-bold">Create an account</a>
                        </p>
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>

<?php include "footer.php"; ?>