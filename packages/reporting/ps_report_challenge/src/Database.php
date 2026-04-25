<?php

declare(strict_types=1);

function createPdoConnection($project = null): PDO
{
    $project = is_scalar($project) ? trim((string)$project) : '';

    // Allow an optional project-specific DB connection when configured.
    if ($project !== '') {
        $projects = getenv('PROJECTS') ?: '';
        $allowedProjects = array_filter(array_map('trim', explode('|', $projects)));
        $exists = in_array($project, $allowedProjects, true);

        if (!$exists) {
            throw new RuntimeException("Unknown project '{$project}'.");
        }

        $dbString = getenv(strtoupper($project) . '_DB') ?: '';
        if ($dbString === '') {
            throw new RuntimeException("Database environment variable for project '{$project}' is not configured.");
        }

        $config = extractFromDbString($dbString);
        $dsn = "mysql:host={$config['host']};port={$config['port']};dbname={$config['database']};charset=utf8mb4";
        $user = $config['user'];
        $password = $config['password'];
    } else {
        $host = getenv('DB_HOST') ?: '157.230.244.125';
        $port = getenv('DB_PORT') ?: '3306';
        $database = getenv('DB_NAME') ?: 'shwemandalar_report_test';
        $user = getenv('DB_USER') ?: 'serverless_user';
        $password = getenv('DB_PASSWORD') ?: 'Im!@robot';

        if ($database === '' || $user === '') {
            throw new RuntimeException('Database environment variables are not configured.');
        }

        $dsn = "mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4";
    }

    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ];

    // Stream large result sets instead of buffering the full query in memory.
    if (defined('PDO::MYSQL_ATTR_USE_BUFFERED_QUERY')) {
        $options[PDO::MYSQL_ATTR_USE_BUFFERED_QUERY] = false;
    }

    return new PDO($dsn, $user, $password, $options);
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
    $stmt = executeDatasetStatement($pdo, $dataset);

    return $stmt->fetchAll();
}

function executeDatasetStatement(PDO $pdo, array $dataset): PDOStatement
{
    $stmt = $pdo->prepare($dataset['sql']);
    $stmt->execute($dataset['bindings'] ?? []);

    return $stmt;
}

function extractFromDbString(string $dbString): array
{
    $parts = explode(';', $dbString);
    $config = [];
    foreach ($parts as $part) {
        list($key, $value) = explode('=', $part);
        $config[$key] = $value;
    }
    return $config;
}
