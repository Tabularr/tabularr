<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks;

use PHPUnit\Framework\TestCase;

/**
 * Sonarr, Radarr, and Lidarr know a file by its path, so a task that gives a video or a track another path on
 * the disk has what they record for it written down first, with {@see \App\MediaManager\FileRecords\KeptFileRecords::keep()}.
 *
 * A new task that renames or moves files of the library fails here until it does so, or is listed with the
 * reason no media manager records what it moves.
 */
final class RenamedFilesKeepTheirRecordsTest extends TestCase
{
    private const array NEEDS_NONE = [
        'User/Audio/FixAudioDelay.php'                             => 'Moves an output it rejects to the trash.',
        'User/Manage/FollowingSidecars.php'                        => 'Moves what is beside a video.',
        'User/Manage/UploadFiles.php'                              => 'Installs a file that was not there.',
        'User/Rename/RenameToEpisodeOrder.php'                     => 'Leaves out every series that a Sonarr manages.',
        'User/Rename/TitleFolderTemplateRename.php'                => 'Renames a title folder, which the media manager is told of with its files.',
        'User/Subtitles/EmbedSubtitles.php'                        => 'Moves a subtitle to the trash.',
        'User/Subtitles/RenameSubtitles.php'                       => 'Renames subtitles.',
        'User/Subtitles/SetLanguagesOfUndeterminedSubtitleFiles.php' => 'Renames subtitles.',
        'User/Subtitles/UploadSubtitles.php'                       => 'Installs subtitles.',
    ];

    public function testEveryTaskThatRenamesAFileKeepsItsRecord(): void
    {
        $root = dirname(__DIR__, 3) . '/src/Tasks/';
        $without = [];
        $keeping = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . 'User', \FilesystemIterator::SKIP_DOTS)) as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            $source = (string) file_get_contents($file->getPathname());
            if (preg_match('/fileTransfer->(?:rename|move|moveLink|renameFolder)\(/', $source) !== 1) {
                continue;
            }
            if (str_contains($source, '$this->fileRecords->keep(')) {
                $keeping++;
            } else {
                $without[] = str_replace('\\', '/', substr($file->getPathname(), strlen($root)));
            }
        }
        sort($without);

        self::assertSame(array_keys(self::NEEDS_NONE), $without);
        self::assertGreaterThanOrEqual(8, $keeping);
    }
}
