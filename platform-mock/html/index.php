<?php
declare(strict_types=1);

require '/infra/carrier.php';
require dirname(__DIR__) . '/platform.php';

header('Content-Type: application/json');
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];
$db = new PDO(...require '/infra/database.php');

try {
    if ($method === 'GET' && $path === '/health') {
        $db->query('SELECT 1');
        $result = ['status' => 'ok'];
    } elseif ($method === 'GET' && $path === '/demo/journal') {
        $query = $db->prepare('SELECT message FROM sms WHERE destination = ? ORDER BY id');
        $query->execute([$_GET['msisdn'] ?? '']);
        $result = ['messages' => $query->fetchAll(PDO::FETCH_COLUMN)];
    } elseif ($method === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($input)) {
            throw new InvalidArgumentException('Expected an object');
        }
        $result = match ($path) {
            '/subscription/send', '/sms/send' => platformRequest($db, $path, $input),
            '/demo/notification', '/demo/mo' => pushCallback($path, $input),
            default => null,
        };
    } else {
        $result = null;
    }
    if ($result === null) {
        http_response_code(404);
        $result = ['error' => 'Route not found'];
    }
} catch (InvalidArgumentException|JsonException $error) {
    http_response_code(400);
    $result = ['error' => 'Invalid request'];
} catch (RuntimeException $error) {
    http_response_code(502);
    $result = ['error' => 'Platform operation failed'];
}
echo json_encode($result, JSON_THROW_ON_ERROR);
