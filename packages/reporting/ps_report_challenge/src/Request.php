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

    return extractBusinessPayload($payload);
}

function extractRawRequestBody(array $args): string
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

    $encoded = json_encode(
        canonicalizePayloadForSignature(extractBusinessPayload($payload)),
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
    );

    if ($encoded === false) {
        throw new InvalidArgumentException('Unable to serialize request payload for signature verification.');
    }

    return $encoded;
}

function extractBusinessPayload(array $payload): array
{
    if (isset($payload['request']) && is_array($payload['request'])) {
        return extractBusinessPayload($payload['request']);
    }

    $allowedKeys = ['file_name', 'format', 'datasets', 'sections', 'mail', 'project'];
    $filtered = [];

    foreach ($allowedKeys as $key) {
        if (array_key_exists($key, $payload)) {
            $filtered[$key] = $payload[$key];
        }
    }

    return $filtered;
}

function canonicalizePayloadForSignature($value)
{
    if (!is_array($value)) {
        return $value;
    }

    if (array_is_list($value)) {
        foreach ($value as $index => $item) {
            $value[$index] = canonicalizePayloadForSignature($item);
        }

        return $value;
    }

    ksort($value);

    foreach ($value as $key => $item) {
        $value[$key] = canonicalizePayloadForSignature($item);
    }

    return $value;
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
    if (isset($request['project']) && (!is_scalar($request['project']) || trim((string)$request['project']) === '')) {
        throw new InvalidArgumentException('project must be a non-empty string when provided.');
    }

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

        foreach ($section['columns'] as $columnIndex => $column) {
            if (!is_array($column)) {
                throw new InvalidArgumentException("Column at section {$index}, index {$columnIndex} must be an object.");
            }

            $hasKey = isset($column['key']) && trim((string)$column['key']) !== '';
            $hasMultiply = isset($column['multiply']) && is_array($column['multiply']) && count($column['multiply']) >= 2;
            $hasExtract = isset($column['extract']) && is_array($column['extract']);

            if (!$hasKey && !$hasMultiply && !$hasExtract) {
                throw new InvalidArgumentException("Column at section {$index}, index {$columnIndex} must define key, multiply, or extract.");
            }

            foreach (['add', 'subtract'] as $operationKey) {
                if (isset($column[$operationKey]) && !is_array($column[$operationKey])) {
                    throw new InvalidArgumentException("Column at section {$index}, index {$columnIndex} field {$operationKey} must be an array.");
                }
            }

            if (isset($column['enum']) && !is_array($column['enum'])) {
                throw new InvalidArgumentException("Column at section {$index}, index {$columnIndex} field enum must be an object.");
            }

            if ($hasExtract) {
                validateColumnExtractConfig($column['extract'], $index, $columnIndex);
            }

            if (array_key_exists('total', $column)) {
                throw new InvalidArgumentException("Column at section {$index}, index {$columnIndex} field total is no longer supported. Use summary_rows instead.");
            }

            if (isset($column['aggregate']) && $column['aggregate'] !== 'sum') {
                throw new InvalidArgumentException("Column at section {$index}, index {$columnIndex} field aggregate currently only supports value sum.");
            }
        }

        $type = (string)($section['type'] ?? 'table');
        if (!in_array($type, ['table', 'group_summary'], true)) {
            throw new InvalidArgumentException("Section at index {$index} has unsupported type [{$type}].");
        }

        if ($type === 'group_summary' && (!isset($section['group_by']) || !is_string($section['group_by']) || $section['group_by'] === '')) {
            throw new InvalidArgumentException("Group summary section at index {$index} must include group_by.");
        }

        if (isset($section['total_row']) || isset($section['totals'])) {
            throw new InvalidArgumentException("Section at index {$index} field total_row/totals is no longer supported. Use summary_rows instead.");
        }

        if (isset($section['summary_rows'])) {
            validateSummaryRowsConfig($section['summary_rows'], $section['columns'], $index);
        }
    }

    if (isset($request['mail'])) {
        validateMailRequest($request['mail']);
    }
}

