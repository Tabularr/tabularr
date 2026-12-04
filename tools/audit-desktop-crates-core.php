<?php

declare(strict_types=1);

/** Reads whether cargo-audit checked what `tools/audit-desktop-crates.php` asks of it. */
final class DesktopCrateAudit
{
    /**
     * The advisories of the window's crates that RustSec does not carry, each with its crate and the
     * first release that holds the fix.
     *
     * Tauri publishes some advisories only in its own GitHub repositories, so cargo-audit never reports
     * them, and the lockfile is held to each fix here instead. An advisory joins this list when it
     * names a crate desktop/Cargo.lock resolves.
     */
    public const array FIXES_OUTSIDE_RUSTSEC = [
        // A webview could take the queued reply of a command another webview called.
        'GHSA-w28w-mhc8-qvjv' => ['tauri', '2.11.6'],
        // The file plugin's default permissions left the WebView's own data folder readable.
        'GHSA-9g54-6x48-9vpw' => ['tauri-plugin-fs', '2.5.2'],
    ];

    /**
     * Each crate the lockfile resolves to a release older than its fix, in a sentence each, or an
     * empty list.
     *
     * A lockfile that names no crate at all answers a sentence too, because a read that found nothing
     * would otherwise pass every fix, and so does a lockfile that does not name a watched crate,
     * because a read wrong in part would pass that crate's fix the same way. A crate that leaves
     * the window therefore fails this check until its entry leaves the list.
     *
     * @param array<string, array{string, string}> $fixes the advisory, then its crate and its first fixed release
     *
     * @return list<string>
     */
    public static function belowFixes(string $lockfile, array $fixes = self::FIXES_OUTSIDE_RUSTSEC): array
    {
        preg_match_all('/^\[\[package\]\]\r?\nname = "([^"]+)"\r?\nversion = "([^"]+)"/m', $lockfile, $packages, PREG_SET_ORDER);
        if ($packages === []) {
            return ['The lockfile names no crate, so no fix could be checked.'];
        }

        $below = [];
        foreach ($fixes as $advisory => [$crate, $fixed]) {
            $named = false;
            foreach ($packages as [, $name, $version]) {
                if ($name !== $crate) {
                    continue;
                }
                $named = true;
                if (version_compare($version, $fixed, '<')) {
                    $below[] = "{$crate} {$version} is older than {$fixed}, the first release with the fix for {$advisory}.";
                }
            }
            if (!$named) {
                $below[] = "The lockfile names no {$crate} crate, so the fix for {$advisory} could not be checked.";
            }
        }

        return $below;
    }

    /**
     * What cargo-audit's own words leave unchecked, in a sentence each, or an empty list.
     *
     * cargo-audit exits 0 when it could not ask crates.io whether a crate was yanked, and when its
     * configuration turned a check off, so its exit code alone does not say that it checked.
     *
     * @return list<string>
     */
    public static function unchecked(string $output, int $crates): array
    {
        $missing = [];
        if (preg_match('/^\s*Fetching advisory database /m', $output) !== 1
            || preg_match('/^\s*Loaded ([0-9]+) security advisories/m', $output, $loaded) !== 1 || (int) $loaded[1] < 1) {
            $missing[] = 'The advisories were not fetched.';
        }
        if (preg_match('/^\s*Scanning .+ for vulnerabilities \(([0-9]+) crate dependencies\)/m', $output, $scanned) !== 1
            || $crates < 1 || (int) $scanned[1] !== $crates) {
            $missing[] = "The {$crates} crates of the lockfile were not all read.";
        }
        if (preg_match('/^\s*Updating crates\.io index/m', $output) !== 1
            || preg_match("/couldn't (?:update|open) crates\.io index|couldn't check if the package is yanked/", $output) === 1) {
            $missing[] = 'crates.io was not asked about every crate, so a yanked one could be among them.';
        }

        return $missing;
    }

    /**
     * The configuration files cargo-audit would read, which can turn off a check or ignore an advisory.
     *
     * @return list<string>
     */
    public static function configurations(string $workingDirectory, string $cargoHome): array
    {
        return array_values(array_filter([$workingDirectory . '/.cargo/audit.toml', $cargoHome . '/audit.toml'], is_file(...)));
    }
}
