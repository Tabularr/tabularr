<?php

declare(strict_types=1);

namespace Tests\Unit\Config;

use App\Config\SettingsRegistry;
use PHPUnit\Framework\TestCase;

/**
 * A setting must be both readable by the app and declared in the registry. The
 * two ways to fail that are symmetric, and the app had shipped both at once (originally
 * on /settings/tasks, but the disease is not tasks-specific. Hence this now covers
 * every registry category):
 *
 * - Invisible: a key the app reads live with no registry row, so it can only be
 * changed by editing the database. `jobs.prune.*` drove real pruning that way,
 * `tasks.file_lock_timeout_seconds` gated every mutating task's file wait, and
 * `logging.max_log_file_mb` set the log-rotation threshold. All with no row and no
 * field until they were registered.
 * - Dead: a registry row (and usually a form field) that no code reads.
 * `tasks.history_retention_days` and friends sat on the page for years, badged "not
 * yet active", controlling nothing, until V32 deleted them.
 *
 * Neither shows up in a review of the diff that causes it: an invisible key looks like a
 * sensible code default, a dead key looks like a feature someone will finish. So this
 * scans the real source and compares it, both directions, against the real registry.
 */
final class SettingsKeyOwnershipTest extends TestCase
{
    private const string APP_DIR = __DIR__ . '/../../../src';

    /** The settings-call methods whose first argument is a setting key. */
    private const string SETTING_CALLS = 'getByKey|getIntSetting|getBoolSetting|getStringSetting|getDatabaseSetting'
        . '|settingInt|settingBool|settingString|readIntSetting|readBoolSetting'
        . '|upsertRaw|upsertJson';

    /**
 * Every setting key the app reads through a settings call, found in the real source
 * rather than a fixture. A fixture would have to be kept in step with the very thing
 * this checks. Covers the legacy get*Setting getters, the registry-backed setting*()
 * wrappers, the pruners' read{Int,Bool}Setting, and the raw AppSettingsRepository
 * getByKey / upsert* calls.
 *
 * Keys reach a call either as a literal or through a `self::CONST` declared in the
 * same file. Both count as a read: a key with exactly one owning class names it once
 * as a constant and passes that around. Which is the *better* shape, and a scan that
 * only saw literals would quietly stop covering a key the moment it was consolidated.
 * {@see \App\Library\Merge\MetadataSourcePrecedence} is the case in point.
 *
 * @return list<string>
 */
    private function keysReadByTheApp(): array
    {
        $literalPattern = '/(?:' . self::SETTING_CALLS . ')\(\s*\'([a-z][a-z0-9_.]+)\'/';
        $constCallPattern = '/(?:' . self::SETTING_CALLS . ')\(\s*self::([A-Z][A-Z0-9_]*)/';

        $keys = [];
        foreach ($this->appPhpFiles() as $source) {
            if (preg_match_all($literalPattern, $source, $matches) > 0) {
                foreach ($matches[1] as $key) {
                    $keys[] = $key;
                }
            }
            if (preg_match_all($constCallPattern, $source, $matches) > 0) {
                foreach ($matches[1] as $constant) {
                    $key = $this->constantValueIn($source, $constant);
                    if ($key !== null) {
                        $keys[] = $key;
                    }
                }
            }
        }

        $keys = array_values(array_unique($keys));
        sort($keys);

        return $keys;
    }

    /**
 * The string value of a `const` declared in the given source, or null when it is not a
 * plain string constant (an interpolated or computed one is not a key we can resolve,
 * and guessing would make the scan report reads that do not exist).
 */
    private function constantValueIn(string $source, string $constant): ?string
    {
        $pattern = '/const\s+(?:string\s+)?' . preg_quote($constant, '/') . '\s*=\s*\'([a-z][a-z0-9_.]+)\'\s*;/';

        return preg_match($pattern, $source, $matches) === 1 ? $matches[1] : null;
    }

    /** @return list<string> Every key with a SETTING_DEFAULTS row. */
    private function registryKeys(): array
    {
        // SETTING_DEFAULTS is a `public const`. The registry's declared surface. Read it
        // directly rather than through reflection, so this scan sees exactly what any
        // production caller sees and cannot outlive the constant being made private.
        $keys = array_map(static fn($k): string => (string) $k, array_keys(SettingsRegistry::SETTING_DEFAULTS));
        sort($keys);

        return $keys;
    }

    /**
 * A key the app reads but that has no registry row can only be changed with a SQL
 * client. That is how jobs.prune.*, tasks.file_lock_timeout_seconds and
 * logging.max_log_file_mb each silently governed real behavior.
 */
    public function testEverySettingTheAppReadsIsRegistered(): void
    {
        $registry = $this->registryKeys();

        $invisible = [];
        foreach ($this->keysReadByTheApp() as $key) {
            if (in_array($key, $registry, true)) {
                continue;
            }
            $invisible[] = $key;
        }

        self::assertSame(
            [],
            $invisible,
            "These keys are read by the app with no SettingsRegistry row, so they cannot be "
            . "classified by type and store. Add a registry row; mark app-written state "
            . "internal so it has no settings editor:\n  " . implode("\n  ", $invisible),
        );
    }

    /**
 * The mirror: a row nothing reads is a switch wired to nothing. The user flips it, the
 * page says "Saved.", and the behavior never changes. Worse than no switch at all.
 * A truly dead key would not appear anywhere in src/ but the registry itself.
 */
    public function testEveryRegistryKeyIsUsedSomewhereInTheApp(): void
    {
        $blob = implode("\n", $this->appPhpFiles(excludeRegistry: true));

        $dead = [];
        foreach ($this->registryKeys() as $key) {
            if (!str_contains($blob, "'" . $key . "'") && !str_contains($blob, '"' . $key . '"')) {
                $dead[] = $key;
            }
        }

        self::assertSame(
            [],
            $dead,
            "These registry keys appear nowhere in src/ outside SettingsRegistry itself, so no "
            . "code reads or renders them — the row is a switch wired to nothing. Wire the key "
            . "up or delete it end-to-end (row, field, and any stored rows via a migration):\n  "
            . implode("\n  ", $dead),
        );
    }

    /** The scan is only meaningful if it actually finds reads across categories. */
    public function testTheScanFindsKnownReadersAcrossCategories(): void
    {
        $read = $this->keysReadByTheApp();

        self::assertContains('tasks.file_lock_timeout_seconds', $read, 'the file claims read this');
        self::assertContains('jobs.prune.age_days', $read, 'JobsPruner reads this');
        self::assertContains('logging.max_log_file_mb', $read, 'FileLogSink reads this');
        self::assertContains('metadata.source_precedence', $read, 'the metadata merge reads this');
        self::assertContains('backups.retention_count', $read, 'BackupService reads this');
    }

    /**
 * The source of every `src/**.php` file, optionally excluding SettingsRegistry.php
 * (the one place a key is *declared* rather than *used*).
 *
 * @return list<string>
 */
    private function appPhpFiles(bool $excludeRegistry = false): array
    {
        $sources = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(self::APP_DIR, \FilesystemIterator::SKIP_DOTS),
        );

        /** @var \SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            if ($excludeRegistry && $file->getFilename() === 'SettingsRegistry.php') {
                continue;
            }
            $sources[] = (string) file_get_contents($file->getPathname());
        }

        return $sources;
    }
}
