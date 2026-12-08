<?php
declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));
define('DATA_DIR', BASE_PATH . '/data');
define('UPLOAD_DIR', BASE_PATH . '/public/uploads');
define('APP_VERSION', '1.0.0');

if (!is_dir(DATA_DIR)) {
    mkdir(DATA_DIR, 0775, true);
}
if (!is_dir(UPLOAD_DIR)) {
    mkdir(UPLOAD_DIR, 0775, true);
}

session_name('openforge_session');
session_start();

date_default_timezone_set('UTC');