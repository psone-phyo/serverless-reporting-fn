<?php

declare(strict_types=1);

final class AuthorizationException extends RuntimeException
{
    public function __construct(string $message, private readonly int $statusCode)
    {
        parent::__construct($message);
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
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

    $requestTime = parseSignatureTimestamp($timestampHeader);
    $ttlSeconds = max(1, (int)(getenv('REPORT_SIGNATURE_TTL_SECONDS') ?: 300));
    $now = new DateTimeImmutable('now', new DateTimeZone(getSignatureTimezone()));
    $ageSeconds = abs($now->getTimestamp() - $requestTime->getTimestamp());

    if ($ageSeconds > $ttlSeconds) {
        throw new AuthorizationException('Request timestamp is expired.', 401);
    }

    $rawBody = extractRawRequestBody($args);
    $payloadToSign = $timestampHeader . "\n" . $rawBody;
    $expected = hash_hmac('sha256', $payloadToSign, $secret);

    if (!hash_equals($expected, trim($signature))) {
        throw new AuthorizationException('Invalid request signature.', 401);
    }
}

function parseSignatureTimestamp(string $timestampHeader): DateTimeImmutable
{
    $timezone = new DateTimeZone(getSignatureTimezone());
    $timestamp = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $timestampHeader, $timezone);
    $errors = DateTimeImmutable::getLastErrors();

    if ($timestamp === false || (($errors['warning_count'] ?? 0) > 0) || (($errors['error_count'] ?? 0) > 0)) {
        throw new AuthorizationException('Invalid X-Timestamp format. Use Y-m-d H:i:s in Asia/Yangon time.', 401);
    }

    return $timestamp;
}

function getSignatureTimezone(): string
{
    return (string)(getenv('REPORT_SIGNATURE_TIMEZONE') ?: 'Asia/Yangon');
}
