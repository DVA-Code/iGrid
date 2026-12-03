<?php
declare(strict_types=1);
require_once __DIR__.'/storage.php';

function publicReading(?array $reading, string $id): ?array {
    if (!$reading) { return null; }
    $out = ['sn' => $id];
    foreach (array_merge(PHASE_FIELDS, ['t','receivedAt','energyInKwh','energyOutKwh','n','first','last']) as $key) {
        $v = $reading[$key] ?? null;
        if ((is_int($v) || is_float($v)) && is_finite($v)) { $out[$key] = $v; }
    }
    if (($reading['origin'] ?? '') === 'MEASURED') { $out['origin'] = 'MEASURED'; }
    if (in_array($reading['timeBasis'] ?? '', ['received','device','aggregate'], true)) {
        $out['timeBasis'] = $reading['timeBasis'];
    }
    $out['quality'] = array_values(array_filter($reading['quality'] ?? [], static fn($flag) =>
        is_string($flag) && preg_match('/^(?:AGGREGATED|RECEPTION_TIME_ONLY|PHASE_[ABC]_(?:LOW|HIGH)_VOLTAGE)$/D', $flag)));
    $rows = $reading['datas'] ?? [];
    if (is_array($rows) && array_is_list($rows) && count($rows) === 3) {
        $clean = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !array_is_list($row) || count($row) < 7) { break; }
            $values = array_slice($row, 0, 7);
            foreach ($values as $v) {
                if ((!is_float($v) && !is_int($v)) || !is_finite($v)) { break 2; }
            }
            $clean[] = $values;
        }
        if (count($clean) === 3) { $out['datas'] = $clean; }
    }
    return $out;
}

function snapshot(PDO $db, array $meters): array {
    $saved = readState($db, 'snapshot');
    $age = clockMs() - ($saved['now'] ?? 0);
    $broker = $age >= -60000 && $age < 15000 ? ($saved['broker'] ?? '') : 'COLLECTOR_OFFLINE';
    if (!array_key_exists($broker, BROKER_REASONS)) { $broker = 'CONNECTION_ERROR'; }
    $prior = array_column($saved['meters'] ?? [], null, 'sn');
    $now = clockMs();
    $list = [];
    foreach ($meters as $id => $m) {
        $meta = $prior[$m['sn']] ?? [];
        $latest = latestReading($db, $m['sn']);
        $interval = isset($meta['intervalSeconds']) ? (float) $meta['intervalSeconds'] : null;
        $list[] = ['id'=>$id, 'sn'=>$id, 'name'=>$m['name'], 'role'=>$m['role'],
            'latest'=>publicReading($latest, $id), 'status'=>meterState($broker, $latest, $interval, $now),
            'count'=>(int) ($meta['count'] ?? 0), 'intervalSeconds'=>$interval,
            'lastError'=>empty($meta['lastError']) ? null : 'A received payload was rejected by validation.'];
    }
    return ['type'=>'snapshot','broker'=>$broker,'reason'=>BROKER_REASONS[$broker],'now'=>$now,
        'staleAfterMs'=>120000,'meters'=>$list];
}

