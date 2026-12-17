<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks;

use App\Tasks\Execution\TaskClassScanner;
use PHPUnit\Framework\TestCase;

/**
 * Every task that takes a file out of the library answers to the Block Move to Trash policy.
 *
 * A task whose files go to the trash with nothing made from them in their place declares
 * `removesFiles`. A task that trashes another file to take its name asks the policies about
 * that file first. The other tasks that send a file to the trash put one made from it in its
 * place, and the third list holds them, so a task that copies either way to the trash is looked at.
 */
final class TaskRemovesFilesInventoryTest extends TestCase
{
    private const string USER_TASK_DIR = __DIR__ . '/../../../src/Tasks/User';

    private const array REMOVES_FILES = ['DeleteTitle', 'MoveToTrash', 'RemoveReleaseLeftoverFiles'];

    /** The tasks that archive an original through `TrashPathProvider` and write what they made from it. */
    private const array ARCHIVES_ORIGINALS = [
        'CheckSubtitleLanguages', 'CoverBurnedInSubtitles', 'EditSubtitleFiles', 'EmbedSubtitles', 'FixAudioDelay', 'FixSubtitleFiles',
        'JoinVideoParts', 'SplitMultiEpisodeFile', 'WriteNfoFiles',
    ];

    public function testOnlyTheListedTasksRemoveFiles(): void
    {
        $scanner = new TaskClassScanner();
        $declared = [];
        foreach ($scanner->scan(self::USER_TASK_DIR, 'App\\Tasks\\User') as $class) {
            if ($scanner->getAttribute($class)?->removesFiles === true) {
                $declared[] = substr($class, (int) strrpos($class, '\\') + 1);
            }
        }
        sort($declared);

        self::assertSame(self::REMOVES_FILES, $declared);
    }

    public function testOnlyTheListedTasksArchiveOriginals(): void
    {
        $archives = [];
        foreach ((array) glob(self::USER_TASK_DIR . '/*/*.php') as $file) {
            if (str_contains((string) file_get_contents((string) $file), 'TrashPathProvider;')) {
                $archives[] = basename((string) $file, '.php');
            }
        }
        sort($archives);

        self::assertSame(self::ARCHIVES_ORIGINALS, $archives, 'A task that sends a file to the trash with nothing made from it in its place declares removesFiles.');
    }

    public function testATaskThatTrashesAnotherFileAsksThePoliciesFirst(): void
    {
        $unasked = [];
        $found = 0;
        foreach ((array) glob(self::USER_TASK_DIR . '/*/*.php') as $file) {
            $source = (string) file_get_contents((string) $file);
            if (!str_contains($source, '->moveToTrash(') || in_array(basename((string) $file, '.php'), self::REMOVES_FILES, true)) {
                continue;
            }
            $found++;
            if (preg_match('/->(replacementRefusal|protectionFromReplacement)\(/', $source) !== 1) {
                $unasked[] = basename((string) $file, '.php');
            }
        }

        self::assertGreaterThan(0, $found, 'the search must still find the tasks that replace a file');
        self::assertSame([], $unasked, 'These tasks trash a file to take its name without asking the safety policies: ' . implode(', ', $unasked));
    }
}
