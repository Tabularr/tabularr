<?php

declare(strict_types=1);

namespace Tests\Unit\Config;

use App\Backup\ConfigRestoreSection;
use App\Backup\SettingsBundle\ConfigBundleSection;
use App\Config\SettingsRegistry;
use PHPUnit\Framework\TestCase;
use Tests\Support\DeclaredCatalogs;

/**
 * Invariants that keep {@see SettingsRegistry::AUTO} a working value everywhere it travels
 * rather than only where it was first wired up.
 *
 * Each test here stands in for a silent failure. A case where the sentinel is quietly
 * rewritten to a number and the setting goes on working, wrongly, with nothing logged and
 * nothing to see on the page.
 */
final class AutoCapableSettingTest extends TestCase
{
    /** Every auto-capable key must declare the sentinel as its own default. */
    public function testEveryAutoCapableKeyDefaultsToTheSentinel(): void
    {
        $keys = DeclaredCatalogs::autoCapableKeys();
        self::assertGreaterThan(1, count($keys), 'a one-element list cannot tell truncation from the truth');

        foreach ($keys as $key) {
            self::assertSame(
                SettingsRegistry::AUTO,
                SettingsRegistry::defaultFor($key),
                sprintf(
                    '"%s" is auto-capable but defaults to something else. An absent key resolves to '
                    . 'the registry default, so a non-sentinel default means an install that never '
                    . 'touched this setting would NOT get Automatic.',
                    $key,
                ),
            );
        }
    }

    /**
 * A `db`-backed key of type `int` cannot hold the sentinel, and the failure is
 * completely silent.
 *
 * `AppSettingsRepository::castValue()` runs `(int)$value` for `type => int` on the way
 * OUT of the table, so a stored "auto" becomes integer 0 before it ever reaches
 * `Config`. Which then sees a perfectly good int and never consults the registry.
 * Worse, the settings page reads through the same path, so it would render "0" and
 * show the user their choice had been rewritten.
 *
 * Nothing today is in that shape (the two int keys are config.json-backed, and the
 * timezone is a string), and this test is what keeps it that way. If a future setting
 * genuinely needs db + int + auto, teach `castValue()` to pass the sentinel through
 * FIRST. Do not delete this test.
 */
    public function testNoAutoCapableKeyIsBothDatabaseBackedAndIntTyped(): void
    {
        foreach (DeclaredCatalogs::autoCapableKeys() as $key) {
            $isDbInt = SettingsRegistry::storeFor($key) === SettingsRegistry::STORE_DB
                && SettingsRegistry::typeFor($key) === 'int';

            self::assertFalse($isDbInt, sprintf(
                '"%s" is auto-capable, db-backed and int-typed. AppSettingsRepository::castValue() '
                . 'would silently turn the stored "%s" into 0 on read — the app would run on 0 and '
                . 'the settings page would display 0, with no error anywhere.',
                $key,
                SettingsRegistry::AUTO,
            ));
        }
    }

    /**
 * defaultInt() must refuse an auto-capable key rather than answer `(int)'auto'` = 0.
 * 0 is a plausible worker count and a plausible cache size; every clamp downstream
 * would accept it.
 */
    public function testDefaultIntRefusesAnAutoCapableKey(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/derived per machine/');

        SettingsRegistry::defaultInt('library_cache_size_mb');
    }

    /** The sentinel is only special for keys that opted in. */
    public function testAutoIsNotSpecialForAKeyThatDidNotOptIn(): void
    {
        self::assertFalse(SettingsRegistry::isAutoValue('general.theme', SettingsRegistry::AUTO));
        self::assertTrue(SettingsRegistry::isAutoValue('mediainfo_workers', SettingsRegistry::AUTO));
    }

    /**
 * The sentinel must survive a settings bundle verbatim, and this is the entire
 * reason Automatic is stored as a word instead of the number it resolved to.
 *
 * A bundle carrying `mediainfo_workers: 8` from a 32-core server pins 8 workers onto
 * the 2-core NAS it is imported into. One carrying "auto" re-derives there. Routed
 * through the int arm instead, `Cast::toInt('auto')` is 0 and the bounds clamp snaps
 * it to the key's minimum. Turning "size this for the machine" into "1 worker".
 *
 * @param class-string $section
 */
    #[\PHPUnit\Framework\Attributes\DataProvider('bundleSectionProvider')]
    public function testTheSentinelSurvivesABundleRoundTrip(string $section): void
    {
        $coerce = new \ReflectionMethod($section, 'coerceForConfig');

        foreach (DeclaredCatalogs::autoCapableKeys() as $key) {
            self::assertSame(
                SettingsRegistry::AUTO,
                $coerce->invoke(null, $key, SettingsRegistry::AUTO),
                sprintf('%s rewrote the Automatic sentinel for "%s".', $section, $key),
            );
        }
    }

    /** An explicit number must still be coerced normally. The guard is not a bypass. */
    public function testAnExplicitValueIsStillCoercedNormally(): void
    {
        $coerce = new \ReflectionMethod(ConfigBundleSection::class, 'coerceForConfig');

        self::assertSame(96, $coerce->invoke(null, 'library_cache_size_mb', '96'));
    }

    /** @return array<string, array{class-string}> */
    public static function bundleSectionProvider(): array
    {
        return [
            'export/import bundle' => [ConfigBundleSection::class],
            'database restore'     => [ConfigRestoreSection::class],
        ];
    }
}
