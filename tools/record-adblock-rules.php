<?php

declare(strict_types=1);

/**
 * Records the ad-block filters that can block a first-party request to the app into
 * `tests/Fixtures/adblock-request-rules.txt`, which `AdblockRequestCoverageTest` reads.
 *
 * It is run by hand and never by a test, because the lists are fetched from the network.
 * Re-run it to pick up new filters, and the fixture diff shows what changed.
 *
 *   php tools/record-adblock-rules.php                 # fetch every list in LISTS
 *   php tools/record-adblock-rules.php --from=<dir>    # read lists saved under <dir> by file name
 *
 * The parsing lives in `Tests\Support\Adblock`, where PHPStan and the unit tests reach it.
 */

use Tests\Support\Adblock\AdblockRule;
use Tests\Support\Adblock\AdblockRuleSet;

require __DIR__ . '/../vendor/autoload.php';

/** The uBlock Origin default lists, plus the cookie and annoyance lists Brave and uBlock offer. */
const LISTS = [
    'https://ublockorigin.github.io/uAssets/filters/filters.min.txt',
    'https://ublockorigin.github.io/uAssets/filters/privacy.min.txt',
    'https://ublockorigin.github.io/uAssets/filters/badware.min.txt',
    'https://ublockorigin.github.io/uAssets/filters/quick-fixes.min.txt',
    'https://ublockorigin.github.io/uAssets/thirdparties/easylist.txt',
    'https://ublockorigin.github.io/uAssets/thirdparties/easyprivacy.txt',
    'https://ublockorigin.github.io/uAssets/thirdparties/easylist-cookies.txt',
    'https://ublockorigin.github.io/uAssets/thirdparties/easylist-annoyances.txt',
    'https://ublockorigin.github.io/uAssets/filters/annoyances-others.txt',
];

const FIXTURE = __DIR__ . '/../tests/Fixtures/adblock-request-rules.txt';

$from = null;
foreach (array_slice($argv, 1) as $argument) {
    if (str_starts_with($argument, '--from=')) {
        $from = rtrim(substr($argument, 7), '/\\');
        continue;
    }
    fwrite(STDERR, "Unknown argument {$argument}. Usage: php tools/record-adblock-rules.php [--from=<dir>]\n");
    exit(2);
}

$lines = [];
$unknown = [];
foreach (LISTS as $url) {
    $source = $from === null ? $url : $from . '/' . basename($url);
    $text = @file_get_contents($source);
    if (!is_string($text) || $text === '') {
        fwrite(STDERR, "Could not read {$source}.\n");
        exit(1);
    }
    foreach (preg_split('/\R/', $text) ?: [] as $line) {
        $line = trim($line);
        $lines[] = $line;
        foreach (AdblockRule::unknownOptions($line) as $option) {
            $unknown[$option] = ($unknown[$option] ?? 0) + 1;
        }
    }
}

$texts = array_map(static fn(AdblockRule $rule): string => $rule->text, AdblockRuleSet::fromLines($lines)->rules());
$texts = array_values(array_unique($texts));
sort($texts, SORT_STRING);

$header = [
    '! The ad-block filters that can block a first-party request to the app.',
    '! Written by tools/record-adblock-rules.php on ' . gmdate('Y-m-d') . ' from:',
    ...array_map(static fn(string $url): string => '!   ' . $url, LISTS),
    "! uBlock Origin's uAssets lists are GPL-3.0, https://github.com/uBlockOrigin/uAssets.",
    '! EasyList, EasyPrivacy and their companion lists are by the EasyList authors, https://easylist.to/,',
    '! under GPL-3.0 or CC BY-SA 3.0, or a later version of either.',
];
file_put_contents(FIXTURE, implode("\n", [...$header, ...$texts]) . "\n");

printf("Wrote %d rules to %s.\n", count($texts), realpath(FIXTURE));
if ($unknown !== []) {
    arsort($unknown);
    $names = array_map(static fn(string $o, int $n): string => "{$o} ({$n})", array_keys($unknown), $unknown);
    printf("Skipped lines with options AdblockRule does not know: %s\n", implode(', ', array_slice($names, 0, 20)));
}
