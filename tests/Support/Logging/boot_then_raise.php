<?php

declare(strict_types=1);

/**
 * Boots as every bin/ script does, makes PHP raise the diagnostic its first argument names,
 * and prints "alive" if the process is still running afterwards, for
 * {@see \Tests\Unit\Core\Logging\CliDeprecationKeepsTheProcessTest}.
 *
 *     compile <file>     requires the file, whose class PHP may deprecate while it compiles it
 *     deprecation <n> <function>
 *                        calls the function twice from the same line with n, such as chr()
 *                        with a number past 255, which PHP 8.5 and later deprecate
 *     warning <file>     reads a file that does not exist, which PHP answers with a warning
 */

require_once dirname(__DIR__, 3) . '/bin/_cli_bootstrap.php';

$kind = $argv[1] ?? '';
$argument = $argv[2] ?? '';
if ($kind === 'compile') {
    require $argument;
} elseif ($kind === 'deprecation') {
    $function = $argv[3] ?? '';
    if (is_callable($function)) {
        for ($i = 0; $i < 2; $i++) {
            $answer = $function((int) $argument);
            fwrite(STDOUT, 'answered ' . (is_string($answer) ? strlen($answer) : 0) . "\n");
        }
    }
} elseif ($kind === 'warning') {
    file_get_contents($argument);
}

fwrite(STDOUT, "alive\n");
