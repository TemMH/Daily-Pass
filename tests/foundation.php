<?php
declare(strict_types=1);

foreach (['service', 'platform-mock'] as $name) {
    $response = file_get_contents("http://{$name}/health");
    if ($response === false || json_decode($response, true) !== ['status' => 'ok']) {
        throw new RuntimeException("Health check failed for {$name}");
    }
    echo "{$name} ready\n";
}
