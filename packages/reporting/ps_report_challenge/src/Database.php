<?php

declare(strict_types=1);

function createPdoConnection($project = null): PDO
{
    $project = is_scalar($project) ? trim((string)$project) : '';

    // Allow an optional project-specific DB connection when configured.
    if ($project !== '') {
        $projects = requiredEnvironmentVariable('PROJECTS');
        $allowedProjects = array_filter(array_map('trim', explode('|', $projects)));
        $exists = in_array($project, $allowedProjects, true);

        if (!$exists) {
            throw new RuntimeException("Unknown project '{$project}'.");
        }

        $projectVariable = strtoupper($project) . '_DB';
        $dbString = requiredEnvironmentVariable($projectVariable);

        $config = extractFromDbString($dbString);
        $dsn = "mysql:host={$config['host']};port={$config['port']};dbname={$config['database']};charset=utf8mb4";
        $user = $config['user'];
        $password = $config['password'];
    } else {
        $host = requiredEnvironmentVariable('DB_HOST');
        $port = requiredEnvironmentVariable('DB_PORT');
        $database = requiredEnvironmentVariable('DB_NAME');
        $user = requiredEnvironmentVariable('DB_USER');
        $password = requiredEnvironmentVariable('DB_PASSWORD');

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
        $part = trim($part);
        if ($part === '') {
            continue;
        }

        if (strpos($part, '=') === false) {
            throw new RuntimeException('Invalid project database string. Use key=value pairs separated by semicolons.');
        }

        list($key, $value) = explode('=', $part, 2);
        $config[trim($key)] = trim($value);
    }

    foreach (['host', 'port', 'database', 'user', 'password'] as $key) {
        if (!array_key_exists($key, $config) || $config[$key] === '') {
            throw new RuntimeException("Project database string is missing [{$key}].");
        }
    }

    if (!ctype_digit((string)$config['port'])) {
        throw new RuntimeException('Project database port must be numeric.');
    }

    return $config;
}
