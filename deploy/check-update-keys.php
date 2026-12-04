<?php

declare(strict_types=1);

/**
 * Build-time gate that says whether a package can check the update feed it ships with.
 *
 *   frankenphp php-cli deploy/check-update-keys.php [--app=<app folder>]
 *
 * The app's signing keys have to be there, an active one and a spare, and the runtime that runs
 * this has to tell a good signature from an altered one. Every build runs it on the runtime it
 * bundles, so no package ships a feed it cannot check. `--app` names the folder that holds
 * `src/`, this checkout's own when it is left out.
 *
 * It runs before any vendor/ exists, so it loads the classes it uses by file. Options are named
 * because FrankenPHP's `php-cli` shifts `$argv`.
 */

use App\Updates\UpdateSignature;
use App\Updates\UpdateSigningKey;
use App\Updates\UpdateSigningKeys;

$app = dirname(__DIR__);
$received = $_SERVER['argv'] ?? [];
foreach (is_array($received) ? array_slice($received, 1) : [] as $argument) {
    if (is_string($argument) && str_starts_with($argument, '--app=')) {
        $app = rtrim(substr($argument, strlen('--app=')), '/\\');
    }
}

function refuse_update_keys(string $message): never
{
    fwrite(STDERR, 'check-update-keys: ' . $message . "\n");
    exit(1);
}

foreach (['UpdateSigningKey', 'UpdateSigningKeys', 'UpdateSignature'] as $class) {
    $file = $app . '/src/Updates/' . $class . '.php';
    if (!is_file($file)) {
        refuse_update_keys("no {$file}");
    }
    require_once $file;
}

// A signature `ssh-keygen -Y sign` made with a key that signs nothing else.
const PROOF_MESSAGE = "{\"schema\":1,\"issued\":\"2026-11-23T00:00:00Z\"}\n";
const PROOF_KEY = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAILOds0pa9HRznE0gRwtARDacuTNLHmM8JmMohD/PB8tr proof';
const PROOF_SIGNATURE = 'U1NIU0lHAAAAAQAAADMAAAALc3NoLWVkMjU1MTkAAAAgs52zSlr0dHOcTSBHC0BENpy5M0'
    . 'seYzwmYyiEP88Hy2sAAAAUdGFidWxhcnItdXBkYXRlLWZlZWQAAAAAAAAABnNoYTUxMgAA'
    . 'AFMAAAALc3NoLWVkMjU1MTkAAABAfIV2LV7uoXTmHklRuhX5i2q/GOYWoKdFIk6s4kxpWI'
    . 'qUtSA/J6wMLDxPRvAPzF4Q+xj6pR6D7Lk/BxOFOgvcAQ==';

$key = UpdateSigningKey::parse(PROOF_KEY);
$signature = UpdateSignature::parse(PROOF_SIGNATURE);
if ($key === null || $signature === null) {
    refuse_update_keys('the proof signature could not be read');
}
if (!$signature->verifies(PROOF_MESSAGE, UpdateSignature::FEED, $key)) {
    refuse_update_keys('this runtime does not verify an Ed25519 signature, so it could not check the update feed. PHP ' . PHP_VERSION . ', ' . (defined('OPENSSL_VERSION_TEXT') ? OPENSSL_VERSION_TEXT : 'no OpenSSL'));
}
if ($signature->verifies(PROOF_MESSAGE . ' ', UpdateSignature::FEED, $key)) {
    refuse_update_keys('this runtime accepts an altered message, so it could not check the update feed');
}

$file = $app . '/src/Updates/' . basename(UpdateSigningKeys::FILE);
$lines = array_filter(
    is_file($file) ? file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] : [],
    static fn(string $line): bool => !str_starts_with(trim($line), '#') && trim($line) !== '',
);
$fingerprints = array_unique(array_map(static fn(UpdateSigningKey $key): string => $key->fingerprint(), UpdateSigningKeys::fromFile($file)->keys));
if (count($lines) !== 2 || count($fingerprints) !== 2) {
    refuse_update_keys(
        sprintf('%s holds %d keys, and a package carries two, the active one and the spare.', $file, count($fingerprints))
        . ' docs/PACKAGING.md "The release signing key" says how they are made.',
    );
}

fwrite(STDOUT, 'check-update-keys: OK, this runtime checks signatures, and the keys are ' . implode(' and ', $fingerprints) . "\n");
