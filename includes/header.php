<?php

$user      = current_user();
$pageTitle = $pageTitle ?? 'RadioTrack';
$forced    = !empty($user['must_change_password']);   // hide menu until password is changed
$current   = basename($_SERVER['SCRIPT_NAME']);

// [label, file, roles allowed to see the link]
$menu = [
    ['Dashboard',    'dashboard.php',            ['admin', 'producer', 'rj', 'technician']],
    ['Schedule',     'calendar.php',             ['admin', 'producer', 'rj', 'technician']],
    ['Interviews',   'interview_scheduling.php', ['admin', 'producer']],
    ['Guests',       'guests.php',               ['admin', 'producer']],
    ['Preparation',  'preparation.php',          ['admin', 'producer', 'rj']],
    ['Availability', 'availability.php',         ['admin', 'rj']],
    ['Leave',        'leave.php',                ['admin', 'rj', 'technician']],
    ['Staff',        'staff.php',                ['admin']],
    ['Reports',      'reports.php',              ['admin']],
];
$showNav = $user && !$forced;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($pageTitle) ?> | RadioTrack</title>
    <script>document.documentElement.classList.add('js');</script>
    <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/style.css">
</head>
<body class="<?= e($bodyClass ?? '') ?>">
<a class="skip-link" href="#main">Skip to main content</a>

<header class="site-header">
    <a class="brand" href="<?= BASE_URL ?>/<?= $user ? 'dashboard.php' : 'login.php' ?>">
        <span class="on-air" aria-hidden="true"></span>RadioTrack
    </a>

    <?php if ($showNav): ?>
        <button class="nav-toggle" type="button" aria-expanded="false" aria-controls="main-nav">
            <span class="nav-toggle-icon" aria-hidden="true">&#9776;</span> Menu
        </button>

        <nav id="main-nav" class="main-nav" aria-label="Main navigation">
            <ul>
                <?php foreach ($menu as [$label, $file, $roles]): ?>
                    <?php if (has_role(...$roles)): ?>
                        <li>
                            <a href="<?= BASE_URL ?>/<?= e($file) ?>"
                               <?= $current === $file ? 'class="active" aria-current="page"' : '' ?>>
                                <?= e($label) ?>
                            </a>
                        </li>
                    <?php endif; ?>
                <?php endforeach; ?>
            </ul>
        </nav>
    <?php endif; ?>

    <div class="user-box">
        <?php if ($user): ?>
            <?php if ($forced): ?>
                <span class="user-name"><?= e($user['full_name']) ?></span>
            <?php else: ?>
                <a class="user-name<?= $current === 'profile.php' ? ' active' : '' ?>"
                   href="<?= BASE_URL ?>/profile.php"
                   title="My profile"><?= e($user['full_name']) ?> <small>(<?= e($user['role']) ?>)</small></a>
            <?php endif; ?>
            <form method="post" action="<?= BASE_URL ?>/logout.php">
                <?= csrf_field() ?>
                <button type="submit" class="btn-logout">Logout</button>
            </form>
        <?php elseif ($current !== 'login.php'): ?>
            <a class="user-name" href="<?= BASE_URL ?>/login.php">Staff Login</a>
        <?php else : ?>
              <a class="user-name" href="<?= BASE_URL ?>/index.php">Main Page</a>
        <?php endif; ?>
         
    </div>
</header>

<main id="main" class="container">