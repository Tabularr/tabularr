<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Processors;

use App\Core\Files\PathAnswer;
use App\Library\Cleanup\TrashLocations;
use App\Library\Cleanup\TrashRootJudgment;
use App\Library\Rename\OwedRenameNote;
use App\Tasks\Batch\Processors\StoppedRenameFolders;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A file of a stopped rename whose folder is away with its disk waits, with the reason a person reads,
 * and one whose folder is gone for good does not.
 */
final class StoppedRenameFoldersTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @return iterable<string, array{array<string, string>, bool, ?string}> The state of each folder, whether the second holds one of the files, and why they wait. */
    public static function states(): iterable
    {
        $present = TrashRootJudgment::PRESENT;
        $elsewhere = TrashRootJudgment::ELSEWHERE;
        $gone = TrashRootJudgment::GONE;
        $offline = TrashRootJudgment::OFFLINE;
        yield 'both are there' => [['one' => $present, 'two' => $present], false, null];
        yield 'one is gone for good' => [['one' => $present, 'two' => $gone], false, null];
        yield 'one is removed beside one that is there' => [['one' => $present, 'two' => $offline], false, null];
        yield 'both are away' => [['one' => $offline, 'two' => $offline], false, 'is not there now'];
        yield 'both are gone for good' => [['one' => $gone, 'two' => $gone], false, null];
        yield 'an empty place of a share' => [['one' => $present, 'two' => $elsewhere], false, 'is on another disk than before and holds none of the files'];
        yield 'a library on a new disk' => [['one' => $present, 'two' => $elsewhere], true, null];
        yield 'one does not answer' => [['one' => $present, 'two' => 'silent'], false, 'does not answer'];
    }

    /** @param array<string, string> $states */
    #[DataProvider('states')]
    public function testOnlyAFolderThatIsAwayMakesTheFilesWait(array $states, bool $holdsAFile, ?string $why): void
    {
        $root = $this->createTemporaryDirectory('stopped-folders');
        $file = $root . '/two/S01E01.mkv';
        if ($holdsAFile) {
            mkdir($root . '/two');
            touch($file);
        }
        $locations = self::createStub(TrashLocations::class);
        $locations->method('answerOf')->willReturnCallback(static fn(string $folder): PathAnswer => $states[basename($folder)] === 'silent' ? PathAnswer::Silent : PathAnswer::Answered);
        $locations->method('stateOfFolder')->willReturnCallback(static fn(string $folder): string => $states[basename($folder)]);

        $answer = (new StoppedRenameFolders($locations))->whyAway([$root . '/one', $root . '/two'], new OwedRenameNote(), [$file]);

        $why === null ? self::assertNull($answer) : self::assertStringContainsString($why, (string) $answer);
    }
}
