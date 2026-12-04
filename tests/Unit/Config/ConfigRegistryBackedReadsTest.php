<?php

declare(strict_types=1);

namespace Tests\Unit\Config;

use App\Config\Config;
use App\Config\SettingsRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\DataRoot\PinsATemporaryDataRoot;
use Tests\Support\DeclaredCatalogs;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Config::setting*() are the drift-proof read API: they name no default, pulling the
 * fallback from {@see \App\Config\SettingsRegistry}. These pin that delegation for the
 * three types, and. Critically. For `general.theme`, whose read site
 * (WebRuntimeBootstrapper) restated `'dark'` inline while the registry row said `'light'`.
 * The registry is now the single source (`'dark'`); this proves the read path follows it.
 */
final class ConfigRegistryBackedReadsTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use PinsATemporaryDataRoot;

    private string $tempRoot;
    private string $configPath;

    protected function setUp(): void
    {
        $this->pinTemporaryDataRoot();
        $this->tempRoot = $this->createTemporaryDirectory('settingreg');
        mkdir($this->tempRoot . '/logs', 0777, true);
        mkdir($this->tempRoot . '/db', 0777, true);

        $this->configPath = $this->tempRoot . '/config.json';
        file_put_contents($this->configPath, (string) json_encode([
            'schema_version' => 2,
            'global_config'  => [
                'log_dir' => $this->tempRoot . '/logs',
                'db_dir'  => $this->tempRoot . '/db',
            ],
            'connections' => [],
        ]));
    }

    protected function tearDown(): void
    {
        $this->unpinTemporaryDataRoot();
        @rmdir($this->tempRoot . '/logs');
        @rmdir($this->tempRoot . '/db');
    }

    public function testWrappersFallBackToTheRegistryDefaultWhenUnset(): void
    {
        $config = new Config([], $this->configPath);
        $config->setDatabaseSettings([]); // no stored rows. Force the fallback path

        // The drift site. The theme fallback must be whatever the registry declares, which is
        // 'light'. A read site that reintroduced its own literal would diverge from this pin the
        // moment the registry row changed again.
        self::assertSame('light', $config->settingString('general.theme'));
        self::assertSame(900, $config->settingInt('tasks.file_lock_timeout_seconds'));
        self::assertTrue($config->settingBool('ui.check_file'));
    }

    /** A Config knows whether its database settings are loaded, even when none are stored. */
    public function testConfigSaysWhetherItsDatabaseSettingsAreLoaded(): void
    {
        $config = new Config([], $this->configPath);
        self::assertFalse($config->hasDatabaseSettings());

        $config->setDatabaseSettings([]);
        self::assertTrue($config->hasDatabaseSettings());
    }

    /**
 * The hydration path, which is not a `setting*()` read at all: Config pulls most of
 * its config.json fields straight out of the decoded array, and every `?? <literal>`
 * there is a second copy of a registry default with nothing keeping it honest.
 *
 * `tdarr_cache_ttl` is the one that actually drifted. The registry said 3600 and the
 * hydration said 60, so the app used a one-minute Tdarr cache TTL while the catalog,
 * the settings export and the docs all said an hour. Nothing could see the two
 * disagree until SettingReadMustUseRegistryDefaultRule learned this shape.
 */
    public function testHydratedConfigJsonFieldsFallBackToTheRegistryNotAnInlineCopy(): void
    {
        $config = new Config([], $this->configPath);

        self::assertSame(
            SettingsRegistry::defaultInt('tdarr_cache_ttl'),
            $config->getTdarrCacheTtl(),
        );
        self::assertSame(
            SettingsRegistry::defaultFor('minimum_log_level'),
            $config->getMinimumLogLevel(),
        );
        self::assertSame(
            SettingsRegistry::defaultFor('task_log_level'),
            $config->getTaskLogLevel(),
        );
    }

    /** A stored number no page would save reads as the nearest one the setting takes. */
    public function testAStoredNumberOutsideItsBoundsReadsAsTheNearestBound(): void
    {
        $config = new Config([], $this->configPath);
        foreach (['logging.max_log_file_mb', 'security.session_max_age_days', 'security.session_idle_minutes'] as $key) {
            ['min' => $min, 'max' => $max] = SettingsRegistry::intBounds($key);
            $config->setDatabaseSettings([$key => '99999999999999999999']);
            self::assertSame($max, $config->settingInt($key), $key);
            $config->setDatabaseSettings([$key => '-99999999999999999999']);
            self::assertSame($min, $config->settingInt($key), $key);
        }
    }

    #[DataProvider('storedValues')]
    public function testAValueFromAFileFitsItsSettingOrIsRefused(string $key, string $value, bool $accepted): void
    {
        self::assertSame($accepted, SettingsRegistry::acceptsStoredValue($key, $value));
    }

    /** @return array<string, array{string, string, bool}> */
    public static function storedValues(): array
    {
        return [
            'a number inside its bounds'   => ['tasks.file_lock_timeout_seconds', '45', true],
            'a number past its bounds'     => ['logging.max_log_file_mb', '99999999999999999999', false],
            'a negative number'            => ['security.session_max_age_days', '-1', false],
            'text for a number'            => ['logging.max_log_file_mb', 'abc', false],
            'nothing for a number'         => ['logging.max_log_file_mb', '', false],
            'a switch'                     => ['ui.check_file', '1', true],
            'a switch in words'            => ['ui.check_file', 'false', true],
            'text for a switch'            => ['ui.check_file', '<b>', false],
            'a JSON value'                 => ['extensions.groups', '{}', true],
            'a JSON value not yet written' => ['extensions.groups', '', true],
            'broken JSON'                  => ['extensions.groups', '{"a":', false],
            'text'                         => ['general.theme', 'dark', true],
            'a very long text'             => ['general.theme', str_repeat('a', SettingsRegistry::STORED_TEXT_MAX_BYTES + 1), false],
        ];
    }

    /** Every default is a value its own setting takes, so an export of a fresh install imports whole. */
    public function testEveryDefaultIsAcceptedFromAFile(): void
    {
        $refused = [];
        foreach (array_keys(SettingsRegistry::SETTING_DEFAULTS) as $key) {
            if (SettingsRegistry::storeFor($key) === SettingsRegistry::STORE_DB && !SettingsRegistry::acceptsStoredValue($key, SettingsRegistry::defaultFor($key))) {
                $refused[] = $key;
            }
        }

        self::assertSame([], $refused);
    }

    public function testAStoredRowStillWinsOverTheRegistryDefault(): void
    {
        $config = new Config([], $this->configPath);
        $config->setDatabaseSettings([
            'general.theme'              => 'light',
            'tasks.file_lock_timeout_seconds' => '45',
            'ui.check_file'              => '0',
        ]);

        // Proves the wrapper reads the store first and only falls back. It is not
        // hardcoding the registry default.
        self::assertSame('light', $config->settingString('general.theme'));
        self::assertSame(45, $config->settingInt('tasks.file_lock_timeout_seconds'));
        self::assertFalse($config->settingBool('ui.check_file'));
    }


    // Round 8-b. The raw get*Setting readers underneath, and the store split

    // `setting*()` delegates to `get*Setting()` with the registry default, and those
    // three coercion ladders had almost nothing on them: eleven mutants across their
    // `if` guards and returns survived, including every `ReturnRemoval`. They decide
    // what an `app_settings` row. Always a *string* in SQLite. Means.


    /**
 * Kills `744:FalseValue` and `775:IncrementInteger`/`775:DecrementInteger`. The
 * declared fallbacks of the raw readers, which every caller that passes no default
 * silently inherits.
 */
    public function testTheRawReadersOwnDeclaredFallbacksAreEmptyFalseAndZero(): void
    {
        $config = new Config([], $this->configPath);
        $config->setDatabaseSettings([]);

        self::assertSame('', $config->getStringSetting('nothing.stored.here'));
        self::assertFalse($config->getBoolSetting('nothing.stored.here'));
        self::assertSame(0, $config->getIntSetting('nothing.stored.here'));
    }

    /**
 * A stored value of the right type is handed back as-is. Kills `726:IfNegation` +
 * `727:ReturnRemoval` (string), `748:ReturnRemoval` (bool) and `779:ReturnRemoval`
 * (int). Each of which drops the value through the coercion ladder below it, where
 * a `false` becomes the default and a string becomes `(string)` of itself again.
 */
    public function testAStoredValueOfTheRightTypeIsReturnedUnchanged(): void
    {
        $config = new Config([], $this->configPath);
        $config->setDatabaseSettings([]);

        // Only the DB-settings map is typed loosely enough to hold real scalars; a row
        // read back from SQLite is a string, but the in-memory overlay is not.
        $config->setDatabaseSettings([
            'a.string' => 'kept',
            'a.bool'   => false,
            'an.int'   => 7,
        ]);

        self::assertSame('kept', $config->getStringSetting('a.string', 'fallback'));
        self::assertFalse($config->getBoolSetting('a.bool', true), 'a stored false must not read as the default true');
        self::assertSame(7, $config->getIntSetting('an.int', 99));
    }

    /**
 * `app_settings` stores strings, so the bool reader has to understand both
 * vocabularies. And it folds case and whitespace first. Kills `751:IfNegation`,
 * `752:UnwrapStrToLower`, `752:UnwrapTrim` and `756:IfNegation`.
 */
    public function testTheBoolReaderUnderstandsBothStringVocabulariesCaseAndSpaceInsensitively(): void
    {
        $config = new Config([], $this->configPath);
        $config->setDatabaseSettings([
            'truthy.upper'   => ' TRUE ',
            'truthy.word'    => 'Yes',
            'truthy.on'      => 'ON',
            'falsy.upper'    => ' FALSE ',
            'falsy.word'     => 'No',
            'falsy.off'      => 'Off',
            'unrecognized'   => 'perhaps',
        ]);

        self::assertTrue($config->getBoolSetting('truthy.upper'));
        self::assertTrue($config->getBoolSetting('truthy.word'));
        self::assertTrue($config->getBoolSetting('truthy.on'));
        self::assertFalse($config->getBoolSetting('falsy.upper', true));
        self::assertFalse($config->getBoolSetting('falsy.word', true));
        self::assertFalse($config->getBoolSetting('falsy.off', true));

        // A word in neither list is not a boolean. The caller's default stands rather
        // than the string being coerced by PHP's truthiness.
        self::assertTrue($config->getBoolSetting('unrecognized', true));
        self::assertFalse($config->getBoolSetting('unrecognized', false));
    }

    /**
 * A value that is neither the declared type nor coercible falls back. Kills the
 * `is_scalar`/`is_numeric` tails of all three readers.
 */
    public function testANonCoercibleStoredValueFallsBackToTheDefault(): void
    {
        $config = new Config([], $this->configPath);
        $config->setDatabaseSettings([
            'an.array'   => ['not', 'scalar'],
            'not.a.number' => 'abc',
        ]);

        self::assertSame('fallback', $config->getStringSetting('an.array', 'fallback'));
        self::assertSame(42, $config->getIntSetting('not.a.number', 42));
        self::assertSame(42, $config->getIntSetting('an.array', 42));
        // …but a scalar of the wrong type is still stringified rather than discarded.
        $config->setDatabaseSettings(['a.number' => 12]);
        self::assertSame('12', $config->getStringSetting('a.number', 'fallback'));
    }

    /**
 * The store split, from the wrong side. A `store => file` key read through the
 * `app_settings` path cannot see config.json, so it returns *the registry default*.
 * And the point of this test is that it is the registry's declared value, not `0`,
 * `''` or `false`. That distinction is the whole `server.*` bug the fileSetting*()
 * family exists to prevent: the keys read as their defaults, which happened to match
 * what was rendered, so nothing failed until worker mode could not be switched off.
 */
    public function testAFileStoreKeyReadThroughTheDatabasePathYieldsTheRegistryDefaultNotAZero(): void
    {
        $config = new Config([], $this->configPath);
        $config->setDatabaseSettings([]);

        // Every key is reached through the registry rather than written as a literal.
        // That is not a trick to dodge the `settings.storeMismatch` PHPStan rule. It is
        // the only honest way to test this at all: the rule makes the literal form a
        // static error, so the mistake can now only arrive through a *dynamic* key, and
        // that is precisely the shape asserted here.
        $intKey = self::aFileBackedKeyOfType('int');
        $boolKey = self::aFileBackedKeyOfType('bool');

        self::assertSame(SettingsRegistry::STORE_FILE, SettingsRegistry::storeFor($intKey));

        // The wrong-side read: no exception, no zero. The registry's own value. That
        // silence is what made the `server.*` block inert for a whole release.
        self::assertSame(SettingsRegistry::defaultInt($intKey), $config->settingInt($intKey));
        self::assertNotSame(0, $config->settingInt($intKey), 'a registry default of 0 would hide this');
        self::assertSame(SettingsRegistry::defaultBool($boolKey), $config->settingBool($boolKey));

        // And the right-side read refuses a db-backed key outright, so the mistake
        // cannot be made in the other direction either.

        // The key is looked up rather than written as a literal on purpose: a literal
        // here is exactly what the `settings.storeMismatch` PHPStan rule forbids, and it
        // is right to. This test wants the runtime refusal, not a static-analysis
        // waiver, and finding the key in the catalog keeps the two rules agreeing.
        $this->expectException(\LogicException::class);
        $config->fileSettingString(self::aDatabaseBackedKey());
    }

    /**
 * The first `store => file` key of the given type, found rather than named. For the
 * int case it must also have a non-zero default, or the assertion it feeds could not
 * tell the registry's answer from a bare `0`.
 */
    private static function aFileBackedKeyOfType(string $type): string
    {
        $autoCapable = DeclaredCatalogs::autoCapableKeys();
        foreach (SettingsRegistry::fileBackedKeys() as $key) {
            if (SettingsRegistry::typeFor($key) !== $type) {
                continue;
            }
            // An auto-capable key has no answerable default. It is derived per machine,
            // and defaultInt() refuses it by design.
            if (in_array($key, $autoCapable, true)) {
                continue;
            }
            if ($type === 'int' && SettingsRegistry::defaultInt($key) === 0) {
                continue;
            }

            return $key;
        }

        self::fail("the registry declares no file-backed {$type} key, which cannot be right");
    }

    /** The first `store => db` key in the catalog, found rather than named. */
    private static function aDatabaseBackedKey(): string
    {
        foreach (array_keys(SettingsRegistry::SETTING_DEFAULTS) as $key) {
            if (SettingsRegistry::storeFor((string) $key) === SettingsRegistry::STORE_DB) {
                return (string) $key;
            }
        }

        self::fail('the registry declares no db-backed key, which cannot be right');
    }
}