function validateSummaryRowsConfig($summaryRows, array $columns, int $sectionIndex): void
{
    if (!is_array($summaryRows) || $summaryRows === []) {
        throw new InvalidArgumentException("Section at index {$sectionIndex} summary_rows must be a non-empty array.");
    }

    $maxColumnIndex = count($columns) - 1;

    foreach ($summaryRows as $rowIndex => $summaryRow) {
        if (!is_array($summaryRow)) {
            throw new InvalidArgumentException("Section at index {$sectionIndex} summary_rows entry {$rowIndex} must be an object.");
        }

        $cells = $summaryRow['cells'] ?? null;
        if (!is_array($cells) || $cells === []) {
            throw new InvalidArgumentException("Section at index {$sectionIndex} summary_rows entry {$rowIndex} must include a non-empty cells object.");
        }

        foreach ($cells as $cellIndex => $cell) {
            if (!is_numeric((string)$cellIndex)) {
                throw new InvalidArgumentException("Section at index {$sectionIndex} summary_rows entry {$rowIndex} cell keys must be numeric column indexes.");
            }

            if (is_array($cell)) {
                $type = trim((string)($cell['type'] ?? ''));
                if (!in_array($type, ['sum', 'row_count'], true)) {
                    throw new InvalidArgumentException("Section at index {$sectionIndex} summary_rows entry {$rowIndex} cell {$cellIndex} type must be sum or row_count.");
                }

                if ($type === 'row_count') {
                    continue;
                }

                if (!array_key_exists('column_index', $cell)) {
                    throw new InvalidArgumentException("Section at index {$sectionIndex} summary_rows entry {$rowIndex} cell {$cellIndex} must include column_index.");
                }

                if (!is_int($cell['column_index']) && !ctype_digit((string)$cell['column_index'])) {
                    throw new InvalidArgumentException("Section at index {$sectionIndex} summary_rows entry {$rowIndex} cell {$cellIndex} column_index must be an integer.");
                }

                $columnIndex = (int)$cell['column_index'];
                if ($columnIndex < 0 || $columnIndex > $maxColumnIndex) {
                    throw new InvalidArgumentException("Section at index {$sectionIndex} summary_rows entry {$rowIndex} cell {$cellIndex} column_index is out of range.");
                }

                continue;
            }

            if (!is_scalar($cell) && $cell !== null) {
                throw new InvalidArgumentException("Section at index {$sectionIndex} summary_rows entry {$rowIndex} cell {$cellIndex} must be a scalar, null, or a sum object.");
            }
        }
    }
}

function validateColumnExtractConfig(array $extract, int $sectionIndex, int $columnIndex): void
{
    $sourceField = trim((string)($extract['source_field'] ?? ''));
    if ($sourceField === '') {
        throw new InvalidArgumentException("Column at section {$sectionIndex}, index {$columnIndex} extract.source_field is required.");
    }

    $format = trim((string)($extract['format'] ?? 'auto'));
    if (!in_array($format, ['json', 'serialized', 'auto'], true)) {
        throw new InvalidArgumentException("Column at section {$sectionIndex}, index {$columnIndex} extract.format must be one of: json, serialized, auto.");
    }

    $directPath = trim((string)($extract['path'] ?? ''));
    if ($directPath !== '') {
        if (isset($extract['path_by_field']) && !is_array($extract['path_by_field'])) {
            throw new InvalidArgumentException("Column at section {$sectionIndex}, index {$columnIndex} extract.path_by_field must be an object when provided.");
        }

        if (isset($extract['path']) && !is_scalar($extract['path'])) {
            throw new InvalidArgumentException("Column at section {$sectionIndex}, index {$columnIndex} extract.path must be a non-empty string.");
        }
    } else {
        if (!isset($extract['path_by_field']) || !is_array($extract['path_by_field'])) {
            throw new InvalidArgumentException("Column at section {$sectionIndex}, index {$columnIndex} extract.path_by_field is required when extract.path is not provided.");
        }

        $pathByField = $extract['path_by_field'];
        $field = trim((string)($pathByField['field'] ?? ''));
        if ($field === '') {
            throw new InvalidArgumentException("Column at section {$sectionIndex}, index {$columnIndex} extract.path_by_field.field is required.");
        }

        if (!isset($pathByField['map']) || !is_array($pathByField['map']) || $pathByField['map'] === []) {
            throw new InvalidArgumentException("Column at section {$sectionIndex}, index {$columnIndex} extract.path_by_field.map must be a non-empty object.");
        }

        foreach ($pathByField['map'] as $matchValue => $path) {
            if (!is_scalar($matchValue) || trim((string)$matchValue) === '') {
                throw new InvalidArgumentException("Column at section {$sectionIndex}, index {$columnIndex} extract.path_by_field.map keys must be non-empty strings.");
            }

            if (!is_scalar($path) || trim((string)$path) === '') {
                throw new InvalidArgumentException("Column at section {$sectionIndex}, index {$columnIndex} extract.path_by_field.map values must be non-empty strings.");
            }
        }
    }

    if (isset($extract['default']) && !is_scalar($extract['default']) && $extract['default'] !== null) {
        throw new InvalidArgumentException("Column at section {$sectionIndex}, index {$columnIndex} extract.default must be a scalar or null.");
    }
}

function validateMailRequest($mail): void
{
    if (!is_array($mail)) {
        throw new InvalidArgumentException('mail must be an object.');
    }

    if (!isset($mail['to']) || !is_array($mail['to']) || $mail['to'] === []) {
        throw new InvalidArgumentException('mail.to must be a non-empty array of email addresses.');
    }

    foreach ($mail['to'] as $index => $email) {
        if (!is_scalar($email) || !filter_var(trim((string)$email), FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException("mail.to entry at index {$index} must be a valid email address.");
        }
    }

    foreach (['subject', 'body'] as $field) {
        if (isset($mail[$field]) && !is_scalar($mail[$field])) {
            throw new InvalidArgumentException("mail.{$field} must be a string.");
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
