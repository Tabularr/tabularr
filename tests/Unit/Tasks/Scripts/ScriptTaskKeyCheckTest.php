<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Scripts;

use App\Core\Utils\ResultHandler;
use App\Tasks\Contracts\Task;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Scripts\ScriptTaskKeyCheck;
use App\Tasks\User\Find\FindTracksLongerThanVideo;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Tasks\UsesScriptTaskDatabase;

/**
 * A script's key and command line name are refused when a built-in task, a retired key or
 * another file of the tasks folder already has them, each with the task it belongs to.
 */
final class ScriptTaskKeyCheckTest extends TestCase
{
    use UsesScriptTaskDatabase;

    protected function setUp(): void
    {
        $this->openScriptTaskDatabase();
    }

    protected function tearDown(): void
    {
        $this->closeScriptTaskDatabase();
    }

    /** @param array<string, string> $retired */
    private function check(array $retired = []): ScriptTaskKeyCheck
    {
        return new ScriptTaskKeyCheck(new TaskRegistry($this->scriptCatalog()), $this->scripts, new ResultHandler($this->scriptLogger), $retired);
    }

    private static function task(string $key, string $label = 'Find Sample Files'): Task
    {
        return new Task(key: $key, label: $label, writesFiles: false, category: 'find');
    }

    public function testAFreshKeyAndNamePass(): void
    {
        self::assertNull($this->check()->problem('FindSampleFiles.php', self::task('5d117bce')));
    }

    public function testABuiltInTasksKeyIsRefused(): void
    {
        $key = TaskKeys::of(FindTracksLongerThanVideo::class);

        self::assertSame(
            'has the key "' . $key . '", which the built-in task Find Tracks Longer Than Video holds',
            $this->check()->problem('FindSampleFiles.php', self::task($key)),
        );
    }

    public function testABuiltInTasksNameIsRefused(): void
    {
        self::assertSame(
            'has the label "Find Tracks Longer Than Video", and the built-in task Find Tracks Longer Than Video already goes by find-tracks-longer-than-video on the command line',
            $this->check()->problem('FindSampleFiles.php', self::task('5d117bce', 'Find Tracks Longer Than Video')),
        );
    }

    public function testARetiredKeyIsRefusedWithTheTaskItCameFrom(): void
    {
        self::assertSame(
            'has the key "5d117bce", which was retired from the task old-sample-finder',
            $this->check(['5d117bce' => 'old-sample-finder'])->problem('FindSampleFiles.php', self::task('5d117bce')),
        );
    }

    public function testAKeyAnotherFileHoldsIsRefusedWhateverItsState(): void
    {
        $this->recordScript('FindOther.php', '5d117bce', 'Find Other Files');

        self::assertSame(
            'has the key "5d117bce", which FindOther.php holds',
            $this->check()->problem('FindSampleFiles.php', self::task('5d117bce')),
        );
    }

    public function testANameAnotherFileDeclaredIsRefused(): void
    {
        $this->recordScript('FindOther.php', '6e228cdf', 'Find Sample Files');

        self::assertSame(
            'has the label "Find Sample Files", and the task in FindOther.php already goes by find-sample-files on the command line',
            $this->check()->problem('FindSampleFiles.php', self::task('5d117bce')),
        );
    }

    public function testTheFilesOwnRowNeverRefusesIt(): void
    {
        $this->recordScript('FindSampleFiles.php', '5d117bce', 'Find Sample Files');
        $this->switchOnScript('FindSampleFiles.php');

        self::assertNull($this->check()->problem('FindSampleFiles.php', self::task('5d117bce')));
    }

    /** The shipped list holds every key the lock retired, so the probe refuses them on an install with no `tools/`. */
    public function testTheShippedRetiredKeysAreTheDefault(): void
    {
        $default = new \ReflectionParameter([ScriptTaskKeyCheck::class, '__construct'], 'retiredKeys');

        self::assertSame(TaskRegistry::RETIRED_KEYS, $default->getDefaultValue());
    }
}
