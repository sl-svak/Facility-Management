<?php

/**
 * Vyhodnocení kontrol za týden nebo měsíc. Jen čte uložené záznamy, nic neukládá.
 * Den začíná hodinou z nastavení (shift_start_hour), stejně jako na Dashboardu.
 */
class EvaluationModel {
    const BASELINE_DAYS = 90;       // z jak dlouhé doby se bere obvyklá délka kontroly
    const MIN_BASELINE = 3;         // kolik starších kontrol je potřeba k porovnání délky
    const MAX_DURATION = 14400;     // delší měření (4 h) znamená zapomenutý otevřený formulář
    const OLD_TICKET_DAYS = 14;
    const TREND_PERIODS = 8;

    private static $months = [1 => 'leden', 'únor', 'březen', 'duben', 'květen', 'červen', 'červenec', 'srpen', 'září', 'říjen', 'listopad', 'prosinec'];

    // ------------------------------------------------------------------ období

    /** Období, do kterého patří datum. Bez platného data poslední ukončené období. */
    public static function period($mode, $date, $shiftHour = 0, $now = null) {
        $mode = $mode === 'month' ? 'month' : 'week';
        $now = $now ?? time();
        $today = strtotime(date('Y-m-d', $now - $shiftHour * 3600));
        $day = null;
        if (is_string($date) && preg_match('/^(20\d\d)-(\d\d)-(\d\d)$/', $date, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            $day = min(strtotime($date), $today);
        }
        $start = self::periodStart($mode, $day ?? $today);
        if ($day === null) $start = self::shiftPeriod($mode, $start, -1);
        $end = self::shiftPeriod($mode, $start, 1);

        return [
            'mode' => $mode,
            'from' => $start,                     // půlnoc prvního dne
            'to' => $end,                         // půlnoc dne po konci období
            'prevFrom' => self::shiftPeriod($mode, $start, -1),
            'today' => $today,
            'shift' => $shiftHour,
            'finished' => $end <= $today,
            'days' => (int)round(($end - $start) / 86400),
            'label' => self::periodLabel($mode, $start),
            'range' => date('j. n. Y', $start) . ' – ' . date('j. n. Y', strtotime('-1 day', $end)),
            'date' => date('Y-m-d', $start),
            'prevDate' => date('Y-m-d', self::shiftPeriod($mode, $start, -1)),
            'nextDate' => $end <= $today ? date('Y-m-d', $end) : null,
        ];
    }

    private static function periodStart($mode, $day) {
        return $mode === 'month' ? strtotime(date('Y-m-01', $day)) : strtotime('-' . (date('N', $day) - 1) . ' days', $day);
    }

    private static function shiftPeriod($mode, $start, $count) {
        return strtotime(sprintf('%+d %s', $count, $mode === 'month' ? 'months' : 'weeks'), $start);
    }

    public static function periodLabel($mode, $start) {
        return $mode === 'month' ? self::$months[(int)date('n', $start)] . ' ' . date('Y', $start) : (int)date('W', $start) . '. týden ' . date('o', $start);
    }

    // Hranice dne v podobě pro porovnání s created_at
    private static function sqlTime($day, $shiftHour) {
        return date('Y-m-d', $day) . ' ' . sprintf('%02d:00:00', $shiftHour);
    }

    /** Začátek a konec období pro porovnání s created_at. */
    public static function sqlBounds(array $p) {
        return [self::sqlTime($p['from'], $p['shift']), self::sqlTime($p['to'], $p['shift'])];
    }

    // ------------------------------------------------------------------ výpočty

    public static function median(array $values) {
        if (!$values) return null;
        sort($values);
        $mid = intdiv(count($values), 2);
        return count($values) % 2 ? $values[$mid] : ($values[$mid - 1] + $values[$mid]) / 2;
    }

    // Další termín: stejné pravidlo jako na Dashboardu (u pětidenního týdne se víkend posouvá na pondělí)
    private static function nextDue($day, $periodDays, $workweek) {
        $due = strtotime('+' . max(1, (int)$periodDays) . ' days', $day);
        if ((int)$workweek === 5) {
            $weekday = (int)date('N', $due);
            if ($weekday >= 6) $due = strtotime('+' . (8 - $weekday) . ' days', $due);
        }
        return $due;
    }

    /**
     * Projde termíny plánu a porovná je s provedenými kontrolami.
     * $base = den poslední kontroly před sledovaným úsekem, nebo den založení plánu ($isNew).
     * $days = seřazené dny provedených kontrol. Vrací [[den, 'ontime'|'late'|'missed'|'pending', dní zpoždění], ...].
     */
    public static function planEvents(array $days, $base, $isNew, $periodDays, $workweek, $today, $until) {
        $events = [];
        $due = self::nextDue($base, $periodDays, $workweek);
        foreach ($days as $day) {
            if ($day < $base || ($day === $base && !$isNew)) continue;
            if ($day === $base) { // kontrola hned v den založení plánu
                $events[] = [$day, 'ontime', 0];
                continue;
            }
            while (($next = self::nextDue($due, $periodDays, $workweek)) <= $day) {
                $events[] = [$due, 'missed', 0];
                $due = $next;
            }
            $events[] = $day <= $due ? [$day, 'ontime', 0] : [$due, 'late', (int)round(($day - $due) / 86400)];
            $due = self::nextDue($day, $periodDays, $workweek);
        }
        for (; $due < $until; $due = self::nextDue($due, $periodDays, $workweek)) {
            $events[] = [$due, $due < $today ? 'missed' : 'pending', 0];
        }
        return $events;
    }

    /** Kolik dní zbývá do překročení limitu při stejném vývoji. Null, když vývoj není zřetelný. $points = [[čas, hodnota], ...] */
    public static function daysToLimit(array $points, $min, $max) {
        $n = count($points);
        if ($n < 5) return null;
        $t0 = $points[0][0];
        $sx = $sy = $sxx = $sxy = $syy = 0.0;
        foreach ($points as $p) {
            $x = ($p[0] - $t0) / 86400;
            $sx += $x; $sy += $p[1]; $sxx += $x * $x; $sxy += $x * $p[1]; $syy += $p[1] * $p[1];
        }
        $vx = $n * $sxx - $sx * $sx;
        $vy = $n * $syy - $sy * $sy;
        if ($vx <= 1e-9 || $vy <= 1e-9) return null;
        $cov = $n * $sxy - $sx * $sy;
        if ($cov * $cov / ($vx * $vy) < 0.6) return null; // hodnoty kolísají, přímkou je nejde popsat
        $slope = $cov / $vx;
        $lastX = ($points[$n - 1][0] - $t0) / 86400;
        $current = ($sy - $slope * $sx) / $n + $slope * $lastX;
        $limit = $slope > 0 ? $max : $min;
        if ($limit === null) return null;
        $days = ($limit - $current) / $slope;
        return $days > 0 ? $days : null;
    }

    // Blíží se hodnota limitu? Hlídá se posledních 10 % povoleného rozsahu.
    private static function nearLimit($value, $min, $max) {
        if ($min !== null && $max !== null) $margin = ($max - $min) * 0.1;
        else $margin = abs((float)($min ?? $max)) * 0.1;
        if ($margin <= 0) return false;
        return ($max !== null && $value <= $max && $value >= $max - $margin) || ($min !== null && $value >= $min && $value <= $min + $margin);
    }

    private static function limit($field, $key) {
        return isset($field[$key]) && is_numeric($field[$key]) ? (float)$field[$key] : null;
    }

    private static function average(array $values) {
        return $values ? array_sum($values) / count($values) : null;
    }

    private static function deviation(array $values) {
        $avg = self::average($values);
        return $values ? sqrt(array_sum(array_map(function ($v) use ($avg) { return ($v - $avg) ** 2; }, $values)) / count($values)) : 0;
    }

    // ------------------------------------------------------------------ sestavení

    /**
     * @param array  $p           období z period()
     * @param string $assetFilter SQL podmínka na tabulku assets s aliasem "a" (oprávnění a zvolený úsek)
     */
    public static function build(array $p, $assetFilter, $withTickets = true) {
        $pdo = Database::getConnection();
        $shift = $p['shift'];
        $sql = function ($day) use ($shift) { return self::sqlTime($day, $shift); };
        $day = function ($time) use ($shift) { return strtotime(date('Y-m-d', strtotime((string)$time) - $shift * 3600)); };
        $inPeriod = function ($d) use ($p) { return $d >= $p['from'] && $d < $p['to']; };

        $assets = [];
        foreach ($pdo->query("SELECT a.id, a.name, a.operational_status, d.name AS department FROM assets a LEFT JOIN departments d ON a.department_id = d.id WHERE a.is_active = 1 AND ($assetFilter) ORDER BY a.name, a.id") as $a) {
            $assets[(int)$a['id']] = $a + ['checks' => 0, 'ko' => 0, 'stopped' => 0, 'seconds' => 0, 'missed' => 0, 'late' => 0, 'tickets' => 0, 'ratios' => []];
        }
        $templates = [];
        foreach ($pdo->query("SELECT id, title, schema_json, estimated_minutes, is_active FROM form_templates") as $t) {
            $schema = json_decode((string)$t['schema_json'], true);
            $fields = [];
            foreach (is_array($schema) ? $schema : [] as $index => $f) {
                if (is_array($f)) $fields[(string)($f['id'] ?? ($f['label'] ?? ('Položka #' . ((int)$index + 1))))] = $f;
            }
            $templates[(int)$t['id']] = ['title' => $t['title'], 'estimate' => (int)$t['estimated_minutes'], 'active' => (int)$t['is_active'], 'fields' => $fields, 'defects' => FormModel::defectMap($schema)];
        }

        $r = [
            'period' => $p, 'assets' => [], 'focus' => [],
            'now' => self::emptyTotals(), 'prev' => self::emptyTotals(),
            'plans' => [], 'planNow' => self::emptyPlan(), 'planPrev' => self::emptyPlan(),
            'durations' => [], 'longChecks' => [], 'technicians' => [],
            'defects' => [], 'values' => [], 'meters' => [],
            'tickets' => null, 'trend' => [], 'noPlan' => [], 'skippedDurations' => 0,
        ];
        if (!$assets) return $r;

        // --- Přehled kontrol (bez vyplněných dat) -------------------------------
        $baselineFrom = strtotime('-' . self::BASELINE_DAYS . ' days', $p['from']);
        $lightFrom = min($p['prevFrom'], $baselineFrom);
        $history = $stops = $durations = [];
        $lastBefore = $pdo->prepare("
            SELECT i.asset_id, i.form_template_id, i.status, i.created_at FROM inspections i
            JOIN (SELECT asset_id, form_template_id, MAX(created_at) AS m FROM inspections WHERE created_at < ? GROUP BY asset_id, form_template_id) x
              ON x.asset_id = i.asset_id AND x.form_template_id = i.form_template_id AND x.m = i.created_at
            JOIN assets a ON a.id = i.asset_id WHERE a.is_active = 1 AND ($assetFilter) ORDER BY i.created_at, i.id");
        $lastBefore->execute([$sql($lightFrom)]);
        foreach ($lastBefore->fetchAll() as $i) {
            $history[$i['asset_id'] . '|' . $i['form_template_id']][] = $day($i['created_at']);
            $stops[(int)$i['asset_id']][] = [$day($i['created_at']), $i['status'] === 'Odstaveno'];
        }
        $light = $pdo->prepare("
            SELECT i.id, i.asset_id, i.form_template_id, i.technician_id, i.status, i.duration_seconds, i.created_at, u.first_name, u.last_name
            FROM inspections i JOIN assets a ON a.id = i.asset_id LEFT JOIN users u ON u.id = i.technician_id
            WHERE i.created_at >= ? AND a.is_active = 1 AND ($assetFilter) ORDER BY i.created_at, i.id");
        $light->execute([$sql($lightFrom)]);
        $current = [];
        while ($i = $light->fetch()) {
            $assetId = (int)$i['asset_id'];
            $key = $assetId . '|' . $i['form_template_id'];
            $d = $day($i['created_at']);
            $history[$key][] = $d;
            $stops[$assetId][] = [$d, $i['status'] === 'Odstaveno'];
            $seconds = (int)$i['duration_seconds'];
            $valid = $seconds > 0 && $seconds <= self::MAX_DURATION && $i['status'] !== 'Odstaveno';
            if ($valid && $d >= $baselineFrom && $d < $p['from']) $durations[$key][] = $seconds;
            $bucket = $inPeriod($d) ? 'now' : ($d >= $p['prevFrom'] && $d < $p['from'] ? 'prev' : null);
            if ($bucket === null) continue;
            $r[$bucket]['checks']++;
            if ($i['status'] === 'KO') $r[$bucket]['ko']++;
            if ($i['status'] === 'Odstaveno') $r[$bucket]['stopped']++;
            if ($valid) $r[$bucket]['seconds'] += $seconds;
            if ($bucket === 'now') $current[] = $i + ['key' => $key, 'seconds' => $seconds, 'valid' => $valid];
        }

        self::evaluateDurations($r, $assets, $templates, $current, $durations);
        self::evaluatePlans($r, $assets, $templates, $pdo, $assetFilter, $history, $stops, $day, $inPeriod);
        self::evaluateAnswers($r, $assets, $templates, $pdo, $assetFilter, $sql, $day);
        if ($withTickets) self::evaluateTickets($r, $assets, $pdo, $assetFilter, $sql);
        self::evaluateTrend($r, $pdo, $assetFilter, $sql);

        foreach ($assets as $id => $a) {
            $a['ratio'] = self::median($a['ratios']);
            unset($a['ratios']);
            if ($a['checks'] || $a['missed'] || $a['late'] || $a['tickets']) $r['assets'][$id] = $a;
        }
        uasort($r['assets'], function ($x, $y) {
            return [$y['ko'] + $y['missed'], $y['tickets'], $y['ratio'] ?? 0] <=> [$x['ko'] + $x['missed'], $x['tickets'], $x['ratio'] ?? 0];
        });
        self::buildFocus($r);
        return $r;
    }

    private static function emptyTotals() {
        return ['checks' => 0, 'ko' => 0, 'stopped' => 0, 'seconds' => 0];
    }

    private static function emptyPlan() {
        return ['ontime' => 0, 'late' => 0, 'missed' => 0, 'excused' => 0, 'pending' => 0];
    }

    // --- Délka kontrol a práce techniků ---------------------------------------
    private static function evaluateDurations(array &$r, array &$assets, array $templates, array $current, array $baseline) {
        $usual = [];
        foreach ($baseline as $key => $list) {
            if (count($list) >= self::MIN_BASELINE) $usual[$key] = self::median($list);
        }
        $groups = [];
        foreach ($current as $i) {
            $assetId = (int)$i['asset_id'];
            $assets[$assetId]['checks']++;
            if ($i['status'] === 'KO') $assets[$assetId]['ko']++;
            if ($i['status'] === 'Odstaveno') $assets[$assetId]['stopped']++;

            $tech = (int)$i['technician_id'];
            if (!isset($r['technicians'][$tech])) {
                $name = trim($i['first_name'] . ' ' . $i['last_name']);
                $r['technicians'][$tech] = ['name' => $name !== '' ? $name : 'Neznámý technik', 'checks' => 0, 'ko' => 0, 'seconds' => 0, 'fast' => 0, 'ratios' => [], 'assets' => []];
            }
            $t = &$r['technicians'][$tech];
            $t['checks']++;
            $t['assets'][$assetId] = true;
            if ($i['status'] === 'KO') $t['ko']++;
            if (!$i['valid']) {
                if ($i['seconds'] > self::MAX_DURATION) $r['skippedDurations']++;
                unset($t);
                continue;
            }
            $assets[$assetId]['seconds'] += $i['seconds'];
            $t['seconds'] += $i['seconds'];
            $groups[$i['key']][] = $i;
            $base = $usual[$i['key']] ?? null;
            if ($base) {
                $ratio = $i['seconds'] / $base;
                $t['ratios'][] = $ratio;
                $assets[$assetId]['ratios'][] = $ratio;
                if ($base >= 120 && $ratio < 0.3) $t['fast']++;
                if ($ratio >= 2 && $i['seconds'] - $base >= 180) {
                    $r['longChecks'][] = ['id' => $i['id'], 'time' => $i['created_at'], 'asset' => $assets[$assetId]['name'], 'template' => $templates[(int)$i['form_template_id']]['title'] ?? '', 'tech' => $t['name'], 'status' => $i['status'], 'seconds' => $i['seconds'], 'usual' => $base, 'ratio' => $ratio];
                }
            }
            unset($t);
        }
        foreach ($groups as $key => $list) {
            [$assetId, $templateId] = array_map('intval', explode('|', $key));
            $seconds = array_column($list, 'seconds');
            $median = self::median($seconds);
            $base = $usual[$key] ?? null;
            $flag = '';
            if ($base) {
                if ($median - $base >= 120 && ($median >= 2 * $base || (count($list) > 1 && $median >= 1.5 * $base))) $flag = 'longer';
                elseif ($base >= 120 && $median <= 0.4 * $base) $flag = 'shorter';
            }
            $r['durations'][] = [
                'asset' => $assets[$assetId]['name'], 'template' => $templates[$templateId]['title'] ?? '', 'estimate' => $templates[$templateId]['estimate'] ?? 0,
                'count' => count($list), 'min' => min($seconds), 'max' => max($seconds), 'median' => $median, 'total' => array_sum($seconds),
                'usual' => $base, 'ratio' => $base ? $median / $base : null, 'flag' => $flag,
            ];
        }
        usort($r['durations'], function ($x, $y) { return [$y['ratio'] ?? 0, $y['total']] <=> [$x['ratio'] ?? 0, $x['total']]; });
        usort($r['longChecks'], function ($x, $y) { return $y['ratio'] <=> $x['ratio']; });
        foreach ($r['technicians'] as &$t) {
            $t['ratio'] = self::median($t['ratios']);
            $t['assets'] = count($t['assets']);
            unset($t['ratios']);
        }
        unset($t);
        uasort($r['technicians'], function ($x, $y) { return $y['checks'] <=> $x['checks']; });
    }

    // --- Plnění plánu ----------------------------------------------------------
    private static function evaluatePlans(array &$r, array &$assets, array $templates, PDO $pdo, $assetFilter, array $history, array $stops, $day, $inPeriod) {
        $p = $r['period'];
        $workweek = SettingModel::get('workweek_days', 5);
        foreach ($stops as &$list) usort($list, function ($x, $y) { return $x[0] <=> $y[0]; });
        unset($list);
        // Odstávka se pozná z kontrol; období po poslední kontrole podle dnešního stavu zařízení
        $wasStopped = function ($assetId, $d) use ($stops, $assets) {
            $list = $stops[$assetId] ?? [];
            $last = null;
            foreach ($list as $index => $s) {
                if ($s[0] > $d) break;
                $last = $index;
            }
            if ($last !== null && $list[$last][1]) return true;
            return $assets[$assetId]['operational_status'] === 'stopped' && ($last === null || $last === count($list) - 1);
        };
        $planned = [];
        $rules = $pdo->query("SELECT r.asset_id, r.form_template_id, r.period_days, r.created_at FROM asset_form_rules r JOIN assets a ON a.id = r.asset_id JOIN form_templates t ON t.id = r.form_template_id WHERE a.is_active = 1 AND t.is_active = 1 AND ($assetFilter)");
        foreach ($rules->fetchAll() as $rule) {
            $assetId = (int)$rule['asset_id'];
            $planned[$assetId] = true;
            $created = $day($rule['created_at']);
            $days = array_values(array_unique($history[$assetId . '|' . $rule['form_template_id']] ?? []));
            sort($days);
            $base = $created;
            $isNew = true;
            foreach ($days as $d) {
                if ($d >= $p['prevFrom'] && !$isNew) break;
                if ($d < $p['prevFrom'] || $d < $created) { $base = $d; $isNew = false; }
            }
            $row = ['asset' => $assets[$assetId]['name'], 'template' => $templates[(int)$rule['form_template_id']]['title'], 'period' => (int)$rule['period_days'], 'last' => $days ? end($days) : null, 'maxLate' => 0, 'missedDays' => []] + self::emptyPlan();
            foreach (self::planEvents($days, $base, $isNew, $rule['period_days'], $workweek, $p['today'], $p['to']) as [$d, $type, $late]) {
                if ($d < $created) continue; // plán tehdy ještě neexistoval
                if ($type !== 'ontime' && $wasStopped($assetId, $d)) $type = 'excused';
                if ($inPeriod($d)) {
                    $row[$type]++;
                    $r['planNow'][$type]++;
                    if ($type === 'missed') $row['missedDays'][] = $d;
                    if ($type === 'late') $row['maxLate'] = max($row['maxLate'], $late);
                } elseif ($d >= $p['prevFrom'] && $d < $p['from']) {
                    $r['planPrev'][$type]++;
                }
            }
            $assets[$assetId]['missed'] += $row['missed'];
            $assets[$assetId]['late'] += $row['late'];
            if ($row['ontime'] + $row['late'] + $row['missed'] + $row['excused'] + $row['pending']) $r['plans'][] = $row;
        }
        usort($r['plans'], function ($x, $y) { return [$y['missed'], $y['late'], $x['asset']] <=> [$x['missed'], $x['late'], $y['asset']]; });
        foreach ($assets as $id => $a) {
            if (!isset($planned[$id]) && $a['operational_status'] !== 'stopped') $r['noPlan'][] = $a['name'];
        }
    }

    // --- Závady podle položek, měřené hodnoty a měřidla --------------------------
    private static function evaluateAnswers(array &$r, array $assets, array $templates, PDO $pdo, $assetFilter, $sql, $day) {
        $p = $r['period'];
        $stmt = $pdo->prepare("SELECT i.id, i.asset_id, i.form_template_id, i.status, i.data_json, i.created_at FROM inspections i JOIN assets a ON a.id = i.asset_id
            WHERE i.created_at >= ? AND i.created_at < ? AND a.is_active = 1 AND ($assetFilter) ORDER BY i.created_at, i.id");
        // O 35 dní víc, aby se spotřeba prvního období měla od čeho počítat
        $stmt->execute([$sql(strtotime('-35 days', $p['prevFrom'])), $sql($p['to'])]);
        $defects = $values = $meters = [];
        while ($i = $stmt->fetch()) {
            $data = json_decode((string)$i['data_json'], true);
            $template = $templates[(int)$i['form_template_id']] ?? null;
            if (!is_array($data) || !$template) continue;
            $d = $day($i['created_at']);
            $bucket = $d >= $p['from'] ? 'now' : ($d >= $p['prevFrom'] ? 'prev' : null);
            foreach ($data as $field => $value) {
                $field = (string)$field;
                if (FormModel::isDetailKey($field) && !isset($template['fields'][$field])) continue;
                $def = $template['fields'][$field] ?? [];
                $type = $def['type'] ?? '';
                $key = $i['asset_id'] . '|' . $i['form_template_id'] . '|' . $field;
                $head = ['asset' => $assets[(int)$i['asset_id']]['name'], 'template' => $template['title'], 'label' => FormModel::dataLabel($field, array_map(function ($f) use ($field) { return $f['label'] ?? $field; }, $template['fields']))];
                $problem = null;

                if (in_array($type, ['number', 'numeric_limit', 'meter_reading'], true) && is_numeric($value)) {
                    $value = (float)$value;
                    $min = self::limit($def, 'min');
                    $max = self::limit($def, 'max');
                    $unit = trim((string)($def['unit'] ?? ''));
                    if ($min !== null && $value < $min) $problem = 'pod limitem';
                    if ($max !== null && $value > $max) $problem = 'nad limitem';
                    if ($type === 'meter_reading') {
                        $meters[$key] = ($meters[$key] ?? $head + ['unit' => $unit]);
                        $meters[$key]['readings'][] = [strtotime((string)$i['created_at']), $value, $bucket];
                    } elseif ($bucket !== null) {
                        $values[$key] = ($values[$key] ?? $head + ['unit' => $unit, 'min' => $min, 'max' => $max, 'now' => [], 'prev' => [], 'points' => [], 'out' => 0]);
                        $values[$key][$bucket][] = $value;
                        $values[$key]['points'][] = [strtotime((string)$i['created_at']), $value];
                        if ($bucket === 'now' && $problem) $values[$key]['out']++;
                    }
                    if ($problem) $problem .= ' (' . self::number($value) . ($unit !== '' ? ' ' . $unit : '') . ')';
                } elseif ($value === 'KO' || $value === 'ko' || (is_array($value) && ($value['status'] ?? '') === 'KO')) {
                    $problem = 'KO';
                } elseif (isset($template['defects'][$field]) && $value === $template['defects'][$field]) {
                    $problem = 'odpověď ' . $value;
                }
                if ($problem === null || $bucket === null || $i['status'] === 'Odstaveno') continue;
                $defects[$key] = $defects[$key] ?? $head + ['now' => 0, 'prev' => 0, 'last' => null, 'problem' => '', 'note' => '', 'id' => 0];
                $defects[$key][$bucket]++;
                if ($bucket === 'now') {
                    $note = $data[$field . FormModel::NOTE_SUFFIX] ?? '';
                    $defects[$key]['last'] = strtotime((string)$i['created_at']);
                    $defects[$key]['problem'] = $problem;
                    $defects[$key]['id'] = (int)$i['id'];
                    if (is_string($note) && trim($note) !== '') $defects[$key]['note'] = trim($note);
                }
            }
        }
        foreach ($defects as $x) {
            if (!$x['now']) continue;
            $x['repeated'] = $x['now'] >= 2 || $x['prev'] >= 1;
            $r['defects'][] = $x;
        }
        usort($r['defects'], function ($x, $y) { return [$y['now'], $y['prev'], $y['last']] <=> [$x['now'], $x['prev'], $x['last']]; });

        foreach ($values as $x) {
            if (!$x['now']) continue;
            $x['low'] = min($x['now']);
            $x['high'] = max($x['now']);
            $x['avg'] = self::average($x['now']);
            $x['lastValue'] = end($x['now']);
            $x['count'] = count($x['now']);
            $x['prevAvg'] = self::average($x['prev']);
            $x['near'] = !$x['out'] && ($x['min'] !== null || $x['max'] !== null) && self::nearLimit($x['lastValue'], $x['min'], $x['max']);
            $days = $x['out'] ? null : self::daysToLimit($x['points'], $x['min'], $x['max']);
            $x['daysToLimit'] = $days !== null && $days <= max(30, $p['days']) ? max(1, (int)floor($days)) : null;
            $x['shifted'] = false;
            if ($x['count'] >= 3 && count($x['prev']) >= 3 && abs($x['prevAvg']) > 1e-9) {
                $change = abs($x['avg'] - $x['prevAvg']);
                $x['shifted'] = $change >= 0.2 * abs($x['prevAvg']) && $change > 2 * self::deviation($x['prev']);
            }
            unset($x['points'], $x['now'], $x['prev']);
            $r['values'][] = $x;
        }
        usort($r['values'], function ($x, $y) {
            return [$y['out'], $y['near'] || $y['daysToLimit'], $y['shifted'], $x['asset']] <=> [$x['out'], $x['near'] || $x['daysToLimit'], $x['shifted'], $y['asset']];
        });

        foreach ($meters as $x) {
            $use = ['now' => [0.0, 0.0], 'prev' => [0.0, 0.0]]; // [spotřeba, dní]
            $drops = $count = 0;
            $last = null;
            foreach ($x['readings'] as $reading) {
                [$time, $value, $bucket] = $reading;
                if ($bucket === 'now') $count++;
                if ($last !== null && $bucket !== null) {
                    if ($value < $last[1]) {
                        if ($bucket === 'now') $drops++; // výměna měřidla nebo překlep, spotřebu z toho určit nejde
                    } else {
                        $use[$bucket][0] += $value - $last[1];
                        $use[$bucket][1] += ($time - $last[0]) / 86400;
                    }
                }
                $last = $reading;
            }
            if (!$count) continue;
            $x['lastValue'] = $last[1];
            $x['count'] = $count;
            $x['drops'] = $drops;
            $x['used'] = $use['now'][1] > 0 ? round($use['now'][0], 3) : null;
            // Odečty těsně po sobě by denní spotřebu zkreslily
            $x['perDay'] = $use['now'][1] >= 0.5 ? $use['now'][0] / $use['now'][1] : null;
            $x['prevPerDay'] = $use['prev'][1] >= 0.5 ? $use['prev'][0] / $use['prev'][1] : null;
            $x['change'] = $x['perDay'] !== null && $x['prevPerDay'] > 0 ? $x['perDay'] / $x['prevPerDay'] - 1 : null;
            $x['flag'] = $x['change'] !== null && abs($x['change']) >= 0.3;
            unset($x['readings']);
            $r['meters'][] = $x;
        }
        usort($r['meters'], function ($x, $y) { return [$y['drops'], $y['flag'], abs($y['change'] ?? 0)] <=> [$x['drops'], $x['flag'], abs($x['change'] ?? 0)]; });
    }

    // --- Úkoly a závady ----------------------------------------------------------
    private static function evaluateTickets(array &$r, array &$assets, PDO $pdo, $assetFilter, $sql) {
        $p = $r['period'];
        $from = $sql($p['from']);
        $to = $sql($p['to']);
        $prev = $sql($p['prevFrom']);
        $stmt = $pdo->prepare("SELECT t.id, t.asset_id, t.title, t.status, t.created_at, t.resolved_at FROM tickets t JOIN assets a ON a.id = t.asset_id
            WHERE t.created_at < ? AND (t.status = 'open' OR t.resolved_at >= ? OR t.created_at >= ?) AND a.is_active = 1 AND ($assetFilter) ORDER BY t.created_at, t.id");
        $stmt->execute([$to, $prev, $prev]);
        $t = ['new' => 0, 'newPrev' => 0, 'missed' => 0, 'closed' => 0, 'closedPrev' => 0, 'open' => 0, 'hours' => [], 'hoursPrev' => [], 'openList' => []];
        $end = min(strtotime($to), time());
        foreach ($stmt->fetchAll() as $x) {
            // Úkol za vynechanou kontrolu zakládá Dashboard sám, mezi závady zařízení nepatří
            $isMissed = strpos((string)$x['title'], 'Opomenutá kontrola:') === 0;
            $closedAt = $x['status'] === 'open' ? null : $x['resolved_at'];
            if ($x['created_at'] >= $from) $isMissed ? $t['missed']++ : $t['new']++;
            elseif ($x['created_at'] >= $prev && !$isMissed) $t['newPrev']++;
            if ($closedAt !== null && !$isMissed && $closedAt >= $prev && $closedAt < $to) {
                $suffix = $closedAt >= $from ? '' : 'Prev';
                $t['closed' . $suffix]++;
                $t['hours' . $suffix][] = max(0, strtotime($closedAt) - strtotime($x['created_at'])) / 3600;
            }
            if ($x['status'] === 'open' || ($closedAt !== null && $closedAt >= $to)) {
                $t['open']++;
                $assets[(int)$x['asset_id']]['tickets']++;
                $t['openList'][] = ['id' => (int)$x['id'], 'asset' => $assets[(int)$x['asset_id']]['name'], 'title' => $x['title'], 'created' => strtotime($x['created_at']), 'days' => (int)floor(max(0, $end - strtotime($x['created_at'])) / 86400)];
            }
        }
        $t['hours'] = self::average($t['hours']);
        $t['hoursPrev'] = self::average($t['hoursPrev']);
        $r['tickets'] = $t;
    }

    // --- Vývoj za posledních několik období --------------------------------------
    private static function evaluateTrend(array &$r, PDO $pdo, $assetFilter, $sql) {
        $p = $r['period'];
        $rows = [];
        for ($i = self::TREND_PERIODS - 1; $i >= 0; $i--) {
            $start = self::shiftPeriod($p['mode'], $p['from'], -$i);
            $rows[$start] = ['label' => $p['mode'] === 'month' ? date('n/Y', $start) : (int)date('W', $start) . '. týden', 'checks' => 0, 'ko' => 0, 'seconds' => 0, 'timed' => 0];
        }
        $shift = (int)$p['shift'];
        $max = self::MAX_DURATION;
        $stmt = $pdo->prepare("
            SELECT DATE(DATE_SUB(i.created_at, INTERVAL $shift HOUR)) AS d, COUNT(*) AS checks, SUM(i.status = 'KO') AS ko,
                   SUM(CASE WHEN i.status <> 'Odstaveno' AND i.duration_seconds BETWEEN 1 AND $max THEN i.duration_seconds ELSE 0 END) AS seconds,
                   SUM(i.status <> 'Odstaveno' AND i.duration_seconds BETWEEN 1 AND $max) AS timed
            FROM inspections i JOIN assets a ON a.id = i.asset_id
            WHERE i.created_at >= ? AND i.created_at < ? AND a.is_active = 1 AND ($assetFilter) GROUP BY d");
        $stmt->execute([$sql(array_key_first($rows)), $sql($p['to'])]);
        foreach ($stmt->fetchAll() as $x) {
            $start = self::periodStart($p['mode'], strtotime($x['d']));
            if (!isset($rows[$start])) continue;
            foreach (['checks', 'ko', 'seconds', 'timed'] as $k) $rows[$start][$k] += (int)$x[$k];
        }
        $r['trend'] = array_values($rows);
    }

    // --- Na co se zaměřit ----------------------------------------------------------
    private static function buildFocus(array &$r) {
        $add = function ($level, $asset, $text) use (&$r) { $r['focus'][] = ['level' => $level, 'asset' => $asset, 'text' => $text]; };
        foreach ($r['plans'] as $x) {
            if ($x['missed']) $add($x['ontime'] + $x['late'] === 0 || $x['missed'] >= 3 ? 3 : 2, $x['asset'], "{$x['template']}: vynecháno {$x['missed']} z " . ($x['ontime'] + $x['late'] + $x['missed']) . ' plánovaných kontrol.');
        }
        foreach ($r['defects'] as $x) {
            if ($x['repeated']) $add($x['now'] >= 2 ? 3 : 2, $x['asset'], "Opakovaná závada „{$x['label']}“: {$x['now']}× v tomto období, {$x['prev']}× v minulém.");
        }
        foreach ($r['values'] as $x) {
            $unit = $x['unit'] !== '' ? ' ' . $x['unit'] : '';
            if ($x['daysToLimit']) $add(2, $x['asset'], "{$x['label']}: při stejném vývoji překročí limit přibližně za " . self::days($x['daysToLimit']) . " (naposledy " . self::number($x['lastValue']) . "$unit).");
            elseif ($x['near']) $add(2, $x['asset'], "{$x['label']}: poslední hodnota " . self::number($x['lastValue']) . "$unit je těsně u limitu.");
            elseif ($x['shifted']) $add(1, $x['asset'], "{$x['label']}: průměr se změnil z " . self::number($x['prevAvg']) . ' na ' . self::number($x['avg']) . "$unit.");
        }
        foreach ($r['durations'] as $x) {
            if ($x['flag'] === 'longer') $add(2, $x['asset'], "{$x['template']}: kontrola trvá " . self::duration($x['median']) . ', obvykle ' . self::duration($x['usual']) . '. Zvýšená pracnost může znamenat problém.');
            if ($x['flag'] === 'shorter') $add(1, $x['asset'], "{$x['template']}: kontrola trvá jen " . self::duration($x['median']) . ', obvykle ' . self::duration($x['usual']) . '.');
        }
        foreach ($r['meters'] as $x) {
            if ($x['drops']) $add(2, $x['asset'], "{$x['label']}: stav měřidla klesl. Byla to výměna měřidla, nebo překlep?");
            if ($x['flag']) $add(2, $x['asset'], "{$x['label']}: denní spotřeba " . ($x['change'] > 0 ? 'vzrostla' : 'klesla') . ' o ' . round(abs($x['change']) * 100) . ' %.');
        }
        foreach ($r['tickets']['openList'] ?? [] as $x) {
            if ($x['days'] >= self::OLD_TICKET_DAYS) $add(2, $x['asset'], "Úkol #{$x['id']} je otevřený už " . self::days($x['days']) . '.');
        }
        $order = array_keys($r['focus']);
        usort($order, function ($x, $y) use ($r) { return [$r['focus'][$y]['level'], $x] <=> [$r['focus'][$x]['level'], $y]; });
        $r['focus'] = array_map(function ($k) use ($r) { return $r['focus'][$k]; }, $order);
    }

    // ------------------------------------------------------------------ zápis hodnot

    public static function number($value, $decimals = 2) {
        if ($value === null) return '–';
        $text = number_format((float)$value, $decimals, ',', "\u{00A0}");
        return strpos($text, ',') === false ? $text : rtrim(rtrim($text, '0'), ',');
    }

    private static function days($count) {
        return $count . ($count === 1 ? ' den' : ($count >= 2 && $count <= 4 ? ' dny' : ' dní'));
    }

    public static function duration($seconds) {
        if ($seconds === null) return '–';
        $seconds = (int)round($seconds);
        if ($seconds < 60) return $seconds . ' s';
        if ($seconds < 600 && $seconds % 60) return intdiv($seconds, 60) . ' min ' . ($seconds % 60) . ' s';
        $minutes = (int)round($seconds / 60);
        return $minutes < 60 ? $minutes . ' min' : intdiv($minutes, 60) . ' h ' . ($minutes % 60) . ' min';
    }
}
