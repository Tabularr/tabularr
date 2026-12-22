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
use App\Library\Rename\OwedRenameNote;
use App\MediaManager\FileRecords\OwedFileRecord;
use App\MediaManager\FileRecords\RenamedFilePlace;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\Servarr\FakeRadarrRecords as Radarr;
use Tests\Support\Logging\SpyLogger;

/** Renamed movie files keep the quality, the release group, the edition, and the scene name they have in Radarr, and the movie shows the file it showed. */
final class ServarrFileRecordsRadarrTest extends TestCase
{
    private const string MAIN = 'Movie (2010) - First.mkv';
    private const string CUT = 'Movie (2010) - Second.mkv';

    private Radarr $radarr;

    #[\Override]
    protected function setUp(): void
    {
        $this->radarr = new Radarr();
    }

    /**
     * Two files of one movie trade names. The file the movie showed goes through a Manual Import, which Radarr gives
     * the movie's file to, and the other keeps its details by a write, so the movie still shows the same file under
     * its new name, and each file has its own edition, group, and scene name.
     */
    public function testTwoFilesOfAMovieThatTradeNamesKeepTheirDetailsAndTheMovieShowsTheSameFile(): void
    {
        $before = $this->library();
        $owed = $this->written([self::MAIN => self::CUT, self::CUT => self::MAIN]);
        $this->radarr->asked = [];

        self::assertTrue($this->records()->putBack(Radarr::FOLDER, $owed)->isSuccess());

        self::assertEquals($before[self::MAIN], $this->radarr->record(self::CUT), 'the shown file is the other name now');
        self::assertEquals($before[self::CUT], $this->radarr->record(self::MAIN));
        self::assertSame(['GET /moviefile', 'GET /parse', 'GET /parse', 'POST /command ManualImport', 'GET /moviefile', 'PUT /moviefile/bulk'], $this->radarr->asked, 'one command and one write for the movie');
        self::assertSame(Radarr::MOVIE, $this->radarr->imported[0]['movieId'] ?? null, 'a Manual Import names the movie');
        self::assertSame(['Theatrical', 'Movie.2010.Theatrical.1080p.BluRay-ONE'], [$this->radarr->imported[0]['edition'] ?? null, $this->radarr->imported[0]['sceneName'] ?? null]);
        self::assertArrayNotHasKey('episodeIds', $this->radarr->imported[0]);
    }

    /**
     * Both files of a movie get new names, and with no library scan in between neither has a record at its new name,
     * so both go through one Manual Import, the shown file last, because Radarr shows the file it imported last.
     */
    public function testTheMovieShowsTheSameFileWhenBothOfItsFilesAreImported(): void
    {
        $before = $this->library();
        $owed = $this->written([self::MAIN => 'Movie (2010) - A.mkv', self::CUT => 'Movie (2010) - B.mkv']);

        self::assertTrue($this->records()->putBack(Radarr::FOLDER, $owed)->isSuccess());

        self::assertCount(2, $this->radarr->imported);
        self::assertEquals($before[self::MAIN], $this->radarr->record('Movie (2010) - A.mkv'));
        self::assertEquals($before[self::CUT], $this->radarr->record('Movie (2010) - B.mkv'));
    }

    /**
     * A file renamed to a name that states nothing gets a new record from Radarr's library scan, with no edition and
     * no group, and the write gives back the edition, the group, and the scene name.
     */
    public function testAFileRenamedToANameThatStatesNothingGetsItsEditionAndSceneNameBack(): void
    {
        $before = $this->library();
        $owed = $this->written([self::MAIN => 'Movie (2010).mkv']);
        $this->radarr->scan(['Movie (2010).mkv', self::CUT]);
        self::assertSame(['', ''], [$this->radarr->record('Movie (2010).mkv')['edition'], $this->radarr->record('Movie (2010).mkv')['scene']]);

        self::assertTrue($this->records()->putBack(Radarr::FOLDER, $owed)->isSuccess());

        self::assertEquals($before[self::MAIN], $this->radarr->record('Movie (2010).mkv'));
    }

