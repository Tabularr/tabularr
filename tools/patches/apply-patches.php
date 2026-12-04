<?php

declare(strict_types=1);

/**
 * Applies locked vendor patches to packages that Composer did not reinstall.
 *
 * Composer Patches covers package install and update events. This post-install script covers
 * existing packages and reads the same `patches.lock.json` file.
 */

$root = dirname(__DIR__, 2);

$lockPath = $root . '/patches.lock.json';

if (!is_file($lockPath)) {
    fwrite(STDERR, "patches: patches.lock.json is missing.\n");
    exit(1);
}

$lock = json_decode((string) file_get_contents($lockPath), true);

if (!is_array($lock)) {
    fwrite(STDERR, "patches: patches.lock.json is not readable JSON.\n");
    exit(1);
}

$patches = $lock['patches'] ?? null;

if (!is_array($patches)) {
    fwrite(STDERR, "patches: patches.lock.json has no patch collection.\n");
    exit(1);
}

if ($patches === []) {
    exit(0);
}

/**
 * Runs a command in $cwd, returning [exitCode, combined output].
 *
 * @param  list<string> $command
 * @return array{int, string}
 */
function patches_run(array $command, string $cwd): array
{
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $cwd);

    if (!is_resource($process)) {
        return [127, 'could not start ' . $command[0]];
    }

    $out = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);

    return [proc_close($process), $out];
}

/**
 * Restores one installed package without recursive scripts or plugin patches.
 *
 * @return array{int, string}
 */
function patches_reinstall(string $package, string $root): array
{
    $composer = getenv('COMPOSER_BINARY');
    if ($composer === false || $composer === '' || !is_file($composer)) {
        return [127, 'COMPOSER_BINARY is missing or unreadable. Run this helper through composer install.'];
    }

    return patches_run([
        PHP_BINARY, $composer, 'reinstall', $package,
        '--no-interaction', '--prefer-dist', '--no-progress',
        '--no-scripts', '--no-plugins', '--no-autoloader',
    ], $root);
}

$failed = 0;

foreach ($patches as $package => $entries) {
    if (!is_string($package) || !is_array($entries)) {
        continue;
    }

    $packageDir = $root . '/vendor/' . $package;

    // A package that is not installed (a --no-dev tree) has nothing to patch, and saying so
    // would be noise on every production install.
    if (!is_dir($packageDir)) {
        continue;
    }

    $entries = array_values($entries);
    $reinstalled = false;
    for ($index = 0; $index < count($entries); ++$index) {
        $entry = $entries[$index];
        if (!is_array($entry)) {
            fwrite(STDERR, sprintf("patches: %s has an invalid locked patch entry.\n", $package));
            ++$failed;
            continue;
        }

        $lockedPackage = $entry['package'] ?? null;
        $description = $entry['description'] ?? null;
        $relative = $entry['url'] ?? null;
        $expectedSha256 = $entry['sha256'] ?? null;
        $depth = $entry['depth'] ?? null;

        if (
            $lockedPackage !== $package
            || !is_string($description)
            || !is_string($relative)
            || !is_string($expectedSha256)
            || !is_int($depth)
            || $depth < 0
        ) {
            fwrite(STDERR, sprintf("patches: %s has an invalid locked patch entry.\n", $package));
            ++$failed;
            continue;
        }

        $patch = $root . '/' . $relative;

        if (!is_file($patch)) {
            fwrite(STDERR, sprintf("patches: %s names %s, which is not there.\n", $package, $relative));
            ++$failed;
            continue;
        }

        if (hash_file('sha256', $patch) !== $expectedSha256) {
            fwrite(STDERR, sprintf(
                "patches: %s does not match its locked SHA-256. Run `composer patches-relock`.\n",
                $relative,
            ));
            ++$failed;
            continue;
        }

        $patchLevel = '-p' . $depth;

        // Already applied? Then the reverse of it applies, and there is nothing to do.
        [$reverse] = patches_run(['git', 'apply', '--check', '--reverse', $patchLevel, $patch], $packageDir);

        if ($reverse === 0) {
            continue;
        }

        [$code, $output] = patches_run(['git', 'apply', $patchLevel, $patch], $packageDir);

        if ($code !== 0 && !$reinstalled) {
            fwrite(STDERR, sprintf("patches: reinstalling %s to restore pristine package files.\n", $package));
            [$reinstallCode, $reinstallOutput] = patches_reinstall($package, $root);
            if ($reinstallCode !== 0) {
                fwrite(STDERR, sprintf(
                    "patches: could not reinstall %s while applying %s.\n%s\n",
                    $package,
                    $relative,
                    trim($reinstallOutput),
                ));
                ++$failed;
                break;
            }

            // Reinstall removes earlier patches too, so retry the package's complete collection once.
            $reinstalled = true;
            $index = -1;
            continue;
        }

        if ($code !== 0) {
            fwrite(STDERR, sprintf(
                "patches: could not apply %s to %s after reinstall.\n%s\n",
                $relative,
                $package,
                trim($output),
            ));
            ++$failed;
            continue;
        }

        fwrite(STDERR, sprintf(
            "patches: applied %s to an already-installed %s (%s).\n",
            $relative,
            $package,
            $description,
        ));
    }
}

exit($failed === 0 ? 0 : 1);
