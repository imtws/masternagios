<?php

class NagiosParser {
    private string $statusFile;
    private string $objectsFile;
    private string $cacheFile;
    private int $cacheTtl;

    public function __construct(
        string $statusFile = '/var/spool/nagios/status.dat',
        string $objectsFile = '/var/spool/nagios/objects.cache',
        string $cacheFile = '/tmp/viewnagios_cache.json',
        int $cacheTtl = 2
    ) {
        $this->statusFile = $statusFile;
        $this->objectsFile = $objectsFile;
        $this->cacheFile = $cacheFile;
        $this->cacheTtl = $cacheTtl;
    }

    /**
     * Get aggregated data, with 2-second file cache
     */
    public function getData(): array {
        $statusMtime = file_exists($this->statusFile) ? filemtime($this->statusFile) : 0;
        $objectsMtime = file_exists($this->objectsFile) ? filemtime($this->objectsFile) : 0;

        if (file_exists($this->cacheFile)) {
            $cacheMtime = filemtime($this->cacheFile);
            if ((time() - $cacheMtime <= $this->cacheTtl) && $cacheMtime >= $statusMtime && $cacheMtime >= $objectsMtime) {
                $cached = @file_get_contents($this->cacheFile);
                if ($cached !== false) {
                    $decoded = json_decode($cached, true);
                    if (is_array($decoded)) {
                        return $decoded;
                    }
                }
            }
        }

        $objects = $this->parseObjectsCache();
        $status = $this->parseStatusDat();

        $data = $this->mergeData($objects, $status);
        @file_put_contents($this->cacheFile, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        return $data;
    }

    private function parseStatusDat(): array {
        if (!file_exists($this->statusFile) || !is_readable($this->statusFile)) {
            return self::parseStatusHandle(false);
        }
        $handle = fopen($this->statusFile, 'r');
        $result = self::parseStatusHandle($handle);
        if ($handle) fclose($handle);
        return $result;
    }

    private function parseObjectsCache(): array {
        if (!file_exists($this->objectsFile) || !is_readable($this->objectsFile)) {
            return self::parseObjectsHandle(false);
        }
        $handle = fopen($this->objectsFile, 'r');
        $result = self::parseObjectsHandle($handle);
        if ($handle) fclose($handle);
        return $result;
    }

    /** 받은 텍스트(원격 내보내기 스크립트가 보낸 status.dat 원문)를 같은 규칙으로 읽는다. */
    public static function parseStatusText(string $text): array {
        $h = self::textHandle($text);
        $result = self::parseStatusHandle($h);
        fclose($h);
        return $result;
    }

    /** 받은 텍스트(objects.cache 원문)를 같은 규칙으로 읽는다. */
    public static function parseObjectsText(string $text): array {
        $h = self::textHandle($text);
        $result = self::parseObjectsHandle($h);
        fclose($h);
        return $result;
    }

    /** @return resource */
    private static function textHandle(string $text) {
        $h = fopen('php://temp/maxmemory:' . (64 * 1024 * 1024), 'w+');
        fwrite($h, $text);
        rewind($h);
        return $h;
    }

    /** @param resource|false $handle */
    private static function parseStatusHandle($handle): array {
        $result = [
            'info' => [],
            'programstatus' => [],
            'hoststatus' => [],
            'servicestatus' => [],
            'hostdowntime' => [],
            'servicedowntime' => [],
            'hostcomment' => [],
            'servicecomment' => []
        ];

        if (!$handle) {
            return $result;
        }

        $curType = '';
        $curItem = [];

        while (($line = fgets($handle)) !== false) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }

            if (str_ends_with($line, '{')) {
                $curType = trim(substr($line, 0, -1));
                $curItem = [];
            } elseif ($line === '}') {
                if ($curType === 'hoststatus' && isset($curItem['host_name'])) {
                    $result['hoststatus'][$curItem['host_name']] = $curItem;
                } elseif ($curType === 'servicestatus' && isset($curItem['host_name'], $curItem['service_description'])) {
                    $result['servicestatus'][$curItem['host_name']][$curItem['service_description']] = $curItem;
                } elseif ($curType === 'programstatus') {
                    $result['programstatus'] = $curItem;
                } elseif ($curType === 'info') {
                    $result['info'] = $curItem;
                } elseif ($curType === 'hostdowntime') {
                    $result['hostdowntime'][] = $curItem;
                } elseif ($curType === 'servicedowntime') {
                    $result['servicedowntime'][] = $curItem;
                } elseif ($curType === 'hostcomment') {
                    $result['hostcomment'][] = $curItem;
                } elseif ($curType === 'servicecomment') {
                    $result['servicecomment'][] = $curItem;
                }
                $curType = '';
            } else {
                $pos = strpos($line, '=');
                if ($pos !== false) {
                    $key = trim(substr($line, 0, $pos));
                    $val = trim(substr($line, $pos + 1));
                    $curItem[$key] = $val;
                }
            }
        }

        return $result;
    }

    /** @param resource|false $handle */
    private static function parseObjectsHandle($handle): array {
        $result = [
            'hosts' => [],
            'services' => [],
            'hostgroups' => [],
            'commands' => [],
            'contacts' => [],
            'contactgroups' => [],
            'timeperiods' => []
        ];

        if (!$handle) {
            return $result;
        }

        $curType = '';
        $curItem = [];

        while (($line = fgets($handle)) !== false) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }

            if (str_starts_with($line, 'define ') && str_ends_with($line, '{')) {
                $curType = trim(substr($line, 7, -1));
                $curItem = [];
            } elseif ($line === '}') {
                if ($curType === 'host' && isset($curItem['host_name'])) {
                    $result['hosts'][$curItem['host_name']] = $curItem;
                } elseif ($curType === 'service' && isset($curItem['host_name'], $curItem['service_description'])) {
                    $result['services'][$curItem['host_name']][$curItem['service_description']] = $curItem['notification_period'] ?? '';
                } elseif ($curType === 'hostgroup' && isset($curItem['hostgroup_name'])) {
                    $members = [];
                    if (!empty($curItem['members'])) {
                        $members = array_map('trim', explode(',', $curItem['members']));
                    }
                    $curItem['members_list'] = $members;
                    $result['hostgroups'][$curItem['hostgroup_name']] = $curItem;
                } elseif ($curType === 'command' && isset($curItem['command_name'])) {
                    $result['commands'][$curItem['command_name']] = $curItem;
                } elseif ($curType === 'contact' && isset($curItem['contact_name'])) {
                    $result['contacts'][$curItem['contact_name']] = $curItem;
                } elseif ($curType === 'contactgroup' && isset($curItem['contactgroup_name'])) {
                    $result['contactgroups'][$curItem['contactgroup_name']] = $curItem;
                } elseif ($curType === 'timeperiod' && isset($curItem['timeperiod_name'])) {
                    $result['timeperiods'][$curItem['timeperiod_name']] = $curItem;
                }
                $curType = '';
            } else {
                $pos = strpos($line, "\t");
                if ($pos === false) {
                    $pos = strpos($line, ' ');
                }
                if ($pos !== false) {
                    $key = trim(substr($line, 0, $pos));
                    $val = trim(substr($line, $pos));
                    $curItem[$key] = $val;
                }
            }
        }

        return $result;
    }

    private function mergeData(array $objects, array $status): array {
        return (new NagiosStateMerger())->merge($objects, $status);
    }
}
