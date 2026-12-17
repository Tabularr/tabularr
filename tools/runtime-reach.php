<?php

/**
 * Prints what a runtime holds that a PHP security advisory may reach, so the record of a runtime
 * update in docs/PACKAGING.md "Runtime updates" reads each advisory's reach from the shipped runtime
 * rather than from assumptions.
 *
 * Usage, with the php.ini the shape ships named in PHPRC:
 *   PHPRC=deploy/php.posix.ini frankenphp php-cli tools/runtime-reach.php
 *
 * It prints one `key: value` line each for the PHP version, whether the build is thread safe, the
 * server API, the OPcache and JIT settings the ini leaves in force, the locale and character set a
 * shell escape runs under, and whether each extension an advisory names is compiled in. It runs on
 * the runtime alone, with no Composer autoloader, so it runs on a runtime before a package holds it.
 */

declare(strict_types=1);

$line = static function (string $key, string|int|bool|null $value): void {
    if (is_bool($value)) {
        $value = $value ? 'yes' : 'no';
    }
    echo $key, ': ', $value ?? '(unset)', "\n";
};
$ini = static function (string $key): string {
    $value = ini_get($key);

    return $value === false ? '(no such setting)' : $value;
};

$line('php_version', PHP_VERSION);
$line('thread_safe', ZEND_THREAD_SAFE);
$line('sapi', PHP_SAPI);
$line('os', PHP_OS_FAMILY . ' ' . php_uname('m'));
$line('php_ini', php_ini_loaded_file() ?: '(none)');
$line('opcache_loaded', extension_loaded('Zend OPcache'));
foreach (['opcache.enable', 'opcache.enable_cli', 'opcache.jit', 'opcache.jit_buffer_size', 'opcache.file_cache', 'opcache.preload'] as $key) {
    $line($key, $ini($key));
}
$line('jit_compiled_in', function_exists('opcache_get_status') && $ini('opcache.jit') !== '(no such setting)');
foreach (['LANG', 'LC_ALL', 'LC_CTYPE'] as $variable) {
    $value = getenv($variable);
    $line('env.' . $variable, $value === false ? null : $value);
}
$line('locale.LC_CTYPE', setlocale(LC_CTYPE, '0') ?: '(unknown)');
$line('default_charset', $ini('default_charset'));
foreach (['mysqlnd', 'mysqli', 'pdo_mysql', 'soap', 'pdo_firebird', 'session', 'date', 'standard', 'mbstring', 'iconv'] as $extension) {
    $line('extension.' . $extension, extension_loaded($extension));
}
$line('function.escapeshellarg', function_exists('escapeshellarg'));
$line('function.mail', function_exists('mail'));
$line('class.DateTimeZone', class_exists('DateTimeZone'));
