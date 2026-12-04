<?php

declare(strict_types=1);

namespace Tests\Unit\Meta;

use PHPUnit\Framework\TestCase;

/**
 * The tracked tree uses none of the prefixes left from the app's earlier names.
 *
 * Each pattern names an identifier the codename used, such as the `mlz_` token prefix or the
 * `media-web` preview names, with the name that replaced it. `mb` alone stays allowed, because
 * PHP's mbstring functions, MusicBrainz ids and Windows message box constants all use it.
 * {@see CodenameIsGoneTest} covers the codename itself.
 */
final class RetiredNamePrefixesAreGoneTest extends TestCase
{
    private const string REPO_ROOT = __DIR__ . '/../../..';

    /** The tree tracks about 9,000 files, so a shorter list means the scan is not reading it. */
    private const int TRACKED_FLOOR = 4000;

    /** Each retired pattern and the name that replaced it. */
    private const array RETIRED = [
        '/\bmlz_/' => 'tbr_, the API token prefix',
        '/\bmb_(?:filter_set_|additional_files_|flat_sort_keys|transient_count_)/' => 'tbr_, the temp table prefix',
        '/\bmb-shell-/' => 'tabularr-shell-',
        '/\bMB_CONFIG_PATH\b/' => 'TABULARR_CONFIG_PATH',
        '/\bmb-(?:verify|ownership)-/' => 'tabularr-',
        '/\bmb-(?:guard-|link-spelling|no-such-|resolve-real|silent-shares|spelling|system-tool-probe|walk-links)/' => 'tabularr-',
        '/\bmedia-web\b/' => 'tabularr, the preview configuration names',
        '/(?<![A-Z0-9_])DATA_DIR\b/' => 'TABULARR_DATA_DIR',
        '/\bAPP_LIFECYCLE_STAY_DOWN\b/' => 'TABULARR_STAY_DOWN',
        '/\bMERCURE_(?:PUBLISHER|SUBSCRIBER)_KEY\b/' => 'the MERCURE_*_JWT_KEY name',
    ];

    /** The files that say a variable named DATA_DIR is not read. */
    private const array NAMES_DATA_DIR = [
        'bin/provision.php',
        'docs/DATA_DIRECTORY.md',
        'tests/Integration/Deployment/ProvisionScriptTest.php',
    ];

    /** Files that are not read, each with its reason. */
    private const array WHOLE_FILES = [
        'CHANGELOG.md' => 'History.',
        'tests/Unit/Meta/RetiredNamePrefixesAreGoneTest.php' => 'This file spells the retired names in order to ban them.',
    ];

    public function testTheTreeUsesNoRetiredPrefix(): void
    {
        $tracked = $this->trackedFiles();
        self::assertGreaterThan(self::TRACKED_FLOOR, count($tracked), 'git ls-files returned only ' . count($tracked) . ' paths.');

        $offenders = [];
        foreach ($tracked as $file) {
            if (isset(self::WHOLE_FILES[$file])) {
                continue;
            }
            $contents = @file_get_contents(self::REPO_ROOT . '/' . $file);
            if ($contents === false || str_contains($contents, "\0")) {
                continue;
            }
            foreach (self::RETIRED as $pattern => $replacement) {
                if ($replacement === 'TABULARR_DATA_DIR' && in_array($file, self::NAMES_DATA_DIR, true)) {
                    continue;
                }
                if (preg_match_all($pattern, $contents, $matches, PREG_OFFSET_CAPTURE) > 0) {
                    foreach ($matches[0] as [$found, $offset]) {
                        $line = substr_count($contents, "\n", 0, $offset) + 1;
                        $offenders[] = "{$file}:{$line}: {$found} (use {$replacement})";
                    }
                }
            }
        }

        self::assertSame([], $offenders, "These lines use a retired prefix:\n  " . implode("\n  ", $offenders));
    }

    public function testEveryPatternStillCatchesTheNameItRetired(): void
    {
        $samples = [
            'mlz_abc', 'temp.mb_flat_sort_keys', 'mb-shell-port-1', 'MB_CONFIG_PATH', 'mb-verify-tls', 'mb-no-such-file', 'media-web-verify',
            'DATA_DIR=/data', '$env:DATA_DIR', '"\nDATA_DIR=/"', 'APP_LIFECYCLE_STAY_DOWN: "1"', 'MERCURE_PUBLISHER_KEY', 'MERCURE_SUBSCRIBER_KEY',
        ];
        $patterns = array_keys(self::RETIRED);

        foreach ($samples as $sample) {
            $caught = array_filter($patterns, static fn(string $pattern): bool => preg_match($pattern, $sample) === 1);
            self::assertNotSame([], $caught, "{$sample} passes every pattern.");
        }
    }

    public function testMbstringAndMusicBrainzNamesStayAllowed(): void
    {
        $allowed = [
            'mb_strlen($name)', "'mb-artist'", 'mb_track', 'MB_YESNO', 'tabularr-verify', 'tbr_filter_set_id_0',
            'TABULARR_DATA_DIR', 'docs/DATA_DIRECTORY.md', 'APP_LIFECYCLE_STAY_DOWN_EXIT', 'MERCURE_PUBLISHER_JWT_KEY',
        ];

        foreach ($allowed as $sample) {
            foreach (array_keys(self::RETIRED) as $pattern) {
                self::assertSame(0, preg_match($pattern, $sample), "{$pattern} catches {$sample}.");
            }
        }
    }

    /** @return list<string> */
    private function trackedFiles(): array
    {
        $command = 'git -C ' . escapeshellarg(realpath(self::REPO_ROOT) ?: self::REPO_ROOT) . ' ls-files 2>&1';
        $output = [];
        $status = 0;
        exec($command, $output, $status);

        if ($status !== 0 || $output === []) {
            self::markTestSkipped('git ls-files unavailable here (deployed copy without .git?): ' . implode(' ', $output));
        }

        return $output;
    }
}
