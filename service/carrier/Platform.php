<?php
declare(strict_types=1);

namespace app\carrier;

use yii\web\HttpException;

require_once '/infra/carrier.php';

final class Platform
{
    public function register(string $subscriber, bool $active): void
    {
        $this->send('/subscription/send', ['subscriberId' => $subscriber, 'action' => $active ? '1' : '0']);
    }

    public function sms(string $number, string $message): void
    {
        $this->send('/sms/send', [
            'destinationAddresses' => [$number], 'message' => $message,
            'sourceAddress' => 'DailyPass', 'encoding' => '0',
        ]);
    }

    public function debit(string $subscriber, string $key, string $amount): array
    {
        return carrierJsonResponse(getenv('CARRIER_URL') . '/caas/direct/debit', carrierCredentials() + [
            'subscriberId' => $subscriber, 'externalTrxId' => $key,
            'amount' => $amount, 'currency' => 'XTS', 'paymentInstrumentName' => 'Mobile Account',
        ]);
    }

    private function send(string $path, array $fields): void
    {
        try {
            postCarrierJson(getenv('CARRIER_URL') . $path, carrierCredentials() + ['version' => '1.0'] + $fields);
        } catch (\RuntimeException $error) {
            throw new HttpException(502, $error->getMessage());
        }
    }
}
