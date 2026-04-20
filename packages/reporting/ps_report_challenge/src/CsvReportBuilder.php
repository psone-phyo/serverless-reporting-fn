<?php

declare(strict_types=1);

function buildCsvReport(string $filePath, array $request, PDO $pdo): array
{
    $handle = fopen($filePath, 'wb');

    if ($handle === false) {
        throw new RuntimeException('Unable to create CSV file.');
    }

    $datasetCounts = [];

    try {
        foreach ($request['sections'] as $index => $section) {
            $sourceName = (string)$section['source'];
            $dataset = $request['datasets'][$sourceName] ?? null;

            if (!is_array($dataset)) {
                throw new RuntimeException("Dataset [{$sourceName}] not found for section.");
            }

            $datasetCounts[$sourceName] = writeSectionToCsv($handle, $section, $pdo, $dataset);

            if ($index < count($request['sections']) - 1) {
                fputcsv($handle, []);
                fputcsv($handle, []);
            }
        }
    } finally {
        fclose($handle);
    }

    return $datasetCounts;
}

function writeSectionToCsv($handle, array $section, PDO $pdo, array $dataset): int
{
    $title = trim((string)($section['title'] ?? ''));
    if ($title !== '') {
        fputcsv($handle, [$title]);
    }

    $headers = [];
    foreach ($section['columns'] as $column) {
        $headers[] = (string)($column['header'] ?? $column['key'] ?? '');
    }
    fputcsv($handle, $headers);

    $type = (string)($section['type'] ?? 'table');

    if ($type === 'group_summary') {
        return writeGroupSummarySectionToCsv($handle, $section, $pdo, $dataset);
    }

    return writeTableSectionToCsv($handle, $section, $pdo, $dataset);
}

function writeTableSectionToCsv($handle, array $section, PDO $pdo, array $dataset): int
{
    $stmt = executeDatasetStatement($pdo, $dataset);
    $columns = $section['columns'];
    $summaryMetrics = initializeSummaryMetrics($columns);
    $rowCount = 0;

    try {
        while (($row = $stmt->fetch()) !== false) {
            fputcsv($handle, mapRowToCsvLine($row, $columns));
            updateSummaryMetrics($summaryMetrics, $row, $columns);
            $rowCount++;
        }
    } finally {
        $stmt->closeCursor();
    }

    foreach (buildSummaryRowsFromMetrics($columns, $section['summary_rows'] ?? [], $summaryMetrics) as $summaryRow) {
        fputcsv($handle, $summaryRow);
    }

    return $rowCount;
}

function mapRowToCsvLine(array $row, array $columns): array
{
    $line = [];

    foreach ($columns as $column) {
        $line[] = formatCsvValue(resolveColumnDisplayValue($row, $column));
    }

    return $line;
}

function writeGroupSummarySectionToCsv($handle, array $section, PDO $pdo, array $dataset): int
{
    $stmt = executeDatasetStatement($pdo, $dataset);
    $datasetRowCount = 0;
    $groupedRows = [];

    try {
        while (($row = $stmt->fetch()) !== false) {
            accumulateGroupSummaryRow($groupedRows, $section, $row);
            $datasetRowCount++;
        }
    } finally {
        $stmt->closeCursor();
    }

    $rows = array_values($groupedRows);
    foreach ($rows as $row) {
        fputcsv($handle, mapRowToCsvLine($row, $section['columns']));
    }

    foreach (buildSummaryRows($rows, $section['columns'], $section['summary_rows'] ?? []) as $summaryRow) {
        fputcsv($handle, $summaryRow);
    }

    return $datasetRowCount;
}

function accumulateGroupSummaryRow(array &$groups, array $section, array $row): void
{
    $groupBy = (string)$section['group_by'];
    $columns = $section['columns'];
    $groupKey = (string)($row[$groupBy] ?? '');

    if (!isset($groups[$groupKey])) {
        $groups[$groupKey] = [];

        foreach ($columns as $column) {
            $columnKey = getColumnStorageKey($column);
            $groups[$groupKey][$columnKey] = isSummedColumn($column)
                ? 0
                : resolveColumnDisplayValue($row, $column);
        }
    }

    foreach ($columns as $column) {
        $columnKey = getColumnStorageKey($column);

        if (isSummedColumn($column)) {
            $groups[$groupKey][$columnKey] += resolveColumnNumericValue($row, $column);
            continue;
        }

        if (($groups[$groupKey][$columnKey] ?? '') === '') {
            $resolvedValue = resolveColumnDisplayValue($row, $column);
            if ($resolvedValue !== '' && $resolvedValue !== null) {
                $groups[$groupKey][$columnKey] = $resolvedValue;
            }
        }
    }
}

function buildSummaryRows(array $rows, array $columns, array $summaryRowsConfig): array
{
    if ($summaryRowsConfig === []) {
        return [];
    }

    $summaryMetrics = buildSummaryMetrics($rows, $columns);
    $output = [];

    foreach ($summaryRowsConfig as $summaryRowConfig) {
        $output[] = buildSummaryRow($summaryRowConfig, $columns, $summaryMetrics);
    }

    return $output;
}

