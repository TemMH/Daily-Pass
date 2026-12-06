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
        $stopped = (int)($status === 'UNREGISTERED');
        $db->prepare('INSERT INTO registration (subscriber_id,status,event_time,stopped) VALUES (?,?,UTC_TIMESTAMP(6),?)
            ON DUPLICATE KEY UPDATE status=?,event_time=UTC_TIMESTAMP(6),stopped=?')
            ->execute([$subscriber, $status, $stopped, $status, $stopped]);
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

function pushCallback(PDO $db, string $path, array $input): array
{
    $notification = $path === '/demo/notification';
    $body = ['applicationId' => carrierCredentials()['applicationId'], 'version' => '1.0'] + $input;
    $body += $notification
        ? ['frequency' => 'Daily', 'timeStamp' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.uP')]
        : ['encoding' => '0'];
    if ($notification) {
        applyRegistrationEvent($db, $body);
    }
    $endpoint = $notification ? '/webhooks/subscription' : '/webhooks/sms';
    return postCarrierJson(getenv('SERVICE_URL') . $endpoint, $body);
}

function applyRegistrationEvent(PDO $db, array $event): void
{
    $subscriber = $event['subscriberId'] ?? null;
    $status = $event['status'] ?? null;
    $rawTime = $event['timeStamp'];
    if (!is_string($subscriber) || $subscriber === '' || strlen($subscriber) > 255
        || !is_string($event['frequency']) || $event['frequency'] === '' || strlen($event['frequency']) > 255
        || !in_array($status, ['REGISTERED', 'UNREGISTERED', 'PENDING', 'CHARGE'], true)
        || !is_string($rawTime) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/D', $rawTime)) {
        throw new InvalidArgumentException('Invalid subscription event');
    }
    $parts = date_parse($rawTime);
    if ($parts['warning_count'] || $parts['error_count']) {
        throw new InvalidArgumentException('Invalid subscription event timestamp');
    }
    if ($status === 'PENDING' || $status === 'CHARGE') {
        return;
    }

    $utc = (new DateTimeImmutable($rawTime))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    $applies = "(incoming.status = 'UNREGISTERED' OR registration.stopped = 0)
        AND (registration.event_time IS NULL OR incoming.event_time > registration.event_time
            OR (incoming.event_time = registration.event_time AND incoming.status = 'UNREGISTERED'))";
    $db->prepare("INSERT INTO registration (subscriber_id,status,event_time) VALUES (?,?,?) AS incoming
        ON DUPLICATE KEY UPDATE status=IF($applies,incoming.status,registration.status),
        event_time=IF($applies,incoming.event_time,registration.event_time)")->execute([$subscriber,$status,$utc]);
}
