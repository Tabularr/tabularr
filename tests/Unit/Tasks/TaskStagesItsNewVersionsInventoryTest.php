<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks;

use App\Core\Files\FileTransfer;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Audio\ExtractAudio;
use App\Tasks\User\Convert\ExtractVideo;
use App\Tasks\User\Manage\AcceptStagedOutput;
use App\Tasks\User\Manage\MoveFiles;
use App\Tasks\User\Manage\RenameFiles;
use App\Tasks\User\Manage\UploadFiles;
use App\Tasks\User\Metadata\RemovePlexmatchFiles;
use App\Tasks\User\Metadata\WriteNfoFiles;
use App\Tasks\User\Metadata\WritePlexmatchFiles;
use App\Tasks\User\Rename\RenameFromTemplate;
use App\Tasks\User\Rename\RenameTitleFoldersFromTemplate;
use App\Tasks\User\Rename\RenameToEpisodeOrder;
use App\Tasks\User\Rename\SyncTitleFolderName;
use App\Tasks\User\Subtitles\ExtractSubtitles;
use PHPUnit\Framework\TestCase;

/**
 * Every task that writes a new file in the place of an old one can wait in Staged Files, so that a
 * person who sets Finished Output to Always Wait has every new version wait.
 *
 * A task is found by the code its constructor reaches, not by what it declares: a class that hands a
 * file to `FileInstaller`, or that writes over a file through {@see FileTransfer}. A task that
 * reaches one either declares `stagesOutput` or stands in {@see MAY_NOT_WAIT} with the reason.
 */
final class TaskStagesItsNewVersionsInventoryTest extends TestCase
{
    /** The calls that put a file in the place of another. */
    private const string PUTS_IN_PLACE = '/->(?:installNewVersion|installInPlaceEdit|installBeside|replaceContents)\(|\boverwrite:\s*(?:true|\$)|->overwriting\(\)/';

    /** @var array<class-string, string> */
    private const array MAY_NOT_WAIT = [
        AcceptStagedOutput::class => 'It installs the outputs that waited, once a person accepted them.',
        ExtractAudio::class => 'It adds files beside the video, and replaces a file of the same name only while Replace Existing Output Files is on, which a person turns on for that.',
        ExtractVideo::class => 'It adds files beside the video, and replaces a file of the same name only while Replace Existing Output Files is on, which a person turns on for that.',
        ExtractSubtitles::class => 'It adds files beside the video, and replaces a file of the same name only while Replace Existing Output Files is on, which a person turns on for that.',
        UploadFiles::class => 'It puts the files a person uploads in place, and that person chooses what happens to a file of the same name.',
        WriteNfoFiles::class => 'It writes NFO files from what the library holds, and a waiting output needs a library file it belongs to, which an NFO file of a series, a season, or an album has none of.',
        WritePlexmatchFiles::class => 'It writes the hints Plex reads, a few lines that Tabularr alone wrote, and no video, music, or subtitle file.',
        RemovePlexmatchFiles::class => 'It takes its own lines out of a .plexmatch file or deletes the file, and changes no video, music, or subtitle file.',
        MoveFiles::class => 'It moves files, and writes only the .plexmatch file that names them.',
        RenameFiles::class => 'It renames files, and writes only the .plexmatch file that names them.',
        RenameFromTemplate::class => 'It renames files, and writes only the .plexmatch file that names them.',
        RenameTitleFoldersFromTemplate::class => 'It renames folders, and writes only the .plexmatch file inside them.',
        RenameToEpisodeOrder::class => 'It renames files, and writes only the .plexmatch file that names them.',
        SyncTitleFolderName::class => 'It renames folders, and writes only the .plexmatch file inside them.',
    ];

    public function testEveryTaskThatReplacesAFileCanWait(): void
    {
        $replacing = [];
        $missing = [];
        foreach ((new TaskRegistry())->all() as $definition) {
            if (!$definition->writesFiles()) {
                continue;
            }
            $through = self::writerReachedBy($definition);
            if ($through === null) {
                continue;
            }
            $replacing[] = $definition->getClassName();
            if (!$definition->stagesOutput() && !isset(self::MAY_NOT_WAIT[$definition->getClassName()])) {
                $missing[$definition->getClassName()] = $through;
            }
        }

        self::assertGreaterThan(50, count($replacing), 'The tasks that replace a file are found.');
        self::assertSame([], $missing, 'Each of these writes over a file through the class named beside it, so it declares stagesOutput and holds its output, or it is added to MAY_NOT_WAIT with the reason a person would accept.');
        self::assertSame([], array_values(array_diff(array_keys(self::MAY_NOT_WAIT), $replacing)), 'Each of these no longer replaces a file, so its reason goes.');
    }

    /** The first class with a call that puts a file in another's place that the task's constructor reaches. */
    private static function writerReachedBy(TaskDefinition $definition): ?string
    {
        $seen = [];
        $queue = [$definition->getClassName()];
        while ($queue !== []) {
            $class = array_shift($queue);
            if (isset($seen[$class]) || !str_starts_with($class, 'App\\') || !(class_exists($class) || interface_exists($class))) {
                continue;
            }
            $seen[$class] = true;
            if (self::putsInPlace($class)) {
                return $class;
            }
            $reflection = new \ReflectionClass($class);
            if ($reflection->getParentClass() !== false) {
                $queue[] = $reflection->getParentClass()->getName();
            }
            foreach ($reflection->getConstructor()?->getParameters() ?? [] as $parameter) {
                $type = $parameter->getType();
                foreach ($type instanceof \ReflectionUnionType ? $type->getTypes() : [$type] as $named) {
                    if ($named instanceof \ReflectionNamedType && !$named->isBuiltin()) {
                        $queue[] = $named->getName();
                    }
                }
            }
        }

        return null;
    }

    /** @param class-string $class */
    private static function putsInPlace(string $class): bool
    {
        /** @var array<class-string, bool> $answers */
        static $answers = [];
        if (in_array($class, [FileTransfer::class, FileInstaller::class], true)) {
            return false;
        }
        $file = (string) (new \ReflectionClass($class))->getFileName();

        return $answers[$class] ??= preg_match(self::PUTS_IN_PLACE, (string) file_get_contents($file)) === 1;
    }
}