    /**
     * A record that a library scan made while the put back waited has the quality Radarr assumes for the extension,
     * at the resolution of the picture, so that one is a guess and the file gets its own quality back. A record with
     * the same source at another resolution than the picture's was set by a person, and stays.
     */
    #[DataProvider('pictures')]
    public function testAQualityAPersonSetWhileTheRecordWaitedStays(string $picture, string $wanted): void
    {
        $this->library();
        $owed = $this->written([self::MAIN => 'Movie (2010).mkv'], isLate: true);
        $this->radarr->scan(['Movie (2010).mkv', self::CUT]);
        $this->radarr->change('Movie (2010).mkv', ['quality' => ['quality' => Radarr::WEBDL_720, 'revision' => ['version' => 1, 'real' => 0, 'isRepack' => false]], 'mediaInfo' => ['audioLanguages' => 'eng', 'resolution' => $picture]]);

        self::assertTrue($this->records()->putBack(Radarr::FOLDER, $owed)->isSuccess());

        self::assertSame($wanted, $this->radarr->record('Movie (2010).mkv')['quality']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function pictures(): iterable
    {
        yield 'a 720p picture, so the scan assumed it' => ['1280x534', 'Bluray-1080p'];
        yield 'a 1080p picture, so a person set it' => ['1920x800', 'WEBDL-720p'];
        yield 'a picture of no size Radarr read, which counts as assumed' => ['', 'Bluray-1080p'];
    }

    /** A word of one of the movie's other titles in a new name is no release group, though Radarr reads it as one. */
    public function testAWordOfAnotherTitleOfTheMovieIsNoReleaseGroup(): void
    {
        $before = $this->library();
        $owed = $this->written([self::CUT => 'Movie (2010) - Return-ONE.mkv']);
        $this->radarr->scan([self::MAIN, 'Movie (2010) - Return-ONE.mkv']);

        self::assertTrue($this->records()->putBack(Radarr::FOLDER, $owed)->isSuccess());

        self::assertSame($before[self::CUT]['group'], $this->radarr->record('Movie (2010) - Return-ONE.mkv')['group']);
    }

    /**
     * A name Radarr does not read leaves the records to wait, whichever read needs it: what the new name states, the
     * quality Radarr assumes for a record made while the put back waited, and the details of a file Radarr had no
     * record of, which took the path of one it had.
     */
    #[DataProvider('unread')]
    public function testANameRadarrDoesNotReadLeavesTheRecordsWaiting(string $case): void
    {
        $this->library();
        $owed = match ($case) {
            'stated' => $this->written([self::MAIN => self::CUT, self::CUT => self::MAIN]),
            'assumed' => $this->written([self::MAIN => 'Movie (2010).mkv'], isLate: true),
            default => [new OwedFileRecord(1, Radarr::FOLDER, Radarr::FOLDER . '/Movie (2010) - Third.mkv', Radarr::FOLDER . '/' . self::CUT, RenamedFilePlace::Named, 5, Radarr::MOVIE, ['size' => 1, 'mtime' => 1, 'inode' => 1], null, former: $this->records()->read(Radarr::FOLDER)->getValue()->at(Radarr::FOLDER . '/' . self::CUT)), ...$this->written([self::CUT => 'Movie (2010).mkv'])],
        };
        if ($case === 'assumed') {
            $this->radarr->scan(['Movie (2010).mkv', self::CUT]);
            $this->radarr->change('Movie (2010).mkv', ['quality' => ['quality' => Radarr::WEBDL_720, 'revision' => ['version' => 1, 'real' => 0, 'isRepack' => false]]]);
        }
        $this->radarr->refused = ['GET /parse'];

        $back = $this->records()->putBack(Radarr::FOLDER, $owed);

        self::assertTrue($back->isFailure());
        self::assertSame('Lab Radarr did not answer', $back->getMessage());
        self::assertNotContains('PUT /moviefile/bulk', $this->radarr->asked);
        self::assertNotContains('POST /command ManualImport', $this->radarr->asked);
    }

    /** @return iterable<string, array{string}> */
    public static function unread(): iterable
    {
        yield 'what the new name states' => ['stated'];
        yield 'the quality Radarr assumes' => ['assumed'];
        yield 'a file Radarr had no record of' => ['guessed'];
    }

    /** @return array<string, array<string, mixed>> Two files of the movie, the one it shows first, by name. */
    private function library(): array
    {
        $this->radarr->has(self::MAIN, ['quality' => ['quality' => Radarr::BLURAY, 'revision' => ['version' => 1, 'real' => 0, 'isRepack' => false]], 'releaseGroup' => 'ONE', 'edition' => 'Theatrical', 'sceneName' => 'Movie.2010.Theatrical.1080p.BluRay-ONE']);
        $this->radarr->has(self::CUT, ['releaseGroup' => 'TWO', 'edition' => 'Director\'s Cut', 'sceneName' => 'Movie.2010.Directors.Cut.1080p.WEB-DL-TWO']);

        return [self::MAIN => $this->radarr->record(self::MAIN), self::CUT => $this->radarr->record(self::CUT)];
    }

    /**
     * @param array<string, string> $moves
     * @return non-empty-list<OwedFileRecord>
     */
    private function written(array $moves, bool $isLate = false): array
    {
        $records = $this->records()->read(Radarr::FOLDER)->getValue();
        $owed = [];
        foreach ($moves as $old => $new) {
            $owed[] = new OwedFileRecord(1, Radarr::FOLDER, Radarr::FOLDER . '/' . $old, Radarr::FOLDER . '/' . $new, RenamedFilePlace::Named, 5, Radarr::MOVIE, ['size' => 1, 'mtime' => 1, 'inode' => 1], $records->at(Radarr::FOLDER . '/' . $old), null, $records->at(Radarr::FOLDER . '/' . $new), ProcessIdentity::current(), new OwedRenameNote(tries: $isLate ? 1 : 0));
        }

        return $owed === [] ? self::fail('A rename moves a file.') : $owed;
    }

    private function records(): ServarrFileRecords
    {
        $logger = new SpyLogger();
        $handler = new ResultHandler($logger);
        $failures = new ServarrFetchFailureTracker();
        $meta = ServarrTypeMeta::forType('radarr');
        self::assertNotNull($meta);
        $contexts = self::createStub(ServarrContextProcessor::class);
        $contexts->method('create')->willReturn(new ServarrContext($meta, Radarr::FOLDER, 'http://radarr', 'key', 5, 'Lab Radarr', connectionKey: 'radarr'));
        $titles = self::createStub(ServarrTitleResolver::class);
        $titles->method('resolve')->willReturnCallback(fn(): Result => Result::successWithArray(['id' => Radarr::MOVIE, 'title' => 'Movie (2010)', 'movieFileId' => $this->radarr->shown, 'alternateTitles' => [['title' => 'Return-ONE']]]));
        $commands = self::createStub(ServarrCommandProcessor::class);
        $commands->method('manualImportAndWait')->willReturnCallback(function (ServarrContext $context, int $id, array $files): Result {
            $this->radarr->import($files);

            return Result::success();
        });
        $trades = self::createStub(NameTrades::class);
        $trades->method('hold')->willReturn(Result::success());
        $client = new ServarrFileRecordClient($logger, $this->radarr, $failures);
        $lists = new ServarrFileRecordLists(
            new ServarrQualityDefinitionClient($logger, $this->radarr, $failures),
            new ServarrLanguageClient($logger, $this->radarr, $failures),
            new ServarrLanguageMapper(new LanguageUtils()),
            $handler,
        );

        return new ServarrFileRecords(
            $contexts,
            $titles,
            self::createStub(MediaManagerSatelliteRepository::class),
            $client,
            new FileRecordPlanner(new ServarrNameReader($client), $lists),
            self::createStub(LidarrAlbumClient::class),
            $commands,
            self::createStub(ServarrFilesClient::class),
            $trades,
            $handler,
            $logger,
        );
    }
}
