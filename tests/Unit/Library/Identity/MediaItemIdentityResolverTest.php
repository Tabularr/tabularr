<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Identity;

use App\Config\Model\MediaKind;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Library\Factories\EpisodeParserFactory;
use App\Library\Factories\LibraryOptionsFactory;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Identity\MediaItemIdentityResolver;
use App\Library\Identity\MediaItemKind;
use App\Library\Paths\MediaTypeClassifier;
use App\Library\Scanner\EpisodeParser;
use App\Library\Scanner\FilmFileRoleParser;
use App\Library\Scanner\MediaKindEntryParsers;
use App\Library\Scanner\SeriesEntryParser;
use App\Library\TitleHistory\TitleChangeCause;
use App\Library\ValueObjects\LibraryScanOptions;
use App\Library\ValueObjects\TitleMetadata;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The resolver mirrors the library scanner's identity rules so that files
 * auto-registered by a task land on the right media_item.
 */
final class MediaItemIdentityResolverTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string PATTERN = '/S(?P<season>\d{1,4})E(?P<start>\d{1,4})-E(?P<end>\d{1,4})/i';

    public function testRefusedItemCreationReturnsZeroForMoviesCompanionsAndEntries(): void
    {
        $identity = self::createStub(MediaIdentityRepository::class);
        $identity->method('lineForSideFile')->willReturn(Result::databaseFailure('side file refused'));
        $identity->method('lineForTitle')->willReturn(Result::databaseFailure('title refused'));
        $identity->method('findOrCreateMediaVolume')->willReturn(1);
        $identity->method('findOrCreateMediaEntry')->willReturn(1);
        $identity->method('lineForEntries')->willReturn(Result::databaseFailure('entry refused'));
        $resolver = $this->makeResolver($identity, self::createStub(MediaTypeClassifier::class));

        self::assertSame(0, $resolver->resolveItemIdForEntries(1, MediaKind::Movie, null, [], '2026-01-01', 'mkv'));
        self::assertSame(0, $resolver->resolveItemIdForEntries(1, null, null, [], '2026-01-01', 'jpg'));
        self::assertSame(0, $resolver->resolveItemIdForEntries(1, MediaKind::Series, 1, [1], '2026-01-01', 'mkv'));
    }

    /**
     * A file replaced under its own name keeps the line of the row it replaces. When the database
     * does not answer which line that row is on, the resolver refuses the file rather than give it
     * a new line, because a new line would start the file's history again and leave the old one
     * empty. The caller then writes nothing and the next scan asks again.
     */
    public function testAReplacedFileWhoseLineIsNotAnsweredGetsNoNewLine(): void
    {
        $identity = $this->createMock(MediaIdentityRepository::class);
        $identity->method('lineWithoutLinks')->willReturn(Result::databaseFailure('The database is locked.'));
        $identity->method('findOrCreateMediaVolume')->willReturn(1);
        $identity->method('findOrCreateMediaEntry')->willReturn(0);
        $identity->expects(self::never())->method('createMediaItem');
        $resolver = $this->makeResolver($identity, self::createStub(MediaTypeClassifier::class));

        self::assertSame(0, $resolver->resolveItemIdForEntries(1, null, null, [], '2026-01-01', 'mp4', [], '/other/Clip.mp4', '/other/Clip.mp4', 7), 'A home video on an Other path.');
        self::assertSame(0, $resolver->resolveItemIdForEntries(1, MediaKind::Series, null, [], '2026-01-01', 'mkv', [], '/tv/Show/Show - A Look Behind.mkv', '/tv/Show', 7), 'A series file that reads as no episode.');
    }

    /**
     * A folder the database does not answer for may hold a title, so the resolver refuses the
     * file and makes no second title, and the lookups say so rather than answer no title.
     */
    public function testAFolderTheDatabaseDoesNotAnswerForMakesNoTitle(): void
    {
        $identity = $this->createMock(MediaIdentityRepository::class);
        $identity->method('findTitleByPath')->willReturn(Result::databaseFailure('no answer'));
        $identity->method('findMediaItemById')->willReturn(Result::databaseFailure('no answer'));
        $identity->expects(self::never())->method('createTitle');
        $identity->expects(self::never())->method('findTitlesInFolderOfSameName');
        $resolver = $this->makeResolver($identity, self::createStub(MediaTypeClassifier::class));

        $resolution = $resolver->resolveTitleId('/tv/Show', new TitleMetadata('/tv/Show', 'Show', null, null, null, null), '2026-01-01');

        self::assertSame([0, false], [$resolution->id, $resolution->existedBefore]);
        self::assertTrue($resolver->findTitleId('/tv/Show')->isDatabaseFailure());
        self::assertTrue($resolver->titleIdOfItem(4)->isDatabaseFailure());
    }

    /**
     * A title whose folder a scan finds moved under the same name, with no app known to list it
     * there, moves with a Title History row that names the scan's run and no app, because neither
     * Tabularr nor the scan moved it.
     */
    public function testATitleFoundMovedUnderTheSameNameNamesTheRunThatFoundIt(): void
    {
        $base = $this->createTemporaryDirectory('moved-same-name');
        mkdir($base . '/FOREIGN/Other Show', 0777, true);
        mkdir($base . '/Shows');
        $old = $base . '/FOREIGN/Show (2005) {tvdb-1}';
        $new = $base . '/Shows/Show (2005) {tvdb-1}';
        $identity = $this->createMock(MediaIdentityRepository::class);
        $identity->method('findTitleByPath')->willReturn(Result::success());
        $identity->method('findTitlesInFolderOfSameName')->willReturn(Result::successWithArray([7 => $old]));
        $identity->expects(self::never())->method('createTitle');
        $identity->expects(self::once())->method('moveTitleToPath')
            ->with(7, $new, '2026-12-17 15:09:34', TitleChangeCause::found(8835))
            ->willReturn(Result::successWithInt(1));
        $resolver = $this->makeResolver($identity, self::createStub(MediaTypeClassifier::class));

        putenv('TASK_JOB_ID=8835');
        try {
            $resolution = $resolver->resolveTitleId($new, new TitleMetadata($new, 'Show', 2005, 1, null, MediaKind::Series->titleKind()), '2026-12-17 15:09:34');
        } finally {
            putenv('TASK_JOB_ID');
        }

        self::assertSame(7, $resolution->id);
    }

    /** A music name carries no entries, because a music file's disc and track come from its tags. */
    public function testPublicParsingReadsNoTrackFromAMusicNameAndRefusesAnInvalidTitle(): void
    {
        $identity = self::createStub(MediaIdentityRepository::class);
        $type = self::createStub(MediaTypeClassifier::class);
        $type->method('getMediaKind')->willReturn(MediaKind::Music);
        $resolver = $this->makeResolver($identity, $type);

        self::assertSame([MediaKind::Music, null, []], $resolver->parseFileEntries('/music/Album/Disc 2/05 - Track.flac'));
        self::assertSame([MediaKind::Music, null, []], $resolver->parseFileEntries('/music/Album/cover.jpg'));
        self::assertSame(0, self::resolveFile($resolver, 0, '/music/Album/01.flac', '2026-01-01'));
    }

    private function makeResolver(MediaIdentityRepository $identity, MediaTypeClassifier $mediaTypeClassifier): MediaItemIdentityResolver
    {
        $logger = self::createStub(LoggerInterface::class);

        $parserFactory = self::createStub(EpisodeParserFactory::class);
        $parserFactory->method('create')->willReturn(new EpisodeParser(self::PATTERN, $logger));

        $optionsFactory = self::createStub(LibraryOptionsFactory::class);
        $optionsFactory->method('create')->willReturn(new LibraryScanOptions(self::PATTERN));

        return new MediaItemIdentityResolver($identity, $mediaTypeClassifier, new MediaKindEntryParsers(new SeriesEntryParser($parserFactory, $optionsFactory, self::createStub(\App\Config\Registry\LibraryRegistry::class), self::createStub(\App\Library\Paths\TitlePathResolver::class), $logger)), new FilmFileRoleParser(), new \App\Library\Identity\FilmPartStacks($identity, new FilmFileRoleParser(), new \App\Library\Scanner\MediaPartParser(), new \App\Library\Identity\PartsReadAgain($identity, new \App\Library\Scanner\MediaPartParser(), $logger), $logger), new \App\Library\Identity\EntryPartStacks($identity, new \App\Library\Scanner\MediaPartParser(), new \App\Library\Identity\PartsReadAgain($identity, new \App\Library\Scanner\MediaPartParser(), $logger), $logger), $logger);
    }

    /**
     * A scan joins a video named in four digits, as a long series names its episodes past 999, to the
     * episode Sonarr gave that absolute number, and gives a year that no episode holds an item of its own.
     */
    public function testAFourDigitNameJoinsOnlyTheEpisodeSonarrGaveItsNumber(): void
    {
        $identity = $this->createMock(MediaIdentityRepository::class);
        $identity->method('findEntriesByAbsoluteNumbers')->willReturnCallback(
            static fn(int $titleId, array $numbers): Result => Result::successWithArray($titleId === 600 && $numbers === [1001] ? [81] : []),
        );
        $identity->method('findLiveTitleFiles')->willReturn(Result::successWithArray([]));
        $identity->expects(self::once())->method('lineForEntries')->with(600, [81], 1)->willReturn(Result::successWithInt(920));
        $identity->expects(self::once())->method('lineWithoutLinks')->willReturn(Result::successWithInt(930));
        $resolver = $this->makeResolver($identity, self::createStub(MediaTypeClassifier::class));

        foreach (['Show - 1001 - The Return.mkv' => 920, 'Show - 2019 - Title.mkv' => 930] as $name => $item) {
            $path = '/lib/Series/Show/' . $name;
            [, $volumeNumber, $entryNumbers] = $resolver->parseFileEntries($path);
            self::assertSame($item, $resolver->resolveItemIdForEntries(600, MediaKind::Series, $volumeNumber, $entryNumbers, '2026-01-01', 'mkv', [], $path, '/lib/Series/Show'), $name);
        }
    }

    /** Resolves a file of the series at `/lib/Series/Show` from the volume and entries its path names, with its path given. */
    private static function resolvePlacedFile(MediaItemIdentityResolver $resolver, int $titleId, string $filePath): int
    {
        [$mediaKind, $volumeNumber, $entryNumbers] = $resolver->parseFileEntries($filePath);

        return $resolver->resolveItemIdForEntries($titleId, $mediaKind, $volumeNumber, $entryNumbers, '2026-07-07 00:00:00', pathinfo($filePath, PATHINFO_EXTENSION), [], $filePath, '/lib/Series/Show');
    }

    /** Resolves a file from the volume and entries its path names, with no path given, so as part 1. */
    private static function resolveFile(MediaItemIdentityResolver $resolver, int $titleId, string $filePath, string $now): int
    {
        [$mediaKind, $volumeNumber, $entryNumbers] = $resolver->parseFileEntries($filePath);

        return $resolver->resolveItemIdForEntries($titleId, $mediaKind, $volumeNumber, $entryNumbers, $now, pathinfo($filePath, PATHINFO_EXTENSION));
    }

    /**
     * A `pt2` subtitle beside a split episode whose video it does not name links the episode with
     * part 2, so it never rides part 1's line.
     */
    public function testASideFileTakesThePartItsVideoStacksTo(): void
    {
        $identity = $this->sideFileIdentity(2, [
            '/lib/Series/Show/Season 01/Show - S01E11 - pt1.mkv',
            '/lib/Series/Show/Season 01/Show - S01E11 - pt2.mkv',
        ]);
        $mediaTypeClassifier = self::createStub(MediaTypeClassifier::class);
        $mediaTypeClassifier->method('getMediaKind')->willReturn(MediaKind::Series);

        $placed = $this->makeResolver($identity, $mediaTypeClassifier)
            ->placeSideFile(600, 950, '/lib/Series/Show/Season 01/Show - S01E11 - pt2.en.srt', '/lib/Series/Show', '2026-01-01');

        self::assertTrue($placed->isSuccess(), $placed->getMessage());
        self::assertSame(950, $placed->getValue());
    }

    /** An episode titled `Part 2` is one whole episode, so its subtitle takes part 1. */
    public function testASideFileOfAnEpisodeTitledPartTwoTakesPartOne(): void
    {
        $identity = $this->sideFileIdentity(1, ['/lib/Series/Show/Season 01/Show - S01E11 - Tell All Part 2.mkv']);
        $mediaTypeClassifier = self::createStub(MediaTypeClassifier::class);
        $mediaTypeClassifier->method('getMediaKind')->willReturn(MediaKind::Series);

        $placed = $this->makeResolver($identity, $mediaTypeClassifier)
            ->placeSideFile(600, 950, '/lib/Series/Show/Season 01/Show - S01E11 - Tell All Part 2.en.srt', '/lib/Series/Show', '2026-01-01');

        self::assertTrue($placed->isSuccess(), $placed->getMessage());
        self::assertSame(950, $placed->getValue());
    }

    /**
     * A repository that finds episode 81 of title 600, holds $videos on lines of their own, finds
     * no video by the side file's name, expects the side file's line 950 to link episode 81 with
     * $part once, and creates no episode and no line of media.
     *
     * @param list<string> $videos
     */
    private function sideFileIdentity(int $part, array $videos): MediaIdentityRepository&MockObject
    {
        $identity = $this->createMock(MediaIdentityRepository::class);
        foreach (['lineForTitle', 'lineWithoutLinks', 'findOrCreateMediaVolume', 'findOrCreateMediaEntry', 'lineForEntries', 'createMediaItem', 'lineForExtra', 'newLineForExtra', 'renumberEntryItem'] as $writes) {
            $identity->expects(self::never())->method($writes);
        }
        $identity->method('findMediaVolume')->willReturn(Result::successWithNullableInt(80));
        $identity->method('findMediaEntry')->willReturn(Result::successWithNullableInt(81));
        $rows = [];
        foreach ($videos as $index => $video) {
            $rows[] = ['id' => $index + 1, 'file_path' => $video, 'file_extension' => 'mkv', 'media_item_id' => 900 + $index, 'item_kind' => MediaItemKind::MEDIA, 'item_linked' => true, 'item_part' => $index + 1];
        }
        $identity->method('findLiveTitleFiles')->willReturn(Result::successWithArray($rows));
        $identity->method('findLiveVideosNamed')->willReturn(Result::successWithArray([]));
        $identity->method('sideFileLineHolds')->willReturn(Result::successWithBool(false, 'Not held.'));
        $identity->expects(self::once())->method('lineForSideFile')
            ->with(600, $part, null, [81], null, '2026-01-01', 950)->willReturn(Result::successWithInt(950));

        return $identity;
    }

    /**
     * A side file whose episode does not exist links nothing and creates no episode, and a file
     * that carries media or names no title is no side file to place.
     */
    public function testPlacingASideFileNeverCreatesAnEpisode(): void
    {
        $identity = $this->createMock(MediaIdentityRepository::class);
        foreach (['lineForTitle', 'lineWithoutLinks', 'findOrCreateMediaVolume', 'findOrCreateMediaEntry', 'lineForEntries', 'createMediaItem', 'lineForExtra', 'newLineForExtra'] as $creates) {
            $identity->expects(self::never())->method($creates);
        }
        $identity->method('findMediaVolume')->willReturn(Result::successWithNullableInt(80));
        $identity->method('findMediaEntry')->willReturn(Result::successWithNullableInt(null));
        $identity->method('findLiveVideosNamed')->willReturn(Result::successWithArray([]));
        $identity->method('sideFileLineHolds')->willReturn(Result::successWithBool(true, 'Held.'));
        $identity->expects(self::never())->method('lineForSideFile');
        $mediaTypeClassifier = self::createStub(MediaTypeClassifier::class);
        $mediaTypeClassifier->method('getMediaKind')->willReturn(MediaKind::Series);
        $resolver = $this->makeResolver($identity, $mediaTypeClassifier);

        self::assertNull($resolver->placeSideFile(600, 950, '/lib/Series/Show/Show - S01E11.en.srt', '/lib/Series/Show', '2026-01-01')->getValue());
        self::assertNull($resolver->placeSideFile(600, 950, '/lib/Series/Show/poster.png', '/lib/Series/Show', '2026-01-01')->getValue());
        self::assertNull($resolver->placeSideFile(600, 950, '/lib/Series/Show/Show - S01E01.mkv', '/lib/Series/Show', '2026-01-01')->getValue());
        self::assertNull($resolver->placeSideFile(0, 950, '/lib/Series/Show/Show - S01E01.en.srt', '/lib/Series/Show', '2026-01-01')->getValue());
    }

    public function testSeriesFileWithEpisodeResolvesToPerEpisodeItem(): void
    {
        $identity = $this->createMock(MediaIdentityRepository::class);
        $identity->expects(self::once())->method('findOrCreateMediaVolume')
            ->with(93713, 1, self::anything())->willReturn(5000);
        $identity->expects(self::once())->method('findOrCreateMediaEntry')
            ->with(93713, 5000, 1, self::anything())->willReturn(880985);
        $identity->expects(self::once())->method('lineForEntries')
            ->with(93713, [880985], 1, self::anything())->willReturn(Result::successWithInt(900));
        $identity->expects(self::never())->method('createMediaItem');

        $mediaTypeClassifier = self::createStub(MediaTypeClassifier::class);
        $mediaTypeClassifier->method('getMediaKind')->willReturn(MediaKind::Series);

        $resolver = $this->makeResolver($identity, $mediaTypeClassifier);
        $itemId = self::resolveFile($resolver, 93713, '/lib/Show - S01E01 - [x264].mkv', '2026-07-07 00:00:00');

        self::assertSame(900, $itemId);
    }

    public function testSeriesFileWithoutParseableEpisodeGetsALineOfItsOwn(): void
    {
        $identity = $this->createMock(MediaIdentityRepository::class);
        $identity->expects(self::never())->method('findOrCreateMediaVolume');
        $identity->expects(self::never())->method('findOrCreateMediaEntry');
        // A line of its own, so unrelated files never merge.
        $identity->expects(self::once())->method('lineWithoutLinks')
            ->with(93713, 1, self::anything(), null)->willReturn(Result::successWithInt(901));

        $mediaTypeClassifier = self::createStub(MediaTypeClassifier::class);
        $mediaTypeClassifier->method('getMediaKind')->willReturn(MediaKind::Series);

        $resolver = $this->makeResolver($identity, $mediaTypeClassifier);
        $itemId = self::resolveFile($resolver, 93713, '/lib/Show/no-episode-marker.mkv', '2026-07-07 00:00:00');

        self::assertSame(901, $itemId);
    }

    /**
     * A track number in a music name mints no entry. The file waits on a line of its own until
     * its tags link it, so two albums' track 5 in one folder never share a line.
     */
    public function testAMusicFileWithATrackNumberInItsNameGetsALineOfItsOwn(): void
    {
        $identity = $this->createMock(MediaIdentityRepository::class);
        $identity->expects(self::never())->method('findOrCreateMediaVolume');
        $identity->expects(self::never())->method('lineForEntries');
        $identity->expects(self::once())->method('lineWithoutLinks')
            ->with(700, 1, self::anything(), null)->willReturn(Result::successWithInt(910));

        $mediaTypeClassifier = self::createStub(MediaTypeClassifier::class);
        $mediaTypeClassifier->method('getMediaKind')->willReturn(MediaKind::Music);

        $resolver = $this->makeResolver($identity, $mediaTypeClassifier);
        $itemId = self::resolveFile($resolver, 700, '/lib/Music/M2M/The Big Room/05 - Everything.flac', '2026-07-07 00:00:00');

        self::assertSame(910, $itemId);
    }

    public function testMusicFileWithoutTrackGetsALineOfItsOwn(): void
    {
        $identity = $this->createMock(MediaIdentityRepository::class);
        $identity->expects(self::never())->method('findOrCreateMediaVolume');
        // No parseable track, so a line of its own, which its tags link later.
        $identity->expects(self::once())->method('lineWithoutLinks')
            ->with(700, 1, self::anything(), null)->willReturn(Result::successWithInt(911));

        $mediaTypeClassifier = self::createStub(MediaTypeClassifier::class);
        $mediaTypeClassifier->method('getMediaKind')->willReturn(MediaKind::Music);

        $resolver = $this->makeResolver($identity, $mediaTypeClassifier);
        $itemId = self::resolveFile($resolver, 700, '/lib/Music/M2M/The Big Room/hidden track.flac', '2026-07-07 00:00:00');

        self::assertSame(911, $itemId);
    }

    /**
     * Album artwork carries no media of its own, so it gets a side file's line that names no video
     * and links no track, never a line of media of its own, so an artwork-only folder is never a
     * trackless album.
     */
    public function testAlbumArtworkGetsASideFileLineOfTheTitle(): void
    {
        $identity = $this->createMock(MediaIdentityRepository::class);
        $identity->expects(self::never())->method('createMediaItem');
        $identity->expects(self::never())->method('lineWithoutLinks');
        $identity->expects(self::once())->method('lineForSideFile')
            ->with(700, 1, null, [], null, self::anything(), null)->willReturn(Result::successWithInt(912));

        $mediaTypeClassifier = self::createStub(MediaTypeClassifier::class);
        $mediaTypeClassifier->method('getMediaKind')->willReturn(MediaKind::Music);

        $resolver = $this->makeResolver($identity, $mediaTypeClassifier);
        $itemId = self::resolveFile($resolver, 700, '/lib/Music/M2M/The Big Room/cover.jpg', '2026-07-07 00:00:00');

        self::assertSame(912, $itemId);
    }

    /** The same for a series: a season poster belongs to the show, not to a line of media. */
    public function testSeriesArtworkGetsASideFileLineOfTheTitle(): void
    {
        $identity = $this->createMock(MediaIdentityRepository::class);
        $identity->expects(self::never())->method('createMediaItem');
        $identity->expects(self::once())->method('lineForSideFile')
            ->with(600, 1, null, [], null, self::anything(), null)->willReturn(Result::successWithInt(913));

        $mediaTypeClassifier = self::createStub(MediaTypeClassifier::class);
        $mediaTypeClassifier->method('getMediaKind')->willReturn(MediaKind::Series);

        $resolver = $this->makeResolver($identity, $mediaTypeClassifier);
        $itemId = self::resolveFile($resolver, 600, '/lib/Series/Show/poster.png', '2026-07-07 00:00:00');

        self::assertSame(913, $itemId);
    }

    /**
     * Primary media never gets a side file's line. Two unparsable episodes sharing one line would
     * merge two different episodes into one identity, the exact collapse this resolver exists to
     * prevent.
     */
    public function testUnparsablePrimaryMediaStillGetsItsOwnLine(): void
    {
        $identity = $this->createMock(MediaIdentityRepository::class);
        $identity->expects(self::never())->method('lineForSideFile');
        $identity->expects(self::once())->method('lineWithoutLinks')
            ->with(600, 1, self::anything(), null)->willReturn(Result::successWithInt(914));

        $mediaTypeClassifier = self::createStub(MediaTypeClassifier::class);
        $mediaTypeClassifier->method('getMediaKind')->willReturn(MediaKind::Series);

        $resolver = $this->makeResolver($identity, $mediaTypeClassifier);
        $itemId = self::resolveFile($resolver, 600, '/lib/Series/Show/behind the scenes.mkv', '2026-07-07 00:00:00');

        self::assertSame(914, $itemId);
    }

    /**
     * A subtitle that names its episode, beside no video it names, links that episode on a line of
     * its own, found and never created. The side file never decides what a line of media holds.
     */
    public function testASubtitleThatNamesItsEpisodeLinksTheEpisode(): void
    {
        $identity = $this->createMock(MediaIdentityRepository::class);
        $identity->expects(self::never())->method('findOrCreateMediaVolume');
        $identity->expects(self::never())->method('findOrCreateMediaEntry');
        $identity->expects(self::never())->method('lineForEntries');
        $identity->expects(self::once())->method('findMediaVolume')
            ->with(600, 1)->willReturn(Result::successWithNullableInt(80));
        $identity->expects(self::once())->method('findMediaEntry')
            ->with(80, 3)->willReturn(Result::successWithNullableInt(81));
        $identity->method('findLiveVideosNamed')->willReturn(Result::successWithArray([]));
        $identity->method('findLiveTitleFiles')->willReturn(Result::successWithArray([]));
        $identity->expects(self::once())->method('lineForSideFile')
            ->with(600, 1, null, [81], null, self::anything(), null)->willReturn(Result::successWithInt(915));

        $mediaTypeClassifier = self::createStub(MediaTypeClassifier::class);
        $mediaTypeClassifier->method('getMediaKind')->willReturn(MediaKind::Series);

        $resolver = $this->makeResolver($identity, $mediaTypeClassifier);
        $itemId = $resolver->resolveItemIdForEntries(600, MediaKind::Series, 1, [3], '2026-07-07 00:00:00', 'srt', [], '/lib/Series/Show/Show - S01E03.en.srt', '/lib/Series/Show');

        self::assertSame(915, $itemId);
    }

    /**
     * The bug this rule exists for. A half-finished download carries the episode number of the
     * file it will become, and a series library parsed that number before anything asked what
     * the extension was, so `.part`, `.!qB` and `.crdownload` minted episodes 11, 12 and 13 for
     * a show that has ten. Identity is durable, so those episodes outlived the download.
     */
    public function testAPartialDownloadMintsNoEpisodeAndGetsASideFileLine(): void
    {
        $identity = $this->createMock(MediaIdentityRepository::class);
        $identity->expects(self::never())->method('findOrCreateMediaVolume');
        $identity->expects(self::never())->method('findOrCreateMediaEntry');
        $identity->expects(self::never())->method('lineForEntries');
        $identity->expects(self::never())->method('createMediaItem');
        $identity->method('findLiveVideosNamed')->willReturn(Result::successWithArray([]));
        $identity->method('findLiveTitleFiles')->willReturn(Result::successWithArray([]));
        // Season 1 exists, because the show's ten episodes are in it. Episode 11 does not.
        $identity->method('findMediaVolume')->willReturn(Result::successWithNullableInt(80));
        $identity->expects(self::once())->method('findMediaEntry')
            ->with(80, 11)->willReturn(Result::successWithNullableInt(null));
        $identity->expects(self::once())->method('lineForSideFile')
            ->with(600, 1, null, [], null, self::anything(), null)->willReturn(Result::successWithInt(916));

        $mediaTypeClassifier = self::createStub(MediaTypeClassifier::class);
        $mediaTypeClassifier->method('getMediaKind')->willReturn(MediaKind::Series);

        $resolver = $this->makeResolver($identity, $mediaTypeClassifier);
        $itemId = self::resolvePlacedFile($resolver, 600, '/lib/Series/Show/Show - S01E11 - Name.mkv.part');

        self::assertSame(916, $itemId);
    }

    /**
     * The stray-subtitle half of the same bug. A `.srt` for an episode no video exists for
     * minted that episode, and it now gets a line that links nothing instead.
     */
    public function testASubtitleForAMissingEpisodeLinksNothing(): void
    {
        $identity = $this->createMock(MediaIdentityRepository::class);
        $identity->expects(self::never())->method('findOrCreateMediaVolume');
        $identity->expects(self::never())->method('findOrCreateMediaEntry');
        $identity->expects(self::never())->method('lineForEntries');
        $identity->method('findLiveVideosNamed')->willReturn(Result::successWithArray([]));
        $identity->method('findLiveTitleFiles')->willReturn(Result::successWithArray([]));
        // Not even the season exists, which is the shape a subtitle-only folder has.
        $identity->expects(self::once())->method('findMediaVolume')
            ->with(600, 1)->willReturn(Result::successWithNullableInt(null));
        $identity->expects(self::never())->method('findMediaEntry');
        $identity->expects(self::once())->method('lineForSideFile')
            ->with(600, 1, null, [], null, self::anything(), null)->willReturn(Result::successWithInt(917));

        $mediaTypeClassifier = self::createStub(MediaTypeClassifier::class);
        $mediaTypeClassifier->method('getMediaKind')->willReturn(MediaKind::Series);

        $resolver = $this->makeResolver($identity, $mediaTypeClassifier);
        $itemId = self::resolvePlacedFile($resolver, 600, '/lib/Series/Show/Show - S01E11.en.srt');

        self::assertSame(917, $itemId);
    }

    /**
     * The entry exists and no line holds that exact ordered set, which is the combined-file shape:
     * episode 4 is linked to a line for `[3, 4]` and to none for `[4]` alone. The side file links
     * episode 4 on its own line rather than ride the combined file's line, because a side file
     * never decides what a line of media holds.
     */
    public function testASideFileOfAnEpisodeInACombinedFileLinksItsOwnEpisode(): void
    {
        $identity = $this->createMock(MediaIdentityRepository::class);
        $identity->expects(self::never())->method('lineForEntries');
        $identity->expects(self::never())->method('findExactItemForEntries');
        $identity->method('findMediaVolume')->willReturn(Result::successWithNullableInt(80));
        $identity->method('findMediaEntry')->willReturn(Result::successWithNullableInt(84));
        $identity->method('findLiveVideosNamed')->willReturn(Result::successWithArray([]));
        $identity->method('findLiveTitleFiles')->willReturn(Result::successWithArray([]));
        $identity->expects(self::once())->method('lineForSideFile')
            ->with(600, 1, null, [84], null, self::anything(), null)->willReturn(Result::successWithInt(918));

        $mediaTypeClassifier = self::createStub(MediaTypeClassifier::class);
        $mediaTypeClassifier->method('getMediaKind')->willReturn(MediaKind::Series);

        $resolver = $this->makeResolver($identity, $mediaTypeClassifier);
        $itemId = $resolver->resolveItemIdForEntries(600, MediaKind::Series, 1, [4], '2026-07-07 00:00:00', 'srt', [], '/lib/Series/Show/Show - S01E04.en.srt', '/lib/Series/Show');

        self::assertSame(918, $itemId);
    }

    /**
     * WavPack carries media, so it gets a line of media of its own rather than a side file's
     * line. Its tags link that line to its track later.
     */
    public function testAWavPackTrackGetsALineOfItsOwn(): void
    {
        $identity = $this->createMock(MediaIdentityRepository::class);
        $identity->expects(self::never())->method('findMediaVolume');
        $identity->expects(self::never())->method('lineForSideFile');
        $identity->expects(self::once())->method('lineWithoutLinks')
            ->with(700, 1, self::anything(), null)->willReturn(Result::successWithInt(919));

        $mediaTypeClassifier = self::createStub(MediaTypeClassifier::class);
        $mediaTypeClassifier->method('getMediaKind')->willReturn(MediaKind::Music);

        $resolver = $this->makeResolver($identity, $mediaTypeClassifier);
        $itemId = self::resolveFile($resolver, 700, '/lib/Music/King Crimson/Red (1974)/05 - Starless.wv', '2026-07-07 00:00:00');

        self::assertSame(919, $itemId);
    }

    public function testNonSeriesFileUsesTitleLevelItem(): void
    {
        $identity = $this->createMock(MediaIdentityRepository::class);
        $identity->expects(self::never())->method('findOrCreateMediaVolume');
        $identity->expects(self::once())->method('lineForTitle')
            ->with(500, 1, self::anything())->willReturn(Result::successWithInt(902));

        $mediaTypeClassifier = self::createStub(MediaTypeClassifier::class);
        $mediaTypeClassifier->method('getMediaKind')->willReturn(MediaKind::Movie);

        $resolver = $this->makeResolver($identity, $mediaTypeClassifier);
        $itemId = self::resolveFile($resolver, 500, '/lib/Movies/Some Movie (2020).mkv', '2026-07-07 00:00:00');

        self::assertSame(902, $itemId);
    }

    public function testInvalidTitleReturnsZero(): void
    {
        $identity = self::createStub(MediaIdentityRepository::class);
        $mediaTypeClassifier = self::createStub(MediaTypeClassifier::class);

        $resolver = $this->makeResolver($identity, $mediaTypeClassifier);
        self::assertSame(0, self::resolveFile($resolver, 0, '/lib/x.mkv', '2026-07-07 00:00:00'));
    }

    // resolveTitleId (shared with the scanner)

    public function testResolveTitleIdReturnsExistingRowAsCacheable(): void
    {
        $identity = $this->createMock(MediaIdentityRepository::class);
        $identity->method('findTitleByPath')->willReturn(Result::successWithArray(['id' => 93713]));
        $identity->expects(self::never())->method('createTitle');

        $resolver = $this->makeResolver($identity, self::createStub(MediaTypeClassifier::class));
        $resolution = $resolver->resolveTitleId('/lib/Show', $this->metadata(), '2026-07-07 00:00:00');

        self::assertSame(93713, $resolution->id);
        self::assertTrue($resolution->existedBefore, 'An existing title id is safe to cache.');
    }

    public function testResolveTitleIdCreatesMissingTitleAsNonCacheable(): void
    {
        $identity = $this->createMock(MediaIdentityRepository::class);
        $identity->method('findTitleByPath')->willReturn(Result::success());
        $metadata = $this->metadata();
        $identity->expects(self::once())->method('createTitle')->with($metadata, self::anything())->willReturn(\App\Core\Models\Result::successWithInt(500));

        $resolver = $this->makeResolver($identity, self::createStub(MediaTypeClassifier::class));
        $resolution = $resolver->resolveTitleId('/lib/Show', $metadata, '2026-07-07 00:00:00');

        self::assertSame(500, $resolution->id);
        self::assertFalse($resolution->existedBefore, 'A freshly-created title must not be cached (its txn may roll back).');
    }

    /**
     * An empty title path names a file outside every library. The lookup would find the one
     * title stored with an empty path and join the file to it, so the path is refused before
     * the repository is asked anything.
     */
    public function testResolveTitleIdRefusesAnEmptyTitlePath(): void
    {
        $identity = $this->createMock(MediaIdentityRepository::class);
        $identity->expects(self::never())->method('findTitleByPath');
        $identity->expects(self::never())->method('createTitle');

        $resolver = $this->makeResolver($identity, self::createStub(MediaTypeClassifier::class));
        $resolution = $resolver->resolveTitleId('', $this->metadata(), '2026-07-07 00:00:00');

        self::assertSame(0, $resolution->id);
        self::assertFalse($resolution->existedBefore);
    }

    // resolveItemId (shared with the scanner)

    public function testResolveItemIdForEntriesSeriesUsesPerEpisodeItem(): void
    {
        $identity = $this->createMock(MediaIdentityRepository::class);
        $identity->expects(self::once())->method('findOrCreateMediaVolume')
            ->with(93713, 1, self::anything())->willReturn(5000);
        $identity->expects(self::once())->method('findOrCreateMediaEntry')
            ->with(93713, 5000, 1, self::anything())->willReturn(880985);
        $identity->expects(self::once())->method('lineForEntries')
            ->with(93713, [880985], 1, self::anything())->willReturn(Result::successWithInt(900));
        $identity->expects(self::never())->method('createMediaItem');

        $resolver = $this->makeResolver($identity, self::createStub(MediaTypeClassifier::class));
        self::assertSame(900, $resolver->resolveItemIdForEntries(93713, MediaKind::Series, 1, [1], '2026-07-07 00:00:00'));
    }

    public function testResolveItemIdMapsAbsoluteNumbersByPosition(): void
    {
        $identity = $this->createMock(MediaIdentityRepository::class);
        $identity->method('findOrCreateMediaVolume')->willReturn(5000);
        $entryIds = [81, 82, 83];
        $identity->expects(self::exactly(3))->method('findOrCreateMediaEntry')
            ->willReturnCallback(static function () use (&$entryIds): int {
                $id = array_shift($entryIds);
                self::assertIsInt($id);
                return $id;
            });
        $expectedWrites = [[81, 101, true], [82, 102, true], [83, 103, true]];
        $identity->expects(self::exactly(3))->method('setMediaEntryAbsoluteNumber')
            ->willReturnCallback(static function (int $id, int $absolute, bool $onlyIfNull) use (&$expectedWrites): Result {
                self::assertSame(array_shift($expectedWrites), [$id, $absolute, $onlyIfNull]);
                return Result::success();
            });
        $identity->method('lineForEntries')->willReturn(Result::successWithInt(900));

        $resolver = $this->makeResolver($identity, self::createStub(MediaTypeClassifier::class));

        self::assertSame(900, $resolver->resolveItemIdForEntries(
            93713,
            MediaKind::Series,
            1,
            [1, 2, 3],
            '2026-07-07 00:00:00',
            'mkv',
            [101, 102, 103],
        ));
    }

    /** A name in absolute numbers alone joins the episodes Sonarr gave those numbers, and mints none. */
    public function testAFileNamedInAbsoluteNumbersJoinsTheEpisodesThatHoldThem(): void
    {
        $identity = $this->createMock(MediaIdentityRepository::class);
        $identity->expects(self::never())->method('findOrCreateMediaVolume');
        $identity->expects(self::never())->method('findOrCreateMediaEntry');
        $identity->expects(self::once())->method('findEntriesByAbsoluteNumbers')->with(93713, [76])->willReturn(Result::successWithArray([81]));
        $identity->expects(self::once())->method('lineForEntries')->with(93713, [81], 1, '2026-07-07 00:00:00')->willReturn(Result::successWithInt(900));
        $identity->expects(self::never())->method('createMediaItem');

        $resolver = $this->makeResolver($identity, self::createStub(MediaTypeClassifier::class));

        self::assertSame(900, $resolver->resolveItemIdForEntries(93713, MediaKind::Series, null, [], '2026-07-07 00:00:00', 'mkv', [76]));
    }

    public function testAFileWhoseAbsoluteNumberNoEpisodeHoldsGetsALineOfItsOwn(): void
    {
        $identity = $this->createMock(MediaIdentityRepository::class);
        $identity->method('findEntriesByAbsoluteNumbers')->willReturn(Result::successWithArray([]));
        $identity->expects(self::never())->method('lineForEntries');
        $identity->expects(self::once())->method('lineWithoutLinks')
            ->with(93713, 1, '2026-07-07 00:00:00', null)->willReturn(Result::successWithInt(901));

        $resolver = $this->makeResolver($identity, self::createStub(MediaTypeClassifier::class));

        self::assertSame(901, $resolver->resolveItemIdForEntries(93713, MediaKind::Series, null, [], '2026-07-07 00:00:00', 'mkv', [76]));
    }

    public function testResolveItemIdStoresNoAbsoluteNumberWhenCountsDiffer(): void
    {
        $identity = $this->createMock(MediaIdentityRepository::class);
        $identity->method('findOrCreateMediaVolume')->willReturn(5000);
        $entryIds = [81, 82, 83];
        $identity->method('findOrCreateMediaEntry')
            ->willReturnCallback(static function () use (&$entryIds): int {
                $id = array_shift($entryIds);
                self::assertIsInt($id);
                return $id;
            });
        $identity->expects(self::never())->method('setMediaEntryAbsoluteNumber');
        $identity->method('lineForEntries')->willReturn(Result::successWithInt(900));

        $resolver = $this->makeResolver($identity, self::createStub(MediaTypeClassifier::class));

        self::assertSame(900, $resolver->resolveItemIdForEntries(
            93713,
            MediaKind::Series,
            1,
            [1, 2, 3],
            '2026-07-07 00:00:00',
            'mkv',
            [101],
        ));
    }

    public function testResolveItemIdForEntriesSeriesWithoutEpisodeGetsALineOfItsOwn(): void
    {
        $identity = $this->createMock(MediaIdentityRepository::class);
        $identity->expects(self::never())->method('findOrCreateMediaVolume');
        $identity->expects(self::never())->method('findOrCreateMediaEntry');
        $identity->expects(self::once())->method('lineWithoutLinks')
            ->with(93713, 1, self::anything(), null)->willReturn(Result::successWithInt(901));

        $resolver = $this->makeResolver($identity, self::createStub(MediaTypeClassifier::class));
        self::assertSame(901, $resolver->resolveItemIdForEntries(93713, MediaKind::Series, null, [], '2026-07-07 00:00:00'));
    }

    public function testResolveItemIdForEntriesResolutionFailureGetsALineOfItsOwn(): void
    {
        $identity = $this->createMock(MediaIdentityRepository::class);
        // A null member id (DB failure / degenerate) links no episode, so the video gets a line of its own.
        $identity->expects(self::once())->method('findOrCreateMediaVolume')->willReturn(5000);
        $identity->expects(self::once())->method('findOrCreateMediaEntry')->willReturn(null);
        $identity->expects(self::once())->method('lineWithoutLinks')
            ->with(93713, 1, self::anything(), null)->willReturn(Result::successWithInt(902));

        $resolver = $this->makeResolver($identity, self::createStub(MediaTypeClassifier::class));
        self::assertSame(902, $resolver->resolveItemIdForEntries(93713, MediaKind::Series, 2, [5], '2026-07-07 00:00:00'));
    }

    public function testResolveItemIdForEntriesNonSeriesUsesTitleLevelItem(): void
    {
        $identity = $this->createMock(MediaIdentityRepository::class);
        $identity->expects(self::never())->method('findOrCreateMediaVolume');
        $identity->expects(self::once())->method('lineForTitle')
            ->with(500, 1, self::anything())->willReturn(Result::successWithInt(903));

        $resolver = $this->makeResolver($identity, self::createStub(MediaTypeClassifier::class));
        self::assertSame(903, $resolver->resolveItemIdForEntries(500, MediaKind::Movie, null, [], '2026-07-07 00:00:00'));
    }

    public function testResolveItemIdForEntriesInvalidTitleReturnsZero(): void
    {
        $identity = self::createStub(MediaIdentityRepository::class);

        $resolver = $this->makeResolver($identity, self::createStub(MediaTypeClassifier::class));
        self::assertSame(0, $resolver->resolveItemIdForEntries(0, MediaKind::Movie, null, [], '2026-07-07 00:00:00'));
    }

    private function metadata(): TitleMetadata
    {
        return new TitleMetadata('/lib/Show', 'Show', 2026, null, null);
    }
}
