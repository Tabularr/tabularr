<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use App\Core\DevDatabaseOverride;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The one thing that can point this installation at a different database than the one it
 * is configured for. And, far more importantly, the three ways it must decline to.
 *
 *  This class had no test at all until an Infection run, which is the wrong shape of gap for
 * what it does. It runs pre-container, from `Bootstrap` and `WebKernel`, and it works by
 * `putenv()`. So when it engages where it should not, nothing throws and nothing is
 * logged: the app simply opens a different `tabularr.db` and every page renders
 * against the wrong library. That is the same silent-empty-list failure the stray data
 * root produces (docs/DATA_DIRECTORY.md), reached by a different route.
 *
 * The server case is the one that matters and it is the first test below: with
 * `SCRIPTS_DEV_DB_PATH` unset, which is every deployment. This must be a no-op no
 * matter what else is in the environment.
 */
final class DevDatabaseOverrideTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string DEV_PATH_ENV = 'SCRIPTS_DEV_DB_PATH';
    private const string TARGET_ENV   = 'TABULARR_DB_PATH';

    private ?string $tempFile = null;

    protected function setUp(): void
    {
        parent::setUp();

        putenv(self::DEV_PATH_ENV);
        putenv(self::TARGET_ENV);
    }

    protected function tearDown(): void
    {
        putenv(self::DEV_PATH_ENV);
        putenv(self::TARGET_ENV);

        $this->tempFile = null;

        parent::tearDown();
    }

    /**
     * The production case. No dev path in the environment means no override, and the
     * variable this class writes must be left exactly as it found it. Unset.
     */
    public function testItDoesNothingOnAnInstallWithNoDevPathConfigured(): void
    {
        DevDatabaseOverride::apply();

        self::assertFalse(getenv(self::TARGET_ENV), 'a server has no SCRIPTS_DEV_DB_PATH, so nothing may be written');
    }

    /**
     * An explicit database path already in the environment outranks the dev override.
     * that is what makes the override safe to leave wired in. Asserted with a dev path
     * that WOULD otherwise apply, so this pins the precedence rather than the absence.
     */
    public function testAnExplicitDatabasePathIsNeverOverridden(): void
    {
        $this->tempFile = $this->existingFile();
        putenv(self::DEV_PATH_ENV . '=' . $this->tempFile);
        putenv(self::TARGET_ENV . '=/explicitly/configured/library.db');

        DevDatabaseOverride::apply();

        self::assertSame('/explicitly/configured/library.db', getenv(self::TARGET_ENV));
    }

    /**
     * A dev path naming a file that is not there is a stale setting, not an instruction.
     * Engaging on it would point the app at a path SQLite would then CREATE. An empty
     * database, and the silent-empty-library failure.
     */
    public function testADevPathThatNamesNoFileIsIgnored(): void
    {
        putenv(self::DEV_PATH_ENV . '=' . sys_get_temp_dir() . '/scripts-no-such-db-' . bin2hex(random_bytes(6)) . '.db');

        DevDatabaseOverride::apply();

        self::assertFalse(getenv(self::TARGET_ENV), 'a missing file must not become the database path');
    }

    /** And the case it exists for: a dev path that is really there is adopted. */
    public function testAnExistingDevDatabaseIsAdopted(): void
    {
        $this->tempFile = $this->existingFile();
        putenv(self::DEV_PATH_ENV . '=' . $this->tempFile);

        DevDatabaseOverride::apply();

        self::assertSame($this->tempFile, getenv(self::TARGET_ENV));
    }

    /**
     * Both reads are trimmed, and the two trims mean opposite things, which is why they
     * are asserted together. A `TABULARR_DB_PATH` of nothing but spaces is NOT a
     * configured path, so it must not block the override; a padded dev path is a real
     * path with whitespace around it, so what gets written must be the trimmed form and
     * not the padding. Dropping either trim leaves the other test above still passing.
     */
    public function testBothEnvironmentReadsAreTrimmed(): void
    {
        $this->tempFile = $this->existingFile();
        putenv(self::DEV_PATH_ENV . '=   ' . $this->tempFile . '   ');
        putenv(self::TARGET_ENV . '=   ');

        DevDatabaseOverride::apply();

        self::assertSame($this->tempFile, getenv(self::TARGET_ENV));
    }

    private function existingFile(): string
    {
        $path = $this->createTemporaryDirectory('dev-db') . '/dev-db.db';
        file_put_contents($path, '');

        return $path;
    }
}
