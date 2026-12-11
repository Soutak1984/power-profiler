<?php
declare(strict_types=1);

ini_set('display_errors', '0');

require_once __DIR__ . '/lib/LogStore.php';
require_once __DIR__ . '/lib/ExcelExport.php';

function fail(int $status, string $message): never
{
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    echo $message . "\n";
    exit;
}

try {
    $format = strtolower(trim((string) ($_GET['format'] ?? 'csv')));
    $device = LogStore::optionalDevice($_GET['device'] ?? '');
    $from = LogStore::parseQueryTime($_GET['from'] ?? null);
    $to = LogStore::parseQueryTime($_GET['to'] ?? null);
    if ($from !== null && $to !== null && $from > $to) {
        fail(400, 'from is after to');
    }

    $name = 'power_profiler';
    if ($device !== null) {
        $name .= '_' . $device;
    }
    $name .= '_' . gmdate('Ymd_His');

    if ($format === 'csv') {
        LogStore::streamCsv($device, $from, $to, $name);
        exit;
    }
    if ($format === 'xlsx' || $format === 'xls' || $format === 'excel') {
        ExcelExport::stream($device, $from, $to, $name);
        exit;
    }
    fail(400, 'format must be csv or xlsx');
} catch (ExportTooLargeException $e) {
    fail(413, $e->getMessage());
} catch (InvalidArgumentException $e) {
    fail(400, $e->getMessage());
} catch (Throwable $e) {
    error_log($e->getMessage());
    fail(500, 'Could not build the download');
}
