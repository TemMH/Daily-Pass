<?php
declare(strict_types=1);

namespace app\subscriptions;

use app\carrier\Platform;
use yii\db\Connection;
use yii\db\Query;
use yii\web\NotFoundHttpException;
use yii\web\ServiceUnavailableHttpException;

final class Lifecycle
{
    public function __construct(
        private Connection $db,
        private Platform $platform,
        private array $aliases,
    ) {}

    public function status(string $number): array
    {
        $row = $this->find($number);
        if (!$row) {
            throw new NotFoundHttpException('Unknown subscription');
        }
        return ['msisdn' => $number, 'subscriberId' => $row['subscriber_id'], 'state' => $row['state']];
    }

    public function optIn(string $number): array
    {
        return $this->locked($number, function () use ($number) {
            $row = $this->ensure($number);
            if ($row['cancel_pending']) {
                $this->finishStop($row);
            }
            if ($row['stopped']) {
                $this->deliverSms($number);
            }
            if ($row['state'] !== 'ACTIVE') {
                $this->platform->register($row['subscriber_id'], true);
                $this->update($number, [
                    'state' => 'ACTIVE', 'stopped' => 0, 'pending_sms' => 'welcome',
                    'event_time' => new \yii\db\Expression('UTC_TIMESTAMP(6)'),
                ]);
            }
            $this->deliverSms($number);
            return $this->status($number);
        });
    }

    public function stop(string $number): void
    {
        $this->locked($number, function () use ($number) {
            $row = $this->ensure($number);
            if (!$row['stopped']) {
                $this->update($number, [
                    'state' => 'INACTIVE', 'stopped' => 1, 'cancel_pending' => 1, 'pending_sms' => null,
                    'event_time' => new \yii\db\Expression('UTC_TIMESTAMP(6)'),
                ]);
                $row['cancel_pending'] = true;
            }
            if ($row['cancel_pending']) {
                $this->finishStop($row);
            }
            $this->deliverSms($number);
        });
    }

    private function finishStop(array $row): void
    {
        $this->platform->register($row['subscriber_id'], false);
        $this->update($row['msisdn'], ['cancel_pending' => 0, 'pending_sms' => 'goodbye']);
    }

    private function deliverSms(string $number): void
    {
        $kind = $this->find($number)['pending_sms'];
        if ($kind !== null) {
            $this->platform->sms($number, $kind === 'welcome' ? 'Welcome to Daily Pass. Text STOP to cancel.' : 'Your Daily Pass has been cancelled.');
            $this->update($number, ['pending_sms' => null]);
        }
    }

    public function notification(string $application, string $subscriber, string $frequency, string $status, string $time): void
    {
        $key = hash('sha256', json_encode([$application, $subscriber, $frequency, $status, $time], JSON_THROW_ON_ERROR));
        $number = (new Query())->select('msisdn')->from('subscription')->where(['subscriber_id' => $subscriber])->scalar($this->db)
            ?: array_search($subscriber, $this->aliases, true);
        if (!$number && preg_match('/^tel:[0-9]{1,124}$/D', $subscriber)) {
            $number = $subscriber;
        }
        $event = ['event_key' => $key, 'subscriber_id' => $subscriber, 'status' => $status, 'event_time' => $time];
        if (!$number) {
            $this->db->createCommand()->upsert('subscription_event', $event + ['outcome' => 'unknown_alias'], false)->execute();
            return;
        }

        $this->locked($number, function () use ($event, $number, $status, $time) {
            $this->db->transaction(function () use ($event, $number, $status, $time) {
                if ((new Query())->from('subscription_event')->where(['event_key' => $event['event_key']])->exists($this->db)) {
                    return;
                }
                $outcome = 'ignored';
                if (in_array($status, ['REGISTERED', 'UNREGISTERED'], true)) {
                    $row = $this->ensure($number);
                    $register = $status === 'REGISTERED';
                    $newer = $time > ($row['event_time'] ?? '') || (!$register && $time === $row['event_time']);
                    if ($newer && (!$register || !$row['stopped'])) {
                        $this->update($number, ['state' => $register ? 'ACTIVE' : 'INACTIVE', 'event_time' => $time]);
                        $outcome = 'applied';
                    }
                }
                $this->db->createCommand()->insert('subscription_event', $event + ['outcome' => $outcome])->execute();
            });
        });
    }

    private function ensure(string $number): array
    {
        $row = $this->find($number);
        if (!$row) {
            $this->db->createCommand()->insert('subscription', [
                'msisdn' => $number, 'subscriber_id' => $this->aliases[$number] ?? $number,
            ])->execute();
            $row = $this->find($number);
        }
        return $row;
    }

    private function find(string $number): array|false
    {
        return (new Query())->from('subscription')->where(['msisdn' => $number])->one($this->db);
    }

    private function update(string $number, array $fields): void
    {
        $this->db->createCommand()->update('subscription', $fields, ['msisdn' => $number])->execute();
    }

    private function locked(string $number, callable $work): mixed
    {
        $params = [':key' => hash('sha256', 'daily-pass:' . $number)];
        if ((int)$this->db->createCommand('SELECT GET_LOCK(:key, 10)', $params)->queryScalar() !== 1) {
            throw new ServiceUnavailableHttpException('Subscription is busy');
        }
        try {
            return $work();
        } finally {
            $this->db->createCommand('SELECT RELEASE_LOCK(:key)', $params)->queryScalar();
        }
    }
}
