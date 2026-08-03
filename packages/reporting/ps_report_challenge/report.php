<?php

declare(strict_types=1);

$autoloadPath = __DIR__ . '/vendor/autoload.php';
if (file_exists($autoloadPath)) {
    require_once $autoloadPath;
}

require_once __DIR__ . '/src/Environment.php';
require_once __DIR__ . '/src/Http.php';
require_once __DIR__ . '/src/Authorization.php';
require_once __DIR__ . '/src/Request.php';
require_once __DIR__ . '/src/Database.php';
require_once __DIR__ . '/src/CsvReportBuilder.php';
require_once __DIR__ . '/src/R2Uploader.php';
require_once __DIR__ . '/src/Mailer.php';

function main(array $args): array
{
    $filePath = null;
    $pdo = null;

    try {
        authorizeReportRequest($args);

        $request = parseReportRequest($args);
        validateReportRequest($request);

        $pdo = createPdoConnection($request['project'] ?? null);
        $fileName = buildOutputFileName($request);
        $filePath = '/tmp/' . uniqid('sql_csv_', true) . '_' . $fileName;

        $datasetCounts = buildCsvReport($filePath, $request, $pdo);
        $url = uploadReportToR2($filePath, $fileName);
        $mailResult = sendReportEmailsIfRequested($request, $fileName, $url);

        $response = [
            'success' => true,
            'file' => $fileName,
            'url' => $url,
            'dataset_counts' => $datasetCounts,
            'section_count' => count($request['sections']),
            'format' => $request['format'],
        ];

        if ($mailResult !== null) {
            $response['mail'] = $mailResult;
        }

        return webResponse(200, $response);
    } catch (AuthorizationException $e) {
        $payload = [
            'success' => false,
            'error' => $e->getMessage(),
        ];

        $context = $e->getContext();
        if ($context !== []) {
            $payload['debug'] = $context;
        }

        return webResponse($e->getStatusCode(), $payload);
    } catch (InvalidArgumentException $e) {
        return webResponse(400, [
            'success' => false,
            'error' => $e->getMessage(),
        ]);
    } catch (Throwable $e) {
        return webResponse(500, [
            'success' => false,
            'error' => $e->getMessage(),
        ]);
    } finally {
        $pdo = null;

        if ($filePath && file_exists($filePath)) {
            @unlink($filePath);
        }
    }
}
