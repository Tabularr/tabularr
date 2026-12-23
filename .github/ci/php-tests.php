<?php

declare(strict_types=1);

/**
 * Runs one part of the PHP suite and prints each failure as it happens.
 *
 * Usage, through .github/ci/run.sh:
 *   php .github/ci/php-tests.php PART PARTS      runs part 2 of 4 as `2 4`
 *   php .github/ci/php-tests.php --seconds LOG   writes php-test-seconds.json from the JUnit log of
 *                                                a whole run in the container
 *
 * {@see \Tests\Support\Ci\PhpTestParts} says how the files are divided. ParaTest runs them in four
 * processes, one for each processor of GitHub's runner, and prints every failure in full at its end.
 */

use Tests\Support\Ci\FailuresAsTheyHappenExtension;
use Tests\Support\Ci\PhpTestParts;

const PROCESSES = 4;

$root = strtr(dirname(__DIR__, 2), '\\', '/');
require $root . '/vendor/autoload.php';

$parts = new PhpTestParts($root);
$given = array_slice($argv, 1);
if (count($given) === 2 && $given[0] === '--seconds') {
    file_put_contents($root . '/' . PhpTestParts::SECONDS_FILE, $parts->secondsFromJunit((string) file_get_contents($given[1])));
    exit(0);
}
if (count($given) !== 2 || !ctype_digit($given[0]) || !ctype_digit($given[1])) {
    fwrite(STDERR, "usage: php .github/ci/php-tests.php PART PARTS | --seconds JUNIT_LOG\n");
    exit(2);
}
[$part, $of] = [(int) $given[0], (int) $given[1]];

$folder = sys_get_temp_dir() . '/php-tests-' . getmypid();
mkdir($folder);
$configuration = $folder . '/phpunit.xml';
$failures = $folder . '/failures.txt';
$files = $parts->part($part, $of);
file_put_contents($configuration, $parts->configurationFor($files));
touch($failures);
printf("Part %d of %d: %d test files, about %d minutes.\n", $part, $of, count($files), (int) ceil($parts->expectedSeconds($part, $of, PROCESSES) / 60));

$process = proc_open(
    [PHP_BINARY, $root . '/vendor/bin/paratest', '--configuration', $configuration, '--processes=' . PROCESSES, '--no-coverage'],
    [1 => STDOUT, 2 => STDERR],
    $pipes,
    $root,
    [...getenv(), FailuresAsTheyHappenExtension::FILE => $failures],
);
if ($process === false) {
    fwrite(STDERR, "ParaTest did not start.\n");
    exit(1);
}
$printed = 0;
do {
    usleep(500_000);
    $status = proc_get_status($process);
    $new = (string) file_get_contents($failures, offset: $printed);
    $printed += strlen($new);
    fwrite(STDOUT, $new);
} while ($status['running']);
exit($status['exitcode']);
