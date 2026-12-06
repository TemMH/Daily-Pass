<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class BillingTest extends TestCase
{
    private string $number;

    protected function setUp(): void
    {
        $this->number = 'tel:0000' . random_int(100000000000, 999999999999);
        $this->http('service/subscriptions', ['msisdn' => $this->number]);
    }

    private function http(string $path, ?array $payload = null): array
    {
        $context = stream_context_create(['http' => [
            'method' => $payload === null ? 'GET' : 'POST',
            'header' => 'Content-Type: application/json',
            'content' => $payload === null ? '' : json_encode($payload, JSON_THROW_ON_ERROR),
            'timeout' => 15,
        ]]);
        return json_decode(file_get_contents("http://{$path}", false, $context), true, flags: JSON_THROW_ON_ERROR);
    }

    private function runJob(): void
    {
        $this->http('service/jobs/daily-charge', ['msisdn' => $this->number]);
    }

    private function audit(): array
    {
        return $this->http('service/billing/audit?' . http_build_query(['msisdn' => $this->number, 'day' => gmdate('Y-m-d')]));
    }

    private function ledger(): array
    {
        return $this->http('platform-mock/demo/debits?subscriberId=' . urlencode($this->number));
    }

    private function scenario(string $code, ?string $pause = null): void
    {
        $this->http('platform-mock/demo/debit-scenario', ['subscriberId' => $this->number, 'code' => $code, 'pauseAt' => $pause]);
    }

    private function clockedJob(DateTimeImmutable $now, string $fee = '5.00'): array
    {
        require_once '/var/www/vendor/autoload.php';
        require_once '/var/www/vendor/yiisoft/yii2/Yii.php';
        Yii::setAlias('@app', '/var/www');
        $db = new yii\db\Connection(require '/infra/database.php');
        $billing = new app\billing\DailyBilling($db, new app\carrier\Platform(), $fee, static fn() => $now);
        return $billing->run($this->number);
    }

    public function testGraceAndNewDayUseDistinctLogicalCharges(): void
    {
        $start = new DateTimeImmutable('today 00:01 UTC');
        $this->scenario('E1326');
        $this->clockedJob($start);
        self::assertSame(0, $this->clockedJob($start->modify('+299 seconds'))['attempted']);
        $this->clockedJob($start->modify('+300 seconds'));
        self::assertSame(0, $this->clockedJob($start->modify('+1199 seconds'))['attempted']);
        $this->scenario('S1000');
        $this->clockedJob($start->modify('+1200 seconds'), '7.00');
        $audit = $this->audit();
        self::assertSame(['E1326','E1326','S1000'], array_column($audit['attempts'], 'statusCode'));
        self::assertCount(1, array_unique(array_column($audit['attempts'], 'externalTrxId')));
        self::assertSame('5.00', $this->ledger()[0]['amount']);
        $this->clockedJob($start->modify('+1 day'));
        self::assertCount(2, array_unique(array_column($this->ledger(), 'externalTrxId')));
    }

    public function testThrottlingStopsAfterThreeAttempts(): void
    {
        $time = new DateTimeImmutable('today 00:01 UTC');
        $this->scenario('E1318');
        foreach ([0 => 1, 9 => 0, 10 => 1, 39 => 0, 40 => 1, 90 => 0] as $seconds => $expected) {
            self::assertSame($expected, $this->clockedJob($time->modify("+{$seconds} seconds"))['attempted']);
        }
        self::assertSame('DECLINED', $this->audit()['charge']['status']);
        self::assertSame([], $this->ledger());
    }

    public function testInsufficientBalanceCanExhaustGraceWithoutSuspending(): void
    {
        $time = new DateTimeImmutable('today 00:01 UTC');
        $this->scenario('E1326');
        foreach ([0, 300, 1200, 1500] as $seconds) {
            $this->clockedJob($time->modify("+{$seconds} seconds"));
        }
        self::assertCount(3, $this->audit()['attempts']);
        self::assertSame('ACTIVE', $this->http('service/subscriptions?msisdn=' . urlencode($this->number))['state']);
    }

    public function testLostDebitResponseIsNotChargedAgain(): void
    {
        $this->scenario('DROP_RESPONSE');
        $this->runJob();
        $this->runJob();
        $this->runJob();
        $audit = $this->audit();
        self::assertSame(['UNCONFIRMED', 'E1337'], array_column($audit['attempts'], 'statusCode'));
        self::assertSame('UNKNOWN', $audit['charge']['status']);
        self::assertNull($audit['charge']['referenceId']);
        self::assertCount(1, $this->ledger());
    }

    public function testPermanentErrorSuspendsSubscription(): void
    {
        $this->scenario('E1308');
        $this->runJob();
        $this->runJob();
        self::assertCount(1, $this->audit()['attempts']);
        self::assertSame('SUSPENDED', $this->http('service/subscriptions?msisdn=' . urlencode($this->number))['state']);
        self::assertSame([], $this->ledger());
    }

    public function testInvalidAmountCannotBeCharged(): void
    {
        foreach (['0.00','-5.00','5','5.000','1e2'] as $fee) {
            try {
                $this->clockedJob(new DateTimeImmutable('now'), $fee);
                self::fail('Invalid fee accepted');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('fee', $e->getMessage());
            }
        }
        self::assertSame([], $this->ledger());
    }

    private function startRequest(string $path, array $fields)
    {
        [$host, $route] = explode('/', $path, 2);
        $socket = stream_socket_client("tcp://{$host}:80");
        stream_set_timeout($socket, 12);
        $body = json_encode($fields, JSON_THROW_ON_ERROR);
        fwrite($socket, "POST /{$route} HTTP/1.1\r\nHost: {$host}\r\nContent-Type: application/json\r\nConnection: close\r\nContent-Length: " . strlen($body) . "\r\n\r\n" . $body);
        return $socket;
    }

    private function overlap(string $pause, bool $secondIsStop): void
    {
        $this->scenario('S1000', $pause);
        $job = ['service/jobs/daily-charge', ['msisdn' => $this->number]];
        $stop = ['platform-mock/demo/mo', ['sourceAddress' => $this->number, 'message' => 'STOP']];
        $first = $this->startRequest(...($pause === 'stop' ? $stop : $job));
        $deadline = microtime(true) + 2.5;
        do {
            $gate = $this->http('platform-mock/demo/debit-scenario?subscriberId=' . urlencode($this->number));
            if ($gate['waiting']) {
                break;
            }
            usleep(10000);
        } while (microtime(true) < $deadline);
        self::assertTrue((bool)$gate['waiting'], 'First request reached the operator gate');
        $second = $this->startRequest(...($secondIsStop ? $stop : $job));
        if ($pause === 'stop') {
            // The local opt-out is durable while the carrier still holds the first request.
            self::assertStringContainsString(' 200 ', fgets($second));
            stream_get_contents($second);
            fclose($second);
            $responses = [$first];
        } else {
            // Wait until the second HTTP worker actually contends for this subscriber.
            $db = new PDO(...require '/infra/database.php');
            $query = $db->prepare("SELECT COUNT(*) FROM information_schema.processlist
                WHERE id <> CONNECTION_ID() AND info LIKE 'SELECT GET_LOCK(%' AND info LIKE ?");
            do {
                $query->execute(['%' . hash('sha256', 'daily-pass:' . $this->number) . '%']);
                $waiting = (bool)$query->fetchColumn();
                if (!$waiting) {
                    usleep(10000);
                }
            } while (!$waiting && microtime(true) < $deadline);
            self::assertTrue($waiting, 'Second worker reached the subscriber lock');
            $responses = [$first, $second];
        }
        $this->scenario('S1000');
        foreach ($responses as $socket) {
            self::assertStringContainsString(' 200 ', fgets($socket));
            stream_get_contents($socket);
            fclose($socket);
        }
    }

    public function testParallelJobsDebitOnce(): void
    {
        $this->overlap('debit', false);
        self::assertCount(1, $this->ledger());
        self::assertCount(1, $this->audit()['attempts']);
    }

    public function testDebitFirstThenStop(): void
    {
        $this->overlap('debit', true);
        $this->runJob();
        self::assertCount(1, $this->ledger());
        self::assertCount(1, $this->audit()['attempts']);
        self::assertSame('INACTIVE', $this->http('service/subscriptions?msisdn=' . urlencode($this->number))['state']);
    }

    public function testStopFirstSkipsDebit(): void
    {
        $this->overlap('stop', false);
        self::assertSame([], $this->ledger());
        self::assertSame([], $this->audit()['attempts']);
    }

    public function testRerunChargesOnceAndSendsOneMatchingReceipt(): void
    {
        $this->runJob();
        $event = ['subscriberId' => $this->number, 'status' => 'REGISTERED', 'timeStamp' => gmdate('c')];
        $this->http('platform-mock/demo/notification', $event);
        $this->http('platform-mock/demo/notification', $event);
        $this->runJob();
        $audit = $this->audit();
        $debits = $this->ledger();
        self::assertCount(1, $audit['attempts']);
        self::assertCount(1, $debits);
        self::assertSame($debits[0]['referenceId'], $audit['charge']['referenceId']);
        $journal = $this->http('platform-mock/demo/journal?msisdn=' . urlencode($this->number));
        self::assertCount(2, $journal['messages']);
        self::assertStringContainsString($debits[0]['referenceId'], $journal['messages'][1]);
    }
}
