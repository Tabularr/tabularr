<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Identity;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\RowCast;
use App\Library\Identity\MediaIdentityPurgeRepository;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\ValueObjects\TitleMetadata;
use PHPUnit\Framework\TestCase;
use SQLite3;
use Tests\Support\AssertsResults;
use Tests\Support\MainDatabaseWrites;
use Tests\Support\MigrationStates;
use Tests\Support\RuntimeAttachment;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Tests the media_item identity semantics of the explicit title-item and
 * entry-item paths, plus createMediaItem.
 *
 * Regression background: files whose episode could not be parsed all fell
 * back to the shared title-level media_item, merging hundreds of unrelated
 * episodes into one identity, and a later successful parse then stamped a
 * specific episode id onto that shared item (update-episode-link branch,
 * now removed).
 */
final class MediaIdentityRepositoryTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use AssertsResults;

    private string $tempDir;
    private string $now = '2026-07-03T10:00:00Z';

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('repo-item');
        $this->runMigration();
    }

    public function testAnEpisodeNoFileHoldsKeepsOneLine(): void
    {
        $repo = $this->createMediaIdentityRepository();
        $titleId = self::assertSucceeded($repo->createTitle($this->titleMetadata('/lib/Show'), $this->now));
        $groupId = $repo->findOrCreateMediaVolume($titleId, 1, $this->now);
        $memberId = $repo->findOrCreateMediaEntry($titleId, $groupId, 2, $this->now);
        self::assertNotNull($memberId);

        $firstResult = $repo->lineForEntries($titleId, [$memberId], 1, $this->now);
        $secondResult = $repo->lineForEntries($titleId, [$memberId], 1, $this->now);
        self::assertTrue($firstResult->isSuccess());
        self::assertTrue($secondResult->isSuccess());
        $first = $firstResult->getValue();
        $second = $secondResult->getValue();

        self::assertGreaterThan(0, $first);
        self::assertSame($first, $second, 'Same (title, member) must resolve to the same media_item.');
    }

    /** A second video of an episode is a second physical file, so it starts a line of versions of its own, linked to the same episode. */
    public function testASecondVideoOfAnEpisodeStartsALineOfItsOwn(): void
    {
        [$repo, $db, $titleId, $entryId] = $this->episode();
        $first = self::assertSucceeded($repo->lineForEntries($titleId, [$entryId], 1, $this->now));
        $this->insertFile($db, $first, $this->onDisk('Show - S01E02 - 1080p.mkv'));

        $second = self::assertSucceeded($repo->lineForEntries($titleId, [$entryId], 1, $this->now));

        self::assertNotSame($first, $second);
        self::assertSame([[$entryId, 1]], $this->linksOf($db, $second));
        self::assertSame('entry', $this->itemKind($second));
    }

    /** A line whose videos are gone, as after an upgrade, takes the next video of its episodes as its next version. */
    public function testAVideoContinuesALineOfItsEpisodesThatHoldsNoLiveVideo(): void
    {
        [$repo, $db, $titleId, $entryId] = $this->episode();
        $line = self::assertSucceeded($repo->lineForEntries($titleId, [$entryId], 1, $this->now));
        $old = $this->insertFile($db, $line, '/lib/Show/Season 01/Show - S01E02 - 720p.mkv');
        $this->insertFile($db, $line, '/lib/Show/Season 01/Show - S01E02 - 720p.en.srt');
        self::assertTrue($db->exec("UPDATE media_files SET deleted_at = '{$this->now}', deleted_reason = 'missing' WHERE id = {$old}"));

        self::assertSame($line, self::assertSucceeded($repo->lineForEntries($titleId, [$entryId], 1, $this->now)));
    }

    /** Only a line of the very episodes, in their order, and of the same part is continued. */
    public function testALineOfOtherEpisodesOrAnotherPartIsNotContinued(): void
    {
        [$repo, $db, $titleId, $entryId] = $this->episode();
        $otherId = $repo->findOrCreateMediaEntry($titleId, $repo->findOrCreateMediaVolume($titleId, 1, $this->now), 3, $this->now);
        self::assertNotNull($otherId);
        $both = self::assertSucceeded($repo->lineForEntries($titleId, [$entryId, $otherId], 1, $this->now));
        $partTwo = self::assertSucceeded($repo->lineForEntries($titleId, [$entryId], 2, $this->now));

        $single = self::assertSucceeded($repo->lineForEntries($titleId, [$entryId], 1, $this->now));
        $reversed = self::assertSucceeded($repo->lineForEntries($titleId, [$otherId, $entryId], 1, $this->now));

        self::assertCount(4, array_unique([$both, $partTwo, $single, $reversed]));
        self::assertSame([[$entryId, 1], [$otherId, 2]], $this->linksOf($db, $both));
        self::assertSame([[$otherId, 1], [$entryId, 2]], $this->linksOf($db, $reversed));
    }

    /** A film's second copy starts a line of its own on the title, and a film whose copy is gone continues it. */
    public function testASecondCopyOfAFilmStartsALineOfItsOwn(): void
    {
        $repo = $this->createMediaIdentityRepository();
        $db = $this->createDatabaseConnection();
        $titleId = self::assertSucceeded($repo->createTitle($this->titleMetadata('/movies/Film (2001)', 'movie'), $this->now));
        $first = self::assertSucceeded($repo->lineForTitle($titleId, 1, $this->now));
        $file = $this->insertFile($db, $first, $this->onDisk('Film (2001).mkv'));

        $second = self::assertSucceeded($repo->lineForTitle($titleId, 1, $this->now));
        self::assertTrue($db->exec("UPDATE media_files SET deleted_at = '{$this->now}', deleted_reason = 'missing' WHERE id = {$file}"));
        $third = self::assertSucceeded($repo->lineForTitle($titleId, 1, $this->now));

        self::assertNotSame($first, $second);
        self::assertSame('title', $this->itemKind($second));
        self::assertSame($first, $third);
    }

    /** A Sonarr upgrade under a new name is found before the scan marks the old path missing, and it is the old file's next version. */
    public function testALineWhoseLiveFileIsGoneFromTheDiskTakesTheNextVideo(): void
    {
        [$repo, $db, $titleId, $entryId] = $this->episode();
        $line = self::assertSucceeded($repo->lineForEntries($titleId, [$entryId], 1, $this->now));
        $this->insertFile($db, $line, $this->tempDir . '/Show - S01E02 - 720p.mkv');

        self::assertSame($line, self::assertSucceeded($repo->lineForEntries($titleId, [$entryId], 1, $this->now)));
    }

    /** A title folder renamed outside Tabularr is scanned as a new title, and the old title's line joins the line its moved file took. */
    public function testAMergedLineContinuesTheLineOfItsMovedFileAndNoCopy(): void
    {
        [$repo, $db, $titleId, $entryId] = $this->episode();
        $moved = self::assertSucceeded($repo->lineForEntries($titleId, [$entryId], 1, $this->now));
        $this->insertFile($db, $moved, $this->onDisk('Show - S01E02.mkv'));
        $copy = self::assertSucceeded($repo->newLineForEntries($titleId, [$entryId], 1, $this->now));
        $this->insertFile($db, $copy, $this->onDisk('Show - S01E02 - 2160p.mkv'));
        self::assertTrue($db->exec("UPDATE media_files SET edge_hash = X'01', file_size = 7 WHERE media_item_id = {$moved}"));
        self::assertTrue($db->exec("UPDATE media_files SET edge_hash = X'02', file_size = 7 WHERE media_item_id = {$copy}"));
        $oldTitle = self::assertSucceeded($repo->createTitle($this->titleMetadata('/lib/Show (2020)'), $this->now));
        $oldEntry = $repo->findOrCreateMediaEntry($oldTitle, $repo->findOrCreateMediaVolume($oldTitle, 1, $this->now), 2, $this->now);
        self::assertNotNull($oldEntry);
        $old = self::assertSucceeded($repo->lineForEntries($oldTitle, [$oldEntry], 1, $this->now));
        $oldFile = $this->insertFile($db, $old, '/lib/Show (2020)/Season 01/Show - S01E02.mkv');
        self::assertTrue($db->exec("UPDATE media_files SET edge_hash = X'01', file_size = 7, deleted_at = '{$this->now}', deleted_reason = 'moved' WHERE id = {$oldFile}"));

        self::assertSame($moved, self::assertSucceeded($repo->newLineForEntries($titleId, [$entryId], 1, $this->now, $old)));

        self::assertTrue($db->exec("UPDATE media_files SET edge_hash = X'03' WHERE id = {$oldFile}"));
        $apart = self::assertSucceeded($repo->newLineForEntries($titleId, [$entryId], 1, $this->now, $old));
        self::assertNotContains($apart, [$moved, $copy], 'A line whose file has other bytes takes a line of its own.');
    }

    /** A file under the test's own folder, written so a line holding it counts as live. */
    private function onDisk(string $name): string
    {
        $path = str_replace('\\', '/', $this->tempDir) . '/' . $name;
        file_put_contents($path, 'video');

        return $path;
    }

    /** @return array{MediaIdentityRepository, SqliteConnection, int, int} */
    private function episode(): array
    {
        $repo = $this->createMediaIdentityRepository();
        $titleId = self::assertSucceeded($repo->createTitle($this->titleMetadata('/lib/Show'), $this->now));
        $entryId = $repo->findOrCreateMediaEntry($titleId, $repo->findOrCreateMediaVolume($titleId, 1, $this->now), 2, $this->now);
        self::assertNotNull($entryId);

        return [$repo, $this->createDatabaseConnection(), $titleId, $entryId];
    }

    /** @return list<array{int, int}> */
    private function linksOf(SqliteConnection $db, int $itemId): array
    {
        $rows = $db->query('SELECT media_entry_id, position FROM media_entry_items WHERE media_item_id = ' . $itemId . ' ORDER BY position');
        self::assertNotFalse($rows);
        $links = [];
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $links[] = [RowCast::int($row['media_entry_id'] ?? null), RowCast::int($row['position'] ?? null)];
        }

        return $links;
    }

    /** A forced pass is sized by the titles of each kind under its folder, and a sibling that shares the prefix is not under it. */
    public function testTitlesAreCountedByKindUnderAFolder(): void
    {
        $repo = $this->createMediaIdentityRepository();
        foreach ([['/lib/TV/Show A', 'series'], ['/lib/TV/Show B', 'series'], ['/lib/TV/Film', 'movie'], ['/lib/TV-SD/Show C', 'series'], ['/lib/Music/Artist/Album', 'album']] as [$path, $kind]) {
            self::assertSucceeded($repo->createTitle($this->titleMetadata($path, $kind), $this->now));
        }

        self::assertSame(['movie' => 1, 'series' => 2], self::assertSucceeded($repo->countTitlesByKindUnder('/lib/TV')));
        self::assertSame(['album' => 1], self::assertSucceeded($repo->countTitlesByKindUnder('/lib/Music/')));
        self::assertSame([], self::assertSucceeded($repo->countTitlesByKindUnder('/elsewhere')));
    }

    public function testFindOrCreateTitleItemReusesTitleLevelItemForMovies(): void
    {
        $repo = $this->createMediaIdentityRepository();
        $titleId = self::assertSucceeded($repo->createTitle($this->titleMetadata('/lib/Movie (2020)'), $this->now));

        $firstResult = $repo->findOrCreateTitleItem($titleId, 1, $this->now);
        $secondResult = $repo->findOrCreateTitleItem($titleId, 1, $this->now);
        self::assertTrue($firstResult->isSuccess());
        self::assertTrue($secondResult->isSuccess());
        $first = $firstResult->getValue();
        $second = $secondResult->getValue();

        self::assertGreaterThan(0, $first);
        self::assertSame($first, $second, 'A movie (episode NULL) must share one title-level media_item.');
    }

    public function testFindOrCreateEntryItemDoesNotStampEpisodeOntoTitleLevelItem(): void
    {
        $repo = $this->createMediaIdentityRepository();
        $titleId = self::assertSucceeded($repo->createTitle($this->titleMetadata('/lib/Show2'), $this->now));

        // A title-level item already exists (e.g. legacy data or a movie).
        $titleResult = $repo->findOrCreateTitleItem($titleId, 1, $this->now);
        self::assertTrue($titleResult->isSuccess());
        $titleLevelItemId = $titleResult->getValue();

        // Resolving a real episode must create a NEW item…
        $groupId = $repo->findOrCreateMediaVolume($titleId, 1, $this->now);
        $memberId = $repo->findOrCreateMediaEntry($titleId, $groupId, 5, $this->now);
        self::assertNotNull($memberId);
        $episodeResult = $repo->lineForEntries($titleId, [$memberId], 1, $this->now);
        self::assertTrue($episodeResult->isSuccess());
        $episodeItemId = $episodeResult->getValue();

        self::assertNotSame($titleLevelItemId, $episodeItemId);

        // …and the existing title-level item must remain member-less.
        $links = $repo->findEntryIdsForItem($titleLevelItemId);
        self::assertTrue($links->isSuccess());
        self::assertSame([], $links->getValue(), 'The shared title-level item must remain entry-less.');
    }

    // Identity reuse across scans (self-healing regression)

    // A new/returning file is resolved via findTitleByPath() +
    // findOrCreateMediaVolume()/findOrCreateMediaEntry() + lineForEntries()
    //. All find-or-create.
    // This proves a second scan discovering a file under a known title_path
    // reconnects to the SAME identity rather than minting new ones, which is
    // what keeps file history intact after a temporary absence.
    // See docs/MEDIA_IDENTITY.md ("A brand-new file reuses existing identity too").

    public function testFindTitleByPathReusesExistingTitleAcrossScans(): void
    {
        $repo = $this->createMediaIdentityRepository();
        $titlePath = '/lib/Reused Show';
        $firstTitleId = self::assertSucceeded($repo->createTitle($this->titleMetadata($titlePath), $this->now));

        // Simulate a later scan (e.g. after the file went missing and came back,
        // or a fresh file appeared under the same title) re-resolving the path.
        $found = $repo->findTitleByPath($titlePath)->getValue();

        self::assertIsArray($found);
        self::assertSame($firstTitleId, Cast::toInt($found['id']), 'A second scan must reconnect to the same media_titles row by title_path.');
    }

    public function testNewFileForExistingEpisodeReusesSameMediaItem(): void
    {
        $repo = $this->createMediaIdentityRepository();
        $titleId = self::assertSucceeded($repo->createTitle($this->titleMetadata('/lib/Reused Series'), $this->now));
        $groupId = $repo->findOrCreateMediaVolume($titleId, 1, $this->now);
        $memberId = $repo->findOrCreateMediaEntry($titleId, $groupId, 1, $this->now);
        self::assertNotNull($memberId);
        $originalResult = $repo->lineForEntries($titleId, [$memberId], 1, $this->now);
        self::assertTrue($originalResult->isSuccess());
        $originalItemId = $originalResult->getValue();

        // A replacement/new file for the same S01E01 resolves identity again.
        // Exactly what LibraryScanner::resolveMediaItemId() does for insertNewFile().
        $foundTitle = $repo->findTitleByPath('/lib/Reused Series')->getValue();
        self::assertIsArray($foundTitle);
        $resolvedTitleId = Cast::toInt($foundTitle['id']);

        $resolvedGroupId = $repo->findOrCreateMediaVolume($resolvedTitleId, 1, $this->now);
        $resolvedMemberId = $repo->findOrCreateMediaEntry($resolvedTitleId, $resolvedGroupId, 1, $this->now);
        self::assertNotNull($resolvedMemberId);
        $resolvedResult = $repo->lineForEntries($resolvedTitleId, [$resolvedMemberId], 1, $this->now);
        self::assertTrue($resolvedResult->isSuccess());
        $resolvedItemId = $resolvedResult->getValue();

        self::assertSame($titleId, $resolvedTitleId);
        self::assertSame($memberId, $resolvedMemberId, 'S01E01 must resolve to the same media_entry.');
        self::assertSame($originalItemId, $resolvedItemId, 'The new file must reconnect to the SAME media_item — this is what keeps its history one continuous timeline.');
    }

    public function testAbsoluteNumberWriteHonorsFilenameAndServarrPrecedence(): void
    {
        $repo = $this->createMediaIdentityRepository();
        $titleId = self::assertSucceeded($repo->createTitle($this->titleMetadata('/lib/Anime'), $this->now));
        $volumeId = $repo->findOrCreateMediaVolume($titleId, 1, $this->now);
        $entryId = $repo->findOrCreateMediaEntry($titleId, $volumeId, 6, $this->now);
        self::assertNotNull($entryId);

        self::assertTrue($repo->setMediaEntryAbsoluteNumber($entryId, 6, true)->isSuccess());
        self::assertTrue($repo->setMediaEntryAbsoluteNumber($entryId, 7, true)->isSuccess());
        self::assertSame(6, $this->absoluteNumber($entryId));

        self::assertTrue($repo->setMediaEntryAbsoluteNumber($entryId, 8, false)->isSuccess());
        self::assertSame(8, $this->absoluteNumber($entryId));

        self::assertTrue($repo->setMediaEntryAbsoluteNumber($entryId, 9, true)->isSuccess());
        self::assertSame(8, $this->absoluteNumber($entryId), 'a later filename scan must not replace Sonarr');

        self::assertTrue($repo->setMediaEntryAbsoluteNumber($entryId, null, false)->isSuccess());
        self::assertNull($this->absoluteNumber($entryId));

        self::assertTrue($repo->setMediaEntryAbsoluteNumber($entryId, 1, false)->isSuccess());
        self::assertSame(1, $this->absoluteNumber($entryId), 'absolute episode one is valid');
        self::assertTrue($repo->setMediaEntryAbsoluteNumber(0, 1, false)->isFailure());
        self::assertTrue($repo->setMediaEntryAbsoluteNumber($entryId, 0, false)->isFailure());
    }

    public function testAnAbsoluteNumberTheEntryHoldsIsNotWrittenAgain(): void
    {
        $main = $this->createMainDatabase();
        $repo = new MediaIdentityRepository($main, self::createStub(LoggerInterface::class), new SqliteRunnerFactory());
        $titleId = self::assertSucceeded($repo->createTitle($this->titleMetadata('/lib/Anime'), $this->now));
        $volumeId = $repo->findOrCreateMediaVolume($titleId, 1, $this->now);
        $entryId = $repo->findOrCreateMediaEntry($titleId, $volumeId, 6, $this->now);
        self::assertNotNull($entryId);
        self::assertTrue($repo->setMediaEntryAbsoluteNumber($entryId, 8, false)->isSuccess());

        $writes = MainDatabaseWrites::count($main->getDb());
        self::assertTrue($repo->setMediaEntryAbsoluteNumber($entryId, 8, false)->isSuccess());
        self::assertTrue($repo->setMediaEntryAbsoluteNumber($entryId, 8, true)->isSuccess());
        $unnumbered = $repo->findOrCreateMediaEntry($titleId, $volumeId, 7, $this->now);
        self::assertNotNull($unnumbered);
        $writes = MainDatabaseWrites::count($main->getDb());
        self::assertTrue($repo->setMediaEntryAbsoluteNumber($unnumbered, null, true)->isSuccess());
        self::assertTrue($repo->setMediaEntryAbsoluteNumber($unnumbered, null, false)->isSuccess());
        self::assertArrayNotHasKey('media_entries UPDATE', $writes->byTable(), 'Every media manager sync sends the number again, and an entry that holds it takes no write.');

        self::assertTrue($repo->setMediaEntryAbsoluteNumber($entryId, 9, false)->isSuccess());
        self::assertSame(1, $writes->byTable()['media_entries UPDATE'] ?? 0);
        self::assertSame(9, $this->absoluteNumber($entryId));
    }

    public function testCreateMediaItemAlwaysCreatesDistinctItems(): void
    {
        $repo = $this->createMediaIdentityRepository();
        $titleId = self::assertSucceeded($repo->createTitle($this->titleMetadata('/lib/Show3'), $this->now));

        $first = $repo->createMediaItem($titleId, null, $this->now);
        $second = $repo->createMediaItem($titleId, null, $this->now);

        self::assertGreaterThan(0, $first);
        self::assertGreaterThan(0, $second);
        self::assertNotSame($first, $second, 'Unparseable series files must each get their own media_item.');
    }

    public function testCreateTitlePersistsResolvedKind(): void
    {
        $repo = $this->createMediaIdentityRepository();
        $titleId = self::assertSucceeded($repo->createTitle(
            new TitleMetadata('/lib/Album Artist/Some Album', 'Some Album', null, null, null, 'album'),
            $this->now,
        ));

        $db = $this->createDatabaseConnection();
        $result = $db->query("SELECT kind FROM media_titles WHERE id = {$titleId}");
        self::assertNotFalse($result);
        $row = $result->fetchArray(SQLITE3_ASSOC);
        self::assertIsArray($row);
        self::assertSame('album', $row['kind'], 'createTitle must persist the kind carried by the metadata.');
    }

    public function testCreateTitlePersistsNullKindWhenUnknown(): void
    {
        $repo = $this->createMediaIdentityRepository();
        $titleId = self::assertSucceeded($repo->createTitle($this->titleMetadata('/lib/Uncategorized'), $this->now));

        $db = $this->createDatabaseConnection();
        $result = $db->query("SELECT kind FROM media_titles WHERE id = {$titleId}");
        self::assertNotFalse($result);
        $row = $result->fetchArray(SQLITE3_ASSOC);
        self::assertIsArray($row);
        self::assertNull($row['kind'], 'A title with no resolved kind stores NULL, not a placeholder.');
    }

    /**
     * Relinking a dedicated item marks it an entry item.
     *
     * `V74MediaItemKind` states `kind = 'entry'` for every item a `media_entry_items` row names,
     * and this is the one runtime path that links an entry to an item that already exists. A
     * music item minted dedicated and refined by its tags reaches it, and before the write the
     * item carried an entry while still reading `dedicated`.
     */
    public function testRelinkingADedicatedItemMarksItAnEntryItem(): void
    {
        $repo = $this->createMediaIdentityRepository();
        $titleId = self::assertSucceeded($repo->createTitle($this->titleMetadata('/lib/Artist/Album', 'album'), $this->now));
        $volumeId = $repo->findOrCreateMediaVolume($titleId, 1, $this->now);
        $entryId = $repo->findOrCreateMediaEntry($titleId, $volumeId, 5, $this->now);
        self::assertNotNull($entryId);

        // A track whose number could not be parsed gets its own item, marked dedicated.
        $itemId = $repo->createMediaItem($titleId, null, $this->now);
        self::assertSame('dedicated', $this->itemKind($itemId));

        $linked = $repo->replaceItemEntryLinks($itemId, $titleId, [$entryId], $this->now);

        self::assertTrue($linked->isSuccess(), $linked->getMessage());
        self::assertSame('entry', $this->itemKind($itemId));
    }

    /** A title item that gains an entry set is an entry item too, by the same rule. */
    /**
     * A file renamed to other episodes keeps its line of versions, and the links the line leaves
     * are kept with when they ended, so its History still lists the other files of the episode it
     * held before. A link the new set keeps is not kept twice.
     */
    public function testRelinkingKeepsTheLinksALineLeaves(): void
    {
        $repo = $this->createMediaIdentityRepository();
        $titleId = self::assertSucceeded($repo->createTitle($this->titleMetadata('/lib/Show'), $this->now));
        $volumeId = $repo->findOrCreateMediaVolume($titleId, 1, $this->now);
        $two = $repo->findOrCreateMediaEntry($titleId, $volumeId, 2, $this->now);
        $three = $repo->findOrCreateMediaEntry($titleId, $volumeId, 3, $this->now);
        $four = $repo->findOrCreateMediaEntry($titleId, $volumeId, 4, $this->now);
        self::assertNotNull($two);
        self::assertNotNull($three);
        self::assertNotNull($four);
        $itemId = $this->createTitleItem($repo, $titleId);
        self::assertTrue($repo->replaceItemEntryLinks($itemId, $titleId, [$two, $three], $this->now)->isSuccess());

        self::assertTrue($repo->replaceItemEntryLinks($itemId, $titleId, [$three, $four], '2026-12-18 10:00:00')->isSuccess());

        // Episode 3 was second and is first now, so the history keeps where it was, and a relink to
        // the same order keeps nothing more.
        self::assertTrue($repo->replaceItemEntryLinks($itemId, $titleId, [$three, $four], '2026-12-19 10:00:00')->isSuccess());
        $result = $this->createDatabaseConnection()->query("SELECT media_entry_id, position, ended_at FROM media_entry_item_spans WHERE media_item_id = {$itemId} ORDER BY position");
        self::assertNotFalse($result);
        self::assertSame(['media_entry_id' => $two, 'position' => 1, 'ended_at' => '2026-12-18 10:00:00'], $result->fetchArray(SQLITE3_ASSOC));
        self::assertSame(['media_entry_id' => $three, 'position' => 2, 'ended_at' => '2026-12-18 10:00:00'], $result->fetchArray(SQLITE3_ASSOC));
        self::assertFalse($result->fetchArray(SQLITE3_ASSOC));
    }

    public function testRelinkingATitleItemMarksItAnEntryItem(): void
    {
        $repo = $this->createMediaIdentityRepository();
        $titleId = self::assertSucceeded($repo->createTitle($this->titleMetadata('/lib/Show'), $this->now));
        $volumeId = $repo->findOrCreateMediaVolume($titleId, 1, $this->now);
        $entryId = $repo->findOrCreateMediaEntry($titleId, $volumeId, 2, $this->now);
        self::assertNotNull($entryId);
        $itemId = $this->createTitleItem($repo, $titleId);
        self::assertSame('title', $this->itemKind($itemId));

        self::assertTrue($repo->replaceItemEntryLinks($itemId, $titleId, [$entryId], $this->now)->isSuccess());

        self::assertSame('entry', $this->itemKind($itemId));
    }

    /**
     * A failed link leaves the kind alone, because the whole call is one savepoint.
     *
     * The entry belongs to another title, so the validation refuses it before any write. A kind
     * stamped outside the savepoint would survive the refusal and label an item that holds
     * nothing.
     */
    public function testARefusedRelinkLeavesTheItemKindUntouched(): void
    {
        $repo = $this->createMediaIdentityRepository();
        $titleA = self::assertSucceeded($repo->createTitle($this->titleMetadata('/lib/A'), $this->now));
        $titleB = self::assertSucceeded($repo->createTitle($this->titleMetadata('/lib/B'), $this->now));
        $volumeB = $repo->findOrCreateMediaVolume($titleB, 1, $this->now);
        $entryB = $repo->findOrCreateMediaEntry($titleB, $volumeB, 1, $this->now);
        self::assertNotNull($entryB);
        $itemA = $this->createTitleItem($repo, $titleA);

        self::assertTrue($repo->replaceItemEntryLinks($itemA, $titleA, [$entryB], $this->now)->isFailure());

        self::assertSame('title', $this->itemKind($itemA));
    }

    private function itemKind(int $mediaItemId): string
    {
        $db = $this->createDatabaseConnection();
        $result = $db->query("SELECT kind FROM media_items WHERE id = {$mediaItemId}");
        self::assertNotFalse($result);
        $row = $result->fetchArray(SQLITE3_ASSOC);
        self::assertIsArray($row);

        return RowCast::string($row['kind'] ?? null);
    }

    private function absoluteNumber(int $mediaEntryId): ?int
    {
        $value = $this->createDatabaseConnection()->querySingle(
            'SELECT absolute_number FROM media_entries WHERE id = ' . $mediaEntryId,
        );

        return is_int($value) ? $value : null;
    }

    // Atomic entry-item creation (no orphan-item trap)

    public function testFailedEntryItemLinkLeavesNoOrphanItem(): void
    {
        $repo = $this->createMediaIdentityRepository();
        $titleA = self::assertSucceeded($repo->createTitle($this->titleMetadata('/lib/ShowA'), $this->now));
        $titleB = self::assertSucceeded($repo->createTitle($this->titleMetadata('/lib/ShowB'), $this->now));

        // An entry that belongs to title B, not A.
        $volumeB = $repo->findOrCreateMediaVolume($titleB, 1, $this->now);
        $entryB = $repo->findOrCreateMediaEntry($titleB, $volumeB, 1, $this->now);
        self::assertNotNull($entryB);

        $db = $this->createDatabaseConnection();
        $before = $db->querySingle('SELECT COUNT(*) FROM media_items');

        // Linking title A's new item to title B's entry must fail validation.
        // And the item insert that preceded it must be rolled back with it.
        $result = $repo->lineForEntries($titleA, [$entryB], 1, $this->now);
        self::assertTrue($result->isFailure(), 'Cross-title entry link must fail.');

        $after = $db->querySingle('SELECT COUNT(*) FROM media_items');
        self::assertSame($before, $after, 'A failed entry-item attempt must leave zero new media_items.');

        // The title-level path must therefore create a fresh item, never reuse a
        // phantom entry-less item left behind by the failed attempt.
        $titleItem = $repo->findOrCreateTitleItem($titleA, 1, $this->now);
        self::assertTrue($titleItem->isSuccess());
        $links = $repo->findEntryIdsForItem($titleItem->getValue());
        self::assertTrue($links->isSuccess());
        self::assertSame([], $links->getValue(), 'The title item must be clean, not a resurrected orphan.');
    }

    public function testEntryItemCreationIsAtomicInsideAnOuterTransaction(): void
    {
        // The identity resolver runs inside the scanner's write transaction (one
        // shared connection), so entry-item creation must nest cleanly via a
        // SAVEPOINT. A second BEGIN IMMEDIATE would fail. Share one connection
        // between the outer transaction and the repository to mirror runtime.
        $libraryDb = $this->createMainDatabase();
        $db = $libraryDb->getDb();
        $repo = new MediaIdentityRepository($libraryDb, self::createStub(LoggerInterface::class), new SqliteRunnerFactory());

        $titleId = self::assertSucceeded($repo->createTitle($this->titleMetadata('/lib/Nested Show'), $this->now));
        $volumeId = $repo->findOrCreateMediaVolume($titleId, 1, $this->now);
        $entryId = $repo->findOrCreateMediaEntry($titleId, $volumeId, 3, $this->now);
        self::assertNotNull($entryId);

        self::assertNotFalse($db->exec('BEGIN IMMEDIATE'), 'outer transaction opens');
        $result = $repo->lineForEntries($titleId, [$entryId], 1, $this->now);
        self::assertTrue($result->isSuccess(), 'Entry-item creation must succeed inside an outer transaction. msg=' . $result->getMessage());
        self::assertNotFalse($db->exec('COMMIT'), 'outer transaction commits');

        $links = $repo->findEntryIdsForItem($result->getValue());
        self::assertTrue($links->isSuccess());
        self::assertSame([$entryId], $links->getValue(), 'The entry link must persist after the outer commit.');
    }

    // Helpers

    public function testExplicitOrphanTitlePurgeRemovesTagAssignmentsButReferencedIdentityKeepsThem(): void
    {
        $repo = $this->createMediaIdentityRepository();
        $purge = $this->createMediaIdentityPurgeRepository();
        $orphanTitleId = self::assertSucceeded($repo->createTitle($this->titleMetadata('/lib/Purge Me'), $this->now));
        $referencedTitleId = self::assertSucceeded($repo->createTitle($this->titleMetadata('/lib/Keep Me'), $this->now));
        $item = $repo->findOrCreateTitleItem($referencedTitleId, 1, $this->now);
        self::assertTrue($item->isSuccess());

        $db = $this->createDatabaseConnection();
        $now = '2026-07-29 00:00:00';
        self::assertTrue($db->exec(
            "INSERT INTO tags
                (id, tag_key, label, label_normalized, created_at, updated_at)
             VALUES
                (1, 'purge-test', 'Purge Test', 'purge test', '{$now}', '{$now}')",
        ));
        foreach ([$orphanTitleId, $referencedTitleId] as $titleId) {
            self::assertTrue($db->exec(
                "INSERT INTO media_title_tags
                    (media_title_id, tag_id, source_kind, source_key, changed_at)
                 VALUES
                    ({$titleId}, 1, 'person', '', '{$now}')",
            ));
        }

        $purged = $purge->deleteOrphanedMediaTitles([$orphanTitleId, $referencedTitleId]);
        self::assertTrue($purged->isSuccess(), $purged->getMessage());
        self::assertSame(1, $purged->getValue());
        self::assertSame(
            0,
            (int) $db->querySingle(
                'SELECT COUNT(*) FROM media_title_tags WHERE media_title_id = ' . $orphanTitleId,
            ),
        );
        self::assertSame(
            1,
            (int) $db->querySingle(
                'SELECT COUNT(*) FROM media_title_tags WHERE media_title_id = ' . $referencedTitleId,
            ),
        );
    }

    // The deferred set

    public function testFindMusicTitlesForFileIdsReturnsOnlyAlbumTitlesOwningThoseFiles(): void
    {
        $repo = $this->createMediaIdentityRepository();
        $db = $this->createDatabaseConnection();

        $albumId = self::assertSucceeded($repo->createTitle($this->titleMetadata('/lib/Music/Artist/Album', 'album'), $this->now));
        $showId = self::assertSucceeded($repo->createTitle($this->titleMetadata('/lib/Series/Show'), $this->now));

        $albumItem = $this->createTitleItem($repo, $albumId);
        $showItem = $this->createTitleItem($repo, $showId);

        $albumFile = $this->insertFile($db, $albumItem, '/lib/Music/Artist/Album/01.flac');
        $showFile = $this->insertFile($db, $showItem, '/lib/Series/Show/S01E01.mkv');

        $result = $repo->findMusicTitlesForFileIds([$albumFile, $showFile]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $deferred = $result->getValue();
        self::assertSame([$albumId], $deferred['ids'], 'A video title owning a pending file must not be deferred.');
        self::assertSame(['/lib/Music/Artist/Album'], $deferred['paths']);
    }

    public function testFindMusicTitlesForFileIdsIgnoresAlbumsWithNoPendingFile(): void
    {
        $repo = $this->createMediaIdentityRepository();
        $db = $this->createDatabaseConnection();

        $settledId = self::assertSucceeded($repo->createTitle($this->titleMetadata('/lib/Music/Artist/Settled', 'album'), $this->now));
        $pendingId = self::assertSucceeded($repo->createTitle($this->titleMetadata('/lib/Music/Artist/Pending', 'album'), $this->now));

        $settledFile = $this->insertFile($db, $this->createTitleItem($repo, $settledId), '/lib/Music/Artist/Settled/01.flac');
        $pendingFile = $this->insertFile($db, $this->createTitleItem($repo, $pendingId), '/lib/Music/Artist/Pending/01.flac');

        // Only the second album's file is in this scan's pending-mediainfo queue: the
        // first album's tags were read by an earlier scan and are settled.
        $result = $repo->findMusicTitlesForFileIds([$pendingFile]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([$pendingId], $result->getValue()['ids']);
        self::assertNotSame($settledFile, $pendingFile);
    }

    public function testFindMusicTitlesForFileIdsDeduplicatesAnAlbumOwningManyFiles(): void
    {
        $repo = $this->createMediaIdentityRepository();
        $db = $this->createDatabaseConnection();

        $albumId = self::assertSucceeded($repo->createTitle($this->titleMetadata('/lib/Music/Artist/Album', 'album'), $this->now));
        $item = $this->createTitleItem($repo, $albumId);

        $fileIds = [];
        for ($track = 1; $track <= 12; $track++) {
            $fileIds[] = $this->insertFile($db, $item, sprintf('/lib/Music/Artist/Album/%02d.flac', $track));
        }

        $result = $repo->findMusicTitlesForFileIds($fileIds);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([$albumId], $result->getValue()['ids'], 'One album must appear once however many files it owns.');
    }

    public function testFindMusicTitlesForFileIdsChunksPastTheSqliteVariableCeiling(): void
    {
        $repo = $this->createMediaIdentityRepository();
        $db = $this->createDatabaseConnection();

        $albumId = self::assertSucceeded($repo->createTitle($this->titleMetadata('/lib/Music/Artist/Album', 'album'), $this->now));
        $item = $this->createTitleItem($repo, $albumId);
        $realFile = $this->insertFile($db, $item, '/lib/Music/Artist/Album/01.flac');

        // Well past SQLITE_MAX_VARIABLE_NUMBER. An unchunked IN () here fails prepare()
        // and would return an EMPTY deferred set. Indistinguishable from "nothing to
        // defer", which is precisely the silent poisoning this chunking prevents.
        $ids = range(100_000, 102_500);
        $ids[] = $realFile;

        $result = $repo->findMusicTitlesForFileIds(array_values($ids));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([$albumId], $result->getValue()['ids']);
    }

    public function testFindMusicTitlesForFileIdsReturnsEmptyForAnEmptyQueue(): void
    {
        $result = $this->createMediaIdentityRepository()->findMusicTitlesForFileIds([]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['ids' => [], 'paths' => []], $result->getValue());
    }

    /** An episode item with no other item at the new part keeps its id and takes the part. */
    public function testRenumberEntryItemRenumbersInPlace(): void
    {
        $repo = $this->createMediaIdentityRepository();
        $db = $this->createDatabaseConnection();
        $titleId = self::assertSucceeded($repo->createTitle($this->titleMetadata('/lib/Show'), $this->now));
        $entryId = $repo->findOrCreateMediaEntry($titleId, $repo->findOrCreateMediaVolume($titleId, 1, $this->now), 1, $this->now);
        self::assertNotNull($entryId);
        $itemId = self::assertSucceeded($repo->lineForEntries($titleId, [$entryId], 1, $this->now));
        $fileId = $this->insertFile($db, $itemId, '/lib/Show/Season 01/Show - s01e01 - pt2.mkv');

        self::assertSame($itemId, self::assertSucceeded($repo->renumberEntryItem($titleId, $itemId, 2, $this->now)));

        self::assertSame($itemId, self::assertSucceeded($repo->findExactItemForEntries($titleId, [$entryId], 2)));
        self::assertNull(self::assertSucceeded($repo->findExactItemForEntries($titleId, [$entryId], 1)));
        self::assertSame($itemId, (int) $db->querySingle('SELECT media_item_id FROM media_files WHERE id = ' . $fileId));
    }

    /** Where the episode already has an item for the part, every row moves onto it and the emptied item stays. */
    public function testRenumberEntryItemMovesRowsOntoTheEpisodesItemForThatPart(): void
    {
        $repo = $this->createMediaIdentityRepository();
        $db = $this->createDatabaseConnection();
        $titleId = self::assertSucceeded($repo->createTitle($this->titleMetadata('/lib/Show'), $this->now));
        $volumeId = $repo->findOrCreateMediaVolume($titleId, 1, $this->now);
        $entryId = $repo->findOrCreateMediaEntry($titleId, $volumeId, 1, $this->now);
        $otherEntryId = $repo->findOrCreateMediaEntry($titleId, $volumeId, 2, $this->now);
        self::assertNotNull($entryId);
        self::assertNotNull($otherEntryId);
        $partOne = self::assertSucceeded($repo->lineForEntries($titleId, [$entryId], 1, $this->now));
        $partTwo = self::assertSucceeded($repo->lineForEntries($titleId, [$entryId], 2, $this->now));
        $otherEpisode = self::assertSucceeded($repo->lineForEntries($titleId, [$otherEntryId], 2, $this->now));
        $fileId = $this->insertFile($db, $partOne, '/lib/Show/Season 01/Show - s01e01 - pt2.mkv');

        self::assertSame($partTwo, self::assertSucceeded($repo->renumberEntryItem($titleId, $partOne, 2, $this->now)));

        self::assertSame($partTwo, (int) $db->querySingle('SELECT media_item_id FROM media_files WHERE id = ' . $fileId));
        self::assertSame(1, (int) $db->querySingle('SELECT part_number FROM media_items WHERE id = ' . $partOne));
        self::assertNotSame($otherEpisode, $partTwo);
    }

    /** A line of the episode at that part that holds another copy's video is another file, so the renumbered line keeps its rows and changes its part in place. */
    public function testRenumberEntryItemLeavesALineThatHoldsAnotherCopyAlone(): void
    {
        [$repo, $db, $titleId, $entryId] = $this->episode();
        $copy = self::assertSucceeded($repo->lineForEntries($titleId, [$entryId], 2, $this->now));
        $this->insertFile($db, $copy, $this->onDisk('Show - S01E02 - pt2 - 720p.mkv'));
        $line = self::assertSucceeded($repo->lineForEntries($titleId, [$entryId], 1, $this->now));
        $fileId = $this->insertFile($db, $line, '/lib/Show/Season 01/Show - S01E02 - pt2 - 1080p.mkv');

        self::assertSame($line, self::assertSucceeded($repo->renumberEntryItem($titleId, $line, 2, $this->now)));

        self::assertSame($line, (int) $db->querySingle('SELECT media_item_id FROM media_files WHERE id = ' . $fileId));
        self::assertSame([2, 2], [(int) $db->querySingle('SELECT part_number FROM media_items WHERE id = ' . $line), (int) $db->querySingle('SELECT part_number FROM media_items WHERE id = ' . $copy)]);
    }

    private function createTitleItem(MediaIdentityRepository $repo, int $titleId): int
    {
        $item = $repo->findOrCreateTitleItem($titleId, 1, $this->now);
        self::assertTrue($item->isSuccess(), $item->getMessage());

        return $item->getValue();
    }

    private function insertFile(SqliteConnection $db, int $mediaItemId, string $path): int
    {
        self::assertTrue($db->exec(sprintf(
            "INSERT INTO media_files
                (media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
             VALUES (%d, '%s', '%s', '%s', 1, 1, '%s')",
            $mediaItemId,
            SQLite3::escapeString($path),
            SQLite3::escapeString(basename($path)),
            SQLite3::escapeString(ltrim(strrchr($path, '.') ?: '', '.')),
            $this->now,
        )));

        return (int) $db->lastInsertRowID();
    }

    /** Album lookup retains every requested title across bounded query chunks. */
    public function testBulkTitleIdentitiesKeepAlbumClassificationAcrossChunks(): void
    {
        $repo = $this->createMediaIdentityRepository();
        $paths = [];
        $expected = [];
        for ($index = 0; $index < 503; $index++) {
            $path = '/lib/Title ' . $index;
            $kind = $index % 2 === 0 ? 'album' : 'movie';
            $id = self::assertSucceeded($repo->createTitle($this->titleMetadata($path, $kind), $this->now));
            $paths[] = $path;
            $expected[$path] = ['id' => $id, 'music' => $kind === 'album'];
        }
        self::assertSucceeded($repo->createTitle($this->titleMetadata(''), $this->now));
        $paths = array_merge($paths, [$paths[0], '', '/unknown', "/lib/Quote's title"]);
        $result = $repo->findTitleIdentitiesByPaths($paths);
        $actual = $result->getValue();
        ksort($expected);
        ksort($actual);
        self::assertSame($expected, $actual);
        self::assertSame([], $repo->findTitleIdentitiesByPaths([])->getValue());
    }

    /** Nested scopes return each title once and exclude neighboring path prefixes. */
    public function testTitleScopesIncludeTheRootAndDescendantsWithoutPrefixNeighbors(): void
    {
        $repo = $this->createMediaIdentityRepository();
        $root = self::assertSucceeded($repo->createTitle($this->titleMetadata("/lib/Artist's album"), $this->now));
        $child = self::assertSucceeded($repo->createTitle($this->titleMetadata("/lib/Artist's album/Disc 1"), $this->now));
        self::assertSucceeded($repo->createTitle($this->titleMetadata("/lib/Artist's albums/Other"), $this->now));
        self::assertSucceeded($repo->createTitle($this->titleMetadata('/other'), $this->now));
        $directories = [];
        for ($index = 0; $index < 501; $index++) {
            $directories[] = '/absent/' . $index;
        }
        $directories[0] = "/lib/Artist's album";
        $directories[] = "/lib/Artist's album/Disc 1";
        $ids = $repo->findTitleIdsUnderPaths($directories)->getValue();
        sort($ids);
        self::assertSame([$root, $child], $ids);
        self::assertSame([], $repo->findTitleIdsUnderPaths([])->getValue());
    }

    /** A missing combined file retains its durable identity and entry order. */
    public function testMissingCombinedFileKeepsItsOrderedEntriesAndDurableItem(): void
    {
        $repo = $this->createMediaIdentityRepository();
        $title = self::assertSucceeded($repo->createTitle($this->titleMetadata('/lib/Combined'), $this->now));
        $volume = $repo->findOrCreateMediaVolume($title, 2, $this->now);
        $first = $repo->findOrCreateMediaEntry($title, $volume, 3, $this->now);
        $second = $repo->findOrCreateMediaEntry($title, $volume, 4, $this->now);
        $item = $repo->createMediaItem($title, $second, $this->now);
        self::assertSucceeded($repo->linkEntryToItem($first ?? 0, $item, $title, 2, $this->now));
        $db = $this->createDatabaseConnection();
        $file = $this->insertFile($db, $item, '/lib/Combined/S02E03-E04.mkv');
        $db->exec("UPDATE media_files SET deleted_at = '2026-10-06 00:00:00', deleted_reason = 'missing'");

        self::assertSame([
            ['id' => $second, 'number' => 4],
            ['id' => $first, 'number' => 3],
        ], $repo->findMediaEntriesForFile($file)->getValue());
        $row = $repo->findMediaItemById($item)->getValue();
        self::assertSame([$item, $title, 'entry'], [$row['id'] ?? null, $row['media_title_id'] ?? null, $row['kind'] ?? null]);
        $titleRow = $repo->findTitleById($title)->getValue();
        self::assertSame(['/lib/Combined', null], [$titleRow['title_path'] ?? null, $titleRow['release_date'] ?? null]);
        self::assertSame([], $repo->findMediaEntriesForFile($file + 100)->getValue());
        self::assertSame(null, $repo->findMediaItemById($item + 100)->getValue());
        self::assertSame(null, $repo->findTitleById($title + 100)->getValue());
        self::assertSame(
            [$title => ['title' => 'Combined', 'title_path' => '/lib/Combined']],
            $repo->findTitleNamesByIds([$title + 100, $title, $title])->getValue(),
        );
        self::assertSame([], $repo->findTitleNamesByIds([])->getValue());
    }

    /** Read failures retain their database subtype and decline identity creation. */
    public function testReadFailuresRemainDatabaseFailuresWithoutCreatingIdentity(): void
    {
        $db = new SqliteConnection(':memory:');
        try {
            $main = self::createStub(MainDatabase::class);
            $main->method('getDb')->willReturn($db);
            $repo = new MediaIdentityRepository($main, self::createStub(LoggerInterface::class), new SqliteRunnerFactory());
            $results = [
                $repo->findTitleIdentitiesByPaths(['/lib']),
                $repo->findTitleIdsUnderPaths(['/lib']),
                $repo->findMediaEntriesForFile(1),
                $repo->findEntryIdsForItem(1),
                $repo->findExactItemForEntries(1, [1], 1),
                $repo->findMediaVolume(1, 1),
                $repo->findMediaEntry(1, 1),
                $repo->findTitleNamesByIds([1]),
                $repo->findMediaItemById(1),
                $repo->findTitleById(1),
                $repo->findEntryById(1),
                $repo->findVolumeById(1),
                $repo->findTitleByPath('/lib'),
            ];
            self::assertSame(array_fill(0, 13, \App\Core\Models\ResultSubtype::DatabaseFailure), array_map(
                static fn(Result $result): ?\App\Core\Models\ResultSubtype => $result->getSubtype(),
                $results,
            ));
            self::assertSame([[], 0, null], [
                $repo->findSeasonEpisodeByEntryIds([1]),
                $repo->findOrCreateMediaVolume(1, 1, $this->now),
                $repo->findOrCreateMediaEntry(1, 1, 1, $this->now),
            ]);
        } finally {
            $db->close();
        }
    }

    private function titleMetadata(string $titlePath, ?string $kind = null): TitleMetadata
    {
        return new TitleMetadata($titlePath, basename($titlePath), null, null, null, $kind);
    }

    private function runMigration(): void
    {
        $taskDb = self::createStub(RuntimeDatabase::class);
        $taskDb->method('ensureAttached')->willReturn(Result::success('attached.', LogLevel::Debug)->withCategory('RuntimeDatabase'));

        $cacheDb = self::createStub(CacheSchema::class);
        $cacheDb->method('ensure')->willReturn(Result::success('ensured.', LogLevel::Debug)->withCategory('CacheSchema'));

        $migrator = new SchemaMigrator(
            new \App\Core\Utils\SystemMonotonicClock(),
            $this->createMainDatabase(),
            self::createStub(LoggerInterface::class),
            $taskDb,
            $cacheDb,
            MigrationStates::temporary(),
            MigrationStates::temporaryLock(),
        );
        $migrator->migrate();
    }

    private function createMediaIdentityRepository(): MediaIdentityRepository
    {
        return new MediaIdentityRepository(
            $this->createMainDatabase(),
            self::createStub(LoggerInterface::class),
            new SqliteRunnerFactory(),
        );
    }

    private function createMediaIdentityPurgeRepository(): MediaIdentityPurgeRepository
    {
        $main = $this->createMainDatabase();
        // A purge deletes the title's tag history from the runtime database, which the stub migration does not attach.
        RuntimeAttachment::ensure($main->getDb());

        return new MediaIdentityPurgeRepository(
            $main,
            self::createStub(LoggerInterface::class),
            new SqliteRunnerFactory(),
        );
    }

    private function createDatabaseConnection(): SqliteConnection
    {
        return $this->createMainDatabase()->getDb();
    }

    private function createMainDatabase(): MainDatabase
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->tempDir);


        return new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
    }
}
