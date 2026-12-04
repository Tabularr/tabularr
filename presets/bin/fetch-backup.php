<?php

declare(strict_types=1);

/**
 * Fetches the newest backup and the newest export of the preset website, and opens the backup.
 *
 *   php presets/bin/fetch-backup.php --host=u123456789@203.0.113.7 --to=FOLDER [--port=65002] [--remote=domains/presets.tabularr.com/private]
 *
 * It runs on the operator's own machine, each week, with an SSH key the host knows. It deletes the copies
 * that are older than the website says a copy is kept. The exit code is 1 when there is no backup to rely on.
 */

use PresetSite\Fetch\Fetcher;
use PresetSite\Fetch\Program;

require dirname(__DIR__) . '/autoload.php';

$options = getopt('', ['host:', 'to:', 'port:', 'remote:']);
$text    = static fn(string $name, string $default = ''): string => is_string($options[$name] ?? null) ? $options[$name] : $default;
if ($text('host') === '' || $text('to') === '') {
    fwrite(STDERR, "Usage: php presets/bin/fetch-backup.php --host=USER@HOST --to=FOLDER [--port=65002] [--remote=domains/presets.tabularr.com/private]\n");
    exit(1);
}

$outcome = (new Fetcher($text('host'), (int) $text('port', '65002'), $text('remote', 'domains/presets.tabularr.com/private'), rtrim($text('to'), '/\\'), Program::run(...), time()))->run();
fwrite($outcome->isGood ? STDOUT : STDERR, $outcome->says . "\n");
exit($outcome->isGood ? 0 : 1);
