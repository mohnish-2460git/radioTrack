<?php
$servername = "localhost";
$username   = "root";
$password   = "";                 // XAMPP default: empty, no space
$dbname     = "radiotrack_db";    // must match the name in phpMyAdmin exactly

try {
    $pdo = new PDO(
        "mysql:host=$servername;dbname=$dbname;charset=utf8mb4",
        $username,
        $password,
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]
    );
} catch (PDOException $e) {
    error_log("DB connection failed: " . $e->getMessage());  // goes to the Apache error log
    http_response_code(500);
    exit("Database connection failed. Please contact the administrator.");
}