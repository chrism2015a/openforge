<?php
declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));
define('DATA_DIR', BASE_PATH . '/data');
define('UPLOAD_DIR', BASE_PATH . '/public/uploads');
define('APP_VERSION', '1.0.1');

if (!is_dir(DATA_DIR)) {
    mkdir(DATA_DIR, 0775, true);
}
if (!is_dir(UPLOAD_DIR)) {
    mkdir(UPLOAD_DIR, 0775, true);
}

// Hard dependencies — show actionable message instead of fatal errors.
$missing = array_values(array_filter([
    !extension_loaded('curl') ? 'curl' : null,
    !extension_loaded('pdo_sqlite') && !in_array('sqlite', PDO::getAvailableDrivers(), true) ? 'pdo_sqlite' : null,
]));
if ($missing) {
    http_response_code(500);
    header('Content-Type: text/plain');
    exit("OpenForge is missing required PHP extensions: " . implode(', ', $missing) . "\n\nInstall them (Debian/Ubuntu example):\n  apt install php-curl php-sqlite3\nThen restart PHP and reload this page.\n");
}

// Fallbacks for optional mbstring extension.
if (!function_exists('mb_substr')) {
    function mb_substr(string $s, int $start, ?int $length = null): string
    {
        return of_substr($s, $start, $length);
    }
}
if (!function_exists('mb_strlen')) {
    function mb_strlen(string $s): int
    {
        return of_strlen($s);
    }
}
if (!function_exists('of_substr')) {
    function of_substr(string $s, int $start, ?int $length = null): string
    {
        if (class_exists('IntlChar')) {
            return \IntlChar::substr($s, $start, $length);
        }
        $bytes = substr($s, $start, $length ?? PHP_INT_MAX);
        // Avoid splitting UTF-8 sequences at the cut point.
        if (preg_match('//u', $bytes) !== 1) {
            $bytes = preg_replace('/[\x80-\xFF]+$/', '', $bytes);
        }
        return $bytes;
    }
}
if (!function_exists('of_strlen')) {
    function of_strlen(string $s): int
    {
        return class_exists('IntlChar') ? \IntlChar::strlen($s) : strlen($s);
    }
}

session_name('openforge_session');
session_start();

date_default_timezone_set('UTC');