<?php

declare(strict_types=1);

function webResponse(int $statusCode, array $payload): array
{
    return [
        'statusCode' => $statusCode,
        'headers' => [
            'Content-Type' => 'application/json',
        ],
        'body' => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
    ];
}