function buildSummaryMetrics(array $rows, array $columns): array
{
    $summaryMetrics = initializeSummaryMetrics($columns);

    foreach ($rows as $row) {
        updateSummaryMetrics($summaryMetrics, $row, $columns);
    }

    return finalizeSummaryMetrics($summaryMetrics);
}

function initializeSummaryMetrics(array $columns): array
{
    $sumByColumnIndex = [];

    foreach ($columns as $index => $column) {
        $sumByColumnIndex[$index] = 0.0;
    }

    return [
        'sum_by_column_index' => $sumByColumnIndex,
        'row_count' => 0,
    ];
}

function updateSummaryMetrics(array &$summaryMetrics, array $row, array $columns): void
{
    foreach ($columns as $index => $column) {
        $summaryMetrics['sum_by_column_index'][$index] += resolveColumnNumericValue($row, $column);
    }

    $summaryMetrics['row_count']++;
}

function finalizeSummaryMetrics(array $summaryMetrics): array
{
    foreach ($summaryMetrics['sum_by_column_index'] as $index => $sum) {
        $summaryMetrics['sum_by_column_index'][$index] = normalizeNumericOutput($sum);
    }

    return $summaryMetrics;
}

function buildSummaryRowsFromMetrics(array $columns, array $summaryRowsConfig, array $summaryMetrics): array
{
    if ($summaryRowsConfig === []) {
        return [];
    }

    $output = [];
    $finalizedMetrics = finalizeSummaryMetrics($summaryMetrics);

    foreach ($summaryRowsConfig as $summaryRowConfig) {
        $output[] = buildSummaryRow($summaryRowConfig, $columns, $finalizedMetrics);
    }

    return $output;
}

function buildSummaryRow(array $summaryRowConfig, array $columns, array $summaryMetrics): array
{
    $line = array_fill(0, count($columns), '');
    $cells = $summaryRowConfig['cells'] ?? [];

    foreach ($cells as $cellIndex => $cellValue) {
        $targetIndex = (int)$cellIndex;
        $line[$targetIndex] = resolveSummaryCellValue($cellValue, $summaryMetrics);
    }

    return $line;
}

function resolveSummaryCellValue($cellValue, array $summaryMetrics)
{
    if (!is_array($cellValue)) {
        return formatCsvValue($cellValue);
    }

    $type = (string)($cellValue['type'] ?? '');

    if ($type === 'sum') {
        $columnIndex = (int)$cellValue['column_index'];
        return $summaryMetrics['sum_by_column_index'][$columnIndex] ?? '0';
    }

    if ($type === 'row_count') {
        return (string)($summaryMetrics['row_count'] ?? 0);
    }

    return '';
}

function isSummedColumn(array $column): bool
{
    return ($column['aggregate'] ?? null) === 'sum';
}

function toNumeric($value): float
{
    if (is_int($value) || is_float($value)) {
        return (float)$value;
    }

    if (is_string($value)) {
        $normalized = str_replace([',', ' '], '', $value);
        if (is_numeric($normalized)) {
            return (float)$normalized;
        }
    }

    return 0.0;
}

function normalizeNumericOutput(float $value): string
{
    if (floor($value) === $value) {
        return (string)(int)$value;
    }

    return number_format($value, 2, '.', '');
}