function coverage(PDO $db, string $sn): array {
    return queryDb($db, 'SELECT MIN(t) AS first, MAX(t) AS last, COUNT(*) AS count,
        COUNT(DISTINCT CAST((t+20700000)/86400000 AS INTEGER)) AS days FROM readings WHERE sn=?', [$sn])->fetch();
}

function historyRows(PDO $db, string $sn, int $start, int $end, int $step): array {
    $columns = array_map(static fn($f) => "AVG(json_extract(data,'$.$f')) AS $f", PHASE_FIELDS);
    foreach (['energyInKwh','energyOutKwh'] as $f) { $columns[] = "MAX(json_extract(data,'$.$f')) AS $f"; }
    $sql = 'SELECT CAST((t+20700000)/? AS INTEGER)*?-20700000 AS t,COUNT(*) AS n,
        MIN(t) AS first,MAX(t) AS last,MAX(received) AS receivedAt,'.implode(',', $columns).'
        FROM readings WHERE sn=? AND t BETWEEN ? AND ? GROUP BY 1 ORDER BY 1 LIMIT 10000';
    return queryDb($db, $sql, [$step,$step,$sn,$start,$end])->fetchAll();
}

function localDay(int $t): string { return gmdate('Y-m-d', intdiv($t + NEPAL_MS, 1000)); }

function analytics(PDO $db, string $sn, int $start, int $end): array {
    $rows = queryDb($db, "SELECT t,json_extract(data,'$.pKw') AS p,json_extract(data,'$.energyInKwh') AS energy
        FROM readings WHERE sn=? AND t BETWEEN ? AND ? ORDER BY t", [$sn,$start,$end]);
    $days = [];
    $previous = null;
    $resets = 0;
    foreach ($rows as $row) {
        $t = $row['t'];
        $p = $row['p'];
        $day = localDay($t);
        $days[$day] ??= ['day'=>$day,'kwh'=>0.0,'coveredHours'=>0.0,'peakKw'=>$p,'samples'=>0];
        $days[$day]['samples']++;
        $days[$day]['peakKw'] = max($days[$day]['peakKw'], $p);
        if ($previous) {
            $dt = $t - $previous['t'];
            if ($row['energy'] !== null && $previous['energy'] !== null && $row['energy'] < $previous['energy']) { $resets++; }
            if ($dt > 0 && $dt <= 360000) {
                $cursor = $previous['t'];
                $slope = ($p - $previous['p']) / $dt;
                while ($cursor < $t) {
                    $stop = min($t, (intdiv($cursor + NEPAL_MS, DAY_MS) + 1) * DAY_MS - NEPAL_MS);
                    $hours = ($stop - $cursor) / 3600000;
                    $mean = $previous['p'] + $slope * (($cursor + $stop) / 2 - $previous['t']);
                    $bucket = localDay($cursor);
                    $days[$bucket]['kwh'] += $mean * $hours;
                    $days[$bucket]['coveredHours'] += $hours;
                    $cursor = $stop;
                }
            }
        }
        $previous = $row;
    }
    return ['daily'=>array_values($days),'kwh'=>array_sum(array_column($days,'kwh')),
        'coveredHours'=>array_sum(array_column($days,'coveredHours')),'resetCount'=>$resets,
        'method'=>'Trapezoidal active power over gaps of up to six minutes, grouped by Nepal local day.'];
}

function localHour(int $t): int { return intdiv(($t + NEPAL_MS) % DAY_MS, 3600000); }

function forecast(PDO $db, string $sn): array {
    $now = clockMs();
    $latest = latestReading($db, $sn);
    $points = [];
    $span = 0;
    $basis = 'Collect at least 24 hours of measurements covering every local hour and a recent reading.';
    $rows = queryDb($db, "SELECT CAST((t+20700000)/60000 AS INTEGER)*60000-20700000 AS minute,
        AVG(json_extract(data,'$.pKw')) AS p FROM readings WHERE sn=? AND t BETWEEN ? AND ? GROUP BY 1 ORDER BY 1",
        [$sn,$now-7*DAY_MS,$now-3600000]);
    $sums = $counts = array_fill(0, 24, 0);
    foreach ($rows as $row) {
        if (!$span) { $span = ($now - $row['minute']) / 3600000; }
        $hour = localHour($row['minute']);
        $sums[$hour] += $row['p'];
        $counts[$hour]++;
    }
    if ($latest && $now - $latest['t'] <= 360000 && $span >= 24 && min($counts) > 0) {
        $means = array_map(static fn($sum,$count) => $sum / $count, $sums, $counts);
        $mean = $means[localHour($now)];
        $ratio = $mean > 0 ? max(0.5, min(2, $latest['pKw'] / $mean)) : 1;
        for ($k=1; $k<=96; $k++) {
            $t = $now + $k * 900000;
            $points[] = ['t'=>$t,'p'=>$means[localHour($t)]*$ratio];
        }
        $basis = 'Experimental local-hour profile adjusted to the latest measured demand.';
    }
    $result = ['generatedAt'=>$now,'points'=>$points,'model'=>'local-hour-profile-v1','coverageHours'=>$span,'basis'=>$basis];
    if ($points) {
        queryDb($db, 'INSERT OR REPLACE INTO predictions(sn,t,data) VALUES(?,?,?)',
            [$sn,intdiv($now,600000)*600000,json_encode($result, JSON_THROW_ON_ERROR)]);
    }
    $result['savedForecasts'] = queryDb($db, 'SELECT COUNT(*) FROM predictions WHERE sn=?', [$sn])->fetchColumn();
    return $result;
}

function publicEvents(PDO $db, array $meters, ?string $id, int $from): array {
    $sql = 'SELECT * FROM events WHERE t>=?';
    $params = [$from];
    if ($id !== null) { $sql .= ' AND sn=?'; $params[] = $meters[$id]['sn']; }
    $bySn = array_column($meters, 'id', 'sn');
    $rows = queryDb($db, $sql.' ORDER BY t DESC,id DESC LIMIT 200', $params);
    $labels = ['VOLTAGE'=>'Measured phase voltage warning changed.','REJECTED'=>'A message failed validation.',
        'COUNTER_RESET'=>'The import energy counter decreased.','CONNECTION'=>'Connection state changed.'];
    $result = [];
    foreach ($rows as $row) {
        $kind = isset($labels[$row['kind']]) ? $row['kind'] : 'EVENT';
        $detail = $labels[$kind] ?? 'A telemetry event was recorded.';
        if ($kind === 'CONNECTION' && preg_match_all('/COLLECTOR_OFFLINE|SUBSCRIPTION_FAILED|CONNECTION_ERROR|NOT_CONFIGURED|AUTH_FAILED|STORAGE_ERROR|DISCONNECTED|CONNECTING|NO DATA|STALE|LIVE|UNKNOWN/', $row['detail'], $matches)) {
            $detail = implode(' → ', array_slice($matches[0], 0, 2));
        }
        $result[] = ['id'=>$row['id'],'sn'=>$bySn[$row['sn']] ?? null,'t'=>$row['t'],'kind'=>$kind,'detail'=>$detail];
    }
    return $result;
}
