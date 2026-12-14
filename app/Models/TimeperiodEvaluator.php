<?php

/**
 * Nagios timeperiod가 지금 유효한지(=알림이 나갈 수 있는 시간인지) 판정한다. (개발판)
 *
 * 지원하는 규칙
 *   - 요일:            monday 09:00-18:00,19:00-20:00
 *   - 날짜:            2026-12-25 00:00-24:00
 *   - 월 날짜:         december 25  /  day 1  /  day -1
 *   - N번째 요일:      thursday 4 november  /  monday -1 may  /  monday 2
 *   - exclude:         다른 timeperiod 이름 목록 (그 시간대 안이면 밖으로 본다)
 * 날짜 규칙이 오늘에 해당하면 요일 규칙보다 앞선다 (Nagios와 같음).
 * 범위(… - …)·건너뛰기(/ N) 같은 해석 못 하는 규칙은 무시한다.
 *
 * 해석할 수 없거나 정의가 없는 시간대는 '유효'로 본다.
 * 알람이 나는 장애를 놓치지 않는 쪽(미처리로 남김)이 안전하기 때문이다.
 */
class TimeperiodEvaluator {
    private const DAYS = ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'];
    private const MONTHS = ['january', 'february', 'march', 'april', 'may', 'june', 'july',
        'august', 'september', 'october', 'november', 'december'];
    private const META_KEYS = ['timeperiod_name', 'alias', 'name', 'use', 'register', 'exclude'];

    /** @var array<string, array> */
    private array $periods;
    private DateTimeZone $tz;
    /** @var array<string, bool> */
    private array $cache = [];

    public function __construct(array $periods, ?DateTimeZone $tz = null) {
        $this->periods = $periods;
        $this->tz = $tz ?? new DateTimeZone(date_default_timezone_get());
    }

    /** 이름이 비었거나 정의를 모르면 true */
    public function isActive(string $name, ?int $ts = null): bool {
        $name = trim($name);
        if ($name === '') return true;
        $ts ??= time();
        $key = $name . '@' . intdiv($ts, 60);
        return $this->cache[$key] ??= $this->evaluate($name, $ts, 0);
    }

    private function evaluate(string $name, int $ts, int $depth): bool {
        $tp = $this->periods[$name] ?? null;
        if (!is_array($tp) || $depth > 5) return true;

        $dt = (new DateTimeImmutable('@' . $ts))->setTimezone($this->tz);
        $minute = (int)$dt->format('G') * 60 + (int)$dt->format('i');

        $inside = false;
        $dateRule = null;
        foreach ($tp as $k => $v) {
            $k = strtolower(trim((string)$k));
            if (in_array($k, self::META_KEYS, true) || in_array($k, self::DAYS, true)) continue;
            if ($this->dateRuleMatches($k, $dt)) {
                $dateRule = (string)$v;
                break;
            }
        }
        if ($dateRule !== null) {
            $inside = self::inRanges($dateRule, $minute);
        } else {
            $day = self::DAYS[(int)$dt->format('w')];
            foreach ($tp as $k => $v) {
                if (strtolower(trim((string)$k)) === $day) {
                    $inside = self::inRanges((string)$v, $minute);
                    break;
                }
            }
        }
        if (!$inside) return false;

        foreach (array_filter(array_map('trim', explode(',', (string)($tp['exclude'] ?? '')))) as $ex) {
            if (isset($this->periods[$ex]) && $this->evaluate($ex, $ts, $depth + 1)) return false;
        }
        return true;
    }

    /** "08:00-12:00,13:00-18:00" 안에 minute(0~1439)이 들어가는지. "00:00-00:00"은 빈 범위. */
    public static function inRanges(string $ranges, int $minute): bool {
        foreach (explode(',', $ranges) as $r) {
            if (!preg_match('/^\s*(\d{1,2}):(\d{2})\s*-\s*(\d{1,2}):(\d{2})\s*$/', $r, $m)) continue;
            $start = (int)$m[1] * 60 + (int)$m[2];
            $end = (int)$m[3] * 60 + (int)$m[4];
            if ($minute >= $start && $minute < $end) return true;
        }
        return false;
    }

    private function dateRuleMatches(string $rule, DateTimeImmutable $dt): bool {
        $rule = preg_replace('/\s+/', ' ', $rule);
        if (str_contains($rule, ' - ') || str_contains($rule, '/')) return false; // 범위·건너뛰기는 해석하지 않음

        // 2026-12-25
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $rule, $m)) {
            return $dt->format('Y-m-d') === "{$m[1]}-{$m[2]}-{$m[3]}";
        }
        $month = (int)$dt->format('n');
        $dom = (int)$dt->format('j');
        $daysInMonth = (int)$dt->format('t');
        $dayMatch = static fn(int $n) => $n > 0 ? $dom === $n : $dom === $daysInMonth + $n + 1;

        // day 1 / day -1
        if (preg_match('/^day (-?\d+)$/', $rule, $m)) {
            return $dayMatch((int)$m[1]);
        }
        // december 25 / december -1
        if (preg_match('/^([a-z]+) (-?\d+)$/', $rule, $m) && ($mi = array_search($m[1], self::MONTHS, true)) !== false) {
            return $mi + 1 === $month && $dayMatch((int)$m[2]);
        }
        // thursday 4 november / monday -1 may / monday 2
        if (preg_match('/^([a-z]+) (-?\d+)(?: ([a-z]+))?$/', $rule, $m) && ($wd = array_search($m[1], self::DAYS, true)) !== false) {
            if (isset($m[3])) {
                $mi = array_search($m[3], self::MONTHS, true);
                if ($mi === false || $mi + 1 !== $month) return false;
            }
            if ((int)$dt->format('w') !== $wd) return false;
            $n = (int)$m[2];
            $nth = intdiv($dom - 1, 7) + 1;                  // 이번 달 몇 번째 그 요일
            $nthFromEnd = -(intdiv($daysInMonth - $dom, 7) + 1); // 끝에서 몇 번째
            return $n > 0 ? $nth === $n : $nthFromEnd === $n;
        }
        return false;
    }
}
