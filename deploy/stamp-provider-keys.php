<?php

declare(strict_types=1);

/**
 * Writes the metadata provider project keys into a staged copy of ProviderProjectKeys.php.
 *
 * Usage: php stamp-provider-keys.php --keys=<key file> --target=<staged ProviderProjectKeys.php>
 *        php stamp-provider-keys.php --keys=<key file> --check [--keys-option=TEXT] [--without-option=TEXT]
 *
 * The key file is the JSON object `TABULARR_PROVIDER_KEYS` names, outside every repository, with
 * a `themoviedb` and a `thetvdb` string. Every packaging script runs `--check` before it stages
 * anything and the stamp on its staged copy, so the repository's own file keeps both constants
 * empty. A missing file, a missing or malformed key, or a target without exactly one empty
 * constant per key exits 1. A build asked for a package without the keys runs neither.
 *
 * A refused check says what is missing, how the builder takes a key file, in the words
 * `--keys-option` gives, and which option builds a package without the keys, in the words
 * `--without-option` gives.
 *
 * It prints only to stderr and never prints a key, because a build log is read and kept.
 */

/** Each key file field, the constant it fills and the name a message uses for it. */
const PROVIDER_KEYS = [
    'themoviedb' => ['constant' => 'THEMOVIEDB', 'label' => 'TMDB'],
    'thetvdb'    => ['constant' => 'THETVDB', 'label' => 'TheTVDB'],
];

/** The characters a TMDB read access token and a TheTVDB project key are made of. */
const KEY_PATTERN = '/^[A-Za-z0-9._-]{16,4096}$/D';

function refuse(string $message): never
{
    fwrite(STDERR, '[stamp-provider-keys] error: ' . $message . "\n");
    exit(1);
}

// Options are named and matched anywhere in argv, because FrankenPHP 1.13.0's `php-cli`
// shifts `$argv`. It runs before vendor/ exists, so it uses core functions only.
$options = [];
$received = $_SERVER['argv'] ?? [];
foreach (is_array($received) ? array_slice($received, 1) : [] as $argument) {
    if ($argument === '--check') {
        $options['check'] = '1';
    } elseif (is_string($argument) && preg_match('/^--(keys|target|keys-option|without-option)=(.*)$/s', $argument, $matches) === 1) {
        $options[$matches[1]] = $matches[2];
    }
}
$check = isset($options['check']);

/** Refuses the key file. A check also says what to do instead. */
$refuseKeys = static function (string $problem) use ($check, $options): never {
    refuse(!$check ? $problem : $problem . "\n"
        . '  A package with the project\'s keys reads them from a JSON file that holds a "themoviedb" and a "thetvdb" key. '
        . ($options['keys-option'] ?? 'Set TABULARR_PROVIDER_KEYS to its path.') . "\n"
        . '  To build a package without the keys, pass ' . ($options['without-option'] ?? '--without-provider-keys') . '. '
        . 'Its TMDB and TheTVDB connections need the user\'s own keys, and it cannot be published as a release.');
};

$keysFile = trim($options['keys'] ?? '');
if ($keysFile === '') {
    $refuseKeys('no provider key file is named.');
}
if (!is_file($keysFile) || !is_readable($keysFile)) {
    $refuseKeys('no readable provider key file at ' . $keysFile . '.');
}
// Windows tools write a byte order mark, which json_decode refuses.
$contents = json_decode((string) preg_replace('/^\xEF\xBB\xBF/', '', (string) file_get_contents($keysFile)), true);
if (!is_array($contents)) {
    $refuseKeys($keysFile . ' is not a JSON object.');
}

$keys = [];
foreach (PROVIDER_KEYS as $field => ['label' => $label]) {
    $key = $contents[$field] ?? null;
    if (!is_string($key) || trim($key) === '') {
        $refuseKeys($keysFile . ' holds no "' . $field . '" key, the ' . $label . ' project key.');
    }
    $keys[$field] = trim($key);
    if (preg_match(KEY_PATTERN, $keys[$field]) !== 1) {
        $refuseKeys('the "' . $field . '" key in ' . $keysFile . ' is too short, or holds a character no ' . $label . ' key has.');
    }
}
if ($check) {
    exit(0);
}

$target = $options['target'] ?? '';
if ($target === '' || !is_file($target)) {
    refuse('--target names no staged ProviderProjectKeys.php: ' . $target);
}
$source = (string) file_get_contents($target);
foreach (PROVIDER_KEYS as $field => ['constant' => $constant]) {
    $empty = "const string {$constant} = '';";
    if (substr_count($source, $empty) !== 1) {
        refuse($target . " must hold exactly one `{$empty}` for the build to stamp it.");
    }
    $source = str_replace($empty, "const string {$constant} = '{$keys[$field]}';", $source);
}

if (file_put_contents($target, $source) === false) {
    refuse('could not write ' . $target);
}
fwrite(STDERR, '[stamp-provider-keys] stamped the TMDB and TheTVDB project keys into ' . $target . "\n");
