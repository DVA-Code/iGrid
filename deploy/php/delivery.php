<?php
declare(strict_types=1);
require_once __DIR__.'/ingest.php';

final class CollectorSink {
    private PDO $db;
    private string $source = '';
    private string $key = '';
    private string $lastBroker = '';
    private float $nextSend = 0;
    private float $lastBeat = 0;
    private bool $pending = false;
    private bool $unreachable = false;

    public function __construct(private array $meters, private string $url) {
        if ($url === '') { $this->db = historyDb(); return; }
        $dest = parse_url($url);
        if (!is_array($dest) || ($dest['scheme'] ?? '') !== 'https' || empty($dest['host']) ||
            isset($dest['user']) || isset($dest['pass']) || isset($dest['query']) || isset($dest['fragment']) ||
            ($dest['path'] ?? '') !== '/system/api/ingest' || !extension_loaded('curl')) {
            throw new RuntimeException('Invalid HTTPS relay configuration');
        }
        $this->key = trim(file_get_contents(privateDir().'/relay.key'));
        if (!preg_match('/^[a-f0-9]{64}$/D', $this->key)) { throw new RuntimeException('Invalid relay key'); }
        $this->db = database(privateDir().'/relay-queue.sqlite');
        $this->db->exec('CREATE TABLE IF NOT EXISTS identity(id TEXT NOT NULL);
            CREATE TABLE IF NOT EXISTS queue(seq INTEGER PRIMARY KEY AUTOINCREMENT, data TEXT NOT NULL)');
        $source = $this->db->query('SELECT id FROM identity LIMIT 1')->fetchColumn();
        if ($source === false) {
            $source = bin2hex(random_bytes(16));
            queryDb($this->db, 'INSERT INTO identity VALUES(?)', [$source]);
        }
        $this->source = $source;
        $this->pending = (bool)$this->db->query('SELECT 1 FROM queue LIMIT 1')->fetchColumn();
    }

    public function record(array $frame, string $broker): void {
        if ($this->url === '') {
            applyBatch($this->db, $this->meters, $broker, clockMs(), [$frame]);
        } else {
            queryDb($this->db, 'INSERT INTO queue(data) VALUES(?)', [json_encode($frame, JSON_THROW_ON_ERROR)]);
            $this->pending = true;
        }
    }

    public function tick(string $broker): void {
        $time = microtime(true);
        if ($time < $this->nextSend || (!$this->pending && $this->lastBroker === $broker && $time-$this->lastBeat < 4)) { return; }
        if ($this->url === '') {
            applyBatch($this->db, $this->meters, $broker, clockMs(), []);
        } else {
            $frames = [];
            foreach ($this->db->query('SELECT seq,data FROM queue ORDER BY seq LIMIT 64') as $row) {
                $frames[] = ['seq'=>$row['seq']] + json_decode($row['data'], true, 32, JSON_THROW_ON_ERROR);
            }
            $end = $frames ? $frames[array_key_last($frames)]['seq'] : 0;
            $body = json_encode(['source'=>$this->source,'at'=>clockMs(),'broker'=>$broker,'frames'=>$frames], JSON_THROW_ON_ERROR);
            $http = curl_init($this->url);
            curl_setopt_array($http, [
                CURLOPT_POST=>true, CURLOPT_POSTFIELDS=>$body, CURLOPT_RETURNTRANSFER=>true,
                CURLOPT_HTTPHEADER=>['Content-Type: application/json','X-GML-Relay-Key: '.$this->key],
                CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION=>false,
                CURLOPT_CONNECTTIMEOUT_MS=>1500, CURLOPT_TIMEOUT_MS=>3000,
            ]);
            $response = curl_exec($http);
            $status = curl_getinfo($http, CURLINFO_RESPONSE_CODE);
            $reply = is_string($response) ? json_decode($response, true) : null;
            if ($status !== 200 || !is_int($reply['ack'] ?? null) || $reply['ack'] < $end) {
                if (!$this->unreachable) {
                    $failure = $status ? "HTTP $status or invalid acknowledgement" : 'cURL error '.curl_errno($http);
                    fwrite(STDERR, "HTTPS delivery unavailable ($failure). Readings remain in the private queue.\n");
                }
                $this->unreachable = true;
                $this->nextSend = microtime(true)+4;
                return;
            }
            if ($this->unreachable) { fwrite(STDERR, "HTTPS delivery resumed.\n"); }
            $this->unreachable = false;
            if ($frames) { queryDb($this->db, 'DELETE FROM queue WHERE seq<=?', [$end]); }
            $this->pending = count($frames) === 64;
            $this->nextSend = microtime(true)+0.25;
        }
        $this->lastBeat = $time;
        $this->lastBroker = $broker;
    }
}
