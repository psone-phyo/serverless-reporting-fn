<?php

declare(strict_types=1);

function buildCsvReport(string $filePath, array $request, array $datasets): void
{
    $handle = fopen($filePath, 'wb');

    if ($handle === false) {
        throw new RuntimeException('Unable to create CSV file.');
    }

    try {
        foreach ($request['sections'] as $index => $section) {
            $rows = buildSectionRows($section, $datasets[$section['source']] ?? []);
            writeSectionToCsv($handle, $section, $rows);

            if ($index < count($request['sections']) - 1) {
                fputcsv($handle, []);
                fputcsv($handle, []);
            }
        }
    } finally {
        fclose($handle);
    }
}

function buildSectionRows(array $section, array $datasetRows): array
{
    $type = (string)($section['type'] ?? 'table');

    if ($type === 'group_summary') {
        return buildGroupSummaryRows($section, $datasetRows);
    }

    return array_values($datasetRows);
}

function writeSectionToCsv($handle, array $section, array $rows): void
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

    foreach ($rows as $row) {
        fputcsv($handle, mapRowToCsvLine($row, $section['columns']));
    }

    $totalConfig = normalizeTotalConfig($section);
    if ($totalConfig['enabled']) {
        fputcsv($handle, buildTotalRow($rows, $section['columns'], $totalConfig));
    }
}

function mapRowToCsvLine(array $row, array $columns): array
{
    $line = [];

    foreach ($columns as $column) {
        $line[] = formatCsvValue(resolveColumnDisplayValue($row, $column));
    }

    return $line;
}

function buildGroupSummaryRows(array $section, array $datasetRows): array
{
    $groupBy = (string)$section['group_by'];
    $columns = $section['columns'];
    $groups = [];

    foreach ($datasetRows as $row) {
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

    return array_values($groups);
}

function normalizeTotalConfig(array $section): array
{
    $config = $section['total_row'] ?? $section['totals'] ?? [];

    return [
        'enabled' => (bool)($config['enabled'] ?? false),
        'label' => (string)($config['label'] ?? 'Total'),
        'label_column_index' => isset($config['label_column_index']) ? (int)$config['label_column_index'] : 0,
    ];
}

function buildTotalRow(array $rows, array $columns, array $totalConfig): array
{
    $line = array_fill(0, count($columns), '');
    $labelIndex = count($columns) > 0 ? max(0, min(count($columns) - 1, $totalConfig['label_column_index'])) : 0;

    if ($columns !== []) {
        $line[$labelIndex] = $totalConfig['label'];
    }

    foreach ($columns as $index => $column) {
        if (!isSummedColumn($column)) {
            continue;
        }

        $sum = 0;

        foreach ($rows as $row) {
            $sum += resolveColumnNumericValue($row, $column);
        }

        $line[$index] = normalizeNumericOutput($sum);
    }

    return $line;
}

function isSummedColumn(array $column): bool
{
    return ($column['total'] ?? null) === 'sum';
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
