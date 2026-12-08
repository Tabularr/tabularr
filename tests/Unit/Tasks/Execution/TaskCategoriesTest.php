<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Tasks\Execution\TaskCategories;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Scripts\ScriptTaskInspector;
use App\Tasks\User\Manage\AddReleaseGroupTags;
use App\Tasks\User\Manage\AddStreamingServiceTags;
use App\Tasks\User\Manage\AddToMediaManager;
use App\Tasks\User\Manage\AskConnectionsToRescan;
use App\Tasks\User\Manage\JoinVideoParts;
use App\Tasks\User\Manage\SplitMultiEpisodeFile;
use App\Tasks\User\Manage\UpdateMediaManagerFileLanguages;
use App\Tasks\User\Metadata\LockMetadataInPlex;
use App\Tasks\User\Metadata\UnlockMetadataInPlex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

/**
 * The Connections category holds the tasks whose effect lands in another app, so Manage holds only
 * the tasks that work on files, and every list of categories shows Connections right after Manage.
 *
 * The five classes stay in the Manage folder, because a moved class file would stay behind on
 * every upgraded install, and the category a task declares is what the picker, the dialogs, the
 * API, and the website read.
 */
final class TaskCategoriesTest extends TestCase
{
    /** @return iterable<string, array{class-string, string}> */
    public static function categoryOfEachTask(): iterable
    {
        yield 'Add Release Group Tags' => [AddReleaseGroupTags::class, 'connections'];
        yield 'Add Streaming Service Tags' => [AddStreamingServiceTags::class, 'connections'];
        yield 'Add Titles Back to Media Manager' => [AddToMediaManager::class, 'connections'];
        yield 'Ask Connections to Rescan' => [AskConnectionsToRescan::class, 'connections'];
        yield 'Set Audio Languages in Media Manager' => [UpdateMediaManagerFileLanguages::class, 'connections'];
        yield 'Join Video Parts' => [JoinVideoParts::class, 'manage'];
        yield 'Split Multi-Episode Files' => [SplitMultiEpisodeFile::class, 'manage'];
        yield 'Lock Titles and Summaries in Media Servers' => [LockMetadataInPlex::class, 'metadata'];
        yield 'Unlock Titles and Summaries in Media Servers' => [UnlockMetadataInPlex::class, 'metadata'];
    }

    /** @param class-string $class */
    #[Test]
    #[DataProvider('categoryOfEachTask')]
    public function eachTaskSitsInItsCategory(string $class, string $category): void
    {
        $definition = (new TaskRegistry())->get(TaskKeys::of($class));

        self::assertNotNull($definition);
        self::assertSame($category, $definition->getCategory());
    }

    #[Test]
    public function connectionsComesRightAfterManage(): void
    {
        $order = TaskCategories::ORDER;
        $manage = array_search('manage', $order, true);

        self::assertIsInt($manage);
        self::assertSame('connections', $order[$manage + 1]);
    }

    #[Test]
    public function everyCategoryABuiltInTaskDeclaresHasItsPlace(): void
    {
        $declared = [];
        foreach ((new TaskRegistry())->all() as $definition) {
            $declared[$definition->getCategory()] = true;
        }

        self::assertSame([], array_values(array_diff(array_keys($declared), TaskCategories::ORDER)));
    }

    #[Test]
    public function categoriesSortInTheirOrderAndAnUnknownOneLast(): void
    {
        $categories = ['subtitles', 'zebra', 'connections', 'metadata', 'manage', 'audio'];
        usort($categories, TaskCategories::compare(...));

        self::assertSame(['audio', 'manage', 'connections', 'metadata', 'subtitles', 'zebra'], $categories);
    }

    #[Test]
    public function aScriptTaskMayDeclareConnections(): void
    {
        self::assertContains('connections', ScriptTaskInspector::CATEGORIES);
    }
}
