<?php
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';
require dirname(__DIR__) . '/vendor/yiisoft/yii2/Yii.php';

$config = require dirname(__DIR__) . '/config.php';
$config['components']['request'] = ['enableCookieValidation' => false];
$config['components']['response'] = ['format' => yii\web\Response::FORMAT_JSON];
$config['components']['urlManager'] = [
    'enablePrettyUrl' => true,
    'showScriptName' => false,
    'enableStrictParsing' => true,
    'rules' => ['GET health' => 'health/index'],
];

(new yii\web\Application($config))->run();
