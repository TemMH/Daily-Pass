<?php
declare(strict_types=1);

function platformRequest(PDO $db, string $path, array $input): array
{
    foreach (carrierCredentials() as $key => $secret) {
        if (!is_string($input[$key] ?? null) || !hash_equals($secret, $input[$key])) {
            http_response_code(403);
            return ['statusCode' => 'FORBIDDEN', 'statusDetail' => 'Invalid credentials'];
        }
    }
    $result = ['version' => '1.0', 'statusCode' => 'S1000', 'statusDetail' => 'Success'];
    if ($path === '/caas/direct/debit') {
        return directDebit($db, $input);
    }
    if (($input['version'] ?? null) !== '1.0') {
        throw new InvalidArgumentException('Unsupported version');
    }
    if ($path === '/subscription/send') {
        $subscriber = $input['subscriberId'] ?? null;
        if (!is_string($subscriber) || $subscriber === '' || strlen($subscriber) > 255) {
            throw new InvalidArgumentException('Invalid subscriber');
        }
        $status = match ($input['action'] ?? null) {
            '1' => 'REGISTERED',
            '0' => 'UNREGISTERED',
            default => throw new InvalidArgumentException('Invalid action'),
        };
        if ($status === 'UNREGISTERED') {
            waitAtGate($db, $subscriber, 'stop');
        }
        $db->prepare('INSERT INTO registration (subscriber_id,status) VALUES (?,?) ON DUPLICATE KEY UPDATE status=?')
            ->execute([$subscriber, $status, $status]);
        return $result + ['subscriptionStatus' => $status, 'requestId' => bin2hex(random_bytes(8))];
    }
    $destinations = $input['destinationAddresses'] ?? null;
    if (!is_array($destinations) || !$destinations || ($input['encoding'] ?? null) !== '0'
        || !is_string($input['sourceAddress'] ?? null) || !is_string($input['message'] ?? null)) {
        throw new InvalidArgumentException('Invalid SMS');
    }
    foreach ($destinations as $address) {
        if (!is_string($address) || !preg_match('/^tel:[0-9]{1,124}$/D', $address)) {
            throw new InvalidArgumentException('Invalid destination');
        }
    }
    $insert = $db->prepare('INSERT INTO sms (destination,message) VALUES (?,?)');
    $db->beginTransaction();
    foreach ($destinations as $address) {
        $insert->execute([$address, $input['message']]);
    }
    $db->commit();
    return $result;
}

function pushCallback(string $path, array $input): array
{
    $notification = $path === '/demo/notification';
    $body = ['applicationId' => carrierCredentials()['applicationId'], 'version' => '1.0'] + $input;
    $body += $notification ? ['frequency' => 'Daily', 'timeStamp' => gmdate('c')] : ['encoding' => '0'];
    $endpoint = $notification ? '/webhooks/subscription' : '/webhooks/sms';
    return postCarrierJson(getenv('SERVICE_URL') . $endpoint, $body);
}
