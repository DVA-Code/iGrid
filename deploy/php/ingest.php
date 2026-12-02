<?php
declare(strict_types=1);
require_once __DIR__.'/storage.php';

function checkInput(bool $ok): void {
    if (!$ok) { throw new InvalidArgumentException('Invalid input'); }
}

function phaseValues(mixed $rows): array {
    checkInput(is_array($rows) && array_is_list($rows) && count($rows) === 3);
    $result = [];
    foreach ($rows as $row) {
        checkInput(is_array($row) && array_is_list($row) && count($row) >= 7);
        $values = [];
        foreach (array_slice($row, 0, 7) as $n) {
            if (is_string($n) && preg_match('/^-?\d+(?:\.\d+)?$/D', $n)) { $n = (float) $n; }
            checkInput((is_float($n) || is_int($n)) && is_finite($n));
            $values[] = $n;
        }
        [$v,$i,$p,$ei,$eo,$hz,$pf] = $values;
        checkInput($v >= 0 && $v <= 600 && $i >= 0 && $i <= 10000 && abs($p) <= 6000000 &&
            $ei >= 0 && $eo >= 0 && is_finite($ei * 3) && is_finite($eo * 3) &&
            $hz >= 0 && $hz <= 100 && abs($pf) <= 1);
        $result[] = $values;
    }
    return $result;
}

function deviceStamp(mixed $value, int $received): int {
    if (is_string($value)) {
        checkInput((bool) preg_match('/^\d{4}-\d\d-\d\d[T ]\d\d:\d\d:\d\d(?:\.\d+)?(?:Z|[+-]\d\d:\d\d)$/D', $value));
        try { $date = new DateTimeImmutable($value); }
        catch (Exception) { throw new InvalidArgumentException('Invalid time'); }
        checkInput(!DateTimeImmutable::getLastErrors());
        $value = (int) $date->format('Uv');
    }
    checkInput((is_int($value) || is_float($value)) && $value >= 946684800000 && $value <= $received + 60000);
    return (int) $value;
}

function mqttFrame(array $meter, string $payload, bool $retained, int $received): array {
    $frame = ['id'=>$meter['id'],'received'=>$received];
    try {
        checkInput(!$retained && strlen($payload) <= 65536);
        $j = json_decode($payload, true, 32, JSON_THROW_ON_ERROR);
        checkInput(is_array($j) && is_string($j['SN'] ?? null) && strtoupper($j['SN']) === $meter['sn']);
        $frame['stamp'] = array_key_exists('timestamp', $j) ? deviceStamp($j['timestamp'], $received) : null;
        $frame['phases'] = phaseValues($j['Datas'] ?? null);
        return $frame;
    } catch (JsonException|InvalidArgumentException) {
        return ['id'=>$meter['id'],'received'=>$received,'rejected'=>true];
    }
}

function measuredReading(array $frame, string $sn): array {
    checkInput(array_key_exists('stamp', $frame));
    $received = $frame['received'];
    $stamp = $frame['stamp'] === null ? $received : deviceStamp($frame['stamp'], $received);
    $rows = phaseValues($frame['phases'] ?? null);
    $result = ['sn'=>$sn,'t'=>$stamp,'receivedAt'=>$received,'origin'=>'MEASURED','datas'=>$rows,
        'timeBasis'=>$frame['stamp'] === null ? 'received' : 'device',
        'quality'=>$frame['stamp'] === null ? ['RECEPTION_TIME_ONLY'] : []];
    foreach (['a','b','c'] as $i=>$phase) {
        $v = $rows[$i][0];
        $result['v'.$phase] = $v;
        $result['i'.$phase] = $rows[$i][1];
        $result['pf'.$phase] = $rows[$i][6];
        if ($v < 40 || $v > 260) {
            $result['quality'][] = 'PHASE_'.strtoupper($phase).($v < 40 ? '_LOW_VOLTAGE' : '_HIGH_VOLTAGE');
        }
    }
    $result['pKw'] = array_sum(array_column($rows,2)) / 1000;
    $result['energyInKwh'] = array_sum(array_column($rows,3));
    $result['energyOutKwh'] = array_sum(array_column($rows,4));
    $result['freq'] = array_sum(array_column($rows,5)) / 3;
    return $result;
}

