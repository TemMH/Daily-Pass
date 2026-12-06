<?php
declare(strict_types=1);

namespace app\subscriptions;

use yii\db\Connection;
use yii\web\ServiceUnavailableHttpException;

final class SubscriberLock
{
    public static function run(Connection $db, string $number, callable $work): mixed
    {
        $params = [':key' => hash('sha256', 'daily-pass:' . $number)];
        if ((int)$db->createCommand('SELECT GET_LOCK(:key, 10)', $params)->queryScalar() !== 1) {
            throw new ServiceUnavailableHttpException('Subscription is busy');
        }
        try {
            return $work();
        } finally {
            $db->createCommand('SELECT RELEASE_LOCK(:key)', $params)->queryScalar();
        }
    }
}
