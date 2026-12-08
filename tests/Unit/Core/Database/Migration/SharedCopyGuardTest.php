<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration;

use App\Core\Database\DatabaseFileInspector;
use App\Core\Database\Migration\RuntimeSchemaMigrator;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\Migration\SharedCopyGuard;
use App\Core\Database\SqliteConnection;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A worktree's preview on the main checkout's data root opens the shared database copy only at
 * its own schema, or to bring an older copy up with the steps its preview compared with develop.
 * A copy newer than the code, or steps that changed since the preview started, hold the start
 * before anything opens the copy, and an install, which sets no variable, is never held.
 */
final class SharedCopyGuardTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $mainPath;

    protected function setUp(): void
    {
        $this->mainPath = $this->createTemporaryDirectory('shared-copy') . '/tabularr.db';
    }

    protected function tearDown(): void
    {
        putenv(SharedCopyGuard::ENV_VAR);
        parent::tearDown();
    }

    public function testAnInstallIsNeverHeldWhateverTheCopy(): void
    {
        $this->stamp(SchemaMigrator::SCHEMA_VERSION + 1, RuntimeSchemaMigrator::SCHEMA_VERSION);

        self::assertNull($this->guard()->refusal($this->mainPath));
    }

    public function testACopyAtTheCodesSchemaIsServed(): void
    {
        putenv(SharedCopyGuard::ENV_VAR . '=steps-of-another-tree');
        $this->stamp(SchemaMigrator::SCHEMA_VERSION, RuntimeSchemaMigrator::SCHEMA_VERSION);

        self::assertNull($this->guard()->refusal($this->mainPath), 'Nothing would change the copy.');
    }

    public function testAnOlderCopyIsBroughtUpWithTheStepsThePreviewCompared(): void
    {
        putenv(SharedCopyGuard::ENV_VAR . '=' . SharedCopyGuard::fingerprint());
        $this->stamp(SchemaMigrator::SCHEMA_VERSION - 1, RuntimeSchemaMigrator::SCHEMA_VERSION - 1);

        self::assertNull($this->guard()->refusal($this->mainPath));
    }

    public function testAnOlderCopyIsHeldWhenTheStepsChangedSinceThePreviewStarted(): void
    {
        putenv(SharedCopyGuard::ENV_VAR . '=steps-before-a-merge');
        $this->stamp(SchemaMigrator::SCHEMA_VERSION - 1, RuntimeSchemaMigrator::SCHEMA_VERSION);

        $refusal = $this->guard()->refusal($this->mainPath);

        self::assertNotNull($refusal);
        self::assertStringContainsString('changed after its preview started', $refusal);
        self::assertStringContainsString(sprintf('from schema v%d and runtime schema v%d', SchemaMigrator::SCHEMA_VERSION - 1, RuntimeSchemaMigrator::SCHEMA_VERSION), $refusal);
        self::assertStringContainsString('--data-root=<folder>', $refusal);
    }

    public function testACopyNewerThanTheCodeIsHeldEvenWithTheComparedSteps(): void
    {
        putenv(SharedCopyGuard::ENV_VAR . '=' . SharedCopyGuard::fingerprint());
        foreach ([[1, 0], [0, 1]] as [$mainAhead, $runtimeAhead]) {
            @unlink($this->mainPath);
            @unlink(dirname($this->mainPath) . '/runtime.db');
            $this->stamp(SchemaMigrator::SCHEMA_VERSION + $mainAhead, RuntimeSchemaMigrator::SCHEMA_VERSION + $runtimeAhead);

            $refusal = $this->guard()->refusal($this->mainPath);

            self::assertNotNull($refusal);
            self::assertStringContainsString(sprintf(
                'is at schema v%d and runtime schema v%d, which is newer than this worktree\'s code, at schema v%d and runtime schema v%d.',
                SchemaMigrator::SCHEMA_VERSION + $mainAhead,
                RuntimeSchemaMigrator::SCHEMA_VERSION + $runtimeAhead,
                SchemaMigrator::SCHEMA_VERSION,
                RuntimeSchemaMigrator::SCHEMA_VERSION,
            ), $refusal);
        }
    }

    public function testTheCheckLeavesNoFileBesideTheCopy(): void
    {
        putenv(SharedCopyGuard::ENV_VAR . '=steps-before-a-merge');
        $this->stamp(SchemaMigrator::SCHEMA_VERSION - 1, RuntimeSchemaMigrator::SCHEMA_VERSION);
        $before = scandir(dirname($this->mainPath));

        $this->guard()->refusal($this->mainPath);

        self::assertSame($before, scandir(dirname($this->mainPath)));
    }

    /** Two step lists that differ in one step's file give two fingerprints. */
    public function testTheFingerprintNamesEveryStep(): void
    {
        $files = SharedCopyGuard::stepFiles();

        self::assertCount(count(SchemaMigrator::migrationSteps()) + count(RuntimeSchemaMigrator::migrationSteps()), $files);
        foreach ($files as $class => $file) {
            self::assertFileExists($file, $class);
        }
        self::assertSame(SharedCopyGuard::fingerprint(), SharedCopyGuard::fingerprint());
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', SharedCopyGuard::fingerprint());
    }

    public function testTheUnlandedStepsRefusalNamesEachStepByItsClass(): void
    {
        $refusal = SharedCopyGuard::unlandedStepsRefusal(
            $this->mainPath,
            ['main' => 310, 'runtime' => 106],
            ['App\\Core\\Database\\Migration\\Steps\\V311StagedSplitReviewRows'],
            'develop',
        );

        self::assertStringContainsString('has schema steps that develop does not have, or has in another form: V311StagedSplitReviewRows.', $refusal);
        self::assertStringContainsString('is at schema v310 and runtime schema v106', $refusal);
        self::assertStringContainsString('Start the preview on a private data root', $refusal);
    }

    private function guard(): SharedCopyGuard
    {
        return new SharedCopyGuard(new DatabaseFileInspector(new SpyLogger()));
    }

    private function stamp(int $main, int $runtime): void
    {
        foreach ([$this->mainPath => $main, dirname($this->mainPath) . '/runtime.db' => $runtime] as $path => $version) {
            $db = new SqliteConnection($path);
            self::assertTrue($db->exec('CREATE TABLE marker (id INTEGER PRIMARY KEY)'));
            self::assertTrue($db->exec('PRAGMA user_version = ' . $version));
            $db->close();
        }
    }
}