function formatCsvValue($value)
{
    if (is_bool($value)) {
        return $value ? 'true' : 'false';
    }

    if ($value === null || is_scalar($value)) {
        return $value;
    }

    return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

function resolveColumnDisplayValue(array $row, array $column)
{
    if (isset($column['extract']) && is_array($column['extract'])) {
        return resolveExtractColumnValue($row, $column['extract']);
    }

    if (hasColumnCalculation($column)) {
        return normalizeNumericOutput(resolveColumnNumericValue($row, $column));
    }

    $value = resolveColumnBaseValue($row, $column);

    if (isset($column['enum']) && is_array($column['enum'])) {
        $lookupKey = is_bool($value) ? (int)$value : (string)$value;

        if (array_key_exists($lookupKey, $column['enum'])) {
            return $column['enum'][$lookupKey];
        }

        if (array_key_exists($value, $column['enum'])) {
            return $column['enum'][$value];
        }
    }

    return $value;
}

function resolveColumnNumericValue(array $row, array $column): float
{
    $result = hasMultiplyOperation($column)
        ? resolveMultiplyValue($row, $column['multiply'])
        : toNumeric(resolveColumnBaseValue($row, $column, 0));

    foreach (($column['add'] ?? []) as $field) {
        $result += toNumeric(resolveFieldValue($row, (string)$field, 0));
    }

    foreach (($column['subtract'] ?? []) as $field) {
        $result -= toNumeric(resolveFieldValue($row, (string)$field, 0));
    }

    return $result;
}

function resolveColumnBaseValue(array $row, array $column, $default = '')
{
    $key = isset($column['key']) ? trim((string)$column['key']) : '';
    $value = $key !== '' ? resolveFieldValue($row, $key, null) : null;

    if (($value === null || $value === '') && isset($column['fallback'])) {
        $fallbackKey = trim((string)$column['fallback']);
        if ($fallbackKey !== '') {
            return resolveFieldValue($row, $fallbackKey, $default);
        }
    }

    if ($value === null || $value === '') {
        return $default;
    }

    return $value;
}

function resolveFieldValue(array $row, string $field, $default = '')
{
    return array_key_exists($field, $row) ? $row[$field] : $default;
}

function hasColumnCalculation(array $column): bool
{
    return hasMultiplyOperation($column)
        || (isset($column['add']) && is_array($column['add']) && $column['add'] !== [])
        || (isset($column['subtract']) && is_array($column['subtract']) && $column['subtract'] !== []);
}

function hasMultiplyOperation(array $column): bool
{
    return isset($column['multiply']) && is_array($column['multiply']) && count($column['multiply']) >= 2;
}

function resolveMultiplyValue(array $row, array $fields): float
{
    $result = 1.0;

    foreach ($fields as $field) {
        $result *= toNumeric(resolveFieldValue($row, (string)$field, 0));
    }

    return $result;
}

function getColumnStorageKey(array $column): string
{
    if (isset($column['key']) && trim((string)$column['key']) !== '') {
        return trim((string)$column['key']);
    }

    return trim((string)($column['header'] ?? 'column'));
}

function resolveExtractColumnValue(array $row, array $extract)
{
    $default = $extract['default'] ?? '';
    $sourceField = trim((string)($extract['source_field'] ?? ''));
    $format = trim((string)($extract['format'] ?? 'auto'));

    if ($sourceField === '') {
        return $default;
    }

    $payload = resolveFieldValue($row, $sourceField, null);
    if (!is_scalar($payload) || trim((string)$payload) === '') {
        return $default;
    }

    $decoded = decodeExtractPayloadByFormat((string)$payload, $format);
    if ($decoded === null) {
        return $default;
    }

    $directPath = trim((string)($extract['path'] ?? ''));
    if ($directPath !== '') {
        $resolvedValue = resolveDataPathValue($decoded, $directPath);

        if ($resolvedValue === null || $resolvedValue === '') {
            return $default;
        }

        return $resolvedValue;
    }

    $pathByField = $extract['path_by_field'] ?? null;
    if (!is_array($pathByField)) {
        return $default;
    }

    $selectorField = trim((string)($pathByField['field'] ?? ''));
    $map = $pathByField['map'] ?? null;
    if ($selectorField === '' || !is_array($map)) {
        return $default;
    }

    $selectorValue = resolveFieldValue($row, $selectorField, null);
    $resolvedPath = resolveExtractPathFromMap($map, $selectorValue);
    if ($resolvedPath === null) {
        return $default;
    }

    $resolvedValue = resolveDataPathValue($decoded, $resolvedPath);

    if ($resolvedValue === null || $resolvedValue === '') {
        return $default;
    }

    return $resolvedValue;
}

function decodeExtractPayloadByFormat(string $payload, string $format)
{
    $trimmed = trim($payload);

    if ($trimmed === '') {
        return null;
    }

    if ($format === 'json') {
        return decodeJsonPayload($trimmed);
    }

    if ($format === 'serialized') {
        return decodeSerializedPayload($payload);
    }

    $json = decodeJsonPayload($trimmed);
    if ($json !== null) {
        return $json;
    }

    return decodeSerializedPayload($payload);
}

function decodeJsonPayload(string $payload)
{
    $decoded = json_decode($payload, true);

    return json_last_error() === JSON_ERROR_NONE ? $decoded : null;
}

function decodeSerializedPayload(string $payload)
{
    $decoded = @unserialize($payload, ['allowed_classes' => false]);

    if ($decoded === false && trim($payload) !== 'b:0;') {
        return null;
    }

    return $decoded;
}

function resolveExtractPathFromMap(array $map, $selectorValue): ?string
{
    if ($selectorValue === null) {
        return null;
    }

    $lookupKeys = [];

    if (is_bool($selectorValue)) {
        $lookupKeys[] = (string)(int)$selectorValue;
    }

    if (is_scalar($selectorValue)) {
        $lookupKeys[] = (string)$selectorValue;
    }

    foreach ($lookupKeys as $lookupKey) {
        if (array_key_exists($lookupKey, $map)) {
            $path = trim((string)$map[$lookupKey]);
            return $path !== '' ? $path : null;
        }
    }

    return null;
}

function resolveDataPathValue($data, string $path)
{
    if ($path === '') {
        return null;
    }

    $segments = explode('.', $path);
    $current = $data;

    foreach ($segments as $segment) {
        if ($segment === '') {
            return null;
        }

        if (is_array($current) && array_key_exists($segment, $current)) {
            $current = $current[$segment];
            continue;
        }

        if (is_object($current) && isset($current->{$segment})) {
            $current = $current->{$segment};
            continue;
        }

        return null;
    }

    return $current;
}
