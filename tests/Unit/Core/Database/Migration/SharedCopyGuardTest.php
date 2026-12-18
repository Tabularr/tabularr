<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration;

use App\Core\Database\DatabaseFileInspector;
use App\Core\Database\Migration\RuntimeSchemaMigrator;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\Migration\SharedCopyGuard;
use App\Core\Database\Migration\TrunkSchemaSteps;
use App\Core\Database\SqliteConnection;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The main checkout's data root names the checkout whose code owns its database copy, and code
 * from any other git checkout opens that copy only at its own schema, or to bring an older copy up
 * with steps the trunk has. A copy newer than the code, a step the trunk lacks, and another
 * database at another schema hold the start before anything opens the copy. A root without the
 * marker, and a program folder that is not a git checkout, are never held.
 */
final class SharedCopyGuardTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dataRoot;

    private string $mainPath;

    private string $worktree;

    /** @var list<list<string>> The git commands the guard ran. */
    private array $gitCalls = [];

    protected function setUp(): void
    {
        $this->dataRoot = $this->createTemporaryDirectory('shared-copy');
        mkdir($this->dataRoot . '/databases');
        $this->mainPath = $this->dataRoot . '/databases/tabularr.db';
        $this->worktree = $this->createTemporaryDirectory('worktree');
        file_put_contents($this->worktree . '/.git', "gitdir: elsewhere\n");
    }

    public function testARootWithoutTheMarkerIsNeverHeldWhateverTheCopy(): void
    {
        $this->stamp(SchemaMigrator::SCHEMA_VERSION + 1, RuntimeSchemaMigrator::SCHEMA_VERSION);

        self::assertNull(SharedCopyGuard::referenceCheckout($this->dataRoot, $this->mainPath));
        self::assertNull($this->guard()->refusal($this->dataRoot, $this->worktree, $this->mainPath, $this->mainPath));
        self::assertNull($this->guard()->watch($this->dataRoot, $this->worktree, $this->mainPath, $this->mainPath));
    }

    public function testTheMarkerNamesTheReferenceCheckoutWithForwardSlashes(): void
    {
        self::assertTrue(SharedCopyGuard::writeMarker($this->dataRoot, 'C:\\Work\\tabularr'));

        self::assertSame('C:/Work/tabularr', SharedCopyGuard::markerIn($this->dataRoot));
        self::assertFileExists($this->dataRoot . '/' . SharedCopyGuard::MARKER_FILE_NAME);
    }

    public function testAMarkerThatNamesNoCheckoutHoldsNothing(): void
    {
        file_put_contents($this->dataRoot . '/' . SharedCopyGuard::MARKER_FILE_NAME, '{"reference_checkout": ""}');

        self::assertNull(SharedCopyGuard::markerIn($this->dataRoot));
        self::assertFalse(SharedCopyGuard::holds($this->dataRoot, $this->worktree, $this->mainPath));
    }

    /** The checkout the marker names, and a program folder that is not a git checkout, are never held. */
    public function testOnlyAnotherGitCheckoutIsHeld(): void
    {
        $main = $this->createTemporaryDirectory('main');
        $installed = $this->createTemporaryDirectory('installed');
        SharedCopyGuard::writeMarker($this->dataRoot, $main);

        self::assertTrue(SharedCopyGuard::holds($this->dataRoot, $this->worktree, $this->mainPath));
        self::assertFalse(SharedCopyGuard::holds($this->dataRoot, $main, $this->mainPath));
        self::assertFalse(SharedCopyGuard::holds($this->dataRoot, $installed, $this->mainPath));
    }

    /**
     * 726-REVIEW-STAGED-SECOND-ROUND 2: a data root with no marker of its own whose config.json
     * names the shared copy's folder in `db_dir` is held, because the marker in the folder of the
     * database a start opens holds every root that names that folder.
     */
    public function testARootWithoutAMarkerIsHeldWhenTheFolderOfItsDatabaseHasOne(): void
    {
        $sharedFolder = $this->createTemporaryDirectory('shared-databases');
        $copy = $sharedFolder . '/tabularr.db';
        $main = $this->createTemporaryDirectory('main');
        self::assertTrue(SharedCopyGuard::writeMarker($sharedFolder, $main));
        $this->stamp(SchemaMigrator::SCHEMA_VERSION + 1, RuntimeSchemaMigrator::SCHEMA_VERSION, $copy);

        self::assertNull(SharedCopyGuard::markerIn($this->dataRoot), 'The data root carries no marker of its own.');
        self::assertSame(str_replace('\\', '/', $main), SharedCopyGuard::referenceCheckout($this->dataRoot, $copy));
        self::assertTrue(SharedCopyGuard::holds($this->dataRoot, $this->worktree, $copy));
        self::assertFalse(SharedCopyGuard::holds($this->dataRoot, $main, $copy), 'The checkout the marker names is not held.');
        self::assertStringContainsString('which is newer than this worktree\'s code', (string) $this->guard()->refusal($this->dataRoot, $this->worktree, $copy, $copy));
        self::assertNotNull($this->guard()->watch($this->dataRoot, $this->worktree, $copy, $copy));
    }

    /**
     * A root whose own database is elsewhere, with `TABULARR_DB_PATH` at the shared copy, opens the
     * copy itself, so the copy's rule holds it, not the rule for another database.
     */
    public function testTheSharedCopyNamedByTheDatabasePathOfAnotherRootIsHeldAsTheCopy(): void
    {
        $sharedFolder = $this->createTemporaryDirectory('shared-databases');
        $copy = $sharedFolder . '/tabularr.db';
        $this->worktree = dirname(__DIR__, 5);
        SharedCopyGuard::writeMarker($sharedFolder, $this->createTemporaryDirectory('main'));
        $this->stamp(SchemaMigrator::SCHEMA_VERSION - 1, RuntimeSchemaMigrator::SCHEMA_VERSION, $copy);
        $lastStep = array_key_last(SharedCopyGuard::stepFiles());
        self::assertNotNull($lastStep);

        $refusal = $this->guard(lacking: [$lastStep])->refusal($this->dataRoot, $this->worktree, $copy, $this->mainPath);

        self::assertNotNull($refusal);
        self::assertStringContainsString('has schema steps that develop does not have', $refusal);
    }

    public function testACopyAtTheCodesSchemaIsServedWithoutAskingGit(): void
    {
        $this->markAnotherCheckout();
        $this->stamp(SchemaMigrator::SCHEMA_VERSION, RuntimeSchemaMigrator::SCHEMA_VERSION);

        self::assertNull($this->guard()->refusal($this->dataRoot, $this->worktree, $this->mainPath, $this->mainPath), 'Nothing would change the copy.');
        self::assertSame([], $this->gitCalls);
    }

    public function testAnOlderCopyIsBroughtUpWhenTheTrunkHasEveryStep(): void
    {
        $this->markAnotherCheckout();
        $this->stamp(SchemaMigrator::SCHEMA_VERSION - 1, RuntimeSchemaMigrator::SCHEMA_VERSION - 1);

        self::assertNull($this->guard(lacking: [])->refusal($this->dataRoot, $this->worktree, $this->mainPath, $this->mainPath));
        self::assertSame(['rev-parse', 'ls-tree', 'hash-object'], array_map(static fn(array $call): string => $call[0], $this->gitCalls));
    }

    public function testAnOlderCopyIsHeldWhenTheTrunkLacksAStep(): void
    {
        $this->markAnotherCheckout();
        $this->stamp(SchemaMigrator::SCHEMA_VERSION - 1, RuntimeSchemaMigrator::SCHEMA_VERSION);
        $lastStep = array_key_last(SharedCopyGuard::stepFiles());
        self::assertNotNull($lastStep);

        $refusal = $this->guard(lacking: [$lastStep])->refusal($this->dataRoot, $this->worktree, $this->mainPath, $this->mainPath);

        self::assertNotNull($refusal);
        self::assertStringContainsString('has schema steps that develop does not have, or has in another form: ' . substr((string) strrchr('\\' . $lastStep, '\\'), 1) . '.', $refusal);
        self::assertStringContainsString(sprintf('is at schema v%d and runtime schema v%d', SchemaMigrator::SCHEMA_VERSION - 1, RuntimeSchemaMigrator::SCHEMA_VERSION), $refusal);
        self::assertStringContainsString('--data-root=<folder>', $refusal);
        self::assertStringContainsString('TABULARR_DATA_DIR set to that folder for a script', $refusal);
    }

    public function testAnOlderCopyIsHeldWhenGitCannotCompare(): void
    {
        $this->markAnotherCheckout();
        $this->stamp(SchemaMigrator::SCHEMA_VERSION - 1, RuntimeSchemaMigrator::SCHEMA_VERSION);
        $guard = new SharedCopyGuard(new DatabaseFileInspector(new SpyLogger()), new TrunkSchemaSteps(static fn(): ?string => null));

        $refusal = $guard->refusal($this->dataRoot, $this->worktree, $this->mainPath, $this->mainPath);

        self::assertNotNull($refusal);
        self::assertStringContainsString('This repository has no develop or master branch', $refusal);
    }

    public function testACopyNewerThanTheCodeIsHeldWithoutAskingGit(): void
    {
        $this->markAnotherCheckout();
        foreach ([[1, 0], [0, 1]] as [$mainAhead, $runtimeAhead]) {
            @unlink($this->mainPath);
            @unlink(dirname($this->mainPath) . '/runtime.db');
            $this->stamp(SchemaMigrator::SCHEMA_VERSION + $mainAhead, RuntimeSchemaMigrator::SCHEMA_VERSION + $runtimeAhead);

            $refusal = $this->guard(lacking: [])->refusal($this->dataRoot, $this->worktree, $this->mainPath, $this->mainPath);

            self::assertNotNull($refusal);
            self::assertStringContainsString(sprintf(
                'is at schema v%d and runtime schema v%d, which is newer than this worktree\'s code, at schema v%d and runtime schema v%d.',
                SchemaMigrator::SCHEMA_VERSION + $mainAhead,
                RuntimeSchemaMigrator::SCHEMA_VERSION + $runtimeAhead,
                SchemaMigrator::SCHEMA_VERSION,
                RuntimeSchemaMigrator::SCHEMA_VERSION,
            ), $refusal);
        }
        self::assertSame([], $this->gitCalls);
    }

    /**
     * `TABULARR_DB_PATH` at another database at another schema on the shared root is refused,
     * because its update would write its backup there and prune there by the rows it holds.
     */
    public function testAnotherDatabaseAtAnotherSchemaIsHeld(): void
    {
        $this->markAnotherCheckout();
        $this->stamp(SchemaMigrator::SCHEMA_VERSION - 1, RuntimeSchemaMigrator::SCHEMA_VERSION);

        $refusal = $this->guard(lacking: [])->refusal($this->dataRoot, $this->worktree, $this->mainPath, $this->dataRoot . '/other/tabularr.db');

        self::assertNotNull($refusal);
        self::assertStringContainsString('TABULARR_DB_PATH names ', $refusal);
        self::assertStringContainsString('which is not the database copy of the main checkout\'s data root', $refusal);
        self::assertSame([], $this->gitCalls);
    }

    public function testTheCheckLeavesNoFileBesideTheCopy(): void
    {
        $this->markAnotherCheckout();
        $this->stamp(SchemaMigrator::SCHEMA_VERSION - 1, RuntimeSchemaMigrator::SCHEMA_VERSION);
        $before = scandir(dirname($this->mainPath));

        $this->guard(lacking: ['Elsewhere'])->refusal($this->dataRoot, $this->worktree, $this->mainPath, $this->mainPath);

        self::assertSame($before, scandir(dirname($this->mainPath)));
    }

    public function testEveryStepIsNamedWithItsFile(): void
    {
        $files = SharedCopyGuard::stepFiles();
        // One class can serve several retired steps, such as RetiredTemplateCopyStep, and its one
        // file is compared once, so the list holds each class of a step once.
        $classes = array_unique(array_map(
            static fn(object $step): string => $step::class,
            [...SchemaMigrator::migrationSteps(), ...RuntimeSchemaMigrator::migrationSteps()],
        ));

        self::assertCount(count($classes), $files);
        foreach ($files as $class => $file) {
            self::assertFileExists($file, $class);
        }
    }

    /**
     * A guard whose git says develop exists and holds every step but `$lacking`, or a guard whose
     * git is never expected to run when `$lacking` is null.
     *
     * @param list<string>|null $lacking
     */
    private function guard(?array $lacking = null): SharedCopyGuard
    {
        /** @param list<string> $arguments */
        $git = function (string $checkout, array $arguments, string $input) use ($lacking): string {
            $this->gitCalls[] = array_values(array_filter($arguments, 'is_string'));
            if ($lacking === null) {
                self::fail('Git was asked although the schemas settle the answer.');
            }

            return match ($arguments[0]) {
                'rev-parse' => "abc\n",
                'ls-tree' => $this->listing($lacking),
                default => implode("\n", array_map(static fn(string $path): string => sha1($path), array_filter(explode("\n", $input)))) . "\n",
            };
        };

        return new SharedCopyGuard(new DatabaseFileInspector(new SpyLogger()), new TrunkSchemaSteps($git));
    }

    /**
     * A `git ls-tree` listing that holds every step file of this code with the blob the fake
     * `hash-object` gives it, except the steps in `$lacking`.
     *
     * @param list<string> $lacking
     */
    private function listing(array $lacking): string
    {
        $root = dirname(__DIR__, 5);
        $lines = '';
        foreach (SharedCopyGuard::stepFiles() as $class => $file) {
            $path = (string) TrunkSchemaSteps::relativeTo($root, $file, true);
            if (!in_array($class, $lacking, true)) {
                $lines .= '100644 blob ' . sha1($path) . "\t" . $path . "\n";
            }
        }

        return $lines;
    }

    /** Points the guard's checkout at this test's code, which the marker does not name. */
    private function markAnotherCheckout(): void
    {
        $this->worktree = dirname(__DIR__, 5);
        self::assertFileExists($this->worktree . '/.git', 'The suite runs from a git checkout.');
        SharedCopyGuard::writeMarker($this->dataRoot, $this->createTemporaryDirectory('main'));
    }

    private function stamp(int $main, int $runtime, ?string $mainPath = null): void
    {
        $mainPath ??= $this->mainPath;
        foreach ([$mainPath => $main, dirname($mainPath) . '/runtime.db' => $runtime] as $path => $version) {
            $db = new SqliteConnection($path);
            self::assertTrue($db->exec('CREATE TABLE marker (id INTEGER PRIMARY KEY)'));
            self::assertTrue($db->exec('PRAGMA user_version = ' . $version));
            $db->close();
        }
    }
}
