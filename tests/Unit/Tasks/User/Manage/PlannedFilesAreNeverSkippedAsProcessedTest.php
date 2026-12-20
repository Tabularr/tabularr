<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Manage;

use App\Tasks\Contracts\Task;
use App\Tasks\User\Manage\CopyFiles;
use App\Tasks\User\Manage\ImportFiles;
use App\Tasks\User\Manage\MoveFiles;
use App\Tasks\User\Manage\RenameFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A run of these tasks names each file and where it goes, so a file an earlier run moved, copied,
 * imported, or renamed is done again. Skip Processed Files would leave it out, because it counts a
 * file this task already processed, and copying a folder to a second place then copied nothing.
 */
final class PlannedFilesAreNeverSkippedAsProcessedTest extends TestCase
{
    /** @return iterable<string, array{class-string}> */
    public static function plannedTasks(): iterable
    {
        yield 'Copy Files' => [CopyFiles::class];
        yield 'Import Files' => [ImportFiles::class];
        yield 'Move Files' => [MoveFiles::class];
        yield 'Rename Files' => [RenameFiles::class];
    }

    /** @param class-string $task */
    #[DataProvider('plannedTasks')]
    public function testItsDefaultsTakeAProcessedFileAgain(string $task): void
    {
        $attribute = (new \ReflectionClass($task))->getAttributes(Task::class)[0]->newInstance();

        self::assertFalse($attribute->defaults['skip_processed'] ?? null);
    }
}
