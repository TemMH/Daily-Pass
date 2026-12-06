<?php
declare(strict_types=1);

$name = getenv('DB_NAME');
$password = file_get_contents("/credentials/{$name}/password");
if ($password === false || $password === '') {
    throw new RuntimeException('Missing database password');
}

return [
    'dsn' => "mysql:host=db;dbname={$name};charset=utf8mb4",
    'username' => $name,
    'password' => $password,
];
