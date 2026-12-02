<?php
declare(strict_types=1);

const DAY_MS = 86400000;
const NEPAL_MS = 20700000;
const PHASE_FIELDS = ['va','vb','vc','ia','ib','ic','pfa','pfb','pfc','pKw','freq'];
const BROKER_REASONS = [
    'LIVE' => '',
    'CONNECTING' => 'Waiting for the broker to acknowledge the meter subscriptions.',
    'SUBSCRIPTION_FAILED' => 'The broker did not acknowledge all meter subscriptions.',
    'CONNECTION_ERROR' => 'The collector could not maintain the broker connection.',
    'AUTH_FAILED' => 'The broker rejected the collector credentials.',
    'NOT_CONFIGURED' => 'The collector needs private MQTT configuration.',
    'COLLECTOR_OFFLINE' => 'The collector heartbeat has expired.',
    'DISCONNECTED' => 'The broker connection closed.',
    'STORAGE_ERROR' => 'The collector could not store readings.',
];

function clockMs(): int { return (int) floor(microtime(true) * 1000); }

function privateDir(): string {
    $dir = realpath(getenv('GML_PRIVATE_DIR') ?: dirname(__DIR__).'/gml-private');
    if (!$dir || !is_dir($dir)) {
        throw new RuntimeException('Missing private directory');
    }
    return $dir;
}

function meterRegistry(): array {
    $meters = json_decode(file_get_contents(privateDir().'/meters.json'), true, 32, JSON_THROW_ON_ERROR);
    $byId = [];
    $serials = [];
    foreach ($meters as $m) {
        if (!preg_match('/^[a-z0-9-]+$/D', $m['id']) || !preg_match('/^[A-Z0-9_-]+$/D', $m['sn']) ||
            !is_string($m['name']) || !is_string($m['role']) ||
            isset($byId[$m['id']]) || isset($serials[$m['sn']])) {
            throw new RuntimeException('Invalid meter registry');
        }
        $byId[$m['id']] = $m;
        $serials[$m['sn']] = true;
    }
    if (!$byId) { throw new RuntimeException('Empty meter registry'); }
    return $byId;
}

function database(string $path): PDO {
    $db = new PDO('sqlite:'.$path, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_TIMEOUT => 5,
    ]);
    $db->exec('PRAGMA journal_mode=WAL');
    return $db;
}

function historyDb(): PDO {
    $db = database(privateDir().'/gml.sqlite');
    $db->exec('CREATE TABLE IF NOT EXISTS readings(sn TEXT NOT NULL,t INTEGER NOT NULL,received INTEGER NOT NULL,data TEXT NOT NULL,PRIMARY KEY(sn,t));
        CREATE INDEX IF NOT EXISTS readings_time ON readings(t);
        CREATE TABLE IF NOT EXISTS events(id INTEGER PRIMARY KEY,sn TEXT,t INTEGER NOT NULL,kind TEXT NOT NULL,detail TEXT NOT NULL);
        CREATE INDEX IF NOT EXISTS events_time ON events(t);
        CREATE TABLE IF NOT EXISTS bridge_state(key TEXT PRIMARY KEY,data TEXT NOT NULL);
        CREATE TABLE IF NOT EXISTS predictions(sn TEXT NOT NULL,t INTEGER NOT NULL,data TEXT NOT NULL,PRIMARY KEY(sn,t));');
    return $db;
}

function queryDb(PDO $db, string $sql, array $params = []): PDOStatement {
    $stmt = $db->prepare($sql);
    foreach (array_values($params) as $i => $value) {
        $type = is_int($value) ? PDO::PARAM_INT : ($value === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue($i + 1, $value, $type);
    }
    $stmt->execute();
    return $stmt;
}

function latestReading(PDO $db, string $sn): ?array {
    $data = queryDb($db, 'SELECT data FROM readings WHERE sn=? ORDER BY t DESC LIMIT 1', [$sn])->fetchColumn();
    return $data === false ? null : json_decode($data, true, 32, JSON_THROW_ON_ERROR);
}

function readState(PDO $db, string $key): array {
    $data = queryDb($db, 'SELECT data FROM bridge_state WHERE key=?', [$key])->fetchColumn();
    return $data === false ? [] : json_decode($data, true, 32, JSON_THROW_ON_ERROR);
}

function saveState(PDO $db, string $key, array $value): void {
    queryDb($db, 'INSERT OR REPLACE INTO bridge_state(key,data) VALUES(?,?)',
        [$key, json_encode($value, JSON_THROW_ON_ERROR)]);
}

function meterState(string $broker, ?array $r, ?float $interval, int $now): string {
    if ($broker !== 'LIVE') { return $broker; }
    if (!$r) { return 'NO DATA'; }
    $age = $now - min($r['t'], $r['receivedAt']);
    return $age > max(120000, ($interval ?? 0) * 3000) || $age < -60000 ? 'STALE' : 'LIVE';
}

function addEvent(PDO $db, ?string $sn, int $t, string $kind, string $detail): void {
    queryDb($db, 'INSERT INTO events(sn,t,kind,detail) VALUES(?,?,?,?)', [$sn,$t,$kind,$detail]);
}
