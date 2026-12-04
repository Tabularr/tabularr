<?php

declare(strict_types=1);

/**
 * Exits 0 when `frankenphp php-cli` hands a script its arguments from `$argv[1]`.
 *
 * Usage: frankenphp php-cli check-php-cli-argv.php first second
 *
 * Every `bin/` script the packages run reads its arguments from `$argv[1]` on: the task
 * worker its job id, `bin/clean-retired-task-files.php` its app root and
 * `bin/install-tool.php` its options. FrankenPHP 1.13.0's `php-cli` puts `frankenphp` ahead
 * of the script, so `$argv[1]` is the script's own path there and the `.deb` postinst stops
 * at the task cleanup. 1.12.7 and 1.13.1 hand over `[script, first, second]`, measured in the
 * lab. `deploy/linux/stage-payload.sh` and
 * `deploy/windows/installer/build-installer.ps1` run this with the two arguments above and
 * refuse the binary on any other answer, as they refuse a Mercure the render cannot serve, so
 * no package carries a runtime whose scripts read the wrong arguments.
 *
 * Exit codes: 0 the arguments arrive in place, 1 they do not. Every line goes to stderr,
 * because stage-payload.sh keeps stdout for its `key=value` output.
 */

$received = $_SERVER['argv'] ?? [];
$received = is_array($received) ? array_values($received) : [];

$arrivesInPlace = count($received) === 3
    && is_string($received[0])
    && basename(str_replace('\\', '/', $received[0])) === basename(__FILE__)
    && $received[1] === 'first'
    && $received[2] === 'second';

if ($arrivesInPlace) {
    fwrite(STDERR, "check-php-cli-argv: OK, php-cli hands a script its arguments from \$argv[1].\n");
    exit(0);
}

fwrite(STDERR, sprintf(
    "check-php-cli-argv: this FrankenPHP's php-cli ran \"%s first second\" with \$argv %s, where every "
    . "bin/ script expects [the script, \"first\", \"second\"]. The packages run their bin/ scripts "
    . "through php-cli, so on this binary they read the wrong arguments. FrankenPHP 1.13.0 is one such "
    . "build. Use a FrankenPHP whose php-cli passes the arguments in place, such as 1.12.7 or 1.13.1.\n",
    basename(__FILE__),
    json_encode($received, JSON_UNESCAPED_SLASHES),
));
exit(1);
