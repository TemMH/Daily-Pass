<?php
declare(strict_types=1);

function carrierCredentials(): array
{
    return [
        'applicationId' => trim(file_get_contents('/credentials/platform/applicationId')),
        'password' => trim(file_get_contents('/credentials/platform/password')),
    ];
}

/** Send JSON without exposing the request or credentials in transport errors. */
function postCarrierJson(string $url, array $payload): array
{
    $response = carrierJsonResponse($url, $payload);
    if ($response['statusCode'] !== 'S1000') {
        throw new RuntimeException('Carrier request was not confirmed');
    }
    return $response;
}

function carrierJsonResponse(string $url, array $payload): array
{
    $context = stream_context_create(['http' => [
        'method' => 'POST', 'header' => 'Content-Type: application/json',
        'content' => json_encode($payload, JSON_THROW_ON_ERROR),
        'timeout' => 4, 'follow_location' => 0,
    ]]);
    $body = @file_get_contents($url, false, $context);
    $response = $body === false ? null : json_decode($body, true);
    if (!is_string($response['statusCode'] ?? null)) {
        throw new RuntimeException('Carrier request was not confirmed');
    }
    return $response;
}
