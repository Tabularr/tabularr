<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution\Models;

use App\Tasks\Execution\Models\MasterOptions;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Convert\ConvertToMkv;
use App\Tasks\User\Manage\CopyFiles;
use App\Tasks\User\Manage\DeleteTitle;
use App\Tasks\User\Manage\MoveToTrash;
use App\Tasks\User\Rename\RenameFilesInMediaManager;
use App\Tasks\User\Rename\RenameTemporaryEpisodeNames;
use App\Tasks\User\Rename\SyncTitleFolderName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

/**
 * The Run Task panel must not offer a push option the run cannot act on.
 *
 * `ask_connections_to_rescan` asks the connections that cover a change to rescan it. A checked box that
 * reaches a task which never marks a file `needsUpdate` is worse than a
 * merely useless control: the user checked it, reasonably believes they asked for
 * something, and nothing happens. With no way to tell that from a working push that
 * found no mapped server.
 *
 * These walk the REAL {@see TaskRegistry}, not a fixture, so a task added or edited later
 * is covered without anyone remembering to extend a list here.
 */
final class OutboundPushOptionVisibilityTest extends TestCase
{
    /** @return array<string, TaskDefinition> */
    private function definitions(): array
    {
        return (new TaskRegistry())->all();
    }

    private function definition(string $taskKey): TaskDefinition
    {
        $definitions = $this->definitions();
        self::assertArrayHasKey($taskKey, $definitions, 'Unknown task key: ' . $taskKey);

        return $definitions[$taskKey];
    }

    /**
     * The four tasks whose own work is the media manager's still ask the media servers, so they
     * offer the request to the connections and never the rename: for Delete Title the title is
     * gone, and for the three rename tasks the run is the rename.
     */
    #[DataProvider('tasksThatTellTheMediaManagerThemselves')]
    public function testATaskThatTellsTheMediaManagerItselfOffersTheRequestWithoutTheRename(string $taskKey): void
    {
        $definition = $this->definition($taskKey);

        self::assertTrue(
            $definition->hasMasterOptions(),
            $taskKey . ' is expected to show the master section; if that changed, this test needs rethinking',
        );
        $keys = array_column(MasterOptions::schemaFor($definition->getHiddenMasterOptions()), 'key');
        self::assertContains('ask_connections_to_rescan', $keys);
        self::assertNotContains('rename_in_media_manager', $keys, $taskKey . ' still renders the rename');
    }

    /** @return array<string, array{string}> */
    public static function tasksThatTellTheMediaManagerThemselves(): array
    {
        return [
            TaskKeys::of(DeleteTitle::class) => [TaskKeys::of(DeleteTitle::class)],
            TaskKeys::of(SyncTitleFolderName::class) => [TaskKeys::of(SyncTitleFolderName::class)],
            TaskKeys::of(RenameTemporaryEpisodeNames::class) => [TaskKeys::of(RenameTemporaryEpisodeNames::class)],
            TaskKeys::of(RenameFilesInMediaManager::class) => [TaskKeys::of(RenameFilesInMediaManager::class)],
        ];
    }

    /**
     * A task that never mutates a file can never broadcast, so no push option is
     * offered on its panel.
     *
     * The keys only ever reach a server through
     * {@see \App\Tasks\Batch\Processors\GroupCompletionTracker}, which fires on a title
     * group whose files were marked `needsUpdate`. And a Find/report task marks none. The
     * hide is derived in {@see TaskDefinition::getHiddenMasterOptions()} rather than
     * written into 28 attributes, so this walks the registry to prove the derivation
     * actually covers them.
     */
    public function testNoMutatingLessTaskWithTheMasterSectionOffersThePushOption(): void
    {
        $checked = [];

        foreach ($this->definitions() as $taskKey => $definition) {
            if ($definition->mutatesFiles() || !$definition->hasMasterOptions()) {
                continue;
            }

            $keys = array_column(MasterOptions::schemaFor($definition->getHiddenMasterOptions()), 'key');
            self::assertNotContains('ask_connections_to_rescan', $keys, $taskKey . ' offers ask_connections_to_rescan but cannot broadcast');
            $checked[] = $taskKey;
        }

        self::assertNotEmpty(
            $checked,
            'No non-mutating task with the master section was found — the assertions above ran against nothing.',
        );
    }

