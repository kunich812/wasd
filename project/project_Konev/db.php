<?php
declare(strict_types=1);

$host = 'localhost';
$db   = 'project_Konev';
$user = 'admin';
$pass = 'admin';
$charset = 'utf8mb4';

$conn = new mysqli($host, $user, $pass, $db);
if ($conn->connect_error) {
    error_log('DB connect error: ' . $conn->connect_error);
    http_response_code(500);
    exit('Ошибка подключения к базе данных.');
}
$conn->set_charset($charset);