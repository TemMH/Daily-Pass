<?php
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';
require dirname(__DIR__) . '/vendor/yiisoft/yii2/Yii.php';

$config = require dirname(__DIR__) . '/config.php';
$config['components']['request'] = ['enableCookieValidation' => false, 'parsers' => ['application/json' => yii\web\JsonParser::class]];
$config['components']['response'] = ['format' => yii\web\Response::FORMAT_JSON];
$config['components']['urlManager'] = [
    'enablePrettyUrl' => true,
    'showScriptName' => false,
    'enableStrictParsing' => true,
    'rules' => [
        'POST jobs/daily-charge' => 'billing/run',
        'GET billing/audit' => 'billing/audit',
        'GET health' => 'health/index',
        'POST subscriptions' => 'subscription/opt-in',
        'GET subscriptions' => 'subscription/status',
        'POST webhooks/subscription' => 'subscription/notification',
        'POST webhooks/sms' => 'subscription/sms',
    ],
];

(new yii\web\Application($config))->run();
