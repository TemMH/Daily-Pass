<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class SubscriptionTest extends TestCase
{
    private const SERVICE = 'http://service';
    private const MOCK = 'http://platform-mock/demo';
    private const ACK = ['statusCode' => 'S1000', 'statusDetail' => 'Success'];

    private string $number;
    private DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->number = 'tel:0000' . random_int(100000000000, 999999999999);
        $this->now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    public function testRejectsInvalidMsisdn(): void
    {
        $this->request(self::SERVICE . '/subscriptions', ['msisdn' => 'bad'], 400);
    }

    public function testRepeatedOptInAndAliasedCallbackProduceOneWelcomeSms(): void
    {
        $this->number = 'tel:0000000001';
        // Reset the reserved alias fixture so repeated suite runs exercise the same transition.
        $this->stop();
        $before = count($this->messages());

        $this->optIn();
        $this->optIn();
        $timestamp = $this->time();
        $this->notify('REGISTERED', $timestamp, 'masked-test');
        $this->notify('REGISTERED', $timestamp, 'masked-test');

        self::assertSame('masked-test', $this->subscriptionStatus()['subscriberId']);
        self::assertSame('ACTIVE', $this->subscriptionStatus()['state']);
        self::assertSame(['Welcome to Daily Pass. Text STOP to cancel.'], array_slice($this->messages(), $before));
    }

    public function testOperatorRegistrationCanBeChargedAndStopPreventsAnotherDebit(): void
    {
        $this->notify('REGISTERED', $this->time());
        self::assertSame('ACTIVE', $this->subscriptionStatus()['state']);

        $job = self::SERVICE . '/jobs/daily-charge';
        $subscriber = ['msisdn' => $this->number];
        $ledger = self::MOCK . '/debits?subscriberId=' . urlencode($this->number);
        self::assertSame(1, $this->request($job, $subscriber)['attempted']);
        self::assertCount(1, $this->request($ledger));

        $this->stop();
        $this->notify('REGISTERED', $this->time(1));
        self::assertSame('INACTIVE', $this->subscriptionStatus()['state']);
        self::assertSame(0, $this->request($job, $subscriber)['attempted']);

        require_once '/infra/carrier.php';
        $debit = $this->request('http://platform-mock/caas/direct/debit', carrierCredentials() + [
            'subscriberId' => $this->number,
            'externalTrxId' => bin2hex(random_bytes(16)),
            'amount' => '5.00',
            'currency' => 'XTS',
            'paymentInstrumentName' => 'Mobile Account',
        ]);
        self::assertSame('E1308', $debit['statusCode']);
        self::assertCount(1, $this->request($ledger));
    }

    public function testSubscriptionNotificationsApplyInTimestampOrder(): void
    {
        $this->notify('REGISTERED', $this->time());
        self::assertSame('ACTIVE', $this->subscriptionStatus()['state']);

        $this->notify('UNREGISTERED', $this->time(2));
        $this->notify('REGISTERED', $this->time(1));
        self::assertSame('INACTIVE', $this->subscriptionStatus()['state']);

        $this->notify('REGISTERED', $this->time(3));
        self::assertSame('ACTIVE', $this->subscriptionStatus()['state']);
    }

    public function testOperatorUnregistrationUsesCurrentTimeWhenTimestampIsOmitted(): void
    {
        $this->optIn();
        $ack = $this->request(self::MOCK . '/notification', [
            'subscriberId' => $this->number,
            'status' => 'UNREGISTERED',
        ]);

        self::assertSame(self::ACK, $ack);
        self::assertSame('INACTIVE', $this->subscriptionStatus()['state']);
    }

    public function testPendingAndChargeNotificationsLeaveActiveStateIntact(): void
    {
        $this->optIn();
        $this->notify('PENDING', $this->time(1));
        $this->notify('CHARGE', $this->time(2));

        self::assertSame('ACTIVE', $this->subscriptionStatus()['state']);
        self::assertCount(1, $this->messages());
    }

    public function testRepeatedStopAndLateRegistrationKeepSubscriptionInactive(): void
    {
        $this->optIn();
        $this->stop();
        $this->stop();
        $this->notify('REGISTERED', $this->time(1));

        self::assertSame('INACTIVE', $this->subscriptionStatus()['state']);
        self::assertSame([
            'Welcome to Daily Pass. Text STOP to cancel.',
            'Your Daily Pass has been cancelled.',
        ], $this->messages());
    }

    public function testAcknowledgesUnknownAlias(): void
    {
        $this->notify('REGISTERED', $this->time(), 'unknown-' . bin2hex(random_bytes(6)));
    }

    private function time(int $seconds = 0): string
    {
        return $this->now
            ->modify("+{$seconds} seconds")
            ->format('Y-m-d\\TH:i:s.uP');
    }

    private function optIn(): void
    {
        $body = $this->request(self::SERVICE . '/subscriptions', ['msisdn' => $this->number]);
        self::assertSame('ACTIVE', $body['state']);
    }

    private function stop(): void
    {
        $body = $this->request(self::MOCK . '/mo', ['sourceAddress' => $this->number, 'message' => 'STOP']);
        self::assertSame(self::ACK, $body);
    }

    private function notify(string $status, string $timestamp, ?string $subscriber = null): void
    {
        $body = $this->request(self::MOCK . '/notification', [
            'subscriberId' => $subscriber ?? $this->number,
            'status' => $status,
            'timeStamp' => $timestamp,
        ]);
        self::assertSame(self::ACK, $body);
    }

    private function subscriptionStatus(): array
    {
        return $this->request(self::SERVICE . '/subscriptions?msisdn=' . urlencode($this->number));
    }

    private function messages(): array
    {
        return $this->request(self::MOCK . '/journal?msisdn=' . urlencode($this->number))['messages'];
    }

    private function request(string $url, ?array $payload = null, int $expected = 200): array
    {
        $context = stream_context_create(['http' => [
            'method' => $payload === null ? 'GET' : 'POST',
            'header' => 'Content-Type: application/json',
            'content' => $payload === null ? '' : json_encode($payload, JSON_THROW_ON_ERROR),
            'ignore_errors' => true,
            'timeout' => 10,
        ]]);
        $result = file_get_contents($url, false, $context);

        self::assertStringContainsString(" {$expected} ", $http_response_header[0] ?? '', "HTTP status for {$url}");
        self::assertNotFalse($result);

        return json_decode($result, true, flags: JSON_THROW_ON_ERROR);
    }
}
