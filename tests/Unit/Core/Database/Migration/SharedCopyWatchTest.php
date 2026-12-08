<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration;

use App\Core\Database\DatabaseFileInspector;
use App\Core\Database\Migration\RuntimeSchemaMigrator;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\Migration\SharedCopyGuard;
use App\Core\Database\Migration\SharedCopyWatch;
use App\Core\Database\Migration\TrunkSchemaSteps;
use App\Core\Database\SqliteConnection;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A started worker asks at each request whether the shared copy moved past its code, and asks git
 * again only when the copy's schemas or the step files' times changed since the last answer.
 */
final class SharedCopyWatchTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dataRoot;

    private string $mainPath;

    private int $gitRuns = 0;

    private SharedCopyGuard $guard;

    protected function setUp(): void
    {
        $this->dataRoot = $this->createTemporaryDirectory('shared-copy-watch');
        mkdir($this->dataRoot . '/databases');
        $this->mainPath = $this->dataRoot . '/databases/tabularr.db';
        SharedCopyGuard::writeMarker($this->dataRoot, $this->createTemporaryDirectory('main'));
    }

    /** The main checkout brings the copy past this code while the worker runs, and the next request is held. */
    public function testACopyTheMainCheckoutMovedPastTheCodeIsHeldAtTheNextRequest(): void
    {
        $this->stamp(SchemaMigrator::SCHEMA_VERSION, RuntimeSchemaMigrator::SCHEMA_VERSION);
        $watch = $this->watch();

        self::assertNull($watch->refusal($this->guard));
        self::assertNull($watch->refusal($this->guard));

        $this->stamp(SchemaMigrator::SCHEMA_VERSION + 1, RuntimeSchemaMigrator::SCHEMA_VERSION);

        self::assertStringContainsString('which is newer than this worktree\'s code', (string) $watch->refusal($this->guard));
        self::assertSame(0, $this->gitRuns, 'The schemas settle both answers.');
    }

    /** An older copy is compared once, and the answer stands while nothing it rests on changes. */
    public function testAnOlderCopyIsComparedOnceWhileNothingChanges(): void
    {
        $this->stamp(SchemaMigrator::SCHEMA_VERSION - 1, RuntimeSchemaMigrator::SCHEMA_VERSION);
        $watch = $this->watch();

        $first = $watch->refusal($this->guard);
        $runs = $this->gitRuns;
        $second = $watch->refusal($this->guard);

        self::assertNotNull($first);
        self::assertGreaterThan(0, $runs);
        self::assertSame($first, $second);
        self::assertSame($runs, $this->gitRuns, 'The second request asked git nothing.');
    }

    private function watch(): SharedCopyWatch
    {
        $git = function (string $checkout, array $arguments, string $input): ?string {
            ++$this->gitRuns;

            return null;
        };
        $this->guard = new SharedCopyGuard(new DatabaseFileInspector(new SpyLogger()), new TrunkSchemaSteps($git));
        $watch = $this->guard->watch($this->dataRoot, dirname(__DIR__, 5), $this->mainPath, $this->mainPath);
        self::assertNotNull($watch, 'The suite runs from a git checkout the marker does not name.');

        return $watch;
    }

    private function stamp(int $main, int $runtime): void
    {
        foreach ([$this->mainPath => $main, dirname($this->mainPath) . '/runtime.db' => $runtime] as $path => $version) {
            $db = new SqliteConnection($path);
            self::assertTrue($db->exec('CREATE TABLE IF NOT EXISTS marker (id INTEGER PRIMARY KEY)'));
            self::assertTrue($db->exec('PRAGMA user_version = ' . $version));
            $db->close();
        }
    }
}
