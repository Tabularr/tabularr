<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Services;

use App\Connections\Servarr\Clients\LidarrAlbumClient;
use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrFileRecordClient;
use App\Connections\Servarr\Clients\ServarrFilesClient;
use App\Connections\Servarr\Clients\ServarrLanguageClient;
use App\Connections\Servarr\Clients\ServarrQualityDefinitionClient;
use App\Connections\Servarr\FileRecords\FileRecordPlanner;
use App\Connections\Servarr\FileRecords\ServarrFileRecordLists;
use App\Connections\Servarr\FileRecords\ServarrNameReader;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrLanguageMapper;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Connections\Servarr\Resolution\ServarrTitleResolver;
use App\Connections\Servarr\Services\ServarrContextProcessor;
use App\Connections\Servarr\Services\ServarrFileRecords;
use App\Connections\Servarr\Updates\ServarrCommandProcessor;
use App\Core\Models\Result;
use App\Core\Process\ProcessIdentity;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\Library\Rename\NameTrades;
use App\MediaManager\FileRecords\OwedFileRecord;
use App\MediaManager\FileRecords\RenamedFilePlace;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\Servarr\FakeLidarrRecords as Lidarr;
use Tests\Support\Logging\SpyLogger;

/**
 * Renamed track files keep the tracks, the quality, and the release group they have in Lidarr, whose records follow
 * a file's tags rather than its name, so a file that took another's name is still on its own tracks.
 */
final class ServarrFileRecordsLidarrTest extends TestCase
{
    private const string ONE = '01 - Overture.flac';
    private const string TWO = '02 - Second Song.flac';
    private const string THREE = '03 - Finale.flac';

    private Lidarr $lidarr;

    #[\Override]
    protected function setUp(): void
    {
        $this->lidarr = new Lidarr();
    }

    /**
     * Two files trade names, with Lidarr's library scan between the rename and the put back and with none. Either
     * way each name still has the record of the file that had it before, which a scan only reads again with the size
     * and the audio of the file there now, so a Manual Import puts each record on the tracks of the file it has now,
     * with the file's own quality and release group.
     */
    #[DataProvider('trades')]
    public function testTrackFilesThatTradeNamesKeepTheirTracksAndDetails(bool $isScanned): void
    {
        $before = $this->library();
        $owed = $this->written([self::ONE => self::TWO, self::TWO => self::ONE]);
        if ($isScanned) {
            $this->lidarr->scan([self::ONE => [4002], self::TWO => [4001], self::THREE => [4003]], [self::ONE => Lidarr::MP3]);
        }
        $this->lidarr->asked = [];

        self::assertTrue($this->records()->putBack(Lidarr::FOLDER, $owed)->isSuccess());

        self::assertEquals($before[self::ONE], $this->lidarr->record(self::TWO), 'the first file is the second name now');
        self::assertEquals($before[self::TWO], $this->lidarr->record(self::ONE), 'the second file is the first name now');
        self::assertEquals($before[self::THREE], $this->lidarr->record(self::THREE));
        self::assertSame(['GET /trackfile', 'GET /track', 'GET /album/' . Lidarr::ALBUM, 'POST /command ManualImport', 'GET /trackfile', 'GET /track'], $this->lidarr->asked);
    }

    /** @return iterable<string, array{bool}> */
    public static function trades(): iterable
    {
        yield 'after a library scan' => [true];
        yield 'with no library scan asked for' => [false];
    }

    /**
     * A Manual Import of Lidarr names the album, its artist, and the release a person chose for it, and does not let
     * Lidarr switch to another release, and it names no languages, which Lidarr's tracks do not have. Lidarr leaves
     * the files beside a track alone, so nothing is put aside for it.
     */
    public function testAManualImportNamesTheAlbumByTheReleaseAPersonChose(): void
    {
        $this->library();
        $owed = $this->written([self::ONE => self::TWO, self::TWO => self::ONE]);
        $trades = $this->createMock(NameTrades::class);
        $trades->expects(self::never())->method('hold');

        self::assertTrue($this->records(trades: $trades)->putBack(Lidarr::FOLDER, $owed)->isSuccess());

        self::assertCount(2, $this->lidarr->imported);
        foreach ($this->lidarr->imported as $file) {
            self::assertSame(['artistId' => Lidarr::ARTIST, 'albumId' => Lidarr::ALBUM, 'albumReleaseId' => Lidarr::RELEASE, 'disableReleaseSwitching' => true], array_intersect_key($file, array_flip(['artistId', 'albumId', 'albumReleaseId', 'disableReleaseSwitching'])));
            self::assertArrayNotHasKey('languages', $file);
        }
        $on = array_column($this->lidarr->imported, 'trackIds', 'path');
        self::assertSame([4002], $on[Lidarr::FOLDER . '/' . self::ONE]);
        self::assertSame([4001], $on[Lidarr::FOLDER . '/' . self::TWO]);
    }

