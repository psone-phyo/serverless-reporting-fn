<?php

declare(strict_types=1);

use Aws\S3\S3Client;

function uploadReportToR2(string $filePath, string $fileName): string
{
    if (!class_exists(S3Client::class)) {
        throw new RuntimeException('aws/aws-sdk-php is required. Run composer install for this function package.');
    }

    $bucket = getenv('R2_BUCKET') ?: 'serverless-report';
    $endpoint = getenv('R2_ENDPOINT') ?: 'https://655c979bed78749d43870fa5c1bbe463.r2.cloudflarestorage.com/serverless-report';
    $accessKey = getenv('R2_ACCESS_KEY') ?: '0112acb946ea791b79efcc87b74a890b';
    $secretKey = getenv('R2_SECRET_KEY') ?: '5f5781db94e0f0d7a823173eb2fb761c8feeea15838528d896a2373162f897ab';
    $publicUrl = getenv('R2_PUBLIC_URL') ?: 'https://pub-d81edb8bf2e5477aafc55777a5874d3d.r2.dev';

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
