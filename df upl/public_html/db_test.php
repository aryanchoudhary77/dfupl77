<?php

$host = "srv1874.hstgr.io";
$db   = "u381218126_dreamfield";
$user = "u381218126_dreamfield";
$pass = "Aryan@7821";

try {
    $pdo = new PDO(
        "mysql:host=$host;dbname=$db;charset=utf8mb4",
        $user,
        $pass
    );
    echo "Connected Successfully";
} catch (PDOException $e) {
    die("Connection Failed: " . $e->getMessage());
}