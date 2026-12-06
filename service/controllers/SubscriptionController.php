<?php
declare(strict_types=1);

namespace app\controllers;

use app\carrier\Platform;
use app\subscriptions\Lifecycle;
use Yii;
use yii\web\BadRequestHttpException;
use yii\web\Controller;
use yii\web\ForbiddenHttpException;

final class SubscriptionController extends Controller
{
    public $enableCsrfValidation = false;
    private const ACK = ['statusCode' => 'S1000', 'statusDetail' => 'Success'];

    private function lifecycle(): Lifecycle
    {
        return new Lifecycle(Yii::$app->db, new Platform(), json_decode(getenv('SUBSCRIBER_ALIASES') ?: '{}', true, flags: JSON_THROW_ON_ERROR));
    }

    private function number(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^tel:[0-9]{1,124}$/D', $value)) {
            throw new BadRequestHttpException('Expected tel: followed by digits');
        }
        return $value;
    }

    public function actionOptIn(): array
    {
        return $this->lifecycle()->optIn($this->number(Yii::$app->request->getBodyParam('msisdn')));
    }

    public function actionStatus(): array
    {
        return $this->lifecycle()->status($this->number(Yii::$app->request->get('msisdn')));
    }

    private function callback(array $fields): array
    {
        $input = Yii::$app->request->bodyParams;
        foreach (array_merge(['applicationId', 'version'], $fields) as $field) {
            if (!is_string($input[$field] ?? null) || $input[$field] === '' || strlen($input[$field]) > 255) {
                throw new BadRequestHttpException("Invalid {$field}");
            }
        }
        if (!hash_equals(trim(file_get_contents('/credentials/platform/applicationId')), $input['applicationId'])) {
            throw new ForbiddenHttpException('Unknown application');
        }
        return $input;
    }

    public function actionNotification(): array
    {
        $input = $this->callback(['subscriberId', 'frequency', 'status', 'timeStamp']);
        if (!in_array($input['status'], ['REGISTERED', 'UNREGISTERED', 'PENDING', 'CHARGE'], true)) {
            throw new BadRequestHttpException('Unknown subscription status');
        }
        $raw = $input['timeStamp'];
        $parts = date_parse($raw);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/D', $raw)
            || $parts['warning_count'] || $parts['error_count']) {
            throw new BadRequestHttpException('Expected an ISO 8601 timestamp with timezone');
        }
        $utc = (new \DateTimeImmutable($raw))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
        $this->lifecycle()->notification($input['applicationId'], $input['subscriberId'], $input['frequency'], $input['status'], $utc);
        return self::ACK;
    }

    public function actionSms(): array
    {
        $input = $this->callback(['sourceAddress', 'message', 'encoding']);
        $number = $this->number($input['sourceAddress']);
        if (strtoupper(trim($input['message'])) === 'STOP') {
            $this->lifecycle()->stop($number);
        }
        return self::ACK;
    }
}
