<?php

declare(strict_types=1);

use Aws\S3\S3Client;

function uploadReportToR2(string $filePath, string $fileName): string
{
    if (!class_exists(S3Client::class)) {
        throw new RuntimeException('aws/aws-sdk-php is required. Run composer install for this function package.');
    }

    $bucket = requiredEnvironmentVariable('R2_BUCKET');
    $endpoint = requiredEnvironmentVariable('R2_ENDPOINT');
    $accessKey = requiredEnvironmentVariable('R2_ACCESS_KEY');
    $secretKey = requiredEnvironmentVariable('R2_SECRET_KEY');
    $publicUrl = requiredEnvironmentVariable('R2_PUBLIC_URL');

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

    // R2.dev and custom public domains are already scoped to the bucket.
    return rtrim((string)$publicUrl, '/') . '/' . rawurlencode($fileName);
}
