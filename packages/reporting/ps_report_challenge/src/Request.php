<?php

declare(strict_types=1);

function parseReportRequest(array $args): array
{
    $payload = $args['body'] ?? $args['request'] ?? $args;

    if (is_string($payload)) {
        $decoded = json_decode($payload, true);

        if (!is_array($decoded)) {
            throw new InvalidArgumentException('Request body must be valid JSON.');
        }

        $payload = $decoded;
    }

    if (!is_array($payload)) {
        throw new InvalidArgumentException('Request payload must be an object.');
    }

    return $payload;
}

function extractRawRequestBody(array $args): string
{
    if (isset($args['body']) && is_string($args['body'])) {
        return $args['body'];
    }

    $payload = $args['body'] ?? $args['request'] ?? $args;

    if (is_string($payload)) {
        return $payload;
    }

    if (!is_array($payload)) {
        throw new InvalidArgumentException('Request payload must be an object.');
    }

    $encoded = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    if ($encoded === false) {
        throw new InvalidArgumentException('Unable to serialize request payload for signature verification.');
    }

    return $encoded;
}

function extractRequestHeaders(array $args): array
{
    $candidates = [];

    if (isset($args['__ow_headers']) && is_array($args['__ow_headers'])) {
        $candidates[] = $args['__ow_headers'];
    }

    if (isset($args['headers']) && is_array($args['headers'])) {
        $candidates[] = $args['headers'];
    }

    if (isset($args['request']['headers']) && is_array($args['request']['headers'])) {
        $candidates[] = $args['request']['headers'];
    }

    $normalized = [];

    foreach ($candidates as $headerSet) {
        foreach ($headerSet as $name => $value) {
            if (!is_string($name)) {
                continue;
            }

            $normalized[strtolower($name)] = is_scalar($value) ? trim((string)$value) : '';
        }
    }

    return $normalized;
}

function getHeaderValue(array $headers, string $headerName): ?string
{
    return $headers[strtolower($headerName)] ?? null;
}

function extractClientIp(array $args): ?string
{
    $headers = extractRequestHeaders($args);
    $forwardedFor = getHeaderValue($headers, 'x-forwarded-for');

    if ($forwardedFor) {
        $parts = array_filter(array_map('trim', explode(',', $forwardedFor)));

        if ($parts !== []) {
            return $parts[0];
        }
    }

    $possibleKeys = ['__ow_remote_addr', 'REMOTE_ADDR', 'remote_addr', 'client_ip'];

    foreach ($possibleKeys as $key) {
        if (isset($args[$key]) && is_scalar($args[$key])) {
            return trim((string)$args[$key]);
        }
    }

    if (isset($args['request']) && is_array($args['request'])) {
        foreach ($possibleKeys as $key) {
            if (isset($args['request'][$key]) && is_scalar($args['request'][$key])) {
                return trim((string)$args['request'][$key]);
            }
        }
    }

    return null;
}

function validateReportRequest(array $request): void
{
    if (!isset($request['datasets']) || !is_array($request['datasets']) || $request['datasets'] === []) {
        throw new InvalidArgumentException('Request must include at least one dataset.');
    }

    if (!isset($request['sections']) || !is_array($request['sections']) || $request['sections'] === []) {
        throw new InvalidArgumentException('Request must include at least one section.');
    }

    $format = strtolower((string)($request['format'] ?? 'csv'));
    if ($format !== 'csv') {
        throw new InvalidArgumentException('Only csv format is currently supported.');
    }

    foreach ($request['datasets'] as $name => $dataset) {
        if (!is_string($name) || $name === '') {
            throw new InvalidArgumentException('Dataset names must be non-empty strings.');
        }

        if (!is_array($dataset) || !isset($dataset['sql']) || !is_string($dataset['sql']) || trim($dataset['sql']) === '') {
            throw new InvalidArgumentException("Dataset [{$name}] must include a SQL string.");
        }

        if (isset($dataset['bindings']) && !is_array($dataset['bindings'])) {
            throw new InvalidArgumentException("Dataset [{$name}] bindings must be an array.");
        }
    }

    foreach ($request['sections'] as $index => $section) {
        if (!is_array($section)) {
            throw new InvalidArgumentException("Section at index {$index} must be an object.");
        }

        $source = (string)($section['source'] ?? '');
        if ($source === '' || !array_key_exists($source, $request['datasets'])) {
            throw new InvalidArgumentException("Section at index {$index} has an unknown source.");
        }

        if (!isset($section['columns']) || !is_array($section['columns']) || $section['columns'] === []) {
            throw new InvalidArgumentException("Section at index {$index} must include columns.");
        }

        $type = (string)($section['type'] ?? 'table');
        if (!in_array($type, ['table', 'group_summary'], true)) {
            throw new InvalidArgumentException("Section at index {$index} has unsupported type [{$type}].");
        }

        if ($type === 'group_summary' && (!isset($section['group_by']) || !is_string($section['group_by']) || $section['group_by'] === '')) {
            throw new InvalidArgumentException("Group summary section at index {$index} must include group_by.");
        }
    }
}

function buildOutputFileName(array $request): string
{
    $requestedName = (string)($request['file_name'] ?? 'report.csv');
    $sanitized = preg_replace('/[^A-Za-z0-9._-]/', '_', basename($requestedName)) ?: 'report.csv';

    if (!str_ends_with(strtolower($sanitized), '.csv')) {
        $sanitized .= '.csv';
    }

    return $sanitized;
}

function buildDatasetCounts(array $datasets): array
{
    $counts = [];

    foreach ($datasets as $name => $rows) {
        $counts[$name] = count($rows);
    }

    return $counts;
}
