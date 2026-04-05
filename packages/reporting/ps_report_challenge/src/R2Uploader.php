<?php

declare(strict_types=1);

use Aws\S3\S3Client;

function uploadReportToR2(string $filePath, string $fileName): string
{
    if (!class_exists(S3Client::class)) {
        throw new RuntimeException('aws/aws-sdk-php is required. Run composer install for this function package.');
    }

    $bucket = getenv('R2_BUCKET');
    $endpoint = getenv('R2_ENDPOINT');
    $accessKey = getenv('R2_ACCESS_KEY');
    $secretKey = getenv('R2_SECRET_KEY');
    $publicUrl = getenv('R2_PUBLIC_URL');

    if (!$bucket || !$endpoint || !$accessKey || !$secretKey || !$publicUrl) {
        throw new RuntimeException('R2 environment variables are not fully configured.');
    }

    $client = new S3Client([
        'version' => 'latest',
        'region' => 'auto',
        'endpoint' => $endpoint,
        'credentials' => [
            'key' => $accessKey,
            'secret' => $secretKey,
        ],
        'use_path_style_endpoint' => true,
    ]);

    $client->putObject([
        'Bucket' => $bucket,
        'Key' => $fileName,
        'Body' => fopen($filePath, 'rb'),
        'ContentType' => 'text/csv',
    ]);

    return rtrim((string)$publicUrl, '/') . '/' . $bucket . '/' . $fileName;
}
