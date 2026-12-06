<?php
declare(strict_types=1);

foreach (['root/password', 'daily_pass/password', 'carrier_mock/password', 'platform/password', 'platform/applicationId'] as $key) {
    $file = "/credentials/{$key}";
    if (is_file($file)) {
        continue;
    }
    $password = bin2hex(random_bytes(32));
    if (file_put_contents($file . '.tmp', $password) !== strlen($password)
        || !rename($file . '.tmp', $file)) {
        throw new RuntimeException("Cannot initialize credentials for {$key}");
    }
}
