<?php
declare(strict_types=1);

return [
    'id' => 'daily-pass',
    'basePath' => __DIR__,
    'components' => [
        'db' => ['class' => yii\db\Connection::class] + require '/infra/database.php',
    ],
];
