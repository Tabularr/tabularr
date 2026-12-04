<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Cleanup;

use App\Core\Process\RuntimeProcessContext;
use App\Library\Cleanup\TrashFolder;
use App\Library\Restore\BackupCopyRestorer;
use App\Library\Restore\FileRestoreService;
use App\Tasks\Execution\Support\WebhookUpgradeCleanup;
use App\Tasks\System\FileVersionRestorer;
use App\Tasks\User\Manage\SplitMultiEpisodeFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TrashFolderTest extends TestCase
{
    public function testAClassNameKeepsOnlyItsShortName(): void
    {
        self::assertSame('SplitMultiEpisodeFile', TrashFolder::of(SplitMultiEpisodeFile::class)->name);
        self::assertSame('StagedFiles', TrashFolder::of('StagedFiles')->name);
    }

    public function testTheRunsFolderIsEmptyOutsideABatchRunAndSoUnusable(): void
    {
        $context = new RuntimeProcessContext();
        self::assertFalse(TrashFolder::ofTheRun()->inRun($context)->isUsable());

        $context->setMainProcessName('MoveToTrash');
        self::assertSame('MoveToTrash', TrashFolder::ofTheRun()->inRun($context)->name);
        self::assertTrue(TrashFolder::ofTheRun()->inRun($context)->isUsable());
        self::assertSame('SplitMultiEpisodeFile', TrashFolder::of('SplitMultiEpisodeFile')->inRun($context)->name, 'A named folder keeps its name in a run.');
    }

    /** @return iterable<string, array{string, bool}> */
    public static function names(): iterable
    {
        yield 'a task class' => ['FileRestoreSystemTask', true];
        yield 'a hyphenated name' => ['staged-files', true];
        yield 'empty' => ['', false];
        yield 'a parent folder' => ['..', false];
        yield 'a nested path' => ['a/b', false];
        yield 'a space' => ['Split Multi', false];
    }

    #[DataProvider('names')]
    public function testOnlyAPlainNameIsUsable(string $name, bool $usable): void
    {
        self::assertSame($usable, TrashFolder::of($name)->isUsable());
    }

    /**
     * Every entry point that moves a file to the trash outside a batch run takes the folder of
     * the task it acts for as a required argument, so none of them can fall back on the run's
     * empty name and be refused, as each of them was put at the top of the trash before.
     *
     * @return iterable<string, array{class-string, string}>
     */
    public static function entryPoints(): iterable
    {
        yield 'Restore File Version' => [FileVersionRestorer::class, 'restore'];
        yield 'the file version restore' => [FileRestoreService::class, 'restore'];
        yield 'the backup copy restore' => [BackupCopyRestorer::class, 'restore'];
        yield 'Clean Up After Media Manager Upgrades' => [WebhookUpgradeCleanup::class, 'clean'];
    }

    /** @param class-string $class */
    #[DataProvider('entryPoints')]
    public function testAnEntryPointOutsideABatchRunRequiresATaskFolder(string $class, string $method): void
    {
        $required = array_filter(
            (new \ReflectionMethod($class, $method))->getParameters(),
            static fn(\ReflectionParameter $p): bool => !$p->isOptional() && (string) $p->getType() === TrashFolder::class,
        );

        self::assertNotSame([], $required, $class . '::' . $method . ' moves files to the trash without a required TrashFolder.');
    }
}
