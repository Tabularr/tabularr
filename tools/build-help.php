<?php

declare(strict_types=1);

/**
 * Builds the app's help pages from the website's guide and manual pages.
 *
 * Usage:
 *   php tools/build-help.php --out=DIR [--site=DIR] [--autoload=FILE]...
 *
 * `--out` receives `index.json`, `pages/` and `shots/`, which the app reads from `help/` at its
 * program folder's root. `--site` is the website's folder, `site/` by default. Each `--autoload`
 * is a Composer autoloader, the checkout's `vendor/autoload.php` by default. A package build
 * passes its staged `--no-dev` autoloader and the one of the site's own packages, because the
 * stage has no development packages. See docs/HELP_PAGES.md "The build".
 *
 * Exit codes: 0 built, 1 a page has a problem or a file could not be written, 3 bad usage.
 */

$repository = dirname(__DIR__);
$options = ['out' => '', 'site' => $repository . '/site', 'autoload' => []];
foreach (array_slice($argv, 1) as $argument) {
    if (preg_match('/^--(out|site|autoload)=(.+)$/', $argument, $m) !== 1) {
        fwrite(STDERR, "Unknown argument {$argument}. Usage: php tools/build-help.php --out=DIR [--site=DIR] [--autoload=FILE]...\n");
        exit(3);
    }
    if ($m[1] === 'autoload') {
        $options['autoload'][] = $m[2];
    } else {
        $options[$m[1]] = $m[2];
    }
}
if ($options['out'] === '') {
    fwrite(STDERR, "Pass --out=DIR, the folder the help pages are written to.\n");
    exit(3);
}

foreach ($options['autoload'] === [] ? [$repository . '/vendor/autoload.php'] : $options['autoload'] as $autoload) {
    if (!is_file($autoload)) {
        fwrite(STDERR, "No autoloader at {$autoload}.\n");
        exit(3);
    }
    require_once $autoload;
}
require_once __DIR__ . '/build-help-core.php';

$started = hrtime(true);
$result = HelpBuild::build($options['site'], $options['out']);
foreach ($result['problems'] as $problem) {
    fwrite(STDERR, $problem . "\n");
}
if ($result['problems'] !== []) {
    fwrite(STDERR, "The help pages were not built.\n");
    exit(1);
}

printf(
    "Built %d help pages and %d shots into %s in %d ms\n",
    $result['pages'],
    $result['shots'],
    $options['out'],
    intdiv(hrtime(true) - $started, 1_000_000),
);
