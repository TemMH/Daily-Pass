<?php
declare(strict_types=1);

namespace app\billing;

use app\carrier\Platform;
use app\subscriptions\SubscriberLock;
use DateTimeImmutable;
use DateTimeZone;
use yii\db\Connection;
use yii\db\Query;

final class DailyBilling
{
    public function __construct(
        private Connection $db,
        private Platform $platform,
        private string $fee,
        private ?\Closure $clock = null,
    ) {
        if (!preg_match('/^(0|[1-9][0-9]{0,9})\.[0-9]{2}$/D', $fee) || $fee === '0.00') {
            throw new \InvalidArgumentException('Daily fee must be a positive two-decimal amount');
        }
    }

    private function now(): DateTimeImmutable
    {
        return $this->clock ? ($this->clock)() : new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    public function run(?string $number = null): array
    {
        $day = $this->now()->format('Y-m-d');
        $pending = (new Query())->select('subscription_id')->from('daily_charge')->where(['receipt_status' => 'PENDING']);
        $candidates = (new Query())->select('msisdn')->from('subscription')
            ->where(['or', ['state' => 'ACTIVE'], ['id' => $pending]])->andFilterWhere(['msisdn' => $number]);
        $sent = 0;
        foreach ($candidates->orderBy('id')->each(100, $this->db) as $candidate) {
            $msisdn = $candidate['msisdn'];
            $sent += SubscriberLock::run($this->db, $msisdn, function () use ($msisdn, $day) {
                $subscriber = (new Query())->from('subscription')->where(['msisdn' => $msisdn])->one($this->db);
                $attempted = $subscriber['state'] === 'ACTIVE' && $this->attempt($subscriber, $day);
                $this->deliverReceipts($subscriber);
                return (int)$attempted;
            });
        }
        return ['billingDay' => $day, 'attempted' => $sent];
    }

    private function attempt(array $subscriber, string $day): bool
    {
        $now = $this->now();
        if ($now->format('Y-m-d') !== $day) {
            return false;
        }
        $where = ['subscription_id' => $subscriber['id'], 'billing_day' => $day];
        $charge = (new Query())->from('daily_charge')->where($where)->one($this->db);
        if (!$charge) {
            $this->db->createCommand()->insert('daily_charge', $where + [
                'external_id' => hash('sha256', "daily-pass/{$subscriber['id']}/{$day}"),
                'amount' => $this->fee, 'status' => 'READY',
            ])->execute();
            $charge = (new Query())->from('daily_charge')->where($where)->one($this->db);
        }
        if (!in_array($charge['status'], ['READY', 'RETRY'], true)
            || $charge['next_attempt_at'] > $now->format('Y-m-d H:i:s')) {
            return false;
        }
        $sequence = (int)$charge['attempt_count'] + 1;
        $attempt = ['charge_id' => $charge['id'], 'sequence_no' => $sequence];
        // Commit the attempt before sending. A crash consumes its slot and preserves the same key.
        $this->db->transaction(function () use ($charge, $attempt, $sequence, $now) {
            $this->db->createCommand()->insert('charge_attempt', $attempt + [
                'status_code' => 'UNCONFIRMED', 'attempted_at' => $now->format('Y-m-d H:i:s.u'),
            ])->execute();
            $this->setCharge($charge['id'], [
                'attempt_count' => $sequence, 'status' => $sequence === 3 ? 'UNKNOWN' : 'RETRY', 'next_attempt_at' => null,
            ]);
        });

        try {
            $response = $this->platform->debit($subscriber['subscriber_id'], $charge['external_id'], $charge['amount']);
        } catch (\RuntimeException) {
            $response = [];
        }
        $code = ($response['externalTrxId'] ?? null) === $charge['external_id'] ? $response['statusCode'] : 'UNCONFIRMED';
        $reference = $response['referenceId'] ?? null;
        if ($code === 'S1000' && (!is_string($reference) || $reference === '' || strlen($reference) > 255)) {
            $code = 'UNCONFIRMED';
        }
        $reference = $code === 'S1000' ? $reference : null;
        $fields = $this->outcome($code, $sequence);
        $this->db->transaction(function () use ($code, $reference, $fields, $charge, $attempt, $subscriber) {
            $this->db->createCommand()->update('charge_attempt', [
                'status_code' => substr($code, 0, 32), 'reference_id' => $reference,
            ], $attempt)->execute();
            $this->setCharge($charge['id'], $fields + ['reference_id' => $reference]);
            if ($code === 'E1308') {
                $this->db->createCommand()->update('subscription', ['state' => 'SUSPENDED'], ['id' => $subscriber['id']])->execute();
            }
        });
        return true;
    }

    private function outcome(string $code, int $sequence): array
    {
        if ($code === 'S1000') {
            return ['status' => 'PAID', 'receipt_status' => 'PENDING'];
        }
        $delays = match ($code) {
            'E1326' => [300, 900],
            'E1318' => [10, 30],
            'UNCONFIRMED' => [0, 0],
            default => [],
        };
        if (isset($delays[$sequence - 1])) {
            $seconds = $delays[$sequence - 1];
            return ['status' => 'RETRY', 'next_attempt_at' => $this->now()->modify("+{$seconds} seconds")->format('Y-m-d H:i:s')];
        }
        return ['status' => in_array($code, ['E1308', 'E1318', 'E1326'], true) ? 'DECLINED' : 'UNKNOWN'];
    }

    private function setCharge(int|string $id, array $fields): void
    {
        $this->db->createCommand()->update('daily_charge', $fields, ['id' => $id])->execute();
    }

    private function deliverReceipts(array $subscriber): void
    {
        $pending = (new Query())->from('daily_charge')->where(['subscription_id' => $subscriber['id'], 'receipt_status' => 'PENDING']);
        foreach ($pending->all($this->db) as $charge) {
            // MT SMS has no idempotency key. An interrupted send requires reconciliation.
            $this->setCharge($charge['id'], ['receipt_status' => 'UNKNOWN']);
            try {
                $this->platform->sms($subscriber['msisdn'], "Daily Pass: {$charge['amount']} XTS. Reference: {$charge['reference_id']}");
            } catch (\yii\web\HttpException) {
                continue;
            }
            $this->setCharge($charge['id'], ['receipt_status' => 'SENT']);
        }
    }

    public function audit(string $number, string $day): array
    {
        $charge = (new Query())->from(['c' => 'daily_charge'])->innerJoin(['s' => 'subscription'], 's.id=c.subscription_id')
            ->select(['c.id', 'status' => 'c.status', 'amount', 'externalTrxId' => 'external_id', 'referenceId' => 'reference_id',
                'nextAttemptAt' => 'next_attempt_at', 'receiptStatus' => 'receipt_status'])
            ->where(['s.msisdn' => $number, 'billing_day' => $day])->one($this->db);
        $attempts = [];
        if ($charge) {
            $attempts = (new Query())->from('charge_attempt')->select(['sequence' => 'sequence_no', 'statusCode' => 'status_code',
                'referenceId' => 'reference_id', 'timestamp' => 'attempted_at'])->where(['charge_id' => $charge['id']])
                ->orderBy('sequence_no')->all($this->db);
            foreach ($attempts as &$attempt) {
                $attempt['externalTrxId'] = $charge['externalTrxId'];
            }
            unset($attempt, $charge['id']);
            if ($day < $this->now()->format('Y-m-d') && $charge['status'] === 'RETRY') {
                $charge['status'] = end($attempts)['statusCode'] === 'UNCONFIRMED' ? 'UNKNOWN' : 'EXPIRED';
                $charge['nextAttemptAt'] = null;
            }
        }
        return ['msisdn' => $number, 'billingDay' => $day, 'currency' => 'XTS', 'charge' => $charge ?: null, 'attempts' => $attempts];
    }
}