    /**
     * THE PREDICATE'S ONE DANGEROUS NEIGHBOR, pinned so it cannot drift.
     *
     * `CopyFiles` declares `mutatesFiles: false` and genuinely DOES broadcast, which looks
     * like a counter-example to the rule above. It is not, because it declares
     * `sharedOptions: false`. The master section never renders for it, so a hidden list
     * cannot reach it. And it takes both flags off its validated plan (the copy dialog's
     * own checkboxes) rather than from the run.
     *
     * If someone ever switches its master section on, this fails and the derivation in
     * {@see TaskDefinition::getHiddenMasterOptions()} has to be reconsidered before it
     * starts hiding a control that task really needs.
     */
    public function testCopyFilesIsExcludedByHavingNoMasterSectionRatherThanByLuck(): void
    {
        $definition = $this->definition(TaskKeys::of(CopyFiles::class));

        self::assertFalse($definition->mutatesFiles(), 'copy-files is the non-mutating task that broadcasts');
        self::assertFalse(
            $definition->hasMasterOptions(),
            'copy-files must keep its master section OFF — it broadcasts, so the derived push hide must never reach it',
        );
    }

    /**
     * The derived hide must not eat a task's own declaration. `delete-title` and
     * `move-to-trash` both mutate files, so they keep what they declared and the push
     * hide adds nothing. `finished_output` and `remove_temp_tracks` are derived separately, because neither stages or extracts tracks.
     */
    public function testTheDerivedHideDoesNotDisturbADeclaredOneOnAMutatingTask(): void
    {
        $definition = $this->definition(TaskKeys::of(DeleteTitle::class));

        self::assertSame(['rename_in_media_manager', 'update_version_tag', 'finished_output', 'remove_temp_tracks'], $definition->getHiddenMasterOptions());
    }

    /**
     * Move To Trash rescans the emptied directories when the run asks, so it offers the
     * checkbox the Delete dialog posts. Hiding it would also drop the key at the launch door.
     */
    public function testMoveToTrashOffersTheRequest(): void
    {
        $definition = $this->definition(TaskKeys::of(MoveToTrash::class));

        $keys = array_column(MasterOptions::schemaFor($definition->getHiddenMasterOptions()), 'key');
        self::assertContains('ask_connections_to_rescan', $keys);
    }

    /**
     * And the mirror: an ordinary mutating batch task still offers the option. Without
     * this, a derivation that hid them everywhere would satisfy every assertion above
     * while removing the controls this whole feature exists to provide.
     */
    public function testAnOrdinaryMutatingTaskStillOffersThePushOption(): void
    {
        $definition = $this->definition(TaskKeys::of(ConvertToMkv::class));

        $keys = array_column(MasterOptions::schemaFor($definition->getHiddenMasterOptions()), 'key');
        self::assertContains('ask_connections_to_rescan', $keys);
    }

    /**
     * A rename run never queues another rename. The run that queues it does not pass the
     * option, so the rename task's own default at tier 3 is what keeps it off.
     */
    #[DataProvider('renameTasks')]
    public function testARenameTaskPinsRenameInMediaManagerOff(string $taskKey): void
    {
        self::assertFalse($this->definition($taskKey)->getDefaultOptions()['rename_in_media_manager'] ?? null);
    }

    /** @return iterable<string, array{string}> */
    public static function renameTasks(): iterable
    {
        yield TaskKeys::of(RenameFilesInMediaManager::class) => [TaskKeys::of(RenameFilesInMediaManager::class)];
        yield TaskKeys::of(RenameTemporaryEpisodeNames::class) => [TaskKeys::of(RenameTemporaryEpisodeNames::class)];
    }
}
