<?php
declare(strict_types=1);
ini_set('display_errors', '0');
umask(0077);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
try {
    // For nonstandard domain document roots KU can set GML_PHP_ROOT to the private code directory.
    require (getenv('GML_PHP_ROOT') ?: dirname(__DIR__, 2).'/gml-php').'/api.php';
    [$status, $response] = handleApi();
    $body = json_encode($response, JSON_THROW_ON_ERROR);
} catch (InvalidArgumentException) {
    $status = 400;
    $body = '{"error":"Invalid request"}';
} catch (OutOfBoundsException) {
    $status = 404;
    $body = '{"error":"Not found"}';
} catch (Throwable) {
    $status = 503;
    $body = '{"error":"Telemetry storage or configuration unavailable"}';
}
http_response_code($status);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'HEAD') { echo $body; }
