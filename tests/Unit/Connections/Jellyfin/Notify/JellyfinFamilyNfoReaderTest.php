<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Jellyfin\Notify;

use App\Config\Model\MediaKind;
use App\Connections\Jellyfin\Clients\JellyfinFamilyApiClient;
use App\Connections\Jellyfin\Notify\JellyfinFamilyMediaUpdates;
use App\Connections\Jellyfin\Notify\JellyfinFamilyNfoReader;
use App\Connections\Registry\Connection;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaServer\NfoReads\NfoReadAnswer;
use App\MediaServer\NfoReads\NfoReadTitle;
use App\MediaServer\Notify\MediaServerUpdateType;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Logging\SpyLogger;

/** Jellyfin and Emby are told of the folders of the written files, in one request, as of any changed file. */
final class JellyfinFamilyNfoReaderTest extends TestCase
{
    private bool $answers = true;

    public function testTheFoldersOfATitleTheServerHoldsAreToldOnceEach(): void
    {
        $sent = [];
        $reader = $this->reader($sent);
        $connection = new Connection('jf', 'Jellyfin', 'jellyfin', true, 'jf', 8096, false, '', 'key', '', [['local' => '/media/tv', 'remote' => '/data/tv']]);
        $title = new NfoReadTitle(1, MediaKind::Series, '/media/tv/Firefly', [
            '/media/tv/Firefly/tvshow.nfo',
            '/media/tv/Firefly/Season 01/S01E01.nfo',
            '/media/tv/Firefly/Season 01/S01E02.nfo',
        ], [['library' => '1', 'id' => 'f1']]);

        self::assertSame(['jellyfin', 'emby'], $reader->types());
        self::assertSame(NfoReadAnswer::Asked, $reader->read($connection, 'http://jf', $title)->getValue());
        $modified = MediaServerUpdateType::Modified->value;
        self::assertSame([[$modified . ' /data/tv/Firefly', $modified . ' /data/tv/Firefly/Season 01']], $sent);

        $this->answers = false;
        self::assertTrue($reader->read($connection, 'http://jf', $title)->isFailure());
    }

    /**
     * A title the server does not hold, a title in the library's own folder, and in Jellyfin a movie,
     * which it holds as its video file, are reached only through the whole library, so the reader
     * holds one library scan of each library for the end of the run and sends it once, where Emby
     * reads the folder of a movie it holds alone.
     */
    public function testATitleReachedOnlyThroughTheWholeLibraryIsOneLibraryScanAfterTheRun(): void
    {
        $sent = [];
        $reader = $this->reader($sent);
        $jellyfin = new Connection('jf', 'Jellyfin', 'jellyfin', true, 'jf', 8096, false, '', 'key', '', [['local' => '/media', 'remote' => '/data']]);
        $emby = new Connection('emby', 'Emby', 'emby', true, 'emby', 8096, false, '', 'key', '', [['local' => '/media', 'remote' => '/data']]);
        $new = new NfoReadTitle(2, MediaKind::Series, '/media/tv/New', ['/media/tv/New/tvshow.nfo'], []);
        $root = new NfoReadTitle(3, MediaKind::Series, '/media/tv', ['/media/tv/tvshow.nfo'], []);
        $movie = new NfoReadTitle(4, MediaKind::Movie, '/media/films/Alien (1979)', ['/media/films/Alien (1979)/movie.nfo'], [['library' => '2', 'id' => 'a1']]);

        self::assertSame(NfoReadAnswer::Held, $reader->read($jellyfin, 'http://jf', $new)->getValue());
        self::assertSame(NfoReadAnswer::Held, $reader->read($jellyfin, 'http://jf', $root)->getValue());
        self::assertSame(NfoReadAnswer::Held, $reader->read($jellyfin, 'http://jf', $movie)->getValue());
        self::assertSame(NfoReadAnswer::Asked, $reader->read($emby, 'http://emby', $movie)->getValue());
        $modified = MediaServerUpdateType::Modified->value;
        self::assertSame([[$modified . ' /data/films/Alien (1979)']], $sent, 'Only Emby\'s movie is sent at once.');

        self::assertTrue($reader->afterLedger($jellyfin, 'http://jf')->isSuccess());
        self::assertSame([[$modified . ' /data/films/Alien (1979)'], [$modified . ' /data/tv'], [$modified . ' /data/films']], $sent);
        self::assertTrue($reader->afterLedger($jellyfin, 'http://jf')->isSuccess());
        self::assertCount(3, $sent, 'What was sent is not sent again.');
    }

