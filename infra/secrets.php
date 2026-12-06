<?php
declare(strict_types=1);

foreach (['root', 'daily_pass', 'carrier_mock'] as $name) {
    $file = "/credentials/{$name}/password";
    if (is_file($file)) {
        continue;
    }
    $password = bin2hex(random_bytes(32));
    if (file_put_contents($file . '.tmp', $password) !== strlen($password)
        || !rename($file . '.tmp', $file)) {
        throw new RuntimeException("Cannot initialize credentials for {$name}");
    }
}
