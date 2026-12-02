<?php
declare(strict_types=1);
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Exceptions\ConnectingToBrokerFailedException;
use PhpMqtt\Client\Exceptions\MqttClientException;
use PhpMqtt\Client\MqttClient;
use PhpMqtt\Client\Repositories\MemoryRepository;

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ini_set('display_errors', '0');
umask(0077);
require_once __DIR__.'/delivery.php';

function collect(): void {
    $lock = fopen(privateDir().'/gml-php-collector.lock', 'c');
    if (!$lock) { throw new RuntimeException('Cannot open collector lock'); }
    if (!flock($lock, LOCK_EX | LOCK_NB)) { return; }
    require __DIR__.'/vendor/autoload.php';
    $config = require privateDir().'/collector.php';
    $meters = meterRegistry();
    $sink = new CollectorSink($meters, $config['relay_url'] ?? '');
    if (empty($config['username']) || empty($config['password']) ||
        (($config['tls'] ?? false) !== true && ($config['allow_plaintext'] ?? false) !== true)) {
        $sink->tick('NOT_CONFIGURED');
        throw new RuntimeException('Incomplete private configuration');
    }
    $settings = (new ConnectionSettings())->setUsername($config['username'])->setPassword($config['password'])
        ->setUseTls($config['tls'] === true)->setTlsVerifyPeer(true)->setTlsVerifyPeerName(true)
        ->setConnectTimeout(5)->setSocketTimeout(3)->setKeepAliveInterval(10);
    $stopping = false;
    if (function_exists('pcntl_async_signals')) {
        pcntl_async_signals(true);
        $stop = static function () use (&$stopping) { $stopping = true; };
        pcntl_signal(SIGTERM, $stop);
        pcntl_signal(SIGINT, $stop);
    }
    while (!$stopping) {
        $repo = new MemoryRepository();
        $mqtt = new MqttClient($config['host'], (int)$config['port'], null, MqttClient::MQTT_3_1_1, $repo);
        $broker = 'CONNECTING';
        try {
            $sink->tick($broker);
            $mqtt->connect($settings, true);
            $writeFailure = null;
            foreach ($meters as $m) {
                $mqtt->subscribe('device/'.$m['sn'].'/realtime',
                    static function ($topic, $payload, $retained) use ($m, $sink, &$broker, &$writeFailure) {
                        try { $sink->record(mqttFrame($m, $payload, $retained, clockMs()), $broker); }
                        catch (Throwable $e) { $writeFailure = $e; }
                    }, 0);
            }
            $started = microtime(true);
            while (!$stopping) {
                $mqtt->loopOnce($started, true, 50000);
                if ($writeFailure) { throw $writeFailure; }
                if ($repo->countSubscriptions() === count($meters)) { $broker = 'LIVE'; }
                elseif (!$repo->countPendingOutgoingMessages() || microtime(true)-$started >= 10) {
                    $broker = 'SUBSCRIPTION_FAILED';
                    break;
                }
                $sink->tick($broker);
            }
        } catch (ConnectingToBrokerFailedException $e) {
            $broker = in_array($e->getCode(), [
                ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_INVALID_CREDENTIALS,
                ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_UNAUTHORIZED,
            ], true) ? 'AUTH_FAILED' : 'CONNECTION_ERROR';
        } catch (MqttClientException) {
            $broker = 'CONNECTION_ERROR';
        } finally {
            try { if ($mqtt->isConnected()) { $mqtt->disconnect(); } } catch (MqttClientException) {}
        }
        for ($i=0; !$stopping && $i<10; $i++) {
            $sink->tick($broker);
            usleep(500000);
        }
    }
    $sink->tick('COLLECTOR_OFFLINE');
}

try { collect(); }
catch (Throwable) {
    fwrite(STDERR, "Collector stopped. Check its private configuration, PHP extensions and writable storage.\n");
    exit(1);
}
