<?php

declare(strict_types=1);

if (!defined('APP_ROOT')) {
    define('APP_ROOT', __DIR__);
}

require APP_ROOT . '/app/autoload.php';

\App\Support\Env::load(APP_ROOT . '/.env');

return \App\App::boot(APP_ROOT);
