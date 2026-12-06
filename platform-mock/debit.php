<?php
declare(strict_types=1);

function debitScenario(PDO $db, string $subscriber): array
{
    $query = $db->prepare('SELECT response_code AS code, pause_at AS pauseAt, waiting FROM debit_scenario WHERE subscriber_id=?');
    $query->execute([$subscriber]);
    return $query->fetch(PDO::FETCH_ASSOC) ?: ['code' => 'S1000', 'pauseAt' => null, 'waiting' => 0];
}

function configureDebit(PDO $db, array $input): array
{
    $id = $input['subscriberId'] ?? null;
    $code = $input['code'] ?? 'S1000';
    $gate = $input['pauseAt'] ?? null;
    if (!is_string($id) || $id === '' || strlen($id) > 255
        || !in_array($code, ['S1000','E1326','E1308','E1318','E1337','DROP_RESPONSE'], true)
        || !in_array($gate, [null, 'debit', 'stop', 'afterCommit'], true)) {
        throw new InvalidArgumentException('Invalid debit scenario');
    }
    $db->prepare('INSERT INTO debit_scenario (subscriber_id,response_code,pause_at) VALUES (?,?,?)
        ON DUPLICATE KEY UPDATE response_code=?,pause_at=?,waiting=0')->execute([$id,$code,$gate,$code,$gate]);
    return debitScenario($db, $id);
}

function waitAtGate(PDO $db, string $subscriber, string $gate): void
{
    $mark = $db->prepare('UPDATE debit_scenario SET waiting=1 WHERE subscriber_id=? AND pause_at=?');
    $mark->execute([$subscriber, $gate]);
    if (!$mark->rowCount()) {
        return;
    }
    $deadline = microtime(true) + 3;
    while (debitScenario($db, $subscriber)['pauseAt'] === $gate) {
        if (microtime(true) >= $deadline) {
            throw new RuntimeException('Demo gate timed out');
        }
        usleep(10000);
    }
}

function directDebit(PDO $db, array $input): array
{
    $id = $input['subscriberId'] ?? null;
    $key = $input['externalTrxId'] ?? null;
    $amount = $input['amount'] ?? null;
    if (!is_string($id) || $id === '' || strlen($id) > 255 || !is_string($key) || $key === '' || strlen($key) > 128
        || !is_string($amount) || !preg_match('/^(0|[1-9][0-9]{0,9})\.[0-9]{2}$/D', $amount) || $amount === '0.00'
        || ($input['currency'] ?? null) !== 'XTS' || ($input['paymentInstrumentName'] ?? null) !== 'Mobile Account') {
        throw new InvalidArgumentException('Invalid debit');
    }

    waitAtGate($db, $id, 'debit');
    $db->beginTransaction();
    $registration = $db->prepare('SELECT status FROM registration WHERE subscriber_id=? FOR UPDATE');
    $registration->execute([$id]);
    $active = $registration->fetchColumn() === 'REGISTERED';
    $duplicate = $db->prepare('SELECT 1 FROM debit WHERE external_id=?');
    $duplicate->execute([$key]);
    $code = $duplicate->fetchColumn() ? 'E1337' : ($active ? debitScenario($db, $id)['code'] : 'E1308');
    $result = ['externalTrxId' => $key];
    if (in_array($code, ['S1000', 'DROP_RESPONSE'], true)) {
        $reference = bin2hex(random_bytes(16));
        $db->prepare('INSERT INTO debit (external_id,subscriber_id,amount,reference_id,charged_at) VALUES (?,?,?,?,UTC_TIMESTAMP(6))')
            ->execute([$key, $id, $amount, $reference]);
        $result += ['referenceId' => $reference, 'internalTrxId' => $reference, 'timeStamp' => gmdate('c')];
    }
    $db->commit();
    waitAtGate($db, $id, 'afterCommit');
    if ($code === 'DROP_RESPONSE') {
        // The debit is durable, but the client never receives a Direct Debit response.
        http_response_code(504);
        exit;
    }
    return $result + ['statusCode' => $code, 'statusDetail' => $code === 'S1000' ? 'Success' : $code];
}
