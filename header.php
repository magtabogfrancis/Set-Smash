<?php
if (!isset($pageTitle)) {
    $pageTitle = "Set & Smash";
}
$homeBodyClass = !empty($homeDarkNav) ? " class=\"smash-home-body\"" : "";
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($pageTitle); ?></title>

    <!-- Bootstrap 5 CSS CDN -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet">

    <!-- Font Awesome Icons -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">

    <!-- Custom CSS -->
    <link rel="stylesheet" href="style.css">
    <?php if (!empty($homeDarkNav)): ?>
    <style>
        body.smash-home-body {
            background-color: #131a17;
            color: #eef4f0;
        }
    </style>
    <?php endif; ?>
</head>
<body<?php echo $homeBodyClass; ?>>