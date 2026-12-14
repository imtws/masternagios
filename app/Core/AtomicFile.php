<?php

/**
 * 같은 디렉터리의 임시 파일에 쓴 뒤 rename()으로 교체한다.
 * 같은 파일시스템 안의 rename()은 원자적이라, 읽는 쪽은 이전 파일이나 새 파일 중
 * 하나만 보고 쓰다 만 파일은 보지 않는다.
 */
class AtomicFile {
    public static function ensureDir(string $dir, int $mode = 0750): void {
        if (is_dir($dir)) return;
        if (!@mkdir($dir, $mode, true) && !is_dir($dir)) {
            throw new RuntimeException("디렉터리를 만들 수 없습니다: {$dir}");
        }
        @chmod($dir, $mode);
    }

    public static function write(string $path, string $contents, int $mode = 0640): void {
        $dir = dirname($path);
        self::ensureDir($dir);
        $tmp = $dir . '/.' . basename($path) . '.' . bin2hex(random_bytes(6)) . '.tmp';
        $fh = @fopen($tmp, 'xb');
        if ($fh === false) {
            throw new RuntimeException("임시 파일을 만들 수 없습니다: {$tmp}");
        }
        try {
            @chmod($tmp, $mode);
            $len = strlen($contents);
            $written = 0;
            while ($written < $len) {
                $n = fwrite($fh, substr($contents, $written, 1 << 20));
                if ($n === false || $n === 0) {
                    throw new RuntimeException("파일 쓰기 실패: {$tmp}");
                }
                $written += $n;
            }
            fflush($fh);
            if (function_exists('fsync')) {
                @fsync($fh);
            }
        } catch (Throwable $e) {
            fclose($fh);
            @unlink($tmp);
            throw $e;
        }
        fclose($fh);
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException("파일 교체 실패: {$path}");
        }
    }

    public static function writeJson(string $path, $data, int $mode = 0640, bool $pretty = false): void {
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;
        if ($pretty) $flags |= JSON_PRETTY_PRINT;
        self::write($path, json_encode($data, $flags) . "\n", $mode);
    }

    public static function readJson(string $path): ?array {
        if (!is_file($path)) return null;
        $raw = @file_get_contents($path);
        if ($raw === false) return null;
        $data = json_decode($raw, true);
        return is_array($data) ? $data : null;
    }

    /** 디렉터리와 그 안의 파일을 지운다 (하위 디렉터리 포함). */
    public static function removeTree(string $dir): void {
        if (!is_dir($dir) || is_link($dir)) return;
        foreach (scandir($dir) ?: [] as $name) {
            if ($name === '.' || $name === '..') continue;
            $p = $dir . '/' . $name;
            if (is_dir($p) && !is_link($p)) self::removeTree($p);
            else @unlink($p);
        }
        @rmdir($dir);
    }
}
