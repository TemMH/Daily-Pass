<?php
declare(strict_types=1);

$rootPassword = file_get_contents('/credentials/root/password');
$mysql = new PDO('mysql:host=db;charset=utf8mb4', 'root', $rootPassword);

foreach (['daily_pass', 'carrier_mock'] as $schema) {
    $password = file_get_contents("/credentials/{$schema}/password");
    if ($password === false || $password === '') {
        throw new RuntimeException("Missing credentials for {$schema}");
    }
    $mysql->exec("CREATE DATABASE IF NOT EXISTS `{$schema}` CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
    $mysql->exec("CREATE USER IF NOT EXISTS '{$schema}'@'%' IDENTIFIED BY " . $mysql->quote($password));
    // MySQL treats underscores as wildcards in database-level grants.
    $grantSchema = str_replace('_', '\\_', $schema);
    $mysql->exec("GRANT ALL ON `{$grantSchema}`.* TO '{$schema}'@'%'");
}
