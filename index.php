<?php

declare(strict_types=1);

use MarkSurvey\App;
use MarkSurvey\Config;
use MarkSurvey\Http\Request;
use MarkSurvey\Security\Csrf;

require __DIR__ . '/src/autoload.php';

ini_set('display_errors', '0');

$request = Request::fromGlobals();
$config = Config::load(__DIR__);
$response = new App($config)->handle($request);

if ($response->sessionCookie !== null) {
    $proxied = in_array($request->serverString('REMOTE_ADDR'), (array) $config->get('trusted_proxies', []), true)
        && strtolower($request->serverString('HTTP_X_FORWARDED_PROTO')) === 'https';
    $https = strtolower($request->serverString('HTTPS'));
    setcookie(Csrf::COOKIE, $response->sessionCookie, [
        'path' => $request->baseUrl . '/',
        'secure' => $proxied || ($https !== '' && $https !== 'off'),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}
http_response_code($response->status);
header_remove('X-Powered-By');
foreach ($response->headers as $name => $value) {
    header($name . ': ' . $value);
}
if ($response->afterSend !== null) {
    // Lets the browser move on while notifications are being sent.
    header('Content-Length: ' . strlen($response->body));
}
if ($request->method !== 'HEAD') {
    echo $response->body;
}
if ($response->afterSend !== null) {
    ($response->afterSend)();
}