    /**
     * A series folder that is another library's own folder is sent to both servers for the NFO files
     * written beside its seasons, and Emby, which reads it in the inner library alone, is also sent one
     * library scan of the library that holds the series after the run.
     */
    public function testASeriesFolderThatIsAnotherLibrarysOwnFolderReachesBothLibraries(): void
    {
        $title = new NfoReadTitle(5, MediaKind::Series, '/data/tv/Alone', ['/data/tv/Alone/tvshow.nfo'], [['library' => '1', 'id' => 'a1']]);
        $modified = MediaServerUpdateType::Modified->value;
        foreach (['jellyfin' => [], 'emby' => [[$modified . ' /data/tv']]] as $type => $after) {
            $sent = [];
            $reader = $this->reader($sent);
            $connection = new Connection($type, $type, $type, true, $type, 8096, false, '', 'key', '');

            self::assertSame(NfoReadAnswer::Asked, $reader->read($connection, 'http://server', $title)->getValue());
            self::assertTrue($reader->afterLedger($connection, 'http://server')->isSuccess());
            self::assertSame([[$modified . ' /data/tv/Alone'], ...$after], $sent);
        }
    }

    /**
     * A title whose folder is a library's own folder that no other library holds is one library scan of
     * that folder after the run, also where its library has other folders, and the duty counts it as
     * asked only then. A series and a movie are one case, and so is a title the server does not hold.
     */
    public function testATitleThatOnlyItsOwnLibraryHoldsIsOneLibraryScanOfItsFolderAfterTheRun(): void
    {
        $modified = MediaServerUpdateType::Modified->value;
        $held = [['library' => '4', 'id' => 'b1']];
        foreach (['jellyfin', 'emby'] as $type) {
            foreach ([[MediaKind::Series, $held], [MediaKind::Movie, $held], [MediaKind::Series, []]] as [$kind, $items]) {
                $sent = [];
                $reader = $this->reader($sent);
                $connection = new Connection($type, $type, $type, true, $type, 8096, false, '', 'key', '');
                $title = new NfoReadTitle(6, $kind, '/data/one/Bluey', ['/data/one/Bluey/tvshow.nfo', '/data/one/Bluey/Season 01/S01E01.nfo'], $items);

                self::assertSame(NfoReadAnswer::Held, $reader->read($connection, 'http://server', $title)->getValue());
                self::assertSame([], $sent);
                self::assertTrue($reader->afterLedger($connection, 'http://server')->isSuccess());
                self::assertSame([[$modified . ' /data/one/Bluey']], $sent);
            }
        }
    }

    /** @param list<list<string>> $sent */
    private function reader(array &$sent): JellyfinFamilyNfoReader
    {
        $api = self::createStub(JellyfinFamilyApiClient::class);
        $api->method('getLibraries')->willReturn(Result::successWithArray([['Name' => 'TV', 'Locations' => ['/data/tv']], ['Name' => 'Films', 'Locations' => ['/data/films']], ['Name' => 'Alone', 'Locations' => ['/data/tv/Alone']], ['Name' => 'Pair', 'Locations' => ['/data/other', '/data/one/Bluey']]]));
        $api->method('notifyLibraryUpdates')->willReturnCallback(function (string $baseUrl, string $token, array $updates) use (&$sent): Result {
            /** @var list<array{path: string, type: MediaServerUpdateType}> $updates */
            $sent[] = array_map(static fn(array $update): string => $update['type']->value . ' ' . $update['path'], $updates);

            return $this->answers ? Result::success() : Result::runtimeFailure('Jellyfin did not answer.');
        });

        return new JellyfinFamilyNfoReader(new JellyfinFamilyMediaUpdates($api, new SpyLogger(), new SettableMonotonicClock()), self::createStub(ResultHandler::class));
    }
}
