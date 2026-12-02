<?php
// Copy to gml-private/collector.php on the machine that runs the MQTT worker.
return [
    'host' => 'mqtt.iammeter.com',
    'port' => 1883,
    'username' => '',
    'password' => '',
    'tls' => false,
    'allow_plaintext' => false,
    // Empty writes directly to the local private gml.sqlite.
    // A remote worker uses the HTTPS receiver and reads gml-private/relay.key.
    'relay_url' => '',
];
