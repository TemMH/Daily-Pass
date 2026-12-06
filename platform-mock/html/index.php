<?php
declare(strict_types=1);

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'GET' || parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) !== '/health') {
    http_response_code(404);
    echo json_encode(['error' => 'Route not found']);
    return;
}

$database = new PDO(...require '/infra/database.php');
$database->query('SELECT 1');
echo json_encode(['status' => 'ok']);
