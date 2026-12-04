<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Proves SchemaMigrator::migrationSteps() bridges every version from MIN_SUPPORTED_VERSION
 * to SCHEMA_VERSION. Without this, a bump that edits CurrentSchema but forgets the step
 * routes every existing database into the too-old dead-end: an error on every boot, with
 * fresh installs diverging from live ones.
 */
final class SchemaMigrationChainTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testStepsBridgeEveryVersionFromFloorToCurrent(): void
    {
        // SCHEMA_VERSION is public. Read it the way production does. Only the floor is
        // private, and it has no accessor by design (nothing outside the migrator may
        // branch on it), so reflection is the minimum tool for that one value.
        $schemaVersion = SchemaMigrator::SCHEMA_VERSION;
        $minSupported = (new ReflectionClass(SchemaMigrator::class))->getConstant('MIN_SUPPORTED_VERSION');

        self::assertIsInt($minSupported);
        self::assertGreaterThanOrEqual(
            $minSupported,
            $schemaVersion,
            'SCHEMA_VERSION must never be below MIN_SUPPORTED_VERSION.',
        );

        $targets = array_map(
            static fn(MigrationStep $step): int => $step->targetVersion(),
            SchemaMigrator::migrationSteps(),
        );

        // No duplicate target versions. Two steps stamping the same version is ambiguous.
        self::assertSame(
            count($targets),
            count(array_unique($targets)),
            'Two migration steps declare the same targetVersion.',
        );

        sort($targets);

        // The chain must cover exactly the open-lower/closed-upper interval
        // (MIN_SUPPORTED_VERSION, SCHEMA_VERSION]. One step per version, no gaps, no
        // steps outside the band. When SCHEMA_VERSION === MIN_SUPPORTED_VERSION the
        // expected chain is empty.
        $expected = $schemaVersion === $minSupported
            ? []
            : range($minSupported + 1, $schemaVersion);

        self::assertSame(
            $expected,
            $targets,
            sprintf(
                'Migration steps must bridge every version in (%d, %d]. '
                . 'Bump SCHEMA_VERSION without adding the matching MigrationStep and this fails.',
                $minSupported,
                $schemaVersion,
            ),
        );
    }

    public function testEveryStepDescribesItself(): void
    {
        foreach (SchemaMigrator::migrationSteps() as $step) {
            self::assertNotSame('', trim($step->describe()), 'A migration step must carry a non-empty description for the logs.');
        }
    }

    /**
     * The behavior the chain invariant above exists to protect, driven through the public
     * surface rather than asserted about the constants.
     *
     * `isPending()` is what the web tier asks before it decides to show the "Updating the
     * database" gate and hand the work to a detached runner. Its three answers are three
     * different databases, and only one of them is an upgrade:
     *
     *  - inside the band is true. A real install one version behind.
     *  - already current is false. The hot path every boot takes.
     *  - below the floor is false, but for the opposite reason: too old to migrate.
     *    `migrate()` fails that database loud and leaves it alone. This is the dead end a
     *    forgotten MigrationStep routes every existing database into, so the structural
     *    test above and this one are the two halves of one guarantee.
     *  - brand new (no tables) is false. It is built directly to the current shape;
     *    nobody should wait behind a progress page for that.
     *
     * The fresh case is stamped INSIDE the band on purpose. Stamping it at 0. The version
     * a genuinely untouched file carries. Would clear the floor gate's job as much as the
     * fresh gate's, so `false` there proves neither: drop `!isFreshDatabase()` entirely and
     * a version-0 database still answers false because it is below the floor. At
     * SCHEMA_VERSION - 1 the floor is satisfied and only the emptiness of the file can
     * produce the answer.
     */
    public function testIsPendingSeparatesAnUpgradeFromCurrentAndFromTooOld(): void
    {
        $floor = $this->minSupportedVersion();

        self::assertTrue(
            $this->isPendingAtVersion(SchemaMigrator::SCHEMA_VERSION - 1, populated: true),
            'A populated database one version behind is an upgrade this app can perform.',
        );
        self::assertFalse(
            $this->isPendingAtVersion(SchemaMigrator::SCHEMA_VERSION, populated: true),
            'A current database must not be reported as pending — that is the every-boot hot path.',
        );
        self::assertFalse(
            $this->isPendingAtVersion($floor - 1, populated: true),
            'A database below MIN_SUPPORTED_VERSION is not "pending"; it is refused.',
        );
        self::assertFalse(
            $this->isPendingAtVersion(SchemaMigrator::SCHEMA_VERSION - 1, populated: false),
            'A brand-new file is built straight to the current shape, not migrated — and this '
            . 'version clears the floor, so only the fresh-database gate can answer false.',
        );
    }

    /** The private floor. No accessor by design, so reflection is the minimum tool. */
    private function minSupportedVersion(): int
    {
        $floor = (new ReflectionClass(SchemaMigrator::class))->getConstant('MIN_SUPPORTED_VERSION');
        self::assertIsInt($floor);

        return $floor;
    }

    /**
     * Stamp a throwaway database at `$version` (optionally giving it a table so it does
     * not read as brand-new) and ask a real SchemaMigrator whether it is pending.
     */
    private function isPendingAtVersion(int $version, bool $populated): bool
    {
        $dir = $this->createTemporaryDirectory('schema-chain');

        try {
            $logger = self::createStub(LoggerInterface::class);

            $config = self::createStub(Config::class);
            $config->method('getDbDir')->willReturn($dir);


            $mainDatabase = new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, $logger);
            $db = $mainDatabase->getDb();
            if ($populated) {
                $db->exec('CREATE TABLE stamped (id INTEGER PRIMARY KEY)');
            } else {
                // The premise of the unpopulated case, asserted rather than assumed: if
                // opening a MainDatabase ever starts creating a bookkeeping table of its
                // own, "brand new" stops meaning what this test says it means and the case
                // below would silently start testing the populated path.
                self::assertSame(
                    0,
                    (int) $db->querySingle(
                        "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'",
                    ),
                    'Opening a MainDatabase must leave a new file genuinely empty.',
                );
            }
            $db->exec('PRAGMA user_version = ' . $version);

            $migrator = new SchemaMigrator(
                new \App\Core\Utils\SystemMonotonicClock(),
                $mainDatabase,
                $logger,
                new RuntimeDatabase($logger, $dir),
                new CacheSchema($logger),
                MigrationStates::temporary(),
                MigrationStates::temporaryLock(),
            );

            $pending = $migrator->isPending();
            $this->closeQuietly($db);

            return $pending;
        } finally {
            foreach (glob($dir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
    }

    private function closeQuietly(SqliteConnection $db): void
    {
        @$db->close();
    }
}
