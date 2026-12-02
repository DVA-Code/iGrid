<?php
declare(strict_types=1);
require_once __DIR__.'/queries.php';
require_once __DIR__.'/ingest.php';

function parameters(string $query, array $allowed): array {
    $params = [];
    if ($query === '') { return $params; }
    checkInput(strlen($query) <= 2048);
    foreach (explode('&', $query) as $pair) {
        $parts = explode('=', $pair, 2);
        $key = urldecode($parts[0]);
        checkInput(count($parts) === 2 && !isset($params[$key]) && in_array($key, $allowed, true));
        $params[$key] = urldecode($parts[1]);
    }
    return $params;
}

function integerParam(array $params, string $key, int $default, int $low=0, int $high=4102444800000): int {
    if (!array_key_exists($key, $params)) { return $default; }
    $raw = $params[$key];
    checkInput((bool) preg_match('/^\d{1,16}$/D', $raw) && (int)$raw >= $low && (int)$raw <= $high);
    return (int)$raw;
}

function readApi(string $path, string $query): array {
    $meters = meterRegistry();
    if ($path === 'status' || $path === 'coverage') {
        parameters($query, []);
        $db = historyDb();
        if ($path === 'status') { return snapshot($db, $meters); }
        return array_map(static fn($m) => coverage($db, $m['sn']), $meters);
    }
    if ($path === 'events') {
        $q = parameters($query, ['sn','from']);
        checkInput(!isset($q['sn']) || isset($meters[$q['sn']]));
        return ['events'=>publicEvents(historyDb(), $meters, $q['sn'] ?? null, integerParam($q,'from',0))];
    }
    if (!preg_match('~^(history|analytics|forecast)/([a-z0-9-]+)$~D', $path, $match) || !isset($meters[$match[2]])) {
        throw new OutOfBoundsException('Unknown endpoint');
    }
    [, $kind, $id] = $match;
    $sn = $meters[$id]['sn'];
    $q = parameters($query, $kind === 'forecast' ? [] : ['range','from','to','step']);
    if ($kind === 'forecast') { return ['sn'=>$id] + forecast(historyDb(), $sn); }
    $ranges = ['6h'=>0.25,'24h'=>1,'48h'=>2,'7d'=>7,'30d'=>30,'365d'=>365];
    $range = $q['range'] ?? '24h';
    checkInput(isset($ranges[$range]));
    $end = integerParam($q,'to',clockMs());
    $start = integerParam($q,'from',max(0,$end-(int)($ranges[$range]*DAY_MS)));
    $step = integerParam($q,'step',max(60000,(int)($ranges[$range]*60000)),1000,366*DAY_MS);
    checkInput($end > $start && $end-$start <= 366*DAY_MS);
    $db = historyDb();
    if ($kind === 'analytics') { return ['sn'=>$id] + analytics($db, $sn, $start, $end); }
    $rows = historyRows($db, $sn, $start, $end, $step);
    return ['rows'=>array_map(static fn($r) => publicReading($r+['origin'=>'MEASURED','timeBasis'=>'aggregate','quality'=>['AGGREGATED']], $id), $rows),
        'coverage'=>coverage($db,$sn)];
}

function handleApi(): array {
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    $uri = explode('?', $_SERVER['REQUEST_URI'] ?? '', 2);
    $query = $uri[1] ?? '';
    if (!in_array(strtolower($_SERVER['HTTPS'] ?? ''), ['on','1'], true)) {
        return [403, ['error'=>'HTTPS required']];
    }
    if (!str_starts_with($uri[0], '/system/api/')) { return [404, ['error'=>'Not found']]; }
    $path = substr($uri[0], strlen('/system/api/'));
    if ($path === 'ingest') {
        if ($method !== 'POST') { header('Allow: POST'); return [405,['error'=>'POST required']]; }
        parameters($query, []);
        $keyFile = privateDir().'/relay.key';
        $expected = is_file($keyFile) ? trim(file_get_contents($keyFile)) : '';
        if (!preg_match('/^[a-f0-9]{64}$/D', $expected) ||
            !hash_equals($expected, $_SERVER['HTTP_X_GML_RELAY_KEY'] ?? '')) {
            return [403, ['error'=>'Access denied']];
        }
        if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') {
            return [415, ['error'=>'JSON required']];
        }
        $max = 262144;
        if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > $max) { return [413,['error'=>'Batch too large']]; }
        $body = file_get_contents('php://input', false, null, 0, $max+1);
        if (strlen($body) > $max) { return [413,['error'=>'Batch too large']]; }
        try { $batch = json_decode($body,true,32,JSON_THROW_ON_ERROR); }
        catch (JsonException) { throw new InvalidArgumentException('Invalid JSON'); }
        checkInput(is_array($batch) && is_string($batch['source'] ?? null) &&
            is_int($batch['at'] ?? null) && is_string($batch['broker'] ?? null) && is_array($batch['frames'] ?? null));
        $ack = applyBatch(historyDb(), meterRegistry(), $batch['broker'], $batch['at'], $batch['frames'], $batch['source']);
        return [200, ['ack'=>$ack]];
    }
    if (!in_array($method, ['GET','HEAD'], true)) { header('Allow: GET, HEAD'); return [405, ['error'=>'Read only']]; }
    return [200, readApi($path, $query)];
}
