<?php

declare(strict_types=1);

final class AuthorizationException extends RuntimeException
{
    private $statusCode;
    private $context;

    public function __construct(string $message, int $statusCode, array $context = [])
    {
        parent::__construct($message);
        $this->statusCode = $statusCode;
        $this->context = $context;
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    public function getContext(): array
    {
        return $this->context;
    }
}

function authorizeReportRequest(array $args): void
{
    enforceIpWhitelist($args);
    verifyRequestSignature($args);
}

function enforceIpWhitelist(array $args): void
{
    $allowedIps = trim((string)(getenv('ALLOWED_IPS') ?: '*'));

    if ($allowedIps === '*' || $allowedIps === '') {
        return;
    }

    $clientIp = extractClientIp($args);

    if ($clientIp === null || $clientIp === '') {
        throw new AuthorizationException('Unable to determine client IP address.', 403);
    }

    $allowedList = array_filter(array_map('trim', explode(',', $allowedIps)));

    if (!in_array($clientIp, $allowedList, true)) {
        throw new AuthorizationException('Client IP is not allowed.', 403);
    }
}

function verifyRequestSignature(array $args): void
{
    $secret = (string)(getenv('REPORT_SIGNATURE_SECRET') ?: 'secret');

    if ($secret === '') {
        throw new RuntimeException('REPORT_SIGNATURE_SECRET is not configured.');
    }

    $headers = extractRequestHeaders($args);
    $signature = getHeaderValue($headers, 'x-signature');
    $timestampHeader = getHeaderValue($headers, 'x-timestamp');

    if ($signature === null || $signature === '') {
        throw new AuthorizationException('Missing X-Signature header.', 401);
    }

    if ($timestampHeader === null || $timestampHeader === '') {
        throw new AuthorizationException('Missing X-Timestamp header.', 401);
    }

    $requestTimestamp = parseSignatureTimestamp($timestampHeader);
    $ttlSeconds = max(1, (int)(getenv('REPORT_SIGNATURE_TTL_SECONDS') ?: 300));
    $nowTimestamp = time();
    $ageSeconds = abs($nowTimestamp - $requestTimestamp);

    if ($ageSeconds > $ttlSeconds) {
        throw new AuthorizationException('Request timestamp is expired.', 401);
    }

    $rawBody = extractRawRequestBody($args);
    $payloadToSign = $timestampHeader . "\n" . $rawBody;
    $expected = hash_hmac('sha256', $payloadToSign, $secret);

    if (!hash_equals($expected, trim($signature))) {
        throw new AuthorizationException('Invalid request signature.', 401, buildSignatureDebugContext(
            $timestampHeader,
            $signature,
            $expected,
            $rawBody,
            $payloadToSign,
            $headers
        ));
    }
}

function parseSignatureTimestamp(string $timestampHeader): int
{
    if (!preg_match('/^\d{10}$/', trim($timestampHeader))) {
        throw new AuthorizationException('Invalid X-Timestamp format. Use a 10-digit Unix timestamp.', 401);
    }

    return (int)trim($timestampHeader);
}

function shouldExposeSignatureDebug(): bool
{
    $value = strtolower(trim((string)(getenv('REPORT_SIGNATURE_DEBUG') ?: 'true')));

    return in_array($value, ['1', 'true', 'yes', 'on'], true);
}

function buildSignatureDebugContext(
    string $timestampHeader,
    ?string $receivedSignature,
    string $expectedSignature,
    string $rawBody,
    string $payloadToSign,
    array $headers
): array {
    if (!shouldExposeSignatureDebug()) {
        return [];
    }

    return [
        'received_signature' => trim((string)$receivedSignature),
        'expected_signature' => $expectedSignature,
        'timestamp_header' => $timestampHeader,
        'server_now_timestamp' => time(),
        'raw_body_length' => strlen($rawBody),
        'raw_body_sha256' => hash('sha256', $rawBody),
        'payload_to_sign_sha256' => hash('sha256', $payloadToSign),
        'raw_body_preview' => substr($rawBody, 0, 500),
        'headers' => $headers,
    ];
}
