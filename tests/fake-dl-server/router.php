<?php
/**
 * Fake download server (nginx secure_link semantics) for E2E testing.
 *   token = base64url( md5(expires . uri . mode . ip . cookie . ' ' . secret, raw) )
 * policy=low  => ip = cookie = ''
 */
$SECRET = getenv('DL_SECRET') ?: 'testsecret123';
$ROOT   = __DIR__ . '/files';

$uri   = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$mode  = $_GET['type'] ?? '';
$exp   = (int) ($_GET['expires'] ?? 0);
$token = (string) ($_GET['md5'] ?? '');

$expected = rtrim(strtr(base64_encode(md5($exp . $uri . $mode . ' ' . $SECRET, true)), '+/', '-_'), '=');

$fail = function ($code, $msg) {
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    if ($_SERVER['REQUEST_METHOD'] !== 'HEAD') {
        echo $msg;
    }
    exit;
};

if ($token === '' || !hash_equals($expected, $token)) {
    $fail(403, 'bad token');
}
if ($exp < time()) {
    $fail(410, 'expired');
}

$path = realpath($ROOT . $uri);
if ($path === false || strpos($path, realpath($ROOT)) !== 0 || !is_file($path)) {
    $fail(404, 'not found');
}

$size = filesize($path);
header('Content-Type: video/mp4');
header('Content-Length: ' . $size);
header('Accept-Ranges: bytes');
header('X-Served-By: fake-dl-server');
http_response_code(200);
if ($_SERVER['REQUEST_METHOD'] !== 'HEAD') {
    readfile($path);
}
