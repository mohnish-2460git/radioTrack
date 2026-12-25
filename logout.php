<?php
require_once __DIR__ . '/includes/auth.php';

// POST + CSRF so another website cannot log users out by loading an image/link
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    logout_user();
    header('Location: ' . BASE_URL . '/login.php?loggedout=1');
    exit;
}

redirect(is_logged_in() ? 'dashboard.php' : 'login.php');