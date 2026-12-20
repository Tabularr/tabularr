<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Identity;

use App\Config\Config;
use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Config\Model\MediaKind;
use App\Config\Registry\LibraryRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\Library\Factories\EpisodeParserFactory;
use App\Library\Factories\LibraryOptionsFactory;
use App\Library\Identity\FilmExtraKeyFollower;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Identity\MediaItemIdentityResolver;
use App\Library\Identity\MediaItemKind;
use App\Library\Paths\MediaTypeClassifier;
use App\Library\Scanner\FilmFileRoleParser;
use App\Library\Scanner\MediaKindEntryParsers;
use App\Library\Scanner\SeriesEntryParser;
use App\Library\ValueObjects\LibraryScanOptions;
use App\Library\ValueObjects\TitleMetadata;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A film's extra takes an item of its own, keyed so a returning extra finds it again, and the
 * film, its versions, its disc tree and its sidecars keep the title's item.
 *
 * Each case resolves against a migrated database, because the key's uniqueness and the kind's
 * CHECK are the schema's, not the resolver's. See docs/MEDIA_IDENTITY.md "Film extras".
 */
final class FilmExtraItemResolutionTest extends TestCase
{
    use \Tests\Support\AssertsResults;
    use CreatesTemporaryDirectories;

    private string $tempDir;
    private string $root;
    private string $now = '2026-10-29 10:00:00';
    private ?MainDatabase $mainDatabase = null;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('film-extras');
        $this->root = str_replace('\\', '/', $this->tempDir) . '/Movies';
        mkdir($this->root, 0777, true);
        $this->runMigration();
    }

    protected function tearDown(): void
    {
        $this->mainDatabase?->close();
        $this->mainDatabase = null;
    }

    public function testEachExtraTakesItsOwnItemAndTheFilmKeepsTheTitleItem(): void
    {
        $title = $this->root . '/Metropolis (1927)';
        $titleId = $this->title($title);

        $film = $this->resolve($titleId, $title, 'Metropolis (1927).mkv');
        $trailer = $this->resolve($titleId, $title, 'Metropolis (1927)-trailer.mkv');
        $featurette = $this->resolve($titleId, $title, 'Featurettes/The Restoration.mkv');
        $extrasFolder = $this->resolve($titleId, $title, 'Extras/Interview.mkv');

        self::assertSame(MediaItemKind::MEDIA, $this->kindOf($film));
        self::assertSame([MediaItemKind::EXTRA, 'metropolis (1927)-trailer'], [$this->kindOf($trailer), $this->keyOf($trailer)]);
        self::assertSame([MediaItemKind::EXTRA, 'featurettes/the restoration'], [$this->kindOf($featurette), $this->keyOf($featurette)]);
        self::assertSame(MediaItemKind::EXTRA, $this->kindOf($extrasFolder));
        self::assertCount(4, array_unique([$film, $trailer, $featurette, $extrasFolder]));
    }

    /** A trailer deleted and downloaded again, in another case and container, finds its item. */
    public function testAReturningExtraFindsItsItem(): void
    {
        $title = $this->root . '/Metropolis (1927)';
        $titleId = $this->title($title);

        $first = $this->resolve($titleId, $title, 'Trailers/Teaser.mkv');
        $again = $this->resolve($titleId, $title, 'trailers/teaser.mp4');

        self::assertSame($first, $again);
    }

    public function testTwoTitlesNeverShareAnExtraItem(): void
    {
        $one = $this->root . '/Metropolis (1927)';
        $two = $this->root . '/Nosferatu (1922)';

        self::assertNotSame(
            $this->resolve($this->title($one), $one, 'Trailers/Teaser.mkv'),
            $this->resolve($this->title($two), $two, 'Trailers/Teaser.mkv'),
        );
    }

    public function testVersionsPartsAndDiscClipsKeepTheTitleItems(): void
    {
        $title = $this->root . '/The General (1926)';
        $titleId = $this->title($title);

        $film = $this->resolve($titleId, $title, 'The General (1926) - 1080p.mkv');
        $version = $this->resolve($titleId, $title, 'The General (1926) - 2160p.mkv');
        $clip = $this->resolve($titleId, $title, 'BDMV/STREAM/00800.m2ts');
        $loneSecondPart = $this->resolve($titleId, $title, 'The General (1926) - cd2.mkv');

        self::assertSame($film, $version);
        self::assertSame($film, $clip);
        self::assertSame($film, $loneSecondPart, 'A cd2 with no cd1 beside it is the whole film, as Plex reads it.');
    }

    /**
     * A sidecar goes with its extra once the extra has a line, and never creates one, and a sidecar
     * the name of no extra gives goes with no extra. Each has a line of its own.
     */
    public function testASideFileGoesWithTheExtraItsKeyNames(): void
    {
        $title = $this->root . '/Metropolis (1927)';
        $titleId = $this->title($title);
        $film = $this->resolve($titleId, $title, 'Metropolis (1927).mkv');

        $early = $this->resolve($titleId, $title, 'Trailers/Teaser.en.srt');
        $trailer = $this->resolve($titleId, $title, 'Trailers/Teaser.mkv');
        $late = $this->resolve($titleId, $title, 'Trailers/Teaser.en.srt');
        $suffixSidecar = $this->resolve($titleId, $title, 'Metropolis (1927)-trailer.en.srt');
        $filmSidecar = $this->resolve($titleId, $title, 'Metropolis (1927).en.srt');
        $poster = $this->resolve($titleId, $title, 'Trailers/poster.jpg');
        $bareSidecar = $this->resolve($titleId, $title, 'Trailers/Teaser.srt');
        $info = $this->resolve($titleId, $title, 'Trailers/Teaser.nfo');

        $extra = $this->extraOf($trailer);
        self::assertGreaterThan(0, $extra);
        self::assertSame(0, $this->extraOf($early), 'A side file never creates an extra.');
        self::assertSame($extra, $this->extraOf($late));
        self::assertSame($extra, $this->extraOf($bareSidecar), 'A sidecar with the video\'s own stem has the extra\'s key itself.');
        self::assertSame($extra, $this->extraOf($info));
        self::assertSame(0, $this->extraOf($suffixSidecar), 'No extra has the key metropolis (1927)-trailer yet.');
        self::assertSame(0, $this->extraOf($filmSidecar));
        self::assertSame(0, $this->extraOf($poster));
        self::assertCount(9, array_unique([$film, $trailer, $early, $late, $suffixSidecar, $filmSidecar, $poster, $bareSidecar, $info]), 'Each file has a line of its own.');
    }

    /** A video with a longer key never rides a shorter one: Teaser and Teaser 2 are two extras. */
    public function testAnExtraKeyIsMatchedWholeAtADot(): void
    {
        $title = $this->root . '/Metropolis (1927)';
        $titleId = $this->title($title);

        $teaser = $this->resolve($titleId, $title, 'Trailers/Teaser.mkv');
        $teaserTwo = $this->resolve($titleId, $title, 'Trailers/Teaser 2.mkv');
        $sidecar = $this->resolve($titleId, $title, 'Trailers/Teaser 2.en.srt');

        self::assertNotSame($teaser, $teaserTwo);
        self::assertNotSame($this->extraOf($teaser), $this->extraOf($teaserTwo));
        self::assertSame($this->extraOf($teaserTwo), $this->extraOf($sidecar));
    }

    /**
     * An extra renamed or moved on disk keeps the item its old row was on, so its history stays
     * one timeline. A file that leaves the extras, a film that joins them and a move to another
     * film keep nothing.
     */
    public function testAnExtraRelocatedOnDiskKeepsItsItem(): void
    {
        $title = $this->root . '/Nosferatu (1922)';
        $titleId = $this->title($title);
        $film = $this->resolve($titleId, $title, 'Nosferatu (1922).mkv');
        $trailer = $this->resolve($titleId, $title, 'Trailers/Theatrical Trailer.mkv');
        $filmRow = $this->record($film, $title . '/Nosferatu (1922).mkv');
        $trailerRow = $this->record($trailer, $title . '/Trailers/Theatrical Trailer.mkv');
        $other = $this->root . '/Metropolis (1927)';
        $otherId = $this->title($other);
        $resolver = $this->resolver();

        self::assertSame($trailer, $resolver->extraItemKeptByRelocation($titleId, $trailerRow, $title . '/Trailers/Teaser.mkv', $title));
        self::assertSame($trailer, $resolver->extraItemKeptByRelocation($titleId, $trailerRow, $title . '/Featurettes/Teaser.mkv', $title));
        self::assertSame($trailer, $resolver->extraItemKeptByRelocation($titleId, $trailerRow, $title . '/Trailers/Teaser.en.srt', $title));
        self::assertNull($resolver->extraItemKeptByRelocation($titleId, $trailerRow, $title . '/Nosferatu (1922) - 1080p.mkv', $title));
        self::assertNull($resolver->extraItemKeptByRelocation($titleId, $filmRow, $title . '/Trailers/Teaser.mkv', $title));
        self::assertNull($resolver->extraItemKeptByRelocation($otherId, $trailerRow, $other . '/Trailers/Teaser.mkv', $other));
    }

    /**
     * An extra's key follows its video to the new path, so the renamed video's sidecars find it
     * and a new file at the old path takes an item of its own.
     */
    public function testARelocatedExtraTakesItsNewPathAsItsKey(): void
    {
        $title = $this->root . '/Nosferatu (1922)';
        $titleId = $this->title($title);
        $film = $this->resolve($titleId, $title, 'Nosferatu (1922).mkv');
        $trailer = $this->resolve($titleId, $title, 'Trailers/A.mkv');
        $this->record($trailer, $title . '/Trailers/A.mkv');
        $renamed = $this->record($trailer, $title . '/Trailers/B.mkv');

        $this->follower()->follow($renamed, $title . '/Trailers/B.mkv', $this->now);

        self::assertSame('trailers/b', $this->keyOf($trailer));
        self::assertSame($this->extraOf($trailer), $this->extraOf($this->resolve($titleId, $title, 'Trailers/B.en.srt')));
        $newcomer = $this->resolve($titleId, $title, 'Trailers/A.mkv');
        self::assertNotSame($trailer, $newcomer, 'Another trailer at the old path is another extra.');
        self::assertNotSame($film, $newcomer);
    }

    /** A sidecar and a path that reads as the film leave the key. */
    public function testAKeyStaysWhereNoVideoOfTheExtraMoved(): void
    {
        $title = $this->root . '/Nosferatu (1922)';
        $titleId = $this->title($title);
        $teaser = $this->resolve($titleId, $title, 'Trailers/Teaser.mkv');
        $sidecar = $this->record($teaser, $title . '/Trailers/Renamed.en.srt');
        $feature = $this->record($teaser, $title . '/Nosferatu (1922) - Teaser Cut.mkv');

        $this->follower()->follow($sidecar, $title . '/Trailers/Renamed.en.srt', $this->now);
        $this->follower()->follow($feature, $title . '/Nosferatu (1922) - Teaser Cut.mkv', $this->now);

        self::assertSame('trailers/teaser', $this->keyOf($teaser));
    }

    /**
     * A video renamed to the key another extra of the title holds is a copy of that extra now, so its
     * line joins that extra and the extra it left keeps its key.
     */
    public function testAVideoRenamedToTheKeyOfAnotherExtraJoinsThatExtra(): void
    {
        $title = $this->root . '/Nosferatu (1922)';
        $titleId = $this->title($title);
        $teaser = $this->resolve($titleId, $title, 'Trailers/Teaser.mkv');
        $other = $this->resolve($titleId, $title, 'Trailers/Other.mkv');
        $teaserExtra = $this->extraOf($teaser);
        $clash = $this->record($teaser, $title . '/Trailers/Other.mp4');

        $this->follower()->follow($clash, $title . '/Trailers/Other.mp4', $this->now);

        self::assertSame('trailers/other', $this->keyOf($teaser));
        self::assertSame($this->extraOf($other), $this->extraOf($teaser));
        self::assertSame('trailers/teaser', $this->extraKey($teaserExtra), 'The extra the video left keeps its key.');
    }

    /** Two copies of one extra on the disk are two lines of the one extra. */
    public function testTwoCopiesOfAnExtraAreTwoLinesOfTheOneExtra(): void
    {
        $title = $this->root . '/Metropolis (1927)';
        $titleId = $this->title($title);

        $first = $this->resolve($titleId, $title, 'Trailers/Teaser.mkv');
        $this->recordOnDisk($first, $title . '/Trailers/Teaser.mkv');
        $second = $this->resolve($titleId, $title, 'Trailers/Teaser.mp4');

        self::assertNotSame($first, $second);
        self::assertSame([MediaItemKind::EXTRA, 'trailers/teaser'], [$this->kindOf($second), $this->keyOf($second)]);
        self::assertSame($this->extraOf($first), $this->extraOf($second));
        self::assertSame(1, RowCast::int($this->mainDatabase()->getDb()->querySingle('SELECT COUNT(*) FROM media_title_extras')));
    }

    /**
     * A copy renamed to a new key, while the other copy stays at the old one, leaves the extra to the
     * copy that stays and takes an extra of its new key, and a lone copy renamed takes its extra along.
     */
    public function testARenamedCopyLeavesItsExtraToTheCopyThatStays(): void
    {
        $title = $this->root . '/Metropolis (1927)';
        $titleId = $this->title($title);
        $first = $this->resolve($titleId, $title, 'Trailers/Teaser.mkv');
        $this->recordOnDisk($first, $title . '/Trailers/Teaser.mkv');
        $second = $this->resolve($titleId, $title, 'Trailers/Teaser.mp4');
        $extra = $this->extraOf($first);
        $renamed = $this->record($second, $title . '/Trailers/Teaser Two.mp4');

        $this->follower()->follow($renamed, $title . '/Trailers/Teaser Two.mp4', $this->now);

        self::assertSame($extra, $this->extraOf($first));
        self::assertSame('trailers/teaser', $this->extraKey($extra));
        self::assertNotSame($extra, $this->extraOf($second));
        self::assertSame(['trailers/teaser two', 'trailers/teaser two'], [$this->keyOf($second), $this->extraKey($this->extraOf($second))]);

        $alone = $this->record($first, $title . '/Trailers/Teaser One.mkv');
        $this->follower()->follow($alone, $title . '/Trailers/Teaser One.mkv', $this->now);

        self::assertSame($extra, $this->extraOf($first), 'The lone copy keeps its extra and gives it its new key.');
        self::assertSame(['trailers/teaser one', 'trailers/teaser one'], [$this->keyOf($first), $this->extraKey($extra)]);
    }

    /** A caller with no path, and a series library, resolve as they did before extras had items. */
    public function testNoPathAndOtherKindsAreUnchanged(): void
    {
        $title = $this->root . '/Metropolis (1927)';
        $titleId = $this->title($title);
        $film = $this->resolve($titleId, $title, 'Metropolis (1927).mkv');

        self::assertSame($film, $this->resolver()->resolveItemIdForEntries($titleId, MediaKind::Movie, null, [], $this->now, 'mkv'));

        $show = $this->root . '/Show';
        $showId = $this->title($show);
        $extra = $this->resolver()->resolveItemIdForEntries(
            $showId,
            MediaKind::Series,
            null,
            [],
            $this->now,
            'mkv',
            [],
            $show . '/Featurettes/Making Of.mkv',
            $show,
        );
        self::assertSame(MediaItemKind::MEDIA, $this->kindOf($extra));
    }

    private function resolve(int $titleId, string $titlePath, string $belowTitle): int
    {
        $filePath = $titlePath . '/' . $belowTitle;

        return $this->resolver()->resolveItemIdForEntries(
            $titleId,
            MediaKind::Movie,
            null,
            [],
            $this->now,
            strtolower(pathinfo($filePath, PATHINFO_EXTENSION)),
            [],
            $filePath,
            $titlePath,
        );
    }

    private function record(int $itemId, string $filePath): int
    {
        $db = $this->mainDatabase()->getDb();
        $insert = $db->prepare('INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (:item, :path, :name, :ext, 1, 1, :now)');
        self::assertNotFalse($insert);
        $insert->bindValue(':item', $itemId, SQLITE3_INTEGER);
        $insert->bindValue(':path', $filePath, SQLITE3_TEXT);
        $insert->bindValue(':name', basename($filePath), SQLITE3_TEXT);
        $insert->bindValue(':ext', strtolower(pathinfo($filePath, PATHINFO_EXTENSION)), SQLITE3_TEXT);
        $insert->bindValue(':now', $this->now, SQLITE3_TEXT);
        self::assertNotFalse($insert->execute());

        return (int) $db->lastInsertRowID();
    }

    private function recordOnDisk(int $itemId, string $filePath): int
    {
        if (!is_dir(dirname($filePath))) {
            mkdir(dirname($filePath), 0777, true);
        }
        file_put_contents($filePath, 'video');

        return $this->record($itemId, $filePath);
    }

    private function extraOf(int $itemId): int
    {
        return RowCast::int($this->mainDatabase()->getDb()->querySingle('SELECT media_title_extra_id FROM media_items WHERE id = ' . $itemId));
    }

    private function extraKey(int $extraId): string
    {
        return RowCast::string($this->mainDatabase()->getDb()->querySingle('SELECT extra_key FROM media_title_extras WHERE id = ' . $extraId));
    }

    private function kindOf(int $itemId): string
    {
        $row = $this->mainDatabase()->getDb()->querySingle('SELECT kind FROM media_items WHERE id = ' . $itemId, true);

        return is_array($row) ? RowCast::string($row['kind'] ?? null) : '';
    }

    private function keyOf(int $itemId): string
    {
        $row = $this->mainDatabase()->getDb()->querySingle('SELECT extra_key FROM media_items WHERE id = ' . $itemId, true);

        return is_array($row) ? RowCast::string($row['extra_key'] ?? null) : '';
    }

    private function title(string $titlePath): int
    {
        $repository = new MediaIdentityRepository($this->mainDatabase(), self::createStub(LoggerInterface::class), new \App\Core\Database\SqliteRunnerFactory());

        return self::assertSucceeded($repository->createTitle(
            new TitleMetadata($titlePath, basename($titlePath), null, null, null, null),
            $this->now,
        ));
    }

    private function resolver(): MediaItemIdentityResolver
    {
        $logger = self::createStub(LoggerInterface::class);
        $registry = self::createStub(LibraryRegistry::class);
        $registry->method('getLibraries')->willReturn([
            new Library('films', 'Films', '', [new LibraryPath($this->root, 'movie', 1, null, false)]),
        ]);
        $registry->method('getMediaKindForPath')->willReturn(MediaKind::Movie);
        $options = self::createStub(LibraryOptionsFactory::class);
        $options->method('create')->willReturn(new LibraryScanOptions('/S(?P<season>\d{1,4})E(?P<start>\d{1,4})-E(?P<end>\d{1,4})/i'));

        return new MediaItemIdentityResolver(
            new MediaIdentityRepository($this->mainDatabase(), $logger, new \App\Core\Database\SqliteRunnerFactory()),
            new MediaTypeClassifier($registry),
            new MediaKindEntryParsers(new SeriesEntryParser(new EpisodeParserFactory($logger), $options, self::createStub(LibraryRegistry::class), self::createStub(\App\Library\Paths\TitlePathResolver::class), $logger)),
            new FilmFileRoleParser(),
            new \App\Library\Identity\FilmPartStacks(new MediaIdentityRepository($this->mainDatabase(), $logger, new \App\Core\Database\SqliteRunnerFactory()), new FilmFileRoleParser(), new \App\Library\Scanner\MediaPartParser(), new \App\Library\Identity\PartsReadAgain(new MediaIdentityRepository($this->mainDatabase(), $logger, new \App\Core\Database\SqliteRunnerFactory()), new \App\Library\Scanner\MediaPartParser(), $logger), $logger),
            new \App\Library\Identity\EntryPartStacks(new MediaIdentityRepository($this->mainDatabase(), $logger, new \App\Core\Database\SqliteRunnerFactory()), new \App\Library\Scanner\MediaPartParser(), new \App\Library\Identity\PartsReadAgain(new MediaIdentityRepository($this->mainDatabase(), $logger, new \App\Core\Database\SqliteRunnerFactory()), new \App\Library\Scanner\MediaPartParser(), $logger), $logger),
            $logger,
        );
    }

    private function follower(): FilmExtraKeyFollower
    {
        $logger = self::createStub(LoggerInterface::class);

        return new FilmExtraKeyFollower(
            new MediaIdentityRepository($this->mainDatabase(), $logger, new \App\Core\Database\SqliteRunnerFactory()),
            new FilmFileRoleParser(),
            $logger,
        );
    }

    private function mainDatabase(): MainDatabase
    {
        if ($this->mainDatabase === null) {
            $config = self::createStub(Config::class);
            $config->method('getDbDir')->willReturn($this->tempDir);
            $this->mainDatabase = new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
        }

        return $this->mainDatabase;
    }

    private function runMigration(): void
    {
        $runtimeDb = self::createStub(RuntimeDatabase::class);
        $runtimeDb->method('ensureAttached')->willReturn(Result::success('attached.', LogLevel::Debug)->withCategory('RuntimeDatabase'));
        $cacheDb = self::createStub(CacheSchema::class);
        $cacheDb->method('ensure')->willReturn(Result::success('ensured.', LogLevel::Debug)->withCategory('CacheSchema'));

        (new SchemaMigrator(
            new \App\Core\Utils\SystemMonotonicClock(),
            $this->mainDatabase(),
            self::createStub(LoggerInterface::class),
            $runtimeDb,
            $cacheDb,
            MigrationStates::temporary(),
            MigrationStates::temporaryLock(),
        ))->migrate();
    }
}