function storeFrame(PDO $db, array $frame, array $meters, array &$meta): void {
    $id = $frame['id'] ?? null;
    $received = $frame['received'] ?? null;
    checkInput(is_string($id) && isset($meters[$id]) && is_int($received) &&
        $received >= 946684800000 && $received <= clockMs()+60000);
    $sn = $meters[$id]['sn'];
    $meta[$sn] ??= ['sn'=>$sn,'count'=>0];
    if (($frame['rejected'] ?? false) === true) {
        $meta[$sn]['lastError'] = true;
        addEvent($db, $sn, $received, 'REJECTED', 'Invalid payload');
        return;
    }
    $r = measuredReading($frame, $sn);
    $previous = latestReading($db, $sn);
    $insert = queryDb($db, 'INSERT OR IGNORE INTO readings(sn,t,received,data) VALUES(?,?,?,?)',
        [$sn,$r['t'],$received,json_encode($r, JSON_THROW_ON_ERROR)]);
    if (!$insert->rowCount()) { return; }
    $meta[$sn]['count']++;
    if ($previous && $r['t'] <= $previous['t']) { return; }
    $meta[$sn]['lastError'] = null;
    if ($previous) {
        $gap = ($received-$previous['receivedAt'])/1000;
        if ($gap > 0 && $gap <= 240) {
            $intervals = $meta[$sn]['intervals'] ?? [];
            $intervals[] = $gap;
            $samples = array_slice($intervals, -30);
            $meta[$sn]['intervals'] = $samples;
            $meta[$sn]['intervalSeconds'] = array_sum($samples)/count($samples);
        }
        if (isset($previous['energyInKwh']) && $r['energyInKwh'] < $previous['energyInKwh']) {
            addEvent($db, $sn, $received, 'COUNTER_RESET', 'Import counter decreased');
        }
    }
    $warnings = static fn($reading) => array_values(array_filter($reading['quality'] ?? [],
        static fn($flag) => str_ends_with($flag, '_VOLTAGE')));
    if ($warnings($previous) !== $warnings($r)) { addEvent($db, $sn, $received, 'VOLTAGE', 'Voltage warning changed'); }
}

// Commit the relay acknowledgement with the readings. A retry after a lost HTTP response is harmless.
function applyBatch(PDO $db, array $meters, string $broker, int $at, array $frames, ?string $source = null): int {
    checkInput(isset(BROKER_REASONS[$broker]) && $at >= 946684800000 && $at <= clockMs()+60000 &&
        array_is_list($frames) && count($frames) <= 64);
    if ($source !== null) { checkInput((bool) preg_match('/^[a-f0-9]{32}$/D', $source)); }
    $db->exec('BEGIN IMMEDIATE');
    try {
        $saved = readState($db, 'snapshot');
        $meta = array_column($saved['meters'] ?? [], null, 'sn');
        $ack = $source === null ? 0 : (readState($db, 'relay-'.$source)['seq'] ?? 0);
        foreach ($frames as $frame) {
            checkInput(is_array($frame));
            if ($source !== null) {
                checkInput(is_int($frame['seq'] ?? null) && $frame['seq'] > 0);
                if ($frame['seq'] <= $ack) { continue; }
                $ack = $frame['seq'];
            }
            storeFrame($db, $frame, $meters, $meta);
        }
        if ($source !== null && $frames) { saveState($db, 'relay-'.$source, ['seq'=>$ack]); }
        if ($at >= ($saved['now'] ?? 0)) {
            foreach ($meters as $m) {
                $sn = $m['sn'];
                $meta[$sn] ??= ['sn'=>$sn,'count'=>0];
                unset($meta[$sn]['latest']);
                $status = meterState($broker, latestReading($db,$sn), $meta[$sn]['intervalSeconds'] ?? null, $at);
                $old = $meta[$sn]['status'] ?? 'UNKNOWN';
                if ($old !== $status) { addEvent($db,$sn,$at,'CONNECTION',"$old → $status"); }
                $meta[$sn]['status'] = $status;
            }
            $saved = ['now'=>$at,'broker'=>$broker];
        }
        $saved['meters'] = array_values($meta);
        saveState($db, 'snapshot', $saved);
        $db->exec('COMMIT');
        return $ack;
    } catch (Throwable $e) {
        $db->exec('ROLLBACK');
        throw $e;
    }
}
