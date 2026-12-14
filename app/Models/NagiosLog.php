<?php

class NagiosLog {
    private string $logFile;

    public function __construct(string $logFile = '/var/log/nagios/nagios.log') {
        $this->logFile = $logFile;
    }

    /**
     * Get recent parsed log entries with filtering and pagination
     */
    public function getLogs(array $filter = [], int $limit = 100, int $page = 1): array {
        if (!file_exists($this->logFile) || !is_readable($this->logFile)) {
            return ['total' => 0, 'page' => $page, 'limit' => $limit, 'items' => []];
        }

        // Fast tail reading: read last 5MB or last 5000 lines
        $lines = $this->readTailLines(3000);
        $parsed = [];

        $typeFilter = $filter['type'] ?? 'all';
        $stateFilter = $filter['state'] ?? 'all';
        $search = mb_strtolower(trim($filter['search'] ?? ''));

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] !== '[') continue;

            $pos = strpos($line, ']');
            if ($pos === false) continue;

            $ts = (int)substr($line, 1, $pos - 1);
            $rest = trim(substr($line, $pos + 1));

            $entry = [
                'timestamp' => $ts,
                'datetime' => date('Y-m-d H:i:s', $ts),
                'raw' => $line,
                'type' => 'INFO',
                'host' => '',
                'service' => '',
                'state' => '',
                'state_type' => '',
                'message' => $rest
            ];

            if (str_starts_with($rest, 'SERVICE ALERT:')) {
                $entry['type'] = 'SERVICE_ALERT';
                $parts = explode(';', substr($rest, 15));
                $entry['host'] = $parts[0] ?? '';
                $entry['service'] = $parts[1] ?? '';
                $entry['state'] = $parts[2] ?? '';
                $entry['state_type'] = $parts[3] ?? '';
                $entry['attempt'] = $parts[4] ?? '';
                $entry['message'] = $parts[5] ?? '';
            } elseif (str_starts_with($rest, 'HOST ALERT:')) {
                $entry['type'] = 'HOST_ALERT';
                $parts = explode(';', substr($rest, 12));
                $entry['host'] = $parts[0] ?? '';
                $entry['state'] = $parts[1] ?? '';
                $entry['state_type'] = $parts[2] ?? '';
                $entry['attempt'] = $parts[3] ?? '';
                $entry['message'] = $parts[4] ?? '';
            } elseif (str_starts_with($rest, 'SERVICE NOTIFICATION:') || str_starts_with($rest, 'HOST NOTIFICATION:')) {
                $entry['type'] = 'NOTIFICATION';
                $colon = strpos($rest, ':');
                $parts = explode(';', substr($rest, $colon + 1));
                $entry['contact'] = $parts[0] ?? '';
                $entry['host'] = $parts[1] ?? '';
                if (count($parts) >= 6) {
                    $entry['service'] = $parts[2] ?? '';
                    $entry['state'] = $parts[3] ?? '';
                    $entry['command'] = $parts[4] ?? '';
                    $entry['message'] = $parts[5] ?? '';
                } else {
                    $entry['state'] = $parts[2] ?? '';
                    $entry['command'] = $parts[3] ?? '';
                    $entry['message'] = $parts[4] ?? '';
                }
            } elseif (str_starts_with($rest, 'SERVICE DOWNTIME ALERT:') || str_starts_with($rest, 'HOST DOWNTIME ALERT:')) {
                $entry['type'] = 'DOWNTIME_ALERT';
                $colon = strpos($rest, ':');
                $parts = explode(';', substr($rest, $colon + 1));
                $entry['host'] = $parts[0] ?? '';
                $entry['service'] = $parts[1] ?? '';
                $entry['state'] = $parts[2] ?? '';
                $entry['message'] = $parts[3] ?? '';
            } elseif (str_starts_with($rest, 'SERVICE FLAPPING ALERT:')) {
                $entry['type'] = 'FLAPPING';
                $parts = explode(';', substr($rest, 23));
                $entry['host'] = $parts[0] ?? '';
                $entry['service'] = $parts[1] ?? '';
                $entry['state'] = $parts[2] ?? 'FLAPPING';
                $entry['is_flapping'] = true;
                $entry['flapping_action'] = $parts[2] ?? '';
                $entry['flapping_detail'] = trim($parts[3] ?? '');
                $entry['message'] = $entry['flapping_detail'] ?: $rest;
            } elseif (str_starts_with($rest, 'HOST FLAPPING ALERT:')) {
                $entry['type'] = 'FLAPPING';
                $parts = explode(';', substr($rest, 20));
                $entry['host'] = $parts[0] ?? '';
                $entry['service'] = '';
                $entry['state'] = $parts[1] ?? 'FLAPPING';
                $entry['is_flapping'] = true;
                $entry['flapping_action'] = $parts[1] ?? '';
                $entry['flapping_detail'] = trim($parts[2] ?? '');
                $entry['message'] = $entry['flapping_detail'] ?: $rest;
            } elseif (str_starts_with($rest, 'Warning:')) {
                $entry['type'] = 'WARNING';
                $entry['state'] = 'WARNING';
            }

            if (mb_stripos($rest, 'flapping') !== false) {
                $entry['is_flapping'] = true;
            }

            // Filtering
            if ($typeFilter !== 'all' && $entry['type'] !== $typeFilter) {
                continue;
            }

            if ($stateFilter !== 'all') {
                if (strcasecmp($entry['state'], $stateFilter) !== 0) {
                    continue;
                }
            }

            if ($search !== '') {
                $match = (
                    mb_stripos($entry['host'], $search) !== false ||
                    mb_stripos($entry['service'], $search) !== false ||
                    mb_stripos($entry['message'], $search) !== false ||
                    mb_stripos($entry['state'], $search) !== false ||
                    mb_stripos($entry['type'], $search) !== false
                );
                if (!$match) continue;
            }

            $parsed[] = $entry;
        }

        // Newest first
        $parsed = array_reverse($parsed);
        $total = count($parsed);

        $offset = ($page - 1) * $limit;
        $items = array_slice($parsed, $offset, $limit);

        return [
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
            'total_pages' => ceil($total / $limit) ?: 1,
            'items' => $items
        ];
    }

    private function readTailLines(int $maxLines = 2000): array {
        $fp = fopen($this->logFile, 'r');
        if (!$fp) return [];

        $pos = -2;
        $lines = [];
        $currentLine = '';

        fseek($fp, 0, SEEK_END);
        $fileSize = ftell($fp);
        if ($fileSize === 0) {
            fclose($fp);
            return [];
        }

        // Read up to 2MB backwards
        $readSize = min($fileSize, 2 * 1024 * 1024);
        fseek($fp, -$readSize, SEEK_END);
        $chunk = fread($fp, $readSize);
        fclose($fp);

        $rawLines = explode("\n", $chunk);
        if (count($rawLines) > $maxLines) {
            $rawLines = array_slice($rawLines, -$maxLines);
        }

        return $rawLines;
    }
}
