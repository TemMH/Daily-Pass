<?php
declare(strict_types=1);

namespace app\controllers;

use Yii;
use yii\web\Controller;

final class HealthController extends Controller
{
    public function actionIndex(): array
    {
        Yii::$app->db->createCommand('SELECT 1')->queryScalar();

        return ['status' => 'ok'];
    }
}
