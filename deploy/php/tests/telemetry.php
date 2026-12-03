<?php
declare(strict_types=1);
require __DIR__.'/../api.php';

function expect(bool $condition, string $name): void {
    if (!$condition) { throw new RuntimeException($name); }
}

$dir = sys_get_temp_dir().'/gml-php-test-'.bin2hex(random_bytes(8));
mkdir($dir, 0700);
putenv('GML_PRIVATE_DIR='.$dir);
try {
    copy(__DIR__.'/../meters.example.json', $dir.'/meters.json');
    $meters = meterRegistry();
    $id = 'main-transformer';
    $m = $meters[$id];
    $db = historyDb();
    $now = clockMs();
    $phase = ['230','10','2000','100','0','50','0'];
    $payload = ['SN'=>$m['sn'],'Datas'=>[$phase,$phase,$phase]];
    $frame = mqttFrame($m, json_encode($payload), false, $now);
    $reading = measuredReading($frame, $m['sn']);
    expect($reading['pKw'] === 6.0 || $reading['pKw'] === 6, 'active power conversion');
    expect($reading['pfa'] === 0.0 && $reading['timeBasis'] === 'received', 'zero PF and receive time');
    foreach ([
        [json_encode($payload),true],['{}',false],['{',false],
        [json_encode(['SN'=>'OTHER']+$payload),false],
        [json_encode(['timestamp'=>$now+120000]+$payload),false],
        [json_encode(['timestamp'=>'2026-01-01T12:00:00']+$payload),false],
    ] as [$body,$retain]) {
        expect(isset(mqttFrame($m,$body,$retain,$now)['rejected']), 'invalid messages rejected');
    }
    expect(count(readApi('status','')['meters']) === 7 && readApi('status','')['broker'] === 'COLLECTOR_OFFLINE', 'empty status');
    $source = str_repeat('a',32);
    $midnight = intdiv($now+NEPAL_MS,DAY_MS)*DAY_MS-NEPAL_MS-DAY_MS;
    $batch = [];
    foreach ([$midnight-60000,$midnight+60000,$midnight+660000] as $i=>$t) {
        $batch[] = ['seq'=>$i+1,'received'=>$t,'stamp'=>$t]+$frame;
    }
    $batch[] = ['seq'=>4,'id'=>$id,'received'=>$now,'rejected'=>true];
    expect(applyBatch($db,$meters,'LIVE',$now,$batch,$source) === 4, 'batch acknowledged');
    applyBatch($db,$meters,'LIVE',$now,$batch,$source);
    $cov = readApi('coverage','')[$id];
    expect($cov['count'] === 3 && $cov['days'] === 2, 'retry and local days');
    $events = readApi('events','sn='.$id)['events'];
    expect(count(array_filter($events,fn($e)=>$e['kind']==='REJECTED'))===1, 'rejection exactly once');
    expect(readApi('status','')['meters'][0]['status'] === 'STALE', 'stale meter with live collector');
    $a = readApi('analytics/'.$id,'range=7d');
    expect(count($a['daily'])===2 && abs($a['kwh']-.2)<.00001 && abs($a['daily'][0]['kwh']-.1)<.00001, 'midnight split and gap exclusion');
    $h = readApi('history/'.$id,'range=7d&step=60000');
    expect(count($h['rows'])===3 && $h['rows'][0]['origin']==='MEASURED' && $h['rows'][0]['sn']===$id, 'public history');
    expect(readApi('forecast/'.$id,'')['points'] === [], 'insufficient forecast history');
    try {
        applyBatch($db,$meters,'LIVE',$now,[['seq'=>5]+$frame,['seq'=>6,'id'=>'unknown']],$source);
        throw new RuntimeException('Expected validation failure');
    } catch (InvalidArgumentException) {}
    expect(coverage($db,$m['sn'])['count'] === 3 && readState($db,'relay-'.$source)['seq'] === 4, 'atomic rollback');
    // Read historical JSON written using the same schema by the Node and Python collectors.
    for ($hour=32; $hour>=0; $hour--) {
        $t = $now-$hour*3600000;
        $old = ['t'=>$t,'receivedAt'=>$t,'privateField'=>'do-not-export']+$reading;
        queryDb($db,'INSERT OR IGNORE INTO readings VALUES(?,?,?,?)',[$m['sn'],$t,$t,json_encode($old)]);
    }
    $f = readApi('forecast/'.$id,'');
    expect(count($f['points']) === 96 && $f['points'][3]['t'] === $f['generatedAt']+3600000 && $f['points'][95]['t'] === $f['generatedAt']+86400000 && $f['savedForecasts'] === 1, 'stored forecast');
    $public = json_encode([readApi('status',''),$h,$events,$f]);
    expect(!str_contains($public,'do-not-export') && !str_contains($public,$m['sn']), 'public field filtering');
    foreach (['range=24h&range=7d','step=-1','from=10&to=5','range=decade','extra=x'] as $q) {
        try { readApi('history/'.$id,$q); throw new RuntimeException('Expected invalid query'); }
        catch (InvalidArgumentException) {}
    }
    saveState($db,'snapshot',['now'=>$now-16000,'broker'=>'LIVE','meters'=>[]]);
    expect(readApi('status','')['broker']==='COLLECTOR_OFFLINE' && readApi('coverage','')[$id]['count']>=35, 'offline history');
    echo "PHP telemetry, migration, forecast, relay replay and rollback tests passed.\n";
} finally {
    unset($db);
    foreach (['gml.sqlite-shm','gml.sqlite-wal','gml.sqlite','meters.json'] as $file) {
        if (is_file($dir.'/'.$file)) { unlink($dir.'/'.$file); }
    }
    rmdir($dir);
}
