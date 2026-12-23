<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Sync;

use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Progress\NullWorkProgress;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaWriteTransaction;
use App\MediaServer\MediaServerService;
use App\MediaServer\MusicSectionMode;
use App\MediaServer\Support\MediaServerSyncStats;
use App\MediaServer\Sync\MediaServerSatelliteWriter;
use App\MediaServer\Sync\MediaServerSyncRun;
use App\MediaServer\Sync\MediaServerTitleWrite;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MediaServerSatelliteDatabase;

final class MediaServerSatelliteWriterTest extends TestCase
{
    use MediaServerSatelliteDatabase;

    private const string OLD = '2000-01-01 00:00:00';

    /** @var list<int> the seconds of each wait before a page was asked for once more */
    private array $waits = [];

    protected function setUp(): void
    {
        $this->setUpSatelliteDatabase();
        $this->db()->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'plex_main', 'Plex', 'plex')");
    }

    /**
     * A combined file links one item to two entries. Each leaf attaches to the entry its
     * own number names rather than falling back to the item's primary entry, so two
     * shared-file leaves decorate two distinct entries.
     */
    public function testALeafAttachesToItsMatchingEntryNotThePrimary(): void
    {
        [$entryOne, $entryTwo, $volumeId] = $this->seedTwoEntryCombinedItem();
        $target = $this->target([$entryOne, $entryTwo], $entryOne, $volumeId);

        self::assertSame($entryTwo, $this->writer()->selectCanonicalEntry($this->syncRun(), $target, 2, '201'), 'The E02 leaf must resolve to its own entry, not the primary.');
        self::assertSame($entryOne, $this->writer()->selectCanonicalEntry($this->syncRun(), $target, 1, '200'));
    }

    /**
     * A leaf whose number names no canonical entry attaches nothing. The primary entry
     * would be a different episode, and a server never creates or links identity.
     */
    public function testALeafWithNoMatchingEntryAttachesNothing(): void
    {
        [$entryOne, $entryTwo, $volumeId] = $this->seedTwoEntryCombinedItem();
        $target = $this->target([$entryOne, $entryTwo], $entryOne, $volumeId);

        self::assertNull($this->writer()->selectCanonicalEntry($this->syncRun(), $target, 5, '205'));
        self::assertNull($this->writer()->selectCanonicalEntry($this->syncRun(), $target, null, '206'), 'No number, no entry.');
    }

    /**
     * A remote file the app does not track, including one the server reported with no
     * path, counts as unmatched and writes no row. Each tracked file writes one, and the
     * targets come back in the order the files were given.
     */
    public function testOnlyATrackedFileWritesARowAndTheRestCountAsUnmatched(): void
    {
        $this->seedTitleChain(10, '/media/Movie', '/media/Movie/movie.mkv');
        $this->seedTitleChain(11, '/media/Other', '/media/Other/other.mkv');
        $run = $this->syncRun();

        $targets = $this->writer()->writeFiles($run, [
            ['path' => '/media/Movie/movie.mkv', 'data' => ['remote_file_id' => '1', 'remote_id' => '100']],
            ['path' => '/media/Elsewhere/other.mkv', 'data' => ['remote_file_id' => '2', 'remote_id' => '101']],
            ['path' => '', 'data' => ['remote_file_id' => '3', 'remote_id' => '102']],
            ['path' => '/media/Other/other.mkv', 'data' => ['remote_file_id' => '4', 'remote_id' => '103']],
        ]);

        self::assertSame([10, 11], array_column($targets, 'media_title_id'));
        self::assertSame(2, $run->stats->getFiles());
        self::assertSame(2, $run->stats->getUnmatchedFiles());
        self::assertSame(2, $this->rowCount('SELECT COUNT(*) FROM mediaserver_files'));
        self::assertSame('plex', $this->scalar("SELECT service FROM mediaserver_files WHERE remote_file_id = '1'"));
    }

    /**
     * Found by 551 on guest 1212: after the files of a series were renamed and Plex and Tabularr
     * synced, the kept read of Plex still held the old file names, so the dialog of the server's
     * count matched no file of Tabularr's and the cell said "24 missing 18 not known" for 24 files.
     * A sync that sees a file of a series at a path the series' kept read does not hold forgets
     * that read once, and a series whose files are all where its kept read has them keeps it.
     */
    public function testASyncThatSeesAFileWhereTheKeptReadDoesNotHaveItForgetsTheKeptRead(): void
    {
        $this->seedTitleChain(10, '/media/Show', '/media/Show/Show - S01E01 - The New Title.mkv');
        $this->seedTitleChain(11, '/media/Other', '/media/Other/other.mkv');
        $this->keptPaths = [10 => ['/media/Show/Show - S01E01 - The Old Title.mkv'], 11 => ['/media/Other/other.mkv']];
        $run = $this->syncRun();
        $writer = $this->writer();

        $writer->writeFiles($run, [
            ['path' => '/media/Show/Show - S01E01 - The New Title.mkv', 'data' => ['remote_file_id' => '1', 'remote_id' => '100']],
            ['path' => '/media/Other/other.mkv', 'data' => ['remote_file_id' => '2', 'remote_id' => '101']],
        ]);
        $writer->writeFiles($run, [['path' => '/media/Show/Show - S01E01 - The New Title.mkv', 'data' => ['remote_file_id' => '1', 'remote_id' => '100']]]);

        self::assertSame([[$run->connectionId, [10]]], $this->forgottenKept);
    }

    /**
     * A server library can span a path that names the server and one that does not. Only
     * the named path's files are written, and a file under the other path is counted as
     * outside rather than unmatched, so it never feeds the no-match verdict.
     */
    public function testAWalkWritesOnlyTheFilesUnderPathsThatNameTheServer(): void
    {
        $this->seedTitleChain(10, '/media/Named/Show', '/media/Named/Show/s01e01.mkv');
        $this->seedTitleChain(11, '/media/Unnamed/Other', '/media/Unnamed/Other/s01e01.mkv');
        $run = $this->syncRun(['/media/Named']);

        $targets = $this->writer()->writeFiles($run, [
            ['path' => '/media/Named/Show/s01e01.mkv', 'data' => ['remote_file_id' => '1', 'remote_id' => '100']],
            ['path' => '/media/Unnamed/Other/s01e01.mkv', 'data' => ['remote_file_id' => '2', 'remote_id' => '101']],
        ]);

        self::assertSame([10], array_column($targets, 'media_title_id'));
        self::assertSame(1, $run->stats->getFiles());
        self::assertSame(1, $run->stats->getFilesOutsidePaths());
        self::assertSame(0, $run->stats->getUnmatchedFiles());
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM mediaserver_files'));
        self::assertSame('1', $this->scalar('SELECT remote_file_id FROM mediaserver_files'));
    }

    /**
     * A Plex on the same Windows host reports the drive in its own casing. The stored path
     * carries the library's configured spelling, so the file matches on a case-insensitive
     * filesystem and stays outside the served path on a case-sensitive one.
     */
    public function testAFileSpelledInAnotherCaseMatchesOnlyWhereTheFilesystemFoldsCase(): void
    {
        $this->seedTitleChain(10, 'd:/Media/TV/Show', 'd:/Media/TV/Show/s01e01.mkv');
        $run = $this->syncRun(['d:/Media/TV']);

        $targets = $this->writer()->writeFiles($run, [
            ['path' => 'D:\\Media\\TV\\Show\\s01e01.mkv', 'data' => ['remote_file_id' => '1', 'remote_id' => '100']],
        ]);

        $foldsCase = \App\Core\Platform\HostPlatform::current()->isWindows();
        self::assertSame($foldsCase ? [10] : [], array_column($targets, 'media_title_id'));
        self::assertSame($foldsCase ? 1 : 0, $run->stats->getFiles());
        self::assertSame($foldsCase ? 0 : 1, $run->stats->getFilesOutsidePaths());
    }

    /** A path that names no server takes no file from any walk. */
    public function testARunWithNoServedPathWritesNoFile(): void
    {
        $this->seedTitleChain(10, '/media/Show', '/media/Show/s01e01.mkv');
        $run = $this->syncRun([]);

        self::assertSame([], $this->writer()->writeFiles($run, [
            ['path' => '/media/Show/s01e01.mkv', 'data' => ['remote_file_id' => '1', 'remote_id' => '100']],
        ]));
        self::assertSame(0, $this->rowCount('SELECT COUNT(*) FROM mediaserver_files'));
    }

    /**
     * A title reached by guid rather than by a file is checked by its own folder. One
     * outside the served paths writes no row, and writeTitle() says so, so the caller
     * writes no people for it.
     */
    public function testATitleOutsideTheServedPathsWritesNoRow(): void
    {
        $this->seedTitleChain(10, '/media/Named/Show', '/media/Named/Show/s01e01.mkv');
        $this->seedTitleChain(11, '/media/Unnamed/Show', '/media/Unnamed/Show/s01e01.mkv');
        $run = $this->syncRun(['/media/Named']);
        $writer = $this->writer();

        self::assertSame(MediaServerTitleWrite::Refused, $writer->writeTitle($run, 11, ['remote_id' => 'outside']));
        self::assertSame(MediaServerTitleWrite::Filled, $writer->writeTitle($run, 10, ['remote_id' => 'inside']));
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM mediaserver_titles'));
        self::assertSame('10', $this->scalar('SELECT media_title_id FROM mediaserver_titles'));
        self::assertSame(1, $run->stats->getTitles());
    }

    /**
     * A row written with its labels is a read of the title's tags, and a row written with a null
     * list, which keeps the stored labels as a Plex section listing does, is not.
     */
    public function testOnlyATitleWrittenWithItsLabelsHasItsTagsRead(): void
    {
        $this->seedTitleChain(10, '/media/Named/One', '/media/Named/One/one.mkv');
        $this->seedTitleChain(11, '/media/Named/Two', '/media/Named/Two/two.mkv');
        $run = $this->syncRun(['/media/Named']);
        $writer = $this->writer();

        $writer->writeTitle($run, 10, ['remote_id' => 'listed', 'labels' => null]);
        $writer->writeTitle($run, 11, ['remote_id' => 'read', 'labels' => []]);

        self::assertSame([10, 11], $run->stats->getTouchedTitleIds());
        self::assertSame([11], $run->stats->getTagsReadTitleIds());
    }

    /**
     * A plain pass updates the rows of a title in its scope and holds every other stored row
     * as it is, with nothing recorded for the merge. A title with no row is still inserted
     * and filled, because no earlier pass answered for it.
     */
    public function testAPlainPassUpdatesItsScopeAndHoldsEveryOtherStoredRow(): void
    {
        $this->seedTitleChain(10, '/media/In', '/media/In/in.mkv');
        $this->seedTitleChain(11, '/media/Out', '/media/Out/out.mkv');
        $this->seedTitleChain(12, '/media/New', '/media/New/new.mkv');
        $volumes = [];
        foreach ([10, 11] as $titleId) {
            $volumes[$titleId] = (int) $this->db()->querySingle("SELECT id FROM media_volumes WHERE media_title_id = {$titleId}");
        }
        $this->writeNamed($this->syncRun(), 'Old', [10, 11], $volumes);
        self::assertTrue($this->sweeps()->openSeenRows(1, '2026-11-18 00:00:00')->isSuccess());
        $plain = $this->syncRun(scopePaths: ['/media/In'], sweep: false);

        $results = $this->writeNamed($plain, 'New', [10, 11, 12], $volumes);

        self::assertSame([10 => MediaServerTitleWrite::Filled, 11 => MediaServerTitleWrite::Held, 12 => MediaServerTitleWrite::Filled], $results);
        self::assertSame(
            ['t10' => 'New', 't11' => 'Old', 't12' => 'New'],
            $this->pairs('SELECT remote_id, title FROM mediaserver_titles ORDER BY remote_id'),
        );
        self::assertSame(['f10' => 'New', 'f11' => 'Old', 'f12' => 'New'], $this->pairs('SELECT remote_file_id, edition_title FROM mediaserver_files ORDER BY remote_file_id'));
        self::assertSame(['v10' => 'New', 'v11' => 'Old'], $this->pairs('SELECT remote_id, title FROM mediaserver_volumes ORDER BY remote_id'));
        self::assertSame([10, 12], $plain->stats->getTouchedTitleIds());
        self::assertSame(3, $plain->stats->getTitles());
    }

    /** A scan announces the rows a media server's pass changed, and not the ones it read again. */
    public function testOnlyARowWhoseStoredValuesChangedIsRecordedAsChanged(): void
    {
        [$entryOne, , $volumeId] = $this->seedTwoEntryCombinedItem();
        $target = $this->target([$entryOne], $entryOne, $volumeId);
        $writer = $this->writer();
        $this->seedTitleChain(10, '/media/Movie', '/media/Movie/movie.mkv');
        $fileId = (int) $this->db()->querySingle("SELECT id FROM media_files WHERE file_path = '/media/Movie/movie.mkv'");
        $write = function (MediaServerSyncRun $run, string $name) use ($writer, $target, $volumeId): array {
            $writer->writeTitle($run, 10, ['remote_id' => 't10', 'title' => $name]);
            $writer->writeFiles($run, [['path' => '/media/Movie/movie.mkv', 'data' => ['remote_file_id' => 'f10', 'remote_id' => '100', 'edition_title' => $name]]]);
            $writer->writeEntry($run, [$target], 1, ['remote_id' => 'e10', 'title' => $name]);
            $writer->writeVolumes($run, [['media_volume_id' => $volumeId, 'data' => ['remote_id' => 'v10', 'title' => $name]]]);

            return $run->stats->changedRows()->toArray();
        };
        $all = ['titles' => [10], 'volumes' => [$volumeId], 'entries' => [$entryOne], 'files' => [$fileId]];

        self::assertSame($all, $write($this->syncRun(), 'Name'));
        self::assertSame(['titles' => [], 'volumes' => [], 'entries' => [], 'files' => []], $write($this->syncRun(), 'Name'));
        self::assertSame($all, $write($this->syncRun(), 'Other'));
    }

    /**
     * A plain pass still inserts a new season or episode row of a title outside its scope, and
     * records the title for the merge. The merge judges the item that wrote the row, and deletes
     * it when that item matched another work, so a walk cannot bring back what the merge took
     * away. A held row records nothing.
     */
    public function testANewSeasonOrEpisodeRowOfAHeldTitleSendsTheTitleToTheMerge(): void
    {
        [$entryOne, , $volumeId] = $this->seedTwoEntryCombinedItem();
        $target = $this->target([$entryOne], $entryOne, $volumeId);
        $writer = $this->writer();
        $first = $this->syncRun(scopePaths: ['/media/Other'], sweep: false);

        self::assertSame($entryOne, $writer->writeEntry($first, [$target], 1, ['remote_id' => '400', 'title' => 'Pilot']));
        $writer->writeVolumes($first, [['media_volume_id' => $volumeId, 'data' => ['remote_id' => 'v400', 'title' => 'Season 1']]]);

        self::assertSame([50], $first->stats->getTouchedTitleIds());

        $again = $this->syncRun(scopePaths: ['/media/Other'], sweep: false);
        $writer->writeEntry($again, [$target], 1, ['remote_id' => '400', 'title' => 'Renamed']);
        $writer->writeVolumes($again, [['media_volume_id' => $volumeId, 'data' => ['remote_id' => 'v400', 'title' => 'Renamed']]]);

        self::assertSame([], $again->stats->getTouchedTitleIds());
        self::assertSame('Pilot', $this->scalar("SELECT title FROM mediaserver_entries WHERE remote_id = '400'"));
        self::assertSame('Season 1', $this->scalar("SELECT title FROM mediaserver_volumes WHERE remote_id = 'v400'"));
    }

    /**
     * An entry exists under the volume with the leaf's number, but the resolved item is not
     * linked to it. That entry belongs to another file, so the leaf never decorates it, and the
     * file's own entry, which holds no item here, takes nothing either.
     */
    public function testAnEntryTheItemIsNotLinkedToIsNeverChosen(): void
    {
        [$entryOne, , $volumeId] = $this->seedTwoEntryCombinedItem();

        self::assertNull($this->writer()->selectCanonicalEntry($this->syncRun(), $this->target([$entryOne], $entryOne, $volumeId), 2, '202'));
    }

    /**
     * An episode a server numbers as another episode, as an NFO file or an absolute order makes
     * it, takes the server's row on the one entry its file sits on, keeping the server's numbers,
     * and the episode the server's numbers name, which holds another file, gets no row from it.
     */
    public function testAnEpisodeTheServerNumbersAsAnotherEpisodeTakesTheRowOnItsOwnEntry(): void
    {
        [$entryOne, $entryTwo, $volumeId] = $this->seedTwoEntryCombinedItem();
        $this->linkItem(60, [$entryOne]);
        $this->linkItem(61, [$entryTwo]);
        $run = $this->syncRun();

        $entryId = $this->writer()->writeEntry($run, [$this->target([$entryOne], $entryOne, $volumeId)], 2, ['remote_id' => '410', 'title' => 'Three', 'group_number' => 2, 'member_number' => 2]);

        self::assertSame($entryOne, $entryId);
        self::assertSame(0, $run->stats->getEntriesUnplaced());
        self::assertSame([], $run->stats->getRenumberedAlbumIds(), 'Only an album is decided again by its tags.');
        self::assertSame('2.2 Three', $this->scalar("SELECT volume_number || '.' || entry_number || ' ' || title FROM mediaserver_entries WHERE media_entry_id = {$entryOne}"));
        self::assertSame(0, $this->rowCount("SELECT COUNT(*) FROM mediaserver_entries WHERE media_entry_id = {$entryTwo}"));
    }

    /**
     * Plex lists a file of two episodes as two leaves that share the file, as it reads
     * `S01E01E02`, while the app reads that name as episode 1 alone. The leaf of episode 1 takes
     * its entry by its number, and the leaf of episode 2 takes nothing, in either order, because
     * the file is episode 1's too and the second row would put episode 2's name, numbers, and watch
     * state on episode 1.
     */
    #[DataProvider('leafOrders')]
    public function testTheSecondEpisodeOfAFileTheServerSplitsNeverTakesTheFirstEpisodesEntry(string $first, string $second): void
    {
        [$entryOne, , ] = $this->seedTwoEntryCombinedItem();
        $this->linkItem(60, [$entryOne]);
        $old = self::OLD;
        $this->db()->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
            VALUES (1, 60, '/media/Show/Season 01/Show - S01E01E02.mkv', 'Show - S01E01E02.mkv', 'mkv', 1, 1, '{$old}')");
        $leaves = ['500' => [1, 'One'], '501' => [2, 'Two']];
        $run = $this->syncRun();

        foreach ([$first, $second] as $remoteId) {
            [$number, $name] = $leaves[$remoteId];
            $targets = $this->writer()->writeFiles($run, [['path' => '/media/Show/Season 01/Show - S01E01E02.mkv', 'data' => ['remote_file_id' => '9', 'remote_id' => $remoteId]]]);
            self::assertCount(1, $targets);
            $this->writer()->writeEntry($run, $targets, $number, ['remote_id' => $remoteId, 'title' => $name, 'group_number' => 1, 'member_number' => $number]);
        }

        self::assertSame('1.1 One 500', $this->scalar("SELECT group_concat(volume_number || '.' || entry_number || ' ' || title || ' ' || remote_id, '; ') FROM mediaserver_entries WHERE media_entry_id = {$entryOne}"));
    }

    /** @return iterable<string, array{string, string}> */
    public static function leafOrders(): iterable
    {
        yield 'episode 1 first' => ['500', '501'];
        yield 'episode 2 first' => ['501', '500'];
    }

    /**
     * An episode whose entry holds a second item, such as the second part of a split episode,
     * names no single file, so a server that numbers it differently decorates nothing.
     */
    public function testAnEpisodeSharingItsEntryWithAnotherItemIsSkipped(): void
    {
        [$entryOne, , $volumeId] = $this->seedTwoEntryCombinedItem();
        $this->linkItem(60, [$entryOne]);
        $this->linkItem(61, [$entryOne], 2);
        $run = $this->syncRun();

        self::assertNull($this->writer()->writeEntry($run, [$this->target([$entryOne], $entryOne, $volumeId)], 7, ['remote_id' => '411', 'title' => 'Seven']));
        self::assertSame(1, $run->stats->getEntriesUnplaced());
        self::assertSame(0, $this->rowCount('SELECT COUNT(*) FROM mediaserver_entries'));
    }

    /**
     * A file of two episodes that a server numbers as neither stays without a row, because the
     * row could name only one of them and the other would carry its name.
     */
    public function testAFileOfSeveralEpisodesTheServerNumbersDifferentlyTakesNoRow(): void
    {
        [$entryOne, $entryTwo, $volumeId] = $this->seedTwoEntryCombinedItem();
        $this->linkItem(60, [$entryOne, $entryTwo]);
        $run = $this->syncRun();

        self::assertNull($this->writer()->writeEntry($run, [$this->target([$entryOne, $entryTwo], $entryOne, $volumeId)], 9, ['remote_id' => '412', 'title' => 'Nine']));
        self::assertSame(1, $run->stats->getEntriesUnplaced());
        self::assertSame(0, $this->rowCount('SELECT COUNT(*) FROM mediaserver_entries'));
    }

    /**
     * A server gives a file named by its air date no episode number, and one that holds two episodes is one
     * item there. No number of it names another episode, so its row is kept on the first of them, as the row
     * of a file of two episodes that the server numbers by the first is.
     */
    public function testAFileOfSeveralEpisodesTheServerGivesNoNumberIsKeptOnTheFirst(): void
    {
        [$entryOne, $entryTwo, $volumeId] = $this->seedTwoEntryCombinedItem();
        $this->linkItem(60, [$entryOne, $entryTwo]);
        $run = $this->syncRun();

        self::assertSame($entryOne, $this->writer()->writeEntry($run, [$this->target([$entryOne, $entryTwo], $entryOne, $volumeId)], null, ['remote_id' => '412', 'title' => 'Episode 01-22']));
        self::assertSame(0, $run->stats->getEntriesUnplaced());
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM mediaserver_entries'));
    }

    /**
     * The first file that names a unique entry decides it, and a later file that names none
     * does not undo it. Every file's title is recorded for the merge either way.
     */
    public function testTheFirstMatchingFileDecidesTheEntryAndEveryTitleIsRecorded(): void
    {
        [$entryOne, $entryTwo, $volumeId] = $this->seedTwoEntryCombinedItem();
        $run = $this->syncRun();
        $matching = $this->target([$entryOne, $entryTwo], $entryOne, $volumeId);
        $other = ['media_file_id' => 2, 'media_title_id' => 51, 'media_entry_ids' => [], 'primary_media_entry_id' => null, 'media_volume_id' => null];

        $entryId = $this->writer()->writeEntry($run, [$matching, $other], 2, ['remote_id' => '300', 'title' => 'Episode 2']);

        self::assertSame($entryTwo, $entryId);
        self::assertSame(1, $run->stats->getMembers());
        self::assertSame([50, 51], $run->stats->getTouchedTitleIds());
        self::assertSame('Episode 2', $this->scalar("SELECT title FROM mediaserver_entries WHERE media_entry_id = {$entryTwo}"));
    }

    /** A leaf with no unique entry writes no entry row, and still records its title. */
    public function testALeafWithNoEntryWritesNoRowButRecordsItsTitle(): void
    {
        [$entryOne, $entryTwo, $volumeId] = $this->seedTwoEntryCombinedItem();
        $run = $this->syncRun();

        self::assertNull($this->writer()->writeEntry($run, [$this->target([$entryOne, $entryTwo], $entryOne, $volumeId)], 9, ['remote_id' => '301']));
        self::assertSame(0, $run->stats->getMembers());
        self::assertSame([50], $run->stats->getTouchedTitleIds());
        self::assertSame(0, $this->rowCount('SELECT COUNT(*) FROM mediaserver_entries'));
    }

    /**
     * A song alone on its track takes the server's track row even when the server numbers it
     * differently, keeping the server's numbers, and its album is recorded for the tag step.
     * An episode in the same shape takes the row too, and no album is recorded for it.
     */
    public function testATrackOrAnEpisodeAloneOnItsEntryTakesTheRow(): void
    {
        [$entryOne, , $volumeId] = $this->seedTwoEntryCombinedItem();
        $this->linkItem(60, [$entryOne]);
        $target = $this->target([$entryOne], $entryOne, $volumeId);
        $data = ['remote_id' => '400', 'title' => 'Instrumental', 'group_number' => 1, 'member_number' => 3];

        $episodeRun = $this->syncRun();
        self::assertSame($entryOne, $this->writer()->writeEntry($episodeRun, [$target], 3, $data));
        self::assertSame(0, $episodeRun->stats->getEntriesUnplaced());
        self::assertSame([], $episodeRun->stats->getRenumberedAlbumIds());

        $trackRun = $this->syncRun();
        self::assertSame($entryOne, $this->writer()->writeEntry($trackRun, [$target], 3, $data, isTrack: true));
        self::assertSame(0, $trackRun->stats->getEntriesUnplaced());
        self::assertSame([50], $trackRun->stats->getRenumberedAlbumIds());
        self::assertSame('1.3', $this->scalar("SELECT volume_number || '.' || entry_number FROM mediaserver_entries WHERE media_entry_id = {$entryOne}"));
    }

    /**
     * A song on disc 1 track 3 that the server lists as disc 2 track 3 is numbered differently
     * too, so its album is recorded for the tag step, and the row keeps the server's disc. A
     * server that gives the same disc, or none, names the track as before.
     */
    public function testATrackOnAnotherDiscIsNumberedDifferently(): void
    {
        [$entryOne, , $volumeId] = $this->seedTwoEntryCombinedItem();
        $this->linkItem(60, [$entryOne]);
        $target = $this->target([$entryOne], $entryOne, $volumeId);

        $sameDisc = $this->syncRun();
        self::assertSame($entryOne, $this->writer()->writeEntry($sameDisc, [$target], 1, ['remote_id' => '403', 'group_number' => 1, 'member_number' => 1], isTrack: true));
        self::assertSame([], $sameDisc->stats->getRenumberedAlbumIds());

        $noDisc = $this->syncRun();
        self::assertSame($entryOne, $this->writer()->writeEntry($noDisc, [$target], 1, ['remote_id' => '403'], isTrack: true));
        self::assertSame([], $noDisc->stats->getRenumberedAlbumIds());

        $otherDisc = $this->syncRun();
        self::assertSame($entryOne, $this->writer()->writeEntry($otherDisc, [$target], 1, ['remote_id' => '403', 'group_number' => 2, 'member_number' => 1], isTrack: true));
        self::assertSame([50], $otherDisc->stats->getRenumberedAlbumIds());
        self::assertSame('2.1', $this->scalar("SELECT volume_number || '.' || entry_number FROM mediaserver_entries WHERE remote_id = '403'"));
    }

    /** A track whose entry holds another song too names no single song, so it is skipped and counted. */
    public function testATrackSharingItsEntryWithAnotherSongIsSkipped(): void
    {
        [$entryOne, , $volumeId] = $this->seedTwoEntryCombinedItem();
        $this->linkItem(60, [$entryOne]);
        $this->linkItem(61, [$entryOne]);
        $run = $this->syncRun();

        self::assertNull($this->writer()->writeEntry($run, [$this->target([$entryOne], $entryOne, $volumeId)], 3, ['remote_id' => '401'], isTrack: true));
        self::assertSame(1, $run->stats->getEntriesUnplaced());
        self::assertSame([50], $run->stats->getRenumberedAlbumIds(), 'The album is still decided again, which is how a collision clears.');
    }

    /** A track whose file the app does not hold, such as one the server lists at an old path, is not counted as unplaced. */
    public function testATrackWithNoFileHereIsNotCountedAsUnplaced(): void
    {
        $run = $this->syncRun();

        self::assertNull($this->writer()->writeEntry($run, [], 3, ['remote_id' => '402'], isTrack: true));
        self::assertSame(0, $run->stats->getEntriesUnplaced());
        self::assertSame([], $run->stats->getRenumberedAlbumIds());
    }

    /**
     * A failed page stops the pagination and marks the run partial, so the stale sweep
     * that follows cannot delete rows the run merely failed to fetch.
     */
    public function testAFailedPageStopsThePaginationAndMarksTheRunPartial(): void
    {
        $stats = new MediaServerSyncStats();
        $starts = [];
        $seen = [];

        $this->writer()->eachPage(
            $stats,
            2,
            static function (int $start) use (&$starts): Result {
                $starts[] = $start;
                return $start === 0
                    ? Result::successWithArray(['items' => self::keyed(['i1', 'i2']), 'total' => 6])
                    : Result::runtimeFailure('page fetch failed', LogLevel::Debug)->withCategory('test');
            },
            static function (array $item) use (&$seen): void {
                $seen[] = $item['Id'];
            },
            false,
            self::itemKey(...),
        );

        self::assertSame([0, 1, 1], $starts, 'The failed page is asked for once more, and the page after it never.');
        self::assertSame(['i1', 'i2'], $seen);
        self::assertSame(1, $stats->getPagesFailed());
    }

    /**
     * A page that fails once, as one that timed out does, is asked for once more after a short
     * wait, and a server that answers the second time leaves the pass whole.
     */
    public function testAPageThatFailsOnceIsAskedAgainAndThePassEndsWhole(): void
    {
        $stats = new MediaServerSyncStats();
        $starts = [];
        $seen = [];
        $failed = false;

        $this->writer()->eachPage(
            $stats,
            2,
            static function (int $start) use (&$starts, &$failed): Result {
                $starts[] = $start;
                if ($start === 1 && !$failed) {
                    $failed = true;

                    return Result::runtimeFailure('Operation timed out after 30001 milliseconds with 0 bytes received', LogLevel::Warning)->withCategory('test');
                }

                return Result::successWithArray(['items' => self::keyed(array_slice(['i1', 'i2', 'i3', 'i4'], $start, 2)), 'total' => 4]);
            },
            static function (array $item) use (&$seen): void {
                $seen[] = $item['Id'];
            },
            false,
            self::itemKey(...),
        );

        self::assertSame([0, 1, 1, 2, 3], $starts);
        self::assertSame(['i1', 'i2', 'i3', 'i4'], $seen);
        self::assertSame(0, $stats->getPagesFailed());
        self::assertSame([SettingsRegistry::MEDIASERVER_PAGE_RETRY_WAIT_SECONDS], $this->waits);
    }

    /**
     * A page the server refused as a request, such as Jellyfin's HTTP 400 for a parent ID it does
     * not hold, is not asked for again, because the same request gets the same answer.
     */
    public function testAPageTheServerRefusedIsNotAskedAgain(): void
    {
        $stats = new MediaServerSyncStats();
        $asked = 0;

        $this->writer()->eachPage(
            $stats,
            2,
            static function () use (&$asked): Result {
                $asked++;

                return Result::invalidArgumentFailure('Jellyfin answered with an error of its own. HTTP 400 Error processing request.', LogLevel::Warning)->withCategory('test');
            },
            static function (array $item): void {},
            false,
            self::itemKey(...),
        );

        self::assertSame(1, $asked);
        self::assertSame(1, $stats->getPagesFailed());
        self::assertSame([], $this->waits);
    }

    /** A page that comes back with no items although its listing counts more is asked for once more, in a walk of tied pages too. */
    public function testAnEmptyPageBeforeTheEndOfItsListingIsAskedAgain(): void
    {
        foreach ([null, static fn(array $item): string => 'same'] as $tieKey) {
            $this->waits = [];
            $stats = new MediaServerSyncStats();
            $asked = 0;
            $seen = [];

            $this->writer()->eachPage(
                $stats,
                5,
                static function (int $start, int $limit) use (&$asked): Result {
                    $asked++;

                    return Result::successWithArray(['items' => $asked === 1 ? [] : self::keyed(array_slice(['i1', 'i2', 'i3'], $start, $limit)), 'total' => 3]);
                },
                static function (array $item) use (&$seen): void {
                    $seen[] = $item['Id'];
                },
                false,
                self::itemKey(...),
                tieKey: $tieKey,
            );

            self::assertSame(['i1', 'i2', 'i3'], $seen);
            self::assertSame(0, $stats->getPagesFailed() + $stats->getListingsMoved());
            self::assertSame([SettingsRegistry::MEDIASERVER_PAGE_RETRY_WAIT_SECONDS], $this->waits);
        }
    }

    /** An empty listing and the request that confirms the end of a listing are answers, so nothing is asked again. */
    public function testAnEmptyPageAtTheEndOfItsListingIsNotAskedAgain(): void
    {
        foreach ([['i1', 'i2'], []] as $listing) {
            $this->writer()->eachPage(
                new MediaServerSyncStats(),
                2,
                static fn(int $start): Result => Result::successWithArray(['items' => self::keyed(array_slice($listing, $start, 2)), 'total' => count($listing)]),
                static function (array $item): void {},
                false,
                self::itemKey(...),
            );
        }

        self::assertSame([], $this->waits);
    }

    /**
     * A property of the paging loop: while items join and leave the listing at random places
     * between two pages, every item that stays in the listing for the whole walk is read, or
     * the walk reports that its listing moved. The slow, simple answer it is compared with is
     * the listing's items that never left it, which a reader of the whole listing at once sees.
     */
    public function testEveryItemThatStaysInAMovingListingIsReadOrTheMoveIsReported(): void
    {
        $moved = 0;
        for ($seed = 1; $seed <= 3000; $seed++) {
            mt_srand($seed);
            $nextId = 0;
            $listing = [];
            for ($i = mt_rand(0, 24); $i > 0; $i--) {
                $listing[] = 'i' . $nextId++;
            }
            $pageSize = mt_rand(2, 6);
            $left = [];
            $before = $listing;
            $seen = [];
            $stats = new MediaServerSyncStats();

            $this->writer()->eachPage(
                $stats,
                $pageSize,
                static function (int $start) use (&$listing, &$left, &$nextId, $pageSize): Result {
                    $page = ['items' => array_map(static fn(string $id): array => ['Id' => $id], array_slice($listing, $start, $pageSize)), 'total' => count($listing), 'offset' => $start];
                    for ($change = mt_rand(0, 3); $change > 0; $change--) {
                        if ($listing !== [] && mt_rand(0, 1) === 0) {
                            $at = mt_rand(0, count($listing) - 1);
                            $left[$listing[$at]] = true;
                            array_splice($listing, $at, 1);
                        } else {
                            array_splice($listing, mt_rand(0, count($listing)), 0, ['i' . $nextId++]);
                        }
                    }

                    return Result::successWithArray($page);
                },
                static function (array $item) use (&$seen): void {
                    $seen[] = self::itemKey($item) ?? '';
                },
                false,
                itemKey: static fn(array $item): ?string => is_string($item['Id'] ?? null) ? $item['Id'] : null,
            );

            self::assertSame(0, $stats->getPagesFailed(), sprintf('Seed %d: a listing that moved is no failed page.', $seed));
            if ($stats->getListingsMoved() > 0) {
                $moved++;
                continue;
            }
            $stayed = array_values(array_filter($before, static fn(string $id): bool => !isset($left[$id])));
            self::assertSame([], array_values(array_diff($stayed, $seen)), sprintf('Seed %d: an item that never left the listing was passed over, and the walk reported no move.', $seed));
            self::assertSame(count($seen), count(array_unique($seen)), sprintf('Seed %d: an item was read twice.', $seed));
        }
        self::assertGreaterThan(300, $moved, 'Enough of the walks moved for the property to be tried on both answers.');
        self::assertLessThan(2700, $moved, 'Enough of the walks held still for the property to be tried on both answers.');
    }

    /**
     * The same property for a listing read through {@see MediaServerSatelliteWriter::eachListedItem()},
     * which reads a listing that moved once more: every item that stays in the listing for the
     * whole read is read, or the read counts a failed page, and a listing that moved only once
     * is never a failed page.
     */
    public function testEveryItemThatStaysInAListingReadAgainOnAMoveIsReadOrAPageFails(): void
    {
        $outcomes = ['held still' => 0, 'read again' => 0, 'failed' => 0];
        for ($seed = 1; $seed <= 3000; $seed++) {
            mt_srand($seed);
            $nextId = 0;
            $listing = [];
            for ($i = mt_rand(0, 24); $i > 0; $i--) {
                $listing[] = 'i' . $nextId++;
            }
            $pageSize = mt_rand(2, 6);
            $left = [];
            $before = $listing;
            $seen = [];
            $stats = new MediaServerSyncStats();

            $this->writer()->eachListedItem(
                $stats,
                $pageSize,
                static function (int $start) use (&$listing, &$left, &$nextId, $pageSize): Result {
                    $page = ['items' => self::keyed(array_slice($listing, $start, $pageSize)), 'total' => count($listing), 'offset' => $start];
                    for ($change = mt_rand(0, 3) - 1; $change > 0; $change--) {
                        if ($listing !== [] && mt_rand(0, 1) === 0) {
                            $at = mt_rand(0, count($listing) - 1);
                            $left[$listing[$at]] = true;
                            array_splice($listing, $at, 1);
                        } else {
                            array_splice($listing, mt_rand(0, count($listing)), 0, ['i' . $nextId++]);
                        }
                    }

                    return Result::successWithArray($page);
                },
                static function (array $item) use (&$seen): void {
                    $seen[self::itemKey($item) ?? ''] = true;
                },
                false,
                self::itemKey(...),
                'the list of a test',
            );

            if ($stats->getPagesFailed() > 0) {
                self::assertSame(2, $stats->getListingsMoved(), sprintf('Seed %d: only a listing that moved in both reads is a failed page.', $seed));
                self::assertSame(1, $stats->getPagesFailed(), sprintf('Seed %d: the second move is one failed page.', $seed));
                $outcomes['failed']++;
                continue;
            }
            $outcomes[$stats->getListingsMoved() === 0 ? 'held still' : 'read again']++;
            $stayed = array_values(array_filter($before, static fn(string $id): bool => !isset($left[$id])));
            self::assertSame([], array_values(array_diff($stayed, array_keys($seen))), sprintf('Seed %d: an item that never left the listing was passed over, and no page failed.', $seed));
        }
        foreach ($outcomes as $outcome => $count) {
            self::assertGreaterThan(100, $count, sprintf('Enough reads ended as "%s" for the property to be tried on it.', $outcome));
        }
    }

    /** A listing that moves in the first read and holds still in the second is read in full, with no failed page. */
    public function testAListingThatMovesOnceIsReadAgainAndFailsNothing(): void
    {
        $stats = new MediaServerSyncStats();
        $starts = [];
        $seen = [];
        $listing = array_map(static fn(int $n): string => 'i' . $n, range(0, 9));
        $moved = false;

        $this->writer()->eachListedItem(
            $stats,
            4,
            static function (int $start) use (&$starts, &$listing, &$moved): Result {
                $starts[] = $start;
                $page = ['items' => self::keyed(array_slice($listing, $start, 4)), 'total' => count($listing), 'offset' => $start];
                if (!$moved) {
                    $moved = true;
                    array_splice($listing, 1, 1);
                }

                return Result::successWithArray($page);
            },
            static function (array $item) use (&$seen): void {
                $seen[] = $item['Id'];
            },
            false,
            self::itemKey(...),
            'the list of a test',
        );

        self::assertSame([0, 3, 0, 3, 6], $starts, 'The first read stops at the page that moved, and the second reads the listing from its start.');
        self::assertSame(['i0', 'i1', 'i2', 'i3', 'i0', 'i2', 'i3', 'i4', 'i5', 'i6', 'i7', 'i8', 'i9'], $seen);
        self::assertSame([0, 1], [$stats->getPagesFailed(), $stats->getListingsMoved()]);
    }

    /** A listing that moves in both reads is one failed page, and the warning names the listing. */
    public function testAListingThatMovesInBothReadsIsAFailedPageThatNamesTheListing(): void
    {
        $stats = new MediaServerSyncStats();
        $logger = new \Tests\Support\Logging\SpyLogger();
        $listing = array_map(static fn(int $n): string => 'i' . $n, range(0, 9));

        $this->writer(logger: $logger)->eachListedItem(
            $stats,
            4,
            static function (int $start) use (&$listing): Result {
                $page = ['items' => self::keyed(array_slice($listing, $start, 4)), 'total' => count($listing), 'offset' => $start];
                if ($start === 0) {
                    array_splice($listing, 1, 1);
                }

                return Result::successWithArray($page);
            },
            static function (array $item): void {},
            false,
            self::itemKey(...),
            'Plex\'s list of episodes of the show "Scrubs"',
        );

        self::assertSame([1, 2], [$stats->getPagesFailed(), $stats->getListingsMoved()]);
        self::assertContains(
            'Plex\'s list of episodes of the show "Scrubs" changed again while Tabularr read it once more, so Tabularr read the rest of the list as it stood, counts this read as incomplete, and removes nothing that the list no longer holds.',
            $logger->messagesAt(LogLevel::Warning),
        );
    }

    /**
     * A listing that moves again during its second read is read on to its end, without the
     * overlap check stopping it, so every item the read reaches is read, and the read still counts
     * one failed page so that nothing is removed. Each first page here removes the listing's
     * second item, so the second read finds the listing moved at offset 3 and goes on from there.
     */
    public function testAListingThatMovesInBothReadsIsReadOnToItsEnd(): void
    {
        $stats = new MediaServerSyncStats();
        $starts = [];
        $seen = [];
        $listing = array_map(static fn(int $n): string => 'i' . $n, range(0, 9));

        $this->writer()->eachListedItem(
            $stats,
            4,
            static function (int $start) use (&$starts, &$listing): Result {
                $starts[] = $start;
                $page = ['items' => self::keyed(array_slice($listing, $start, 4)), 'total' => count($listing), 'offset' => $start];
                if ($start === 0) {
                    array_splice($listing, 1, 1);
                }

                return Result::successWithArray($page);
            },
            static function (array $item) use (&$seen): void {
                $seen[] = $item['Id'];
            },
            false,
            self::itemKey(...),
            'the list of a test',
        );

        self::assertSame([0, 3, 0, 3, 6], $starts, 'The second read goes on past the page that moved.');
        self::assertSame(['i0', 'i1', 'i2', 'i3', 'i0', 'i2', 'i3', 'i4', 'i5', 'i6', 'i7', 'i8', 'i9'], $seen, 'Every item to the end of the listing is read, and the item the two pages share is read once.');
        self::assertSame([1, 2], [$stats->getPagesFailed(), $stats->getListingsMoved()]);
    }

    /**
     * A property of the read after a second move: while items join and leave the listing at
     * random places between any two pages, the read through
     * {@see MediaServerSatelliteWriter::eachListedItem()} always goes on until a page reaches the
     * end of the listing as the server then counts it, and stops within a bounded number of pages.
     */
    public function testEveryListedReadGoesOnToTheEndOfItsListing(): void
    {
        $failed = 0;
        for ($seed = 1; $seed <= 3000; $seed++) {
            mt_srand($seed);
            $nextId = 0;
            $listing = [];
            for ($i = mt_rand(0, 30); $i > 0; $i--) {
                $listing[] = 'i' . $nextId++;
            }
            $pageSize = mt_rand(2, 6);
            $reachedTheEnd = false;
            $fetches = 0;
            $stats = new MediaServerSyncStats();

            $this->writer()->eachListedItem(
                $stats,
                $pageSize,
                static function (int $start) use (&$listing, &$nextId, &$reachedTheEnd, &$fetches, $pageSize): Result {
                    $fetches++;
                    $items = array_slice($listing, $start, $pageSize);
                    $reachedTheEnd = $start + count($items) >= count($listing);
                    $page = ['items' => self::keyed($items), 'total' => count($listing), 'offset' => $start];
                    for ($change = mt_rand(0, 3) - 1; $change > 0; $change--) {
                        if ($listing !== [] && mt_rand(0, 1) === 0) {
                            array_splice($listing, mt_rand(0, count($listing) - 1), 1);
                        } else {
                            array_splice($listing, mt_rand(0, count($listing)), 0, ['i' . $nextId++]);
                        }
                    }

                    return Result::successWithArray($page);
                },
                static function (array $item): void {},
                false,
                self::itemKey(...),
                'the list of a test',
            );

            self::assertTrue($reachedTheEnd, sprintf('Seed %d: the read stopped before the end of the listing.', $seed));
            self::assertLessThan(200, $fetches, sprintf('Seed %d: the read did not stop.', $seed));
            if ($stats->getPagesFailed() > 0) {
                $failed++;
            }
        }
        self::assertGreaterThan(100, $failed, 'Enough reads moved twice for the property to be tried on them.');
    }

    /**
     * With item keys, a page after the first starts on the item the page before it ended on, so a
     * listing that held still is read once to its end, each item once.
     */
    public function testAKeyedWalkOverlapsItsPagesByOneItemAndReadsEachItemOnce(): void
    {
        $stats = new MediaServerSyncStats();
        $starts = [];
        $seen = [];
        $listing = array_map(static fn(int $n): string => 'i' . $n, range(0, 9));

        $this->writer()->eachPage(
            $stats,
            4,
            static function (int $start) use (&$starts, $listing): Result {
                $starts[] = $start;

                return Result::successWithArray(['items' => self::keyed(array_slice($listing, $start, 4)), 'total' => 10, 'offset' => $start]);
            },
            static function (array $item) use (&$seen): void {
                $seen[] = $item['Id'];
            },
            false,
            itemKey: self::itemKey(...),
        );

        self::assertSame([0, 3, 6, 9], $starts, 'The page at 6 is full and reaches the total, so one more request confirms the end.');
        self::assertSame($listing, $seen);
        self::assertSame([0, 0], [$stats->getPagesFailed(), $stats->getListingsMoved()]);
    }

    /**
     * Jellyfin and Emby list by sort name, and a rename moves an item at once, which guest 602
     * measured on 2026-11-29. Two renames between two pages, one of an item already read that
     * now sorts last and one of an item not yet read that now sorts first, leave the item at the
     * page boundary in its place, so the walk reads the first item twice and passes over the
     * second. The item read twice shows that the listing moved, so the walk counts a move and is
     * read again rather than passing as a read of the whole listing.
     */
    public function testAnItemTheWalkReadsTwiceCountsAsAMovedListing(): void
    {
        $stats = new MediaServerSyncStats();
        $seen = [];
        $listing = array_map(static fn(int $n): string => 'i' . $n, range(0, 9));

        $this->writer()->eachPage(
            $stats,
            4,
            static function (int $start) use (&$listing): Result {
                if ($start > 0 && $listing[0] === 'i0') {
                    // i1 now sorts last and i8 first, and i3 at the boundary keeps its place.
                    $listing = ['i8', 'i0', 'i2', 'i3', 'i4', 'i5', 'i6', 'i7', 'i9', 'i1'];
                }

                return Result::successWithArray(['items' => self::keyed(array_slice($listing, $start, 4)), 'total' => count($listing), 'offset' => $start]);
            },
            static function (array $item) use (&$seen): void {
                $seen[] = $item['Id'];
            },
            false,
            itemKey: self::itemKey(...),
        );

        self::assertNotContains('i8', $seen, 'the walk passed over the item that moved in front of its place');
        self::assertSame(1, $stats->getListingsMoved(), 'the item read twice shows that the listing moved');
        self::assertSame(0, $stats->getPagesFailed());
    }

    /**
     * Twelve items removed before the second page, as Jellyfin removed twelve episodes of Anime
     * Shows in the production run, end the walk as a moved listing, not a failed page.
     */
    public function testAKeyedWalkWhoseListingMovesStopsAndCountsAMoveNotAFailedPage(): void
    {
        $stats = new MediaServerSyncStats();
        $starts = [];
        $listing = array_map(static fn(int $n): string => 'i' . $n, range(0, 39));

        $this->writer()->eachPage(
            $stats,
            10,
            static function (int $start) use (&$starts, &$listing): Result {
                $starts[] = $start;
                $page = ['items' => self::keyed(array_slice($listing, $start, 10)), 'total' => count($listing)];
                if ($start === 0) {
                    array_splice($listing, 2, 12);
                }

                return Result::successWithArray($page);
            },
            static function (array $item): void {},
            false,
            itemKey: self::itemKey(...),
        );

        self::assertSame([0, 9], $starts, 'The walk stops at the page that moved.');
        self::assertSame([0, 1], [$stats->getPagesFailed(), $stats->getListingsMoved()]);
    }

    /**
     * A page that ends before the total it sends, while it holds fewer items than were asked
     * for, disagrees with its own count, so the keyed walk counts the listing as moved rather
     * than ending as if it had read every item. Both a short first page and a later page that
     * brings only the item it overlaps are such pages.
     */
    public function testAKeyedPageShortOfItsOwnTotalCountsAsMoved(): void
    {
        foreach (['a short first page' => [['a'], ['a']], 'a later page with only its overlap' => [['a', 'b', 'c'], ['c']]] as $case => [$first, $later]) {
            $stats = new MediaServerSyncStats();
            $seen = [];

            $this->writer()->eachPage(
                $stats,
                3,
                static fn(int $start): Result => Result::successWithArray(['items' => self::keyed($start === 0 ? $first : $later), 'total' => 9, 'offset' => $start]),
                static function (array $item) use (&$seen): void {
                    $seen[] = $item['Id'];
                },
                false,
                itemKey: self::itemKey(...),
            );

            self::assertSame([0, 1], [$stats->getPagesFailed(), $stats->getListingsMoved()], $case);
        }
    }

    /**
     * A server that counts fewer items than it lists must not end the walk at its count, because
     * when that count falls on the end of a full page the walk has read exactly as many items as
     * the server counts, and a caller that removes the rows of items the walk did not read would
     * remove the rows of the items past the count. The walk reads on to the end of the listing.
     */
    public function testAListingThatHoldsMoreItemsThanItCountsIsNotReadAsComplete(): void
    {
        $stats = new MediaServerSyncStats();
        $seen = [];
        $listing = array_map(static fn(int $n): string => 'i' . $n, range(0, 9));

        $this->writer()->eachPage(
            $stats,
            4,
            static fn(int $start): Result => Result::successWithArray(['items' => self::keyed(array_slice($listing, $start, 4)), 'total' => 7, 'offset' => $start]),
            static function (array $item) use (&$seen): void {
                $seen[] = $item['Id'];
            },
            false,
            itemKey: self::itemKey(...),
        );

        self::assertSame($listing, $seen, 'The walk reads all 10 items the server lists, not the 7 it counts.');
        self::assertSame([0, 0], [$stats->getPagesFailed(), $stats->getListingsMoved()]);
    }

    /**
     * A listing whose count falls on the end of a full page, and which holds no more than it
     * counts, is read once to its end with one more request that brings only the overlapped item.
     */
    public function testAListingThatEndsOnAFullPageIsConfirmedWithOneMoreRequest(): void
    {
        $stats = new MediaServerSyncStats();
        $starts = [];
        $seen = [];
        $listing = array_map(static fn(int $n): string => 'i' . $n, range(0, 6));

        $this->writer()->eachPage(
            $stats,
            4,
            static function (int $start) use (&$starts, $listing): Result {
                $starts[] = $start;

                return Result::successWithArray(['items' => self::keyed(array_slice($listing, $start, 4)), 'total' => 7, 'offset' => $start]);
            },
            static function (array $item) use (&$seen): void {
                $seen[] = $item['Id'];
            },
            false,
            itemKey: self::itemKey(...),
        );

        self::assertSame([0, 3, 6], $starts);
        self::assertSame($listing, $seen);
        self::assertSame([0, 0], [$stats->getPagesFailed(), $stats->getListingsMoved()]);
    }

    /**
     * The property the removal of stale rows rests on, tried on 6,000 listings in which items
     * join and leave at random places and whose server counts them right, too low, or too high:
     * a walk that reports no move and no failed page, and that read as many items as the server
     * counted before the walk, read every item that was listed before the walk and is still
     * listed after it. A caller removes the rows of the items such a walk did not read, so an
     * item it passed over would lose its rows while the server still lists it.
     */
    public function testAWalkThatPassesAsCompleteReadEveryItemTheServerStillLists(): void
    {
        $proven = 0;
        for ($seed = 50001; $seed <= 56000; $seed++) {
            mt_srand($seed);
            $nextId = 0;
            $listing = [];
            for ($i = mt_rand(0, 24); $i > 0; $i--) {
                $listing[] = 'i' . $nextId++;
            }
            $pageSize = mt_rand(2, 6);
            // The server's count is wrong by the same amount in every answer, as a server that
            // counts items it does not list, or lists items it does not count, would be.
            $miscount = mt_rand(0, 2) === 0 ? mt_rand(-3, 3) : 0;
            $changes = mt_rand(0, 3) === 0;
            $before = $listing;
            $counted = max(0, count($listing) + $miscount);
            $seen = [];
            $stats = new MediaServerSyncStats();

            $this->writer()->eachPage(
                $stats,
                $pageSize,
                static function (int $start) use (&$listing, &$nextId, $pageSize, $miscount, $changes): Result {
                    $page = ['items' => self::keyed(array_slice($listing, $start, $pageSize)), 'total' => max(0, count($listing) + $miscount), 'offset' => $start];
                    for ($change = $changes ? mt_rand(0, 2) : 0; $change > 0; $change--) {
                        if ($listing !== [] && mt_rand(0, 1) === 0) {
                            array_splice($listing, mt_rand(0, count($listing) - 1), 1);
                        } else {
                            array_splice($listing, mt_rand(0, count($listing)), 0, ['i' . $nextId++]);
                        }
                    }

                    return Result::successWithArray($page);
                },
                static function (array $item) use (&$seen): void {
                    $seen[] = self::itemKey($item) ?? '';
                },
                false,
                itemKey: self::itemKey(...),
            );

            if ($stats->getListingsMoved() > 0 || $stats->getPagesFailed() > 0 || count($seen) !== $counted) {
                continue;
            }
            $proven++;
            $stillListed = array_values(array_intersect($before, $listing));
            self::assertSame([], array_values(array_diff($stillListed, $seen)), sprintf(
                'Seed %d: the walk passed as a read of all %d items the server counted, and passed over an item the server still lists (page size %d, count off by %d).',
                $seed,
                $counted,
                $pageSize,
                $miscount,
            ));
        }
        self::assertGreaterThan(1500, $proven, 'Enough of the walks passed as complete for the property to be tried on them.');
    }

    /** An item with no id cannot be checked against the next page, so the walk counts as moved. */
    public function testAKeyedWalkThatMeetsAnItemWithNoIdCountsAsMoved(): void
    {
        $stats = new MediaServerSyncStats();
        $seen = 0;

        $this->writer()->eachPage(
            $stats,
            3,
            static fn(int $start): Result => Result::successWithArray(['items' => [['Id' => 'a'], ['Name' => 'no id'], ['Id' => 'c']], 'total' => 6]),
            static function (array $item) use (&$seen): void {
                $seen++;
            },
            false,
            itemKey: self::itemKey(...),
        );

        self::assertSame([0, 0, 1], [$seen, $stats->getPagesFailed(), $stats->getListingsMoved()]);
    }

    /** A first page whose total the caller does not accept ends the walk with nothing applied. */
    public function testAFirstPageWhoseTotalIsNotAcceptedEndsTheWalkUnread(): void
    {
        $stats = new MediaServerSyncStats();
        $starts = [];
        $seen = 0;
        $totals = [];

        $this->writer()->eachPage(
            $stats,
            2,
            static function (int $start) use (&$starts): Result {
                $starts[] = $start;

                return Result::successWithArray(['items' => [['Id' => 'a'], ['Id' => 'b']], 'total' => 60]);
            },
            static function (array $item) use (&$seen): void {
                $seen++;
            },
            false,
            itemKey: self::itemKey(...),
            acceptsTotal: static function (int $total) use (&$totals): bool {
                $totals[] = $total;

                return $total <= 50;
            },
        );

        self::assertSame([[0], 0, [60], 0, 0], [$starts, $seen, $totals, $stats->getPagesFailed(), $stats->getListingsMoved()]);
    }

    /**
     * @param list<string> $ids
     * @return list<array{Id: string}>
     */
    private static function keyed(array $ids): array
    {
        return array_map(static fn(string $id): array => ['Id' => $id], $ids);
    }

    /** @param array<array-key, mixed> $item */
    private static function itemKey(array $item): ?string
    {
        return is_string($item['Id'] ?? null) ? $item['Id'] : null;
    }

    /** @param array<array-key, mixed> $item */
    private static function tieKey(array $item): string
    {
        return strtolower(is_string($item['SortName'] ?? null) ? $item['SortName'] : '');
    }

    /**
     * One page of a listing sorted by sort name, whose items that share a sort name come in an
     * order that depends on where the page ends, as Jellyfin 10.11 lists tracks: SQLite keeps the
     * first `start + limit` items of a sort, and which items that share a name fall inside that
     * many is decided again for each request.
     *
     * @param list<array<string, string>> $listing sorted by sort name, each item with an `Id` and a `SortName`
     * @return Result<array{items: list<array<array-key, mixed>>, total: int, offset: int}>
     */
    private static function tiedPage(array $listing, int $start, int $limit): Result
    {
        $byName = [];
        foreach ($listing as $item) {
            $byName[strtolower($item['SortName'])][] = $item;
        }
        $ordered = [];
        foreach ($byName as $name => $group) {
            usort($group, static fn(array $a, array $b): int => strcmp(md5($a['Id'] . '|' . ($start + $limit) . '|' . $name), md5($b['Id'] . '|' . ($start + $limit) . '|' . $name)));
            array_push($ordered, ...$group);
        }

        return Result::successWithArray(['items' => array_slice($ordered, $start, $limit), 'total' => count($ordered), 'offset' => $start]);
    }

    /**
     * Jellyfin 10.11 returns the tracks that share a sort name in another order on each page,
     * measured in the lab on 2026-11-29, so a walk that starts each page on the last item read
     * finds another item there and counts a move on a listing nobody changed. With the sort key,
     * each page starts at the first item of the run that shares the last item's name, so the walk
     * reads every item once and sees no move.
     */
    public function testAWalkByTheSortKeyReadsATiedListingOnceWhereTheItemKeyAloneSeesAMove(): void
    {
        $listing = [];
        foreach (range(0, 39) as $n) {
            $listing[] = ['Id' => 'i' . $n, 'SortName' => $n < 6 ? 'A ' . $n : ($n < 30 ? 'Intro' : 'Z ' . $n)];
        }

        $plain = new MediaServerSyncStats();
        $this->writer()->eachPage($plain, 10, static fn(int $start): Result => self::tiedPage($listing, $start, 10), static function (array $item): void {}, false, itemKey: self::itemKey(...));
        self::assertSame(1, $plain->getListingsMoved(), 'the item key alone takes the tied order for a move');

        $stats = new MediaServerSyncStats();
        $seen = [];
        $asked = [];
        $this->writer()->eachPage(
            $stats,
            10,
            static function (int $start, int $limit) use ($listing, &$asked): Result {
                $asked[] = [$start, $limit];

                return self::tiedPage($listing, $start, $limit);
            },
            static function (array $item) use (&$seen): void {
                $seen[] = $item['Id'];
            },
            false,
            itemKey: self::itemKey(...),
            tieKey: self::tieKey(...),
        );

        self::assertEqualsCanonicalizing(array_column($listing, 'Id'), $seen);
        self::assertCount(40, $seen, 'each item once');
        self::assertSame([0, 0], [$stats->getPagesFailed(), $stats->getListingsMoved()]);
        self::assertSame([[0, 10], [5, 11], [5, 21], [5, 41]], $asked, 'each later page starts one place before the run on the item before it, and the run of 24 tracks named Intro fills a page, so its page is asked again with twice the room until the run ends inside it');
    }

    /**
     * Property: on any listing of tied items that nobody changes, the walk by the sort key reads
     * every item exactly once and sees no move, whatever the page size. With one item that sorts
     * last renamed to sort first and one that sorts first renamed to sort last between two pages,
     * which is FIX-SYNC-PICKS's swap cue, it either sees a move or has read every item, so it never
     * passes over an item as a read of the whole listing.
     */
    public function testAWalkByTheSortKeyReadsEveryItemOnceOrSeesAMove(): void
    {
        for ($seed = 1; $seed <= 400; $seed++) {
            mt_srand($seed);
            $count = mt_rand(1, 120);
            $names = mt_rand(1, 12);
            $pageSize = mt_rand(2, 25);
            $listing = [];
            foreach (range(0, $count - 1) as $n) {
                $listing[] = ['Id' => 'i' . $n, 'SortName' => 'n' . str_pad((string) mt_rand(0, $names - 1), 2, '0', STR_PAD_LEFT)];
            }
            usort($listing, static fn(array $a, array $b): int => strcmp($a['SortName'], $b['SortName']));
            $swapAt = $seed % 2 === 0 && $count > 2 ? mt_rand(1, 4) : 0;

            $stats = new MediaServerSyncStats();
            $seen = [];
            $requests = 0;
            $this->writer()->eachPage(
                $stats,
                $pageSize,
                static function (int $start, int $limit) use (&$listing, &$requests, $swapAt): Result {
                    $requests++;
                    if ($requests === $swapAt + 1 && $swapAt > 0) {
                        $listing[0]['SortName'] = 'zz';
                        $listing[count($listing) - 1]['SortName'] = 'a';
                        usort($listing, static fn(array $a, array $b): int => strcmp($a['SortName'], $b['SortName']));
                    }

                    return self::tiedPage($listing, $start, $limit);
                },
                static function (array $item) use (&$seen): void {
                    $seen[] = Cast::toString($item['Id']);
                },
                false,
                itemKey: self::itemKey(...),
                tieKey: self::tieKey(...),
            );

            self::assertLessThan(500, $requests, sprintf('Seed %d: the walk did not stop.', $seed));
            self::assertSame(count($seen), count(array_unique($seen)), sprintf('Seed %d: an item was applied twice.', $seed));
            // A run of 32 pages or more cannot be read with a check, so its walk counts a failed page.
            $tooLong = max(array_count_values(array_column($listing, 'SortName'))) >= 32 * $pageSize;
            if ($swapAt === 0 && $tooLong) {
                self::assertSame([1, 0], [$stats->getPagesFailed(), $stats->getListingsMoved()], sprintf('Seed %d: a run too long to check.', $seed));
            } elseif ($swapAt === 0) {
                self::assertSame([0, 0, $count], [$stats->getPagesFailed(), $stats->getListingsMoved(), count($seen)], sprintf('Seed %d: a listing nobody changed.', $seed));
            } elseif ($stats->getListingsMoved() === 0 && $stats->getPagesFailed() === 0) {
                self::assertCount($count, $seen, sprintf('Seed %d: the walk saw no move, so it read every item.', $seed));
            }
        }
    }

    /**
     * Property: when an item the walk read already is removed between two pages, which moves every
     * later item one place toward the start, a walk by the sort key either sees a move or has read
     * every item the listing still holds. FABLE-SCAN 6 found that a run of equal sort names across
     * the page boundary let one unread item of the run slip below the next page's start with every
     * check passing. Half of the seeds also add an item that sorts last, which keeps the count the
     * listing sends as it was before the removal.
     */
    public function testAWalkByTheSortKeyNeverPassesOverAnItemWhenAnItemItReadIsRemoved(): void
    {
        $passedOver = [];
        for ($seed = 1; $seed <= 600; $seed++) {
            mt_srand($seed);
            $count = mt_rand(6, 120);
            $names = mt_rand(1, 6);
            $pageSize = mt_rand(2, 12);
            $listing = [];
            foreach (range(0, $count - 1) as $n) {
                $listing[] = ['Id' => 'i' . $n, 'SortName' => 'n' . str_pad((string) mt_rand(0, $names - 1), 2, '0', STR_PAD_LEFT)];
            }
            usort($listing, static fn(array $a, array $b): int => strcmp($a['SortName'], $b['SortName']));
            $original = array_column($listing, 'Id');
            $cueAt = mt_rand(1, 4);
            $adds = $seed % 2 === 0;
            $removed = null;

            $stats = new MediaServerSyncStats();
            $seen = [];
            $requests = 0;
            $this->writer()->eachPage(
                $stats,
                $pageSize,
                static function (int $start, int $limit) use (&$listing, &$requests, &$removed, $cueAt, $adds): Result {
                    $requests++;
                    if ($removed === null && $requests > $cueAt && $start > 0) {
                        $at = mt_rand(0, $start - 1);
                        $removed = $listing[$at]['Id'];
                        array_splice($listing, $at, 1);
                        if ($adds) {
                            $listing[] = ['Id' => 'added', 'SortName' => 'zz'];
                        }
                    }

                    return self::tiedPage($listing, $start, $limit);
                },
                static function (array $item) use (&$seen): void {
                    $seen[] = Cast::toString($item['Id']);
                },
                false,
                itemKey: self::itemKey(...),
                tieKey: self::tieKey(...),
            );

            self::assertLessThan(1000, $requests, sprintf('Seed %d: the walk did not stop.', $seed));
            $unread = array_values(array_diff($original, $seen, [$removed]));
            if ($stats->getListingsMoved() === 0 && $stats->getPagesFailed() === 0 && $unread !== []) {
                $passedOver[] = sprintf('seed %d passed over %s', $seed, implode(', ', $unread));
            }
        }

        self::assertSame([], $passedOver, 'a walk that saw no move read every item the listing still held');
    }

    /**
     * Property: while items join and leave a listing of long runs of one sort name at random places
     * between pages, before the walk's place, inside the run it is reading, or after it, and the
     * server sometimes fails a request once, which the walk asks again, or twice, which fails the
     * page, a walk by the sort key never applies an item twice, counts a page that failed twice as
     * failed, and when it sees no move and no failed page has read every item that
     * stayed in the listing from the first page to the last. That is what lets a Jellyfin or Emby
     * library be marked filled only when it is.
     */
    public function testATiedWalkReadsEveryItemThatStayedOrSaysItDidNotWhileItemsJoinAndLeave(): void
    {
        $wrong = [];
        for ($seed = 1; $seed <= 800; $seed++) {
            mt_srand($seed);
            $count = mt_rand(4, 160);
            $names = mt_rand(1, 5);
            $pageSize = mt_rand(2, 16);
            $listing = [];
            for ($n = 0; $n < $count; $n++) {
                $listing[] = ['Id' => 'i' . $n, 'SortName' => 'n' . mt_rand(0, $names - 1)];
            }
            usort($listing, static fn(array $a, array $b): int => strcmp($a['SortName'], $b['SortName']));
            $stayed = array_fill_keys(array_column($listing, 'Id'), true);
            $changes = mt_rand(0, 4);
            $failAt = $seed % 5 === 0 ? mt_rand(1, 6) : 0;
            $failsTwice = $seed % 10 === 0;
            $added = 0;

            $stats = new MediaServerSyncStats();
            $seen = [];
            $requests = 0;
            $this->writer()->eachPage(
                $stats,
                $pageSize,
                static function (int $start, int $limit) use (&$listing, &$requests, &$stayed, &$changes, &$added, $failAt, $failsTwice, $names): Result {
                    $requests++;
                    if ($requests === $failAt || ($failsTwice && $failAt > 0 && $requests === $failAt + 1)) {
                        return Result::runtimeFailure('Operation timed out after 30001 milliseconds with 0 bytes received', LogLevel::Debug)->withCategory('test');
                    }
                    if ($requests > 1 && $changes > 0 && mt_rand(0, 1) === 1) {
                        $changes--;
                        if ($listing !== [] && mt_rand(0, 1) === 1) {
                            $at = mt_rand(0, count($listing) - 1);
                            unset($stayed[$listing[$at]['Id']]);
                            array_splice($listing, $at, 1);
                        } else {
                            $listing[] = ['Id' => 'added' . ++$added, 'SortName' => 'n' . mt_rand(0, $names)];
                            usort($listing, static fn(array $a, array $b): int => strcmp($a['SortName'], $b['SortName']));
                        }
                    }

                    return self::tiedPage($listing, $start, $limit);
                },
                static function (array $item) use (&$seen): void {
                    $seen[] = Cast::toString($item['Id']);
                },
                false,
                itemKey: self::itemKey(...),
                tieKey: self::tieKey(...),
            );

            if ($requests >= 2000) {
                $wrong[] = sprintf('seed %d did not stop', $seed);
            }
            if (count($seen) !== count(array_unique($seen))) {
                $wrong[] = sprintf('seed %d applied an item twice', $seed);
            }
            if ($failsTwice && $failAt > 0 && $requests > $failAt && $stats->getPagesFailed() === 0) {
                $wrong[] = sprintf('seed %d did not count the failed page', $seed);
            }
            $unread = array_values(array_diff(array_keys($stayed), $seen));
            if ($stats->getListingsMoved() === 0 && $stats->getPagesFailed() === 0 && $unread !== []) {
                $wrong[] = sprintf('seed %d saw no move and passed over %s', $seed, implode(', ', $unread));
            }
        }

        self::assertSame([], $wrong);
    }

    /**
     * A walk that read fewer distinct items than the listing counts has not read the whole listing,
     * whatever its pages showed, so it counts as a move, and its caller reads the listing again
     * rather than let a sweeping pass remove the item it did not read. Here the server counts seven
     * items, lists b1 twice on its last page, and never lists b5, so every page passes its checks.
     */
    public function testATiedWalkThatReadsFewerItemsThanTheListingCountsSeesAMove(): void
    {
        $item = static fn(string $id, string $name): array => ['Id' => $id, 'SortName' => $name];
        $pages = [
            '0:4' => [$item('a', 'A'), $item('b1', 'B'), $item('b2', 'B'), $item('b3', 'B')],
            '1:4' => [$item('b2', 'B'), $item('b1', 'B'), $item('b3', 'B'), $item('b4', 'B')],
            '1:8' => [$item('b1', 'B'), $item('b2', 'B'), $item('b3', 'B'), $item('b4', 'B'), $item('b1', 'B'), $item('c', 'C')],
        ];
        $stats = new MediaServerSyncStats();
        $seen = [];

        $this->writer()->eachPage(
            $stats,
            4,
            static function (int $start, int $limit) use ($pages): Result {
                // The page before a later one starts one place early on the item it ended before,
                // so it is looked up by the place the walk keeps reading from.
                $page = $pages[$start . ':' . $limit] ?? $pages[($start + 1) . ':' . ($limit - 1)] ?? null;
                if ($page === null) {
                    return Result::successWithArray(['items' => [], 'total' => 7, 'offset' => $start]);
                }
                if (!isset($pages[$start . ':' . $limit])) {
                    array_unshift($page, ['Id' => 'a', 'SortName' => 'A']);
                }

                return Result::successWithArray(['items' => $page, 'total' => 7, 'offset' => $start]);
            },
            static function (array $item) use (&$seen): void {
                $seen[] = Cast::toString($item['Id']);
            },
            false,
            itemKey: self::itemKey(...),
            tieKey: self::tieKey(...),
        );

        self::assertNotContains('b5', $seen);
        self::assertSame(1, $stats->getListingsMoved(), 'six distinct items read where the listing counts seven');
    }

    /**
     * A run that fills a page past the largest page the walk asks for cannot be read with a
     * check, so the walk stops there and counts a failed page rather than reading on unchecked.
     */
    public function testARunOfTiedItemsPastTheLargestPageCountsAsAFailedPage(): void
    {
        $listing = array_map(static fn(int $n): array => ['Id' => 'i' . $n, 'SortName' => 'Intro'], range(0, 70));
        $stats = new MediaServerSyncStats();

        $this->writer()->eachPage($stats, 2, static fn(int $start, int $limit): Result => self::tiedPage($listing, $start, $limit), static function (array $item): void {}, false, itemKey: self::itemKey(...), tieKey: self::tieKey(...));

        self::assertSame([1, 0], [$stats->getPagesFailed(), $stats->getListingsMoved()], 'a run of 71 with pages of 2 passes 32 times the page');
    }

    /**
     * A page grown for a run of tied items is bounded by its bytes as well as its items, so a run
     * of large items fails its page with a warning before the page outgrows a worker's memory. A
     * Jellyfin stand-in that gave thousands of episodes one sort name grew its page to 8,000 items, about
     * 18 MB, and asked for 16,000, and Finish Media Server Reads died at its memory limit.
     */
    public function testAGrownPageIsBoundedByItsBytesAsWellAsItsItems(): void
    {
        $itemBytes = 100_000;
        $listing = array_map(static fn(int $n): array => ['Id' => 'i' . $n, 'SortName' => 'Intro'], range(0, 299));
        $logger = new \Tests\Support\Logging\SpyLogger();
        $stats = new MediaServerSyncStats();
        $largest = 0;

        $this->writer(logger: $logger)->eachPage(
            $stats,
            10,
            static function (int $start, int $limit) use ($listing, $itemBytes, &$largest): Result {
                $largest = max($largest, $limit);
                $page = self::tiedPage($listing, $start, $limit)->getValue();

                return Result::successWithArray($page + ['bytes' => count($page['items']) * $itemBytes]);
            },
            static function (array $item): void {},
            false,
            itemKey: self::itemKey(...),
            tieKey: self::tieKey(...),
        );

        self::assertLessThanOrEqual(SettingsRegistry::MEDIASERVER_TIED_PAGE_MAX_BYTES, $largest * $itemBytes, 'No page of more bytes than a page may hold is asked for.');
        self::assertSame([1, 0], [$stats->getPagesFailed(), $stats->getListingsMoved()]);
        self::assertCount(1, array_filter(
            $logger->messagesAt(\App\Core\Models\LogLevel::Warning),
            static fn(string $line): bool => str_contains($line, 'share one sort key'),
        ));
    }

    /**
     * The byte bound weighs only a page grown for a run of tied items, so a walk whose sort keys
     * rarely repeat, as a real Jellyfin's and Emby's do, reads pages of any size as before, and the
     * items it stores are the same.
     */
    public function testAPageThatDoesNotGrowIsReadWhateverItsBytes(): void
    {
        $listing = array_map(static fn(int $n): array => ['Id' => 'i' . $n, 'SortName' => 'Title ' . intdiv($n, 3)], range(0, 299));
        $stats = new MediaServerSyncStats();
        $largest = 0;
        $read = [];

        $this->writer()->eachPage(
            $stats,
            10,
            static function (int $start, int $limit) use ($listing, &$largest): Result {
                $largest = max($largest, $limit);
                $page = self::tiedPage($listing, $start, $limit)->getValue();

                return Result::successWithArray($page + ['bytes' => SettingsRegistry::MEDIASERVER_TIED_PAGE_MAX_BYTES * 4]);
            },
            static function (array $item) use (&$read): void {
                $read[] = $item;
            },
            false,
            itemKey: self::itemKey(...),
            tieKey: self::tieKey(...),
        );

        self::assertSame([0, 0], [$stats->getPagesFailed(), $stats->getListingsMoved()]);
        self::assertSame(300, count(array_unique(array_map(self::itemKey(...), $read))), 'Every item is read.');
        self::assertLessThanOrEqual(11, $largest, 'No page grows past the page and the item before the run.');
    }

    /**
     * A listing that sends no total is read on until a page holds fewer items than asked, and the
     * run counts as partial, so the sweep that follows deletes nothing.
     */
    public function testAListingWithNoTotalIsReadToAShortPageAndMarksTheRunPartial(): void
    {
        $stats = new MediaServerSyncStats();
        $starts = [];
        $seen = [];
        $listing = ['i0', 'i1', 'i2', 'i3', 'i4'];

        $this->writer()->eachPage(
            $stats,
            2,
            static function (int $start) use (&$starts, $listing): Result {
                $starts[] = $start;

                return Result::successWithArray(['items' => self::keyed(array_slice($listing, $start, 2)), 'total' => null]);
            },
            static function (array $item) use (&$seen): void {
                $seen[] = $item['Id'];
            },
            false,
            self::itemKey(...),
        );

        self::assertSame([[0, 1, 2, 3, 4], $listing, 1], [$starts, $seen, $stats->getPagesFailed()]);
    }

    /**
     * A server or a cache in front of it that answers every page with the first one says so in
     * the offset it reports, and the walk stops there rather than taking the repeats for the rest.
     */
    public function testAPageAtAnotherOffsetThanAskedFailsThePage(): void
    {
        $stats = new MediaServerSyncStats();
        $seen = [];

        $this->writer()->eachPage(
            $stats,
            2,
            static fn(int $start): Result => Result::successWithArray(['items' => self::keyed(['i1', 'i2']), 'total' => 6, 'offset' => 0]),
            static function (array $item) use (&$seen): void {
                $seen[] = $item['Id'];
            },
            false,
            self::itemKey(...),
        );

        self::assertSame(['i1', 'i2'], $seen, 'The repeated page is not taken for the next one.');
        self::assertSame(1, $stats->getPagesFailed());
    }

    /** A listing that stays put walks to its end as a complete run. */
    public function testAStableListingWithOffsetsStaysComplete(): void
    {
        $stats = new MediaServerSyncStats();
        $seen = [];
        $listing = ['i0', 'i1', 'i2', 'i3', 'i4'];

        $this->writer()->eachPage(
            $stats,
            2,
            static fn(int $start): Result => Result::successWithArray(['items' => self::keyed(array_slice($listing, $start, 2)), 'total' => 5, 'offset' => $start]),
            static function (array $item) use (&$seen): void {
                $seen[] = $item['Id'];
            },
            false,
            self::itemKey(...),
        );

        self::assertSame($listing, $seen);
        self::assertSame(0, $stats->getPagesFailed());
    }

    /** Each page reports how long the server took to answer it, which the slow-server note reads. */
    public function testEachPageReportsHowLongTheServerTookToAnswer(): void
    {
        $clock = new \Tests\Support\Clock\SettableMonotonicClock();
        $answeredIn = [];

        $this->writer(clock: $clock)->eachPage(
            new MediaServerSyncStats(),
            2,
            static function (int $start) use ($clock): Result {
                $clock->advance($start === 0 ? 31.5 : 1.0);

                return Result::successWithArray(['items' => self::keyed(array_slice(['i0', 'i1', 'i2'], $start, 2)), 'total' => 3]);
            },
            static function (array $item): void {},
            false,
            self::itemKey(...),
            static function (int $start, int $total, float $seconds) use (&$answeredIn): void {
                $answeredIn[] = $seconds;
            },
        );

        self::assertSame([31.5, 1.0], $answeredIn);
    }

    /**
     * Pagination ends once a page reaches the reported total and a last request, which starts on
     * the last item read, brings nothing after it.
     */
    public function testPaginationEndsAtTheReportedTotal(): void
    {
        $stats = new MediaServerSyncStats();
        $starts = [];

        $this->writer()->eachPage(
            $stats,
            2,
            static function (int $start) use (&$starts): Result {
                $starts[] = $start;
                return Result::successWithArray(['items' => self::keyed(array_slice(['i0', 'i1', 'i2', 'i3'], $start, 2)), 'total' => 4]);
            },
            static function (array $item): void {},
            true,
            self::itemKey(...),
        );

        self::assertSame([0, 1, 2, 3], $starts);
        self::assertSame(0, $stats->getPagesFailed());
    }

    /** Title and volume writes retain matched rows and record their work for the merge. */
    public function testTitleAndVolumeWritesRetainTheirRowsAndCounts(): void
    {
        $this->seedTitleChain(1, '/media/Show', '/media/Show/episode.mkv');
        $volume = (int) $this->db()->querySingle('SELECT id FROM media_volumes WHERE media_title_id = 1');
        $run = $this->syncRun();
        $writer = $this->writer();
        $writer->writeTitle($run, 1, ['remote_id' => 'show', 'title' => 'Show']);
        $writer->writeVolumes($run, [
            ['media_volume_id' => $volume, 'data' => ['remote_id' => 'season', 'remote_library_id' => '1', 'guid' => 'guid', 'title' => 'Season', 'summary' => 'Summary', 'remote_added_at' => '2026-01-01 00:00:00', 'remote_updated_at' => '2026-02-01 00:00:00']],
        ]);
        self::assertSame(1, $run->stats->getTitles());
        self::assertSame(1, $run->stats->getGroups());
        self::assertSame([1], $run->stats->getTouchedTitleIds());
        self::assertSame('Show', $this->scalar('SELECT title FROM mediaserver_titles'));
        self::assertSame([
            'media_volume_id' => $volume, 'service' => 'plex', 'remote_library_id' => '1', 'guid' => 'guid',
            'title' => 'Season', 'summary' => 'Summary', 'remote_added_at' => '2026-01-01 00:00:00',
            'remote_updated_at' => '2026-02-01 00:00:00',
        ], $this->db()->querySingle('SELECT media_volume_id, service, remote_library_id, guid, title, (SELECT value FROM shared_strings WHERE id = summary_id) AS summary, remote_added_at, remote_updated_at FROM mediaserver_volumes', true));
        $writer->writeVolumes($run, []);
        self::assertSame(1, $run->stats->getGroups());
    }

    /** Every fetched page commits its writes and reports the next offset. */
    public function testPageWorkCommitsAndPublishesEachPageOffset(): void
    {
        $this->seedTitleChain(1, '/media/Film', '/media/Film/file.mkv');
        $run = $this->syncRun();
        $writer = $this->writer();
        $offsets = [];

        $writer->eachPage(
            $run->stats,
            2,
            static fn(int $start): Result => Result::successWithArray(['items' => self::keyed(array_slice(['a', 'b', 'c'], $start, 2)), 'total' => 3]),
            static function (array $item) use ($writer, $run): void {
                $writer->writeTitle($run, 1, ['remote_id' => \App\Core\Utils\Cast::toString($item['Id']), 'title' => 'Film']);
            },
            true,
            self::itemKey(...),
            static function (int $start, int $total) use (&$offsets): void {
                $offsets[] = [$start, $total];
            },
        );

        self::assertSame(3, $this->rowCount('SELECT COUNT(*) FROM mediaserver_titles'));
        self::assertSame(3, $run->stats->getTitles());
        self::assertSame([[2, 3], [3, 3]], $offsets);
        self::assertSame(0, $run->stats->getPagesFailed());
    }

    /** An exhausted listing opens no transaction because it has no writes to commit. */
    public function testAnEmptyTailOpensNoTransactionInsideAnExistingTransaction(): void
    {
        $database = $this->mainDatabase();
        $db = $database->getDb();
        self::assertTrue($db->exec('BEGIN IMMEDIATE'));
        $stats = new MediaServerSyncStats();
        $items = [];
        try {
            $this->writer($database)->eachPage(
                $stats,
                2,
                static fn(int $start): Result => Result::successWithArray(['items' => [], 'total' => 0]),
                static function (array $item) use (&$items): void {
                    $items[] = $item;
                },
                true,
                self::itemKey(...),
            );
            self::assertSame([], $items);
            self::assertSame(0, $stats->getPagesFailed());
        } finally {
            $db->exec('ROLLBACK');
        }
    }

    /** A refused transaction prevents page work and vetoes the stale sweep. */
    public function testARefusedPageTransactionSkipsTheWorkAndMarksThePageFailed(): void
    {
        $database = $this->mainDatabase();
        $db = $database->getDb();
        self::assertTrue($db->exec('BEGIN IMMEDIATE'));
        $stats = new MediaServerSyncStats();
        $ran = false;
        $logger = new \Tests\Support\Logging\SpyLogger();
        try {
            $this->writer($database, logger: $logger)->inPageTransaction($stats, static function () use (&$ran): void {
                $ran = true;
            });
            self::assertFalse($ran);
            self::assertSame(1, $stats->getPagesFailed());
            // The Events page shows the line, so it says in whole sentences what happened and what follows.
            self::assertContains(
                'Tabularr could not save the items of a page it read from a media server, because the database did not take the write, so this read removes nothing it could not check, and the next run reads those items again.',
                $logger->messagesAt(LogLevel::Warning),
            );
        } finally {
            $db->exec('ROLLBACK');
        }
    }

    /**
     * Refused satellite writes veto the sweep in both transaction modes and at both failure stages.
     * @param 'file'|'title'|'entry' $kind
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('satelliteWriteFailures')]
    public function testARefusedSatelliteWriteMarksTheRunPartial(string $kind, bool $batch, bool $prepare): void
    {
        $this->seedTitleChain(1, '/media/Film', '/media/Film/file.mkv');
        $db = $this->db();
        $entryId = (int) $db->querySingle('SELECT id FROM media_entries WHERE media_title_id = 1');
        $volumeId = (int) $db->querySingle('SELECT id FROM media_volumes WHERE media_title_id = 1');
        self::assertTrue($db->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, created_at) VALUES ({$entryId}, 1, 1, '2000-01-01 00:00:00')"));
        $table = match ($kind) {
            'file' => 'mediaserver_files',
            'title' => 'mediaserver_titles',
            'entry' => 'mediaserver_entries',
        };
        if ($prepare) {
            self::assertTrue($db->exec("DROP TABLE {$table}"));
        } else {
            self::assertTrue($db->exec("CREATE TRIGGER reject_satellite BEFORE INSERT ON {$table} BEGIN SELECT RAISE(FAIL, 'write refused'); END"));
        }
        $run = $this->syncRun();
        $writer = $this->writer();
        $writer->eachPage(
            $run->stats,
            2,
            static fn(int $start): Result => Result::successWithArray(['items' => self::keyed(['x']), 'total' => 1]),
            function (array $item) use ($writer, $run, $kind, $entryId, $volumeId): void {
                if ($kind === 'file') {
                    $writer->writeFiles($run, [['path' => '/media/Film/file.mkv', 'data' => ['remote_file_id' => 'file']]]);
                    return;
                }
                if ($kind === 'title') {
                    $writer->writeTitle($run, 1, ['remote_id' => 'title']);
                    return;
                }
                $writer->writeEntry($run, [$this->target([$entryId], $entryId, $volumeId)], 1, ['remote_id' => 'entry']);
            },
            $batch,
            self::itemKey(...),
        );
        self::assertSame(1, $run->stats->getPagesFailed());
        self::assertSame(0, $run->stats->getFiles());
        self::assertSame(0, $run->stats->getTitles());
        self::assertSame(0, $run->stats->getMembers());
        if (!$prepare) {
            self::assertSame(0, $this->rowCount("SELECT COUNT(*) FROM {$table}"));
        }
        self::assertTrue($db->exec('BEGIN IMMEDIATE'));
        self::assertTrue($db->exec('ROLLBACK'));
    }

    /** @return iterable<string, array{'file'|'title'|'entry', bool, bool}> */
    public static function satelliteWriteFailures(): iterable
    {
        foreach (['file', 'title', 'entry'] as $kind) {
            foreach ([false, true] as $batch) {
                foreach ([false, true] as $prepare) {
                    yield $kind . ($batch ? ' batched' : ' unbatched') . ($prepare ? ' prepare' : ' execute') => [$kind, $batch, $prepare];
                }
            }
        }
    }

    /** A failed statement rolls back the page's earlier successful writes. */
    public function testARefusedWriteRollsBackTheRestOfItsPage(): void
    {
        $this->seedTitleChain(1, '/media/Film', '/media/Film/file.mkv');
        self::assertTrue($this->db()->exec("CREATE TRIGGER reject_satellite BEFORE INSERT ON mediaserver_files BEGIN SELECT RAISE(FAIL, 'write refused'); END"));
        $run = $this->syncRun();
        $writer = $this->writer();
        $writer->inPageTransaction($run->stats, static function () use ($writer, $run): void {
            $writer->writeTitle($run, 1, ['remote_id' => 'title']);
            $writer->writeFiles($run, [['path' => '/media/Film/file.mkv', 'data' => ['remote_file_id' => 'file']]]);
        });
        self::assertSame(1, $run->stats->getPagesFailed());
        self::assertSame(0, $this->rowCount('SELECT COUNT(*) FROM mediaserver_titles'));
        self::assertSame(0, $this->rowCount('SELECT COUNT(*) FROM mediaserver_files'));
    }

    /** Volume failures veto the sweep and roll back earlier writes in the volume batch. */
    #[\PHPUnit\Framework\Attributes\DataProvider('volumeWriteFailures')]
    public function testARefusedVolumeWriteMarksTheRunPartial(bool $prepare): void
    {
        $this->seedTitleChain(1, '/media/Show', '/media/Show/episode.mkv');
        $volumeId = (int) $this->db()->querySingle('SELECT id FROM media_volumes WHERE media_title_id = 1');
        if ($prepare) {
            self::assertTrue($this->db()->exec('DROP TABLE mediaserver_volumes'));
        } else {
            self::assertTrue($this->db()->exec("CREATE TRIGGER reject_volume BEFORE INSERT ON mediaserver_volumes WHEN NEW.remote_id = 'refused' BEGIN SELECT RAISE(FAIL, 'write refused'); END"));
        }
        $run = $this->syncRun();
        $this->writer()->writeVolumes($run, [
            ['media_volume_id' => $volumeId, 'data' => ['remote_id' => 'first']],
            ['media_volume_id' => $volumeId, 'data' => ['remote_id' => 'refused']],
        ]);
        self::assertGreaterThan(0, $run->stats->getPagesFailed());
        if (!$prepare) {
            self::assertSame(0, $this->rowCount('SELECT COUNT(*) FROM mediaserver_volumes'));
        }
    }

    /** @return iterable<string, array{bool}> */
    public static function volumeWriteFailures(): iterable
    {
        yield 'prepare' => [true];
        yield 'execute' => [false];
    }

    /**
     * A successful page after a failed page still commits its own writes. The first page's refused
     * write rolls back that whole page, and the second page applies the one item it brings.
     */
    public function testALaterPageCommitsAfterAnEarlierWriteFailure(): void
    {
        $this->seedTitleChain(1, '/media/Film', '/media/Film/file.mkv');
        self::assertTrue($this->db()->exec("CREATE TRIGGER reject_title BEFORE INSERT ON mediaserver_titles WHEN NEW.remote_id = '0' BEGIN SELECT RAISE(FAIL, 'write refused'); END"));
        $run = $this->syncRun();
        $writer = $this->writer();

        $writer->eachPage(
            $run->stats,
            2,
            static fn(int $start): Result => Result::successWithArray(['items' => self::keyed(array_slice(['0', '1', '2'], $start, 2)), 'total' => 3]),
            static function (array $item) use ($writer, $run): void {
                $writer->writeTitle($run, 1, ['remote_id' => \App\Core\Utils\Cast::toString($item['Id'])]);
            },
            true,
            self::itemKey(...),
        );

        self::assertSame(1, $run->stats->getPagesFailed());
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM mediaserver_titles'));
        self::assertSame('2', $this->scalar('SELECT remote_id FROM mediaserver_titles'));
    }

    /** @var array<int, list<string>> The paths of the files each series' kept read of the server holds, by title. */
    private array $keptPaths = [];

    private ?\App\MediaServer\Repositories\MediaServerLeftFolderRepository $leftFolders = null;

    /**
     * A pass that sees a file at a folder a title left when Tabularr renamed it notes that folder once,
     * so the server is asked to drop the old path, and reads the folders once for the whole pass. A
     * file Tabularr does not track anywhere else notes nothing (806 5, 818).
     */
    public function testAFileAtAFolderATitleLeftIsNotedOnce(): void
    {
        $this->seedTitleChain(10, '/media/New', '/media/New/Season 01/a.mkv');
        $noted = [];
        $reads = 0;
        $left = self::createStub(\App\MediaServer\Repositories\MediaServerLeftFolderRepository::class);
        $left->method('unseen')->willReturnCallback(static function (int $connectionId) use (&$reads): Result {
            $reads++;

            return Result::successWithArray(['/media/Old']);
        });
        $left->method('noteListed')->willReturnCallback(static function (int $connectionId, string $folder) use (&$noted): Result {
            $noted[] = [$connectionId, $folder];

            return Result::success();
        });
        $this->leftFolders = $left;
        $run = $this->syncRun();

        $this->writer()->writeFiles($run, [
            ['path' => '/media/New/Season 01/a.mkv', 'data' => ['remote_file_id' => '1', 'remote_id' => '100']],
            ['path' => '/media/Older/Season 01/a.mkv', 'data' => ['remote_file_id' => '2', 'remote_id' => '101']],
            ['path' => '/media/Old/Season 01/a.mkv', 'data' => ['remote_file_id' => '3', 'remote_id' => '100']],
            ['path' => '/media/Old/Season 01/b.mkv', 'data' => ['remote_file_id' => '4', 'remote_id' => '102']],
        ]);

        self::assertSame([[[1, '/media/Old']], 1], [$noted, $reads]);
        self::assertSame(3, $run->stats->getUnmatchedFiles());
    }

    /** @var list<array{int, list<int>}> The kept reads each sync forgot: the connection and the titles. */
    private array $forgottenKept = [];

    private function keptOrders(): \App\MediaServer\EpisodeOrders\KeptOrderRepository
    {
        $kept = self::createStub(\App\MediaServer\EpisodeOrders\KeptOrderRepository::class);
        $kept->method('keptPaths')->willReturnCallback(fn(): Result => Result::successWithArray($this->keptPaths));
        $kept->method('forget')->willReturnCallback($this->forgetKept(...));

        return $kept;
    }

    /**
     * Records which kept reads a sync forgot.
     *
     * @param list<int> $titleIds
     * @return Result<int>
     */
    private function forgetKept(int $connectionId, array $titleIds): Result
    {
        $this->forgottenKept[] = [$connectionId, $titleIds];

        return Result::successWithInt(count($titleIds));
    }

    /** The page transaction and every satellite repository share one database connection. */
    private function writer(?\App\Core\Database\MainDatabase $database = null, ?\App\Core\Utils\MonotonicClock $clock = null, ?LoggerInterface $logger = null): MediaServerSatelliteWriter
    {
        $logger ??= self::createStub(LoggerInterface::class);
        $database ??= $this->mainDatabase();
        $factory = new SqliteRunnerFactory();

        return new MediaServerSatelliteWriter(
            new \App\MediaServer\Repositories\MediaServerTitleRepository($database, $factory, $logger),
            new \App\MediaServer\Repositories\MediaServerVolumeRepository($database, $factory, $logger),
            new \App\MediaServer\Repositories\MediaServerEntryRepository($database, $factory, $logger),
            new \App\MediaServer\Repositories\MediaServerFileRepository($database, $factory, $logger),
            new \App\MediaServer\Repositories\MediaServerTargetRepository($database, $factory, $logger, self::createStub(\App\Library\Exclusions\ScanExclusionPolicyFactory::class)),
            new \App\MediaServer\Repositories\MediaServerAnotherWorkRepository($database, $factory, $logger, new \App\Library\Identity\PeopleRepository($database, $factory, $logger), self::createStub(\App\MetadataProvider\MetadataProviderIdChanges::class), new \App\Library\Merge\MediaTitleOwedMergeRepository($database, $logger, $factory, new \App\Library\Owed\OwedWorkLedger($database, $logger, $factory))),
            new MediaWriteTransaction($database, $logger, $factory),
            new ResultHandler($logger),
            $logger,
            $this->keptOrders(),
            $this->leftFolders ?? new \Tests\Support\MediaServer\NoLeftFolders(),
            $clock ?? new \App\Core\Utils\SystemMonotonicClock(),
            function (int $seconds): void {
                $this->waits[] = $seconds;
            },
        );
    }

    /** @param list<string> $servedPaths */
    /**
     * Writes the file, title and season of each title under one name, and returns what
     * writeTitle() did with each.
     *
     * @param list<int> $titleIds
     * @param array<int, int> $volumes title id to its volume id
     * @return array<int, MediaServerTitleWrite>
     */
    private function writeNamed(MediaServerSyncRun $run, string $name, array $titleIds, array $volumes): array
    {
        $writer = $this->writer();
        $results = [];
        foreach ($titleIds as $titleId) {
            $path = match ($titleId) {
                10 => '/media/In/in.mkv',
                11 => '/media/Out/out.mkv',
                default => '/media/New/new.mkv',
            };
            $writer->writeFiles($run, [['path' => $path, 'data' => ['remote_file_id' => "f{$titleId}", 'remote_id' => "{$titleId}", 'edition_title' => $name]]]);
            $results[$titleId] = $writer->writeTitle($run, $titleId, ['remote_id' => "t{$titleId}", 'title' => $name]);
            if (isset($volumes[$titleId])) {
                $writer->writeVolumes($run, [['media_volume_id' => $volumes[$titleId], 'data' => ['remote_id' => "v{$titleId}", 'title' => $name]]]);
            }
        }

        return $results;
    }

    /** @return array<string, string> the first column to the second, row by row */
    private function pairs(string $sql): array
    {
        $out = [];
        $rows = $this->db()->query($sql);
        while ($rows !== false && ($row = $rows->fetchArray(SQLITE3_NUM)) !== false) {
            $out[\App\Core\Utils\Cast::toString($row[0])] = \App\Core\Utils\Cast::toString($row[1]);
        }

        return $out;
    }

    /**
     * @param list<string> $servedPaths
     * @param list<string>|null $scopePaths
     */
    private function syncRun(array $servedPaths = ['/media'], ?array $scopePaths = null, bool $sweep = true): MediaServerSyncRun
    {
        return MediaServerSyncRun::start(
            new Connection('plex_main', 'Plex', 'plex', true, 'plex.local', 32400, false, '', 'tok', ''),
            1,
            MediaServerService::from('plex'),
            'http://plex.local:32400',
            'tok',
            new MediaServerSyncStats(),
            new NullWorkProgress(),
            $scopePaths,
            $sweep,
            false,
            MusicSectionMode::Include,
            $servedPaths,
            new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger()),
        );
    }

    /**
     * @param list<int> $entryIds
     * @return array{media_file_id: int, media_title_id: int, media_entry_ids: list<int>, primary_media_entry_id: int|null, media_volume_id: int|null}
     */
    private function target(array $entryIds, int $primaryEntryId, int $volumeId): array
    {
        return [
            'media_file_id'          => 1,
            'media_title_id'         => 50,
            'media_entry_ids'        => $entryIds,
            'primary_media_entry_id' => $primaryEntryId,
            'media_volume_id'        => $volumeId,
        ];
    }

    /** @param list<int> $entryIds */
    private function linkItem(int $itemId, array $entryIds, int $part = 1): void
    {
        $old = self::OLD;
        $this->db()->exec("INSERT INTO media_items (id, media_title_id, part_number, created_at, updated_at) VALUES ({$itemId}, 50, {$part}, '{$old}', '{$old}')");
        foreach ($entryIds as $position => $entryId) {
            $this->db()->exec('INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES ('
                . $entryId . ', ' . $itemId . ", 50, " . ($position + 1) . ", '{$old}')");
        }
    }

    /**
     * Seeds a title, a volume and two entries, E01 and E02, and returns
     * [entryOneId, entryTwoId, volumeId].
     *
     * @return array{0: int, 1: int, 2: int}
     */
    private function seedTwoEntryCombinedItem(): array
    {
        $db = $this->db();
        $old = self::OLD;
        $db->exec("INSERT INTO media_titles (id, title, title_path, created_at, updated_at) VALUES (50, 'Combined Show', '/media/Show', '{$old}', '{$old}')");
        $db->exec("INSERT INTO media_volumes (media_title_id, number, created_at, updated_at) VALUES (50, 1, '{$old}', '{$old}')");
        $volumeId = (int) $db->lastInsertRowID();
        $db->exec("INSERT INTO media_entries (media_volume_id, media_title_id, number, created_at, updated_at) VALUES ({$volumeId}, 50, 1, '{$old}', '{$old}')");
        $entryOne = (int) $db->lastInsertRowID();
        $db->exec("INSERT INTO media_entries (media_volume_id, media_title_id, number, created_at, updated_at) VALUES ({$volumeId}, 50, 2, '{$old}', '{$old}')");
        $entryTwo = (int) $db->lastInsertRowID();

        return [$entryOne, $entryTwo, $volumeId];
    }
}
