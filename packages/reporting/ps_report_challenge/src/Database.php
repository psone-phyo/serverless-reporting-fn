<?php

declare(strict_types=1);

function createPdoConnection(): PDO
{
    $host = getenv('DB_HOST') ?: '157.230.244.125';
    $port = getenv('DB_PORT') ?: '3306';
    $database = getenv('DB_NAME') ?: 'shwemandalar';
    $user = getenv('DB_USER') ?: 'serverless_user';
    $password = getenv('DB_PASSWORD') ?: 'Im!@robot';

    if ($database === '' || $user === '') {
        throw new RuntimeException('Database environment variables are not configured.');
    }

    $dsn = "mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4";

    return new PDO($dsn, $user, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
}

function executeDatasets(PDO $pdo, array $datasets): array
{
    $results = [];

    foreach ($datasets as $name => $dataset) {
        $results[$name] = executeDataset($pdo, $dataset);
    }

    return $results;
}

function executeDataset(PDO $pdo, array $dataset): array
{
    $stmt = $pdo->prepare($dataset['sql']);
    $stmt->execute($dataset['bindings'] ?? []);

    return $stmt->fetchAll();
}
