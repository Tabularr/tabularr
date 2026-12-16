<?php

declare(strict_types=1);

namespace Tests\Unit\Meta;

use App\Library\Merge\MetadataMergeService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Pins that a rename, a `.plexmatch` file, an NFO file, a tag sync, a send to an app or a media
 * server, a media copy, the History rows that tasks and the library list export read, and the API
 * read only the title's own year, release date, and IDs, never the year or the date a person sees
 * or the IDs a search finds a title by, because those come from a provider match no person
 * confirmed and must never reach a file name, a file, or an app.
 *
 * `ShownTitleIdentity` owns what a person sees, and the merge leaves a search match's year, date,
 * and IDs out of the title, so the title's own columns hold only what a confirmed source gave.
 * `TitleYearMustUseShownAuthorityRule` and `TitleReleaseDateMustUseShownAuthorityRule` check the
 * other direction, that a display reads the authority.
 */
final class TitleOwnYearReadersTest extends TestCase
{
    private const string SRC = __DIR__ . '/../../../src/';

    /** The folders whose code writes the title's year or IDs somewhere a person did not check. */
    private const array WORK_FOLDERS = [
        'Library/Rename' => 'Bulk Rename',
        'MetadataProvider/EpisodeRename' => 'Rename Episodes',
        'MediaServer/Plexmatch' => '.plexmatch files',
        'Nfo' => 'NFO files',
        'Library/TitleTags' => 'the tag sync',
        'MediaManager' => 'a send to Sonarr, Radarr, or Lidarr',
        'Connections' => 'the connections\' adapters',
        'Web/Api' => 'the API',
        'Backup/LibraryList' => 'the library list export',
    ];

    /** The single files outside those folders that do such work. */
    private const array WORK_FILES = [
        'Web/Repositories/MediaTitleCommandsRepository.php' => 'a media copy',
        'MediaServer/Repositories/MediaServerTargetRepository.php' => 'a send to a media server',
        'Library/History/LibraryHistoryRepository.php' => 'the History rows that Add to Media Manager, List Library Files, and the library list export read',
    ];

    /** Each work path and the title's own column it reads, so the guard never checks an empty place. */
    private const array OWN_READS = [
        'Library/Rename/TemplateContextLoader.php' => 'mt.release_year AS title_release_year',
        'MetadataProvider/EpisodeRename/EpisodeRenameRepository.php' => 'SELECT title, release_year, title_path, kind FROM media_titles',
        'MediaServer/Plexmatch/PlexmatchSeriesRepository.php' => 'mt.release_year',
        'Nfo/Writing/NfoComposer.php' => "'release_year'",
        'Web/Repositories/MediaTitleCommandsRepository.php' => 'release_year',
        'Library/History/LibraryHistoryRepository.php' => 'mt.release_year AS title_year',
        'Library/Rename/TemplateContextLoader.php#date' => 'mtd.release_date AS title_release_date',
        'Nfo/Writing/NfoComposer.php#date' => "'release_date'",
        'Web/Api/V1/Queries/TitleRecord.php' => 'd.release_date',
        'MediaManager/TitleFolders/MediaTitleFolderChoiceRepository.php' => 'SELECT mt.release_year AS year FROM media_titles mt',
    ];

    /** @return iterable<string, array{string, string}> */
    public static function workFiles(): iterable
    {
        foreach (self::WORK_FOLDERS as $folder => $work) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::SRC . $folder, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                    $path = str_replace('\\', '/', substr($file->getPathname(), strlen(self::SRC)));
                    yield $path => [$path, $work];
                }
            }
        }
        foreach (self::WORK_FILES as $path => $work) {
            yield $path => [$path, $work];
        }
    }

    #[DataProvider('workFiles')]
    public function testAWorkPathReadsOnlyTheTitlesOwnYearDateAndIds(string $path, string $work): void
    {
        $source = (string) file_get_contents(self::SRC . $path);

        self::assertStringNotContainsString(
            'ShownTitleIdentity',
            $source,
            $path . ' does ' . $work . ', which reads only the title\'s own year, date, and IDs, so a provider\'s unconfirmed year, date, or ID never reaches it.',
        );
    }

    /** @return iterable<string, array{string, string}> */
    public static function ownReads(): iterable
    {
        foreach (self::OWN_READS as $key => $read) {
            yield $key => [explode('#', $key)[0], $read];
        }
    }

    #[DataProvider('ownReads')]
    public function testEachWorkPathStillReadsTheTitlesOwnYearAndDate(string $path, string $read): void
    {
        self::assertStringContainsString($read, (string) file_get_contents(self::SRC . $path), $path . ' moved its read of the title\'s year or date, so update this test.');
    }

    /** A search match gives the title no year, no date, and no IDs, so the title's own columns hold only what a confirmed source gave. */
    public function testASearchMatchFillsNoneOfTheTitlesOwnYearAndIds(): void
    {
        $columns = (new \ReflectionClassConstant(MetadataMergeService::class, 'METADATA_PROVIDER_IDENTITY_COLUMNS'))->getValue();
        self::assertIsArray($columns);

        foreach (['year', 'release_date', 'tvdb_id', 'tmdb_id', 'imdb_id'] as $column) {
            self::assertContains($column, $columns);
        }
    }
}
