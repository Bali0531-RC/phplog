<?php

declare(strict_types=1);

/** @var \App\App $app */
$app = require __DIR__ . '/bootstrap.php';

$config = $app->config;
$app->logger->debug('landing page rendered');

$redirect = $config->string('redirect.url', '');
if (!filter_var($redirect, FILTER_VALIDATE_URL) || preg_match('#^https?://#i', $redirect) !== 1) {
    $redirect = '/';
}

if (!headers_sent()) {
    header('Content-Type: text/html; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: no-referrer');
    header('Cache-Control: no-store, max-age=0');
    header('Permissions-Policy: geolocation=(), microphone=(), camera=()');
    header(
        "Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; "
        . "img-src 'self' data:; connect-src 'self'; base-uri 'none'; form-action 'self'; "
        . 'frame-ancestors \'none\''
    );
}

require __DIR__ . '/app/views/wait.php';
