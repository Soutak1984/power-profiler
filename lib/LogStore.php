<?php
declare(strict_types=1);

/**
 * Append-only CSV log for INA3221 power samples.
 * The ESP32 keeps posting the same JSON as before. Nothing is written to a database.
 */
final class LogStore
{
    public const COLUMNS = [
        'received_at',
        'device',
        'source_voltage_v',
        'load_voltage_v',
        'current_ma',
        'power_mw',
        'energy_wh',
        'range_channel',
        'ch1_mv',
        'ch2_mv',
        'ch3_mv',
    ];

    private const MAX_POINTS = 5000;

    public static function directory(): string
    {
        return dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage';
    }

    public static function csvPath(): string
    {
        return self::directory() . DIRECTORY_SEPARATOR . 'power_logs.csv';
    }

    private static function metaPath(): string
    {
        return self::directory() . DIRECTORY_SEPARATOR . 'meta.json';
    }

    public static function ensureDirectory(): void
    {
        $dir = self::directory();
        if (is_dir($dir)) {
            return;
        }
        if (!mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException('Could not create the storage directory');
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function appendReading(array $data): int
    {
        $reading = self::validateReading($data);
        self::ensureDirectory();

        $fp = fopen(self::csvPath(), 'c+b');
        if ($fp === false) {
            throw new RuntimeException('Could not open the log');
        }

        try {
            if (!flock($fp, LOCK_EX)) {
                throw new RuntimeException('Could not lock the log');
            }

            $stat = fstat($fp);
            $size = (int) ($stat['size'] ?? 0);
            if ($size === 0) {
                fwrite($fp, self::csvLine(self::COLUMNS));
                $meta = ['rows' => 0, 'devices' => []];
            } else {
                rewind($fp);
                $header = fgets($fp);
                if (!is_string($header) || !str_starts_with($header, 'received_at,')) {
                    throw new RuntimeException('Existing log is not the power profiler CSV');
                }
                $meta = is_file(self::metaPath()) ? self::readMeta() : null;
                if ($meta === null || ((int) $meta['rows'] === 0 && $size > self::headerBytes())) {
                    $meta = self::rebuildMeta($fp);
                }
                fseek($fp, 0, SEEK_END);
            }

            $line = self::csvLine([
                gmdate('Y-m-d\TH:i:s\Z'),
                $reading['device'],
                self::fmt($reading['source_voltage'], 5),
                self::fmt($reading['load_voltage'], 5),
                self::fmt($reading['current_ma'], 6),
                self::fmt($reading['power_mw'], 6),
                self::fmt($reading['energy_wh'], 9),
                (string) $reading['range'],
                self::fmt($reading['ch1_mv'], 5),
                self::fmt($reading['ch2_mv'], 5),
                self::fmt($reading['ch3_mv'], 5),
            ]);
            if (fwrite($fp, $line) === false) {
                throw new RuntimeException('Could not write the log');
            }
            fflush($fp);

            $devices = is_array($meta['devices'] ?? null) ? $meta['devices'] : [];
            if (!in_array($reading['device'], $devices, true)) {
                $devices[] = $reading['device'];
            }
            $rows = (int) ($meta['rows'] ?? 0) + 1;
            self::writeMeta(['rows' => $rows, 'devices' => array_values($devices)]);
            return $rows;
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public static function query(array $query): array
    {
        $device = self::optionalDevice($query['device'] ?? '');
        $from = self::parseQueryTime($query['from'] ?? null);
        $to = self::parseQueryTime($query['to'] ?? null);
        if ($from === null) {
            $from = ($to ?? time()) - 3600;
        }
        if ($to === null) {
            $to = time();
        }
        if ($from > $to) {
            throw new InvalidArgumentException('from is after to');
        }

        $maxPoints = (int) ($query['max_points'] ?? 1200);
        if ($maxPoints < 100) {
            $maxPoints = 100;
        }
        if ($maxPoints > self::MAX_POINTS) {
            $maxPoints = self::MAX_POINTS;
        }

        $scanned = self::reduce($device, $from, $to, $maxPoints);
        $meta = self::ensureMeta();
        $devices = $meta['devices'];
        if ($scanned['latest'] !== null && !in_array($scanned['latest']['device'], $devices, true)) {
            $devices[] = $scanned['latest']['device'];
        }

        $latestAge = null;
        if ($scanned['latest'] !== null) {
            $latestAge = max(0, time() - $scanned['latest']['ts']);
        }

        return [
            'success' => true,
            'storage' => 'csv',
            'server_now' => time(),
            'file_rows' => (int) $meta['rows'],
            'devices' => $devices,
            'matched' => $scanned['matched'],
            'plotted' => count($scanned['points']),
            'from' => $from,
            'to' => $to,
            'latest' => $scanned['latest'],
            'latest_age_s' => $latestAge,
            'stats' => $scanned['stats'],
            'recent' => $scanned['recent'],
            'points' => $scanned['points'],
        ];
    }

    /**
     * @return array{rows: int, devices: list<string>}
     */
    public static function clear(): void
    {
        self::ensureDirectory();
        $fp = fopen(self::csvPath(), 'c+b');
        if ($fp === false) {
            throw new RuntimeException('Could not open the log');
        }
        try {
            if (!flock($fp, LOCK_EX)) {
                throw new RuntimeException('Could not lock the log');
            }
            if (!ftruncate($fp, 0)) {
                throw new RuntimeException('Could not clear the log');
            }
            rewind($fp);
            if (fwrite($fp, self::csvLine(self::COLUMNS)) === false) {
                throw new RuntimeException('Could not clear the log');
            }
            fflush($fp);
            self::writeMeta(['rows' => 0, 'devices' => []]);
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    public static function health(): array
    {
        $meta = self::ensureMeta();
        return [
            'success' => true,
            'storage' => 'csv',
            'path' => 'storage/power_logs.csv',
            'rows' => (int) $meta['rows'],
            'devices' => $meta['devices'],
            'server_now' => time(),
        ];
    }

    public static function optionalDevice(mixed $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '' || strcasecmp($value, 'all') === 0) {
            return null;
        }
        if (!preg_match('/^[A-Za-z0-9._-]{1,40}$/', $value)) {
            throw new InvalidArgumentException('Invalid device');
        }
        return $value;
    }

    public static function parseQueryTime(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        if (!preg_match('/^\d{1,12}$/', $value)) {
            throw new InvalidArgumentException('Time filters must be unix seconds');
        }
        return (int) $value;
    }

    public static function countRows(?string $device, ?int $from, ?int $to): int
    {
        $count = 0;
        self::scanFile($device, $from, $to, static function () use (&$count): void {
            $count++;
        });
        return $count;
    }

    /**
     * @param callable(array<string, mixed>): void $onRow
     */
    public static function iterate(?string $device, ?int $from, ?int $to, callable $onRow): void
    {
        self::scanFile($device, $from, $to, $onRow);
    }

    public static function streamCsv(?string $device, ?int $from, ?int $to, string $downloadName): void
    {
        self::prepareDownload('text/csv; charset=utf-8', $downloadName . '.csv');
        echo "\xEF\xBB\xBF";
        echo self::csvLine(self::COLUMNS);
        $n = 0;
        self::scanFile($device, $from, $to, static function (array $row) use (&$n): void {
            echo self::csvLine(self::rowToFields($row));
            $n++;
            if (($n % 500) === 0) {
                flush();
            }
        });
    }

    /**
     * @param array<string, mixed> $row
     * @return list<string>
     */
    public static function rowToFields(array $row): array
    {
        return [
            (string) $row['received_at'],
            (string) $row['device'],
            self::fmt((float) $row['source_voltage_v'], 5),
            self::fmt((float) $row['load_voltage_v'], 5),
            self::fmt((float) $row['current_ma'], 6),
            self::fmt((float) $row['power_mw'], 6),
            self::fmt((float) $row['energy_wh'], 9),
            (string) $row['range_channel'],
            self::fmt((float) $row['ch1_mv'], 5),
            self::fmt((float) $row['ch2_mv'], 5),
            self::fmt((float) $row['ch3_mv'], 5),
        ];
    }

    /**
     * @param list<string> $fields
     */
    public static function csvLine(array $fields): string
    {
        return implode(',', $fields) . "\n";
    }

    public static function prepareDownload(string $contentType, string $filename): void
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: ' . $contentType);
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }

    /**
     * @param array<string, mixed> $data
     * @return array{device: string, source_voltage: float, load_voltage: float, current_ma: float, power_mw: float, energy_wh: float, range: int, ch1_mv: float, ch2_mv: float, ch3_mv: float}
     */
    private static function validateReading(array $data): array
    {
        $device = trim((string) ($data['device'] ?? ''));
        if (!preg_match('/^[A-Za-z0-9._-]{1,40}$/', $device)) {
            throw new InvalidArgumentException('Invalid device');
        }

        $range = $data['range'] ?? null;
        if (!is_numeric($range) || (int) $range < 1 || (int) $range > 3) {
            throw new InvalidArgumentException('Missing/invalid field: range');
        }

        return [
            'device' => $device,
            'source_voltage' => self::requireNumber($data, 'source_voltage'),
            'load_voltage' => self::requireNumber($data, 'load_voltage'),
            'current_ma' => self::requireNumber($data, 'current_ma'),
            'power_mw' => self::requireNumber($data, 'power_mw'),
            'energy_wh' => self::requireNumber($data, 'energy_wh'),
            'range' => (int) $range,
            'ch1_mv' => self::requireNumber($data, 'ch1_mv'),
            'ch2_mv' => self::requireNumber($data, 'ch2_mv'),
            'ch3_mv' => self::requireNumber($data, 'ch3_mv'),
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function requireNumber(array $data, string $key): float
    {
        if (!array_key_exists($key, $data) || !is_numeric($data[$key])) {
            throw new InvalidArgumentException('Missing/invalid field: ' . $key);
        }
        $value = (float) $data[$key];
        if (!is_finite($value)) {
            throw new InvalidArgumentException('Missing/invalid field: ' . $key);
        }
        return $value;
    }

    private static function fmt(float $value, int $digits): string
    {
        return number_format($value, $digits, '.', '');
    }

    private static function headerBytes(): int
    {
        return strlen(self::csvLine(self::COLUMNS));
    }

    /**
     * @return array{rows: int, devices: list<string>}
     */
    private static function ensureMeta(): array
    {
        if (is_file(self::metaPath())) {
            $meta = self::readMeta();
            $size = is_file(self::csvPath()) ? (int) filesize(self::csvPath()) : 0;
            if ($meta['rows'] > 0 || $size <= self::headerBytes()) {
                return $meta;
            }
        } elseif (!is_file(self::csvPath())) {
            return ['rows' => 0, 'devices' => []];
        }

        $fp = fopen(self::csvPath(), 'rb');
        if ($fp === false) {
            return ['rows' => 0, 'devices' => []];
        }
        try {
            if (!flock($fp, LOCK_EX)) {
                return self::readMeta();
            }
            if (is_file(self::metaPath())) {
                $meta = self::readMeta();
                if ($meta['rows'] > 0) {
                    return $meta;
                }
            }
            $meta = self::rebuildMeta($fp);
            self::writeMeta($meta);
            return $meta;
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    /**
     * @return array{rows: int, devices: list<string>}
     */
    private static function readMeta(): array
    {
        $path = self::metaPath();
        if (!is_file($path)) {
            return ['rows' => 0, 'devices' => []];
        }
        $raw = file_get_contents($path);
        $data = json_decode(is_string($raw) ? $raw : '', true);
        if (!is_array($data)) {
            return ['rows' => 0, 'devices' => []];
        }
        $devices = [];
        foreach ($data['devices'] ?? [] as $device) {
            if (is_string($device) && $device !== '') {
                $devices[] = $device;
            }
        }
        return [
            'rows' => (int) ($data['rows'] ?? 0),
            'devices' => $devices,
        ];
    }

    /**
     * @param array{rows: int, devices: list<string>} $meta
     */
    private static function writeMeta(array $meta): void
    {
        $path = self::metaPath();
        $tmp = $path . '.tmp';
        $json = json_encode(
            ['rows' => (int) $meta['rows'], 'devices' => array_values($meta['devices'])],
            JSON_UNESCAPED_SLASHES
        );
        if ($json === false || file_put_contents($tmp, $json) === false) {
            throw new RuntimeException('Could not update the log index');
        }
        if (is_file($path)) {
            @unlink($path);
        }
        if (!rename($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException('Could not update the log index');
        }
    }

    /**
     * @param resource $fp
     * @return array{rows: int, devices: list<string>}
     */
    private static function rebuildMeta($fp): array
    {
        rewind($fp);
        $rows = 0;
        $devices = [];
        while (($line = fgets($fp)) !== false) {
            $row = self::parseLine($line);
            if ($row === null) {
                continue;
            }
            $rows++;
            $devices[$row['device']] = true;
        }
        return ['rows' => $rows, 'devices' => array_keys($devices)];
    }

    /**
     * @return array{matched: int, latest: ?array<string, mixed>, stats: ?array<string, mixed>, recent: list<array<string, mixed>>, points: list<array<string, mixed>>}
     */
    private static function reduce(?string $device, int $from, int $to, int $maxPoints): array
    {
        $matched = 0;
        $recent = [];
        $buckets = [];
        $first = null;
        $last = null;
        $sumSource = 0.0;
        $sumLoad = 0.0;
        $sumCurrent = 0.0;
        $sumPower = 0.0;
        $minSource = INF;
        $maxSource = -INF;
        $minLoad = INF;
        $maxLoad = -INF;
        $minCurrent = INF;
        $maxCurrent = -INF;
        $minPower = INF;
        $maxPower = -INF;

        $span = max(1, $to - $from);
        $width = $span / $maxPoints;
        if ($width < 1) {
            $width = 1;
        }

        self::scanFile($device, $from, $to, static function (array $row) use (
            &$matched,
            &$recent,
            &$buckets,
            &$first,
            &$last,
            &$sumSource,
            &$sumLoad,
            &$sumCurrent,
            &$sumPower,
            &$minSource,
            &$maxSource,
            &$minLoad,
            &$maxLoad,
            &$minCurrent,
            &$maxCurrent,
            &$minPower,
            &$maxPower,
            $from,
            $width
        ): void {
            $shaped = self::shape($row);
            $matched++;
            if ($first === null) {
                $first = $shaped;
            }
            $last = $shaped;
            $recent[] = $shaped;
            if (count($recent) > 40) {
                array_shift($recent);
            }

            $source = (float) $shaped['source_voltage'];
            $load = (float) $shaped['load_voltage'];
            $current = (float) $shaped['current_ma'];
            $power = (float) $shaped['power_mw'];
            $sumSource += $source;
            $sumLoad += $load;
            $sumCurrent += $current;
            $sumPower += $power;
            $minSource = min($minSource, $source);
            $maxSource = max($maxSource, $source);
            $minLoad = min($minLoad, $load);
            $maxLoad = max($maxLoad, $load);
            $minCurrent = min($minCurrent, $current);
            $maxCurrent = max($maxCurrent, $current);
            $minPower = min($minPower, $power);
            $maxPower = max($maxPower, $power);

            $index = (int) floor(((int) $shaped['ts'] - $from) / $width);
            if ($index < 0) {
                $index = 0;
            }
            if (!isset($buckets[$index]) || abs($current) >= abs((float) $buckets[$index]['current_ma'])) {
                $buckets[$index] = $shaped;
            }
        });

        ksort($buckets);
        $points = array_values($buckets);
        $stats = null;
        if ($matched > 0 && $first !== null && $last !== null) {
            $stats = [
                'source_voltage' => self::aggregate($minSource, $maxSource, $sumSource, $matched),
                'load_voltage' => self::aggregate($minLoad, $maxLoad, $sumLoad, $matched),
                'current_ma' => self::aggregate($minCurrent, $maxCurrent, $sumCurrent, $matched),
                'power_mw' => self::aggregate($minPower, $maxPower, $sumPower, $matched),
                'energy_wh' => [
                    'start' => $first['energy_wh'],
                    'end' => $last['energy_wh'],
                    'delta' => $last['energy_wh'] - $first['energy_wh'],
                ],
            ];
        }

        return [
            'matched' => $matched,
            'latest' => $last,
            'stats' => $stats,
            'recent' => $recent,
            'points' => $points,
        ];
    }

    /**
     * @return array{min: float, max: float, avg: float}
     */
    private static function aggregate(float $min, float $max, float $sum, int $count): array
    {
        return [
            'min' => $min,
            'max' => $max,
            'avg' => $sum / $count,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function shape(array $row): array
    {
        return [
            'ts' => (int) $row['ts'],
            'received_at' => $row['received_at'],
            'device' => $row['device'],
            'source_voltage' => (float) $row['source_voltage_v'],
            'load_voltage' => (float) $row['load_voltage_v'],
            'current_ma' => (float) $row['current_ma'],
            'power_mw' => (float) $row['power_mw'],
            'energy_wh' => (float) $row['energy_wh'],
            'range' => (int) $row['range_channel'],
            'ch1_mv' => (float) $row['ch1_mv'],
            'ch2_mv' => (float) $row['ch2_mv'],
            'ch3_mv' => (float) $row['ch3_mv'],
        ];
    }

    /**
     * @param callable(array<string, mixed>): void $onRow
     */
    private static function scanFile(?string $device, ?int $from, ?int $to, callable $onRow): void
    {
        $path = self::csvPath();
        if (!is_file($path)) {
            return;
        }

        $fp = fopen($path, 'rb');
        if ($fp === false) {
            throw new RuntimeException('Could not open the log');
        }

        try {
            if (!flock($fp, LOCK_SH)) {
                throw new RuntimeException('Could not lock the log');
            }
            $stat = fstat($fp);
            $size = (int) ($stat['size'] ?? 0);
            flock($fp, LOCK_UN);

            if ($size <= 0) {
                return;
            }

            rewind($fp);
            $header = self::readLineUpTo($fp, $size);
            if ($header === null || !str_starts_with($header, 'received_at,')) {
                throw new RuntimeException('Log file header is not the expected CSV header');
            }
            $dataStart = ftell($fp);
            if ($dataStart === false || $dataStart >= $size) {
                return;
            }

            $start = $dataStart;
            if ($from !== null) {
                $start = self::checkpointStart($fp, $dataStart, $size, $from);
            }
            fseek($fp, $start);

            while (($line = self::readLineUpTo($fp, $size)) !== null) {
                $row = self::parseLine($line);
                if ($row === null) {
                    continue;
                }
                if ($from !== null && $row['ts'] < $from) {
                    continue;
                }
                if ($to !== null && $row['ts'] > $to) {
                    break;
                }
                if ($device !== null && $row['device'] !== $device) {
                    continue;
                }
                $onRow($row);
            }
        } finally {
            fclose($fp);
        }
    }

    /**
     * Timestamps are monotonic, so jump near the requested time and scan forward.
     *
     * @param resource $fp
     */
    private static function checkpointStart($fp, int $dataStart, int $fileSize, int $fromUnix): int
    {
        $span = $fileSize - $dataStart;
        if ($span <= 0) {
            return $dataStart;
        }

        $step = (int) max(262144, (int) ceil($span / 400));
        $prev = $dataStart;
        for ($offset = $dataStart; $offset < $fileSize; $offset += $step) {
            $lineStart = self::alignLine($fp, $offset, $dataStart, $fileSize);
            if ($lineStart === null) {
                break;
            }
            fseek($fp, $lineStart);
            $line = self::readLineUpTo($fp, $fileSize);
            if ($line === null) {
                break;
            }
            $ts = self::timestampFromCsvLine($line);
            if ($ts !== null && $ts >= $fromUnix) {
                return $prev;
            }
            $prev = $lineStart;
        }
        return $prev;
    }

    /**
     * @param resource $fp
     */
    private static function alignLine($fp, int $offset, int $dataStart, int $fileSize): ?int
    {
        if ($offset <= $dataStart) {
            return $dataStart;
        }
        if ($offset >= $fileSize) {
            return null;
        }
        fseek($fp, $offset);
        if (self::readLineUpTo($fp, $fileSize) === null) {
            return null;
        }
        $next = ftell($fp);
        if ($next === false || $next >= $fileSize) {
            return null;
        }
        return $next;
    }

    /**
     * Read one line without going past $end, and without asking PHP to
     * allocate a buffer the size of the rest of the file.
     *
     * @param resource $fp
     */
    private static function readLineUpTo($fp, int $end): ?string
    {
        $pos = ftell($fp);
        if ($pos === false || $pos >= $end) {
            return null;
        }

        $line = '';
        while ($pos < $end) {
            $chunk = fread($fp, (int) min(4096, $end - $pos));
            if (!is_string($chunk) || $chunk === '') {
                break;
            }
            $newline = strpos($chunk, "\n");
            if ($newline !== false) {
                $take = $newline + 1;
                $line .= substr($chunk, 0, $take);
                $extra = strlen($chunk) - $take;
                if ($extra > 0) {
                    fseek($fp, -$extra, SEEK_CUR);
                }
                return $line;
            }
            $line .= $chunk;
            if (strlen($line) > 8192) {
                return $line;
            }
            $pos = ftell($fp);
            if ($pos === false) {
                break;
            }
        }

        return $line === '' ? null : $line;
    }

    private static function timestampFromCsvLine(string $line): ?int
    {
        $comma = strpos($line, ',');
        if ($comma === false) {
            return null;
        }
        return self::parseStamp(substr($line, 0, $comma));
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function parseLine(string $line): ?array
    {
        $line = rtrim($line, "\r\n");
        if ($line === '') {
            return null;
        }
        $cols = str_getcsv($line);
        if (count($cols) < 11 || $cols[0] === 'received_at') {
            return null;
        }
        $ts = self::parseStamp((string) $cols[0]);
        if ($ts === null) {
            return null;
        }
        return [
            'received_at' => (string) $cols[0],
            'ts' => $ts,
            'device' => (string) $cols[1],
            'source_voltage_v' => (float) $cols[2],
            'load_voltage_v' => (float) $cols[3],
            'current_ma' => (float) $cols[4],
            'power_mw' => (float) $cols[5],
            'energy_wh' => (float) $cols[6],
            'range_channel' => (int) $cols[7],
            'ch1_mv' => (float) $cols[8],
            'ch2_mv' => (float) $cols[9],
            'ch3_mv' => (float) $cols[10],
        ];
    }

    private static function parseStamp(string $value): ?int
    {
        $stamp = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $value, new DateTimeZone('UTC'));
        if (!$stamp instanceof DateTimeImmutable) {
            return null;
        }
        $errors = DateTimeImmutable::getLastErrors();
        if (is_array($errors) && (($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0)) {
            return null;
        }
        return $stamp->getTimestamp();
    }
}
