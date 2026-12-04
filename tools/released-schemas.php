<?php

declare(strict_types=1);

/**
 * Records a release's schemas and migration steps in `tools/released-schemas.json`.
 *
 * Usage:
 *   php tools/released-schemas.php --write   record the version the code is
 *   php tools/released-schemas.php --check   exit 1 when the record is not of this code
 *
 * `--write` refuses a version whose tag holds its record, because a published record never changes.
 * docs/VERSIONING.md "Release procedure" says when each runs.
 */

require_once __DIR__ . '/released-schemas-core.php';

use App\Core\AppVersion;

$version = AppVersion::composeFull(AppVersion::VERSION, '', AppVersion::CHANNEL);
$arguments = array_slice($argv, 1);

if ($arguments === ['--check']) {
    $problems = ReleasedSchemas::releaseProblems(ReleasedSchemas::read(), $version, ReleasedSchemas::code());
    foreach ($problems as $problem) {
        fwrite(STDERR, $problem . "\n");
    }
    if ($problems !== []) {
        exit(1);
    }
    echo "The record is of {$version} and of this code.\n";
    exit(0);
}

if ($arguments !== ['--write']) {
    fwrite(STDERR, "Usage: php tools/released-schemas.php --write | --check\n");
    exit(2);
}

$git = static function (string ...$command): string {
    $process = proc_open(['git', '-C', dirname(__DIR__), ...array_values($command)], [1 => ['pipe', 'w'], 2 => STDERR], $pipes);
    $output = is_resource($process) ? trim((string) stream_get_contents($pipes[1])) : '';
    if (!is_resource($process) || proc_close($process) !== 0) {
        fwrite(STDERR, "git failed, so nobody can say whether this version is published.\n");
        exit(1);
    }

    return $output;
};
$tag = 'refs/tags/v' . $version;
$tagged = $git('for-each-ref', $tag) !== '' && $git('ls-tree', $tag, 'tools/released-schemas.json') !== '';
$releases = ReleasedSchemas::read();
if ($tagged && in_array($version, array_column($releases, 'version'), true)) {
    fwrite(STDERR, "v{$version} is tagged, so its record never changes. Set AppVersion::VERSION to the next release first.\n");
    exit(1);
}

ReleasedSchemas::write(ReleasedSchemas::record($releases, $version, ReleasedSchemas::code()));
echo "Recorded {$version}.\n";