    /**
     * Two files that get new names of their own lose their release group to the new records a library scan gives
     * them, and the write gives it back, in one request for the files with the same details and in one each for
     * files whose details differ, because Lidarr's editor gives every file of a request the same values.
     */
    #[DataProvider('releaseGroups')]
    public function testFilesWithDifferentDetailsAreWrittenInARequestEach(string $group, int $requests): void
    {
        $this->library();
        $this->lidarr->change(self::THREE, ['releaseGroup' => $group]);
        $before = [self::ONE => $this->lidarr->record(self::ONE), self::THREE => $this->lidarr->record(self::THREE)];
        $owed = $this->written([self::ONE => '01 - Overture (remaster).flac', self::THREE => '03 - Finale (remaster).flac']);
        $this->lidarr->scan(['01 - Overture (remaster).flac' => [4001], self::TWO => [4002], '03 - Finale (remaster).flac' => [4003]]);
        self::assertSame('', $this->lidarr->record('01 - Overture (remaster).flac')['group'], 'a scan gives a new record no release group');
        $this->lidarr->asked = [];

        self::assertTrue($this->records()->putBack(Lidarr::FOLDER, $owed)->isSuccess());

        self::assertSame(['GET /trackfile', 'GET /track', ...array_fill(0, $requests, 'PUT /trackfile/editor')], $this->lidarr->asked);
        self::assertEquals($before[self::ONE], $this->lidarr->record('01 - Overture (remaster).flac'));
        self::assertEquals($before[self::THREE], $this->lidarr->record('03 - Finale (remaster).flac'));
    }

    /** @return iterable<string, array{string, int}> */
    public static function releaseGroups(): iterable
    {
        yield 'the same release group' => ['ONE', 1];
        yield 'another release group' => ['THR', 2];
    }

    /** Lidarr that does not answer the read of the album leaves the records to wait, and imports nothing. */
    public function testALidarrThatDoesNotAnswerForTheAlbumLeavesTheRecordsWaiting(): void
    {
        $this->library();
        $owed = $this->written([self::ONE => self::TWO, self::TWO => self::ONE]);
        $this->lidarr->answersAlbum = false;

        $back = $this->records()->putBack(Lidarr::FOLDER, $owed);

        self::assertTrue($back->isFailure());
        self::assertSame('Lab Lidarr did not answer', $back->getMessage());
        self::assertSame([], $this->lidarr->imported);
    }

    public function testALidarrThatIsAwaySaysSo(): void
    {
        $this->library();
        $owed = $this->written([self::ONE => '01 - Overture (remaster).flac']);
        $this->lidarr->isUp = false;

        self::assertTrue($this->records()->read(Lidarr::FOLDER)->isFailure());
        $back = $this->records()->putBack(Lidarr::FOLDER, $owed);
        self::assertTrue($back->isFailure());
        self::assertSame('Lab Lidarr did not answer', $back->getMessage());
    }

    /** Lidarr's album is found by its folder in Tabularr's own database, so a folder it holds no album of asks Lidarr nothing. */
    public function testAnAlbumLidarrDoesNotHoldHasNothingToGiveBack(): void
    {
        $records = $this->records(album: Result::successWithArray([]));

        self::assertTrue($records->read(Lidarr::FOLDER)->isNoOp());
        self::assertTrue($records->putBack(Lidarr::FOLDER, [$this->owed(self::ONE, self::TWO)])->isSuccess());
        self::assertSame([], $this->lidarr->asked);
    }

    public function testADatabaseThatDoesNotAnswerLeavesTheRecordsWaiting(): void
    {
        $back = $this->records(album: Result::databaseFailure('locked'))->putBack(Lidarr::FOLDER, [$this->owed(self::ONE, self::TWO)]);

        self::assertTrue($back->isFailure());
        self::assertSame('the database did not answer', $back->getMessage());
        self::assertSame([], $this->lidarr->asked);
    }

