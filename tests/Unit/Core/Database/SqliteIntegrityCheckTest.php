<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteIntegrityCheck;
use App\Core\Database\SqliteRunnerFactory;
use PHPUnit\Framework\TestCase;
use Tests\Support\Database\DatabaseFileFixtures;
use Tests\Support\Logging\FaultRunningLogger;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * `quick_check` as Optimize Databases and a new backup run it, on a file opened by itself.
 */
final class SqliteIntegrityCheckTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('integrity');
    }

    public function testASoundFilePasses(): void
    {
        $path = DatabaseFileFixtures::usable($this->dir . '/sound.db');

        $result = $this->check()->checkFile($path);

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    public function testADamagedPageIsAFindingWithSqlitesLinesAndNoHeader(): void
    {
        $path = DatabaseFileFixtures::dataDamaged($this->dir . '/damaged.db');

        $found = $this->check()->findDamageInFile($path);

        self::assertTrue($found->isSuccess(), $found->getMessage());
        $problems = $found->getValue();
        self::assertNotSame([], $problems);
        self::assertStringContainsString('btreeInitPage() returns error code 11', $problems[0]);
        foreach ($problems as $line) {
            self::assertStringStartsNotWith('***', $line);
        }
    }

    public function testCheckFileFailsOnADamagedPage(): void
    {
        $path = DatabaseFileFixtures::dataDamaged($this->dir . '/damaged.db');

        $result = $this->check()->checkFile($path);

        self::assertTrue($result->isDatabaseFailure());
        self::assertStringStartsWith('The integrity check found damage in the main database: ', $result->getMessage());
    }

    public function testAFileThatIsNotADatabaseIsAFinding(): void
    {
        $path = DatabaseFileFixtures::garbage($this->dir . '/garbage.db');

        $found = $this->check()->findDamageInFile($path);

        self::assertTrue($found->isSuccess(), $found->getMessage());
        self::assertSame(['file is not a database'], $found->getValue());
        self::assertTrue($this->check()->checkFile($path)->isDatabaseFailure());
    }

    /** A sound file another connection holds cannot be checked, and that is not a finding of damage. */
    public function testALockedSoundFileCannotBeCheckedAndIsNoFinding(): void
    {
        $path = DatabaseFileFixtures::usable($this->dir . '/locked.db');
        $holder = new SqliteConnection($path);
        $holder->exec('PRAGMA locking_mode=EXCLUSIVE');
        $holder->exec('BEGIN EXCLUSIVE');
        $holder->exec("INSERT INTO t(v) VALUES ('held')");

        $found = $this->check()->findDamageInFile($path);
        $holder->exec('ROLLBACK');
        $holder->close();

        self::assertTrue($found->isDatabaseFailure());
        self::assertStringContainsString('could not run', $found->getMessage());
    }

    /**
     * A damaged leaf page that SQLite cannot read past stops the check as malformed. The file
     * is the only one on the check's connection, so the answer is its damage, even when the
     * logger runs a statement on another connection between the failure and its reading, as a
     * worker's Events channel does.
     */
    public function testALeafPageThatStopsTheCheckIsThatFilesFinding(): void
    {
        $path = DatabaseFileFixtures::leafDamaged($this->dir . '/leaf.db');
        $other = new SqliteConnection(DatabaseFileFixtures::usable($this->dir . '/other.db'));
        $logger = new FaultRunningLogger(static function () use ($other): void {
            $other->querySingle('SELECT 1');
        });

        $found = (new SqliteIntegrityCheck(new SqliteRunnerFactory(), $logger))->findDamageInFile($path);
        $other->close();

        self::assertTrue($found->isSuccess(), $found->getMessage());
        self::assertSame(['database disk image is malformed'], $found->getValue());
    }

    private function check(): SqliteIntegrityCheck
    {
        return new SqliteIntegrityCheck(new SqliteRunnerFactory(), new SpyLogger());
    }
}
