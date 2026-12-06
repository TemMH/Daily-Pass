<?php
declare(strict_types=1);

namespace app\controllers;

use app\billing\DailyBilling;
use app\carrier\Platform;
use Yii;
use yii\web\BadRequestHttpException;
use yii\web\Controller;

final class BillingController extends Controller
{
    public $enableCsrfValidation = false;

    private function billing(): DailyBilling
    {
        return new DailyBilling(Yii::$app->db, new Platform(), getenv('DAILY_FEE'));
    }

    private function number(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^tel:[0-9]{1,124}$/D', $value)) {
            throw new BadRequestHttpException('Invalid MSISDN');
        }
        return $value;
    }

    public function actionRun(): array
    {
        $params = Yii::$app->request->bodyParams;
        if (array_diff(array_keys($params), ['msisdn'])) {
            throw new BadRequestHttpException('Only the optional msisdn filter is supported');
        }
        return $this->billing()->run(array_key_exists('msisdn', $params) ? $this->number($params['msisdn']) : null);
    }

    public function actionAudit(mixed $msisdn, mixed $day): array
    {
        if (!is_string($day) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $day, $parts)
            || !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1])) {
            throw new BadRequestHttpException('Invalid billing day');
        }
        return $this->billing()->audit($this->number($msisdn), $day);
    }
}