    /**
     * Lidarr was away before the rename, so what Tabularr last read stands in for the record its library scan dropped
     * since. Lidarr's history says nothing of a dropped track file, so it is not asked.
     */
    public function testAFileWhoseRecordCouldNotBeReadGetsWhatTabularrLastReadOfIt(): void
    {
        $this->library();
        $known = ['id' => $this->lidarr->idOf(self::ONE), 'release_group' => 'ONE', 'edition' => '', 'quality' => 'FLAC', 'languages' => []];
        $owed = [new OwedFileRecord(1, Lidarr::FOLDER, Lidarr::FOLDER . '/' . self::ONE, Lidarr::FOLDER . '/01 - Overture (remaster).flac', RenamedFilePlace::Held, 0, 0, ['size' => 1, 'mtime' => 1, 'inode' => 1], null, $known)];
        $this->lidarr->scan(['01 - Overture (remaster).flac' => [4001], self::TWO => [4002], self::THREE => [4003]]);
        $this->lidarr->asked = [];

        self::assertTrue($this->records()->putBack(Lidarr::FOLDER, $owed)->isSuccess());

        self::assertSame(['on' => [4001], 'quality' => 'FLAC', 'group' => 'ONE'], $this->lidarr->record('01 - Overture (remaster).flac'));
        self::assertSame([], array_values(array_filter($this->lidarr->asked, static fn(string $asked): bool => str_contains($asked, '/history'))));
    }

    /** @return array<string, array<string, mixed>> Three track files with details of their own, by name. */
    private function library(): array
    {
        $this->lidarr->has(self::ONE, [4001], ['releaseGroup' => 'ONE']);
        $this->lidarr->has(self::TWO, [4002], ['releaseGroup' => 'TWO', 'quality' => ['quality' => Lidarr::MP3, 'revision' => ['version' => 1, 'real' => 0, 'isRepack' => false]]]);
        $this->lidarr->has(self::THREE, [4003], ['releaseGroup' => 'THR']);

        return [self::ONE => $this->lidarr->record(self::ONE), self::TWO => $this->lidarr->record(self::TWO), self::THREE => $this->lidarr->record(self::THREE)];
    }

    /**
     * @param array<string, string> $moves
     * @return non-empty-list<OwedFileRecord>
     */
    private function written(array $moves): array
    {
        $records = $this->records()->read(Lidarr::FOLDER)->getValue();
        $owed = [];
        foreach ($moves as $old => $new) {
            $owed[] = new OwedFileRecord(1, Lidarr::FOLDER, Lidarr::FOLDER . '/' . $old, Lidarr::FOLDER . '/' . $new, RenamedFilePlace::Named, 6, Lidarr::ALBUM, ['size' => 1, 'mtime' => 1, 'inode' => 1], $records->at(Lidarr::FOLDER . '/' . $old), null, $records->at(Lidarr::FOLDER . '/' . $new), ProcessIdentity::current());
        }

        return $owed === [] ? self::fail('A rename moves a file.') : $owed;
    }

    private function owed(string $old, string $new): OwedFileRecord
    {
        return new OwedFileRecord(1, Lidarr::FOLDER, Lidarr::FOLDER . '/' . $old, Lidarr::FOLDER . '/' . $new, RenamedFilePlace::Named, 6, Lidarr::ALBUM, ['size' => 1, 'mtime' => 1, 'inode' => 1], null);
    }

    /** @param Result<array<string, mixed>>|null $album What Tabularr's database holds of the album at the folder. */
    private function records(?NameTrades $trades = null, ?Result $album = null): ServarrFileRecords
    {
        $logger = new SpyLogger();
        $handler = new ResultHandler($logger);
        $failures = new ServarrFetchFailureTracker();
        $meta = ServarrTypeMeta::forType('lidarr');
        self::assertNotNull($meta);
        $contexts = self::createStub(ServarrContextProcessor::class);
        $contexts->method('create')->willReturn(new ServarrContext($meta, Lidarr::FOLDER, 'http://lidarr', 'key', 6, 'Lab Lidarr', connectionKey: 'lidarr'));
        $satellites = self::createStub(MediaManagerSatelliteRepository::class);
        $satellites->method('findTitleByPath')->willReturn($album ?? Result::successWithArray(['servarr_title_id' => Lidarr::ALBUM]));
        $commands = self::createStub(ServarrCommandProcessor::class);
        $commands->method('manualImportAndWait')->willReturnCallback(function (ServarrContext $context, int $id, array $files): Result {
            $this->lidarr->import($files);

            return Result::success();
        });
        $client = new ServarrFileRecordClient($logger, $this->lidarr, $failures);
        $lists = new ServarrFileRecordLists(
            new ServarrQualityDefinitionClient($logger, $this->lidarr, $failures),
            new ServarrLanguageClient($logger, $this->lidarr, $failures),
            new ServarrLanguageMapper(new LanguageUtils()),
            $handler,
        );

        return new ServarrFileRecords(
            $contexts,
            self::createStub(ServarrTitleResolver::class),
            $satellites,
            $client,
            new FileRecordPlanner(new ServarrNameReader($client), $lists),
            new LidarrAlbumClient($logger, $this->lidarr, $failures),
            $commands,
            self::createStub(ServarrFilesClient::class),
            $trades ?? self::createStub(NameTrades::class),
            $handler,
            $logger,
        );
    }
}
