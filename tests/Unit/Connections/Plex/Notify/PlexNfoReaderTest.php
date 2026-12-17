<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Plex\Notify;

use App\Config\Model\MediaKind;
use App\Connections\Plex\Clients\PlexApiClient;
use App\Connections\Plex\Notify\PlexNfoReader;
use App\Connections\Plex\ProviderSetup\PlexMetadataAgent;
use App\Connections\Plex\ProviderSetup\PlexMetadataAgentClient;
use App\Connections\Plex\Services\PlexFolderRefresh;
use App\Connections\Plex\Services\PlexSectionIndex;
use App\Connections\Registry\Connection;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaServer\NfoReads\NfoReadAnswer;
use App\MediaServer\NfoReads\NfoReadTitle;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Logging\SpyLogger;

/** Plex refreshes a title in each library that reads NFO files, and scans the folder where it holds none of it. */
final class PlexNfoReaderTest extends TestCase
{
    private const string SHOW = '/data/tv/Firefly';

    /** @var list<string> each request, in order */
    private array $asked = [];

    /** @var list<string> the items Plex holds */
    private array $held = ['77', '78'];

    private bool $answers = true;

    private SpyLogger $logger;

    protected function setUp(): void
    {
        $this->logger = new SpyLogger();
    }

    /**
     * Libraries 1 and 2 hold the shows, 1 on Plex NFO Series and 2 on Plex Series. Library 3 holds them
     * too, on a custom agent with NFO second, and library 4, on one without.
     */
    private function reader(): PlexNfoReader
    {
        $clock = new SettableMonotonicClock();
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturnCallback(fn(): Result => $this->answers ? Result::successWithArray(array_map(
            static fn(string $key): array => ['key' => $key, 'Location' => [['path' => '/data/tv']]],
            ['1', '2', '3', '4'],
        )) : Result::runtimeFailure('Plex did not answer.'));
        $api->method('refreshItem')->willReturnCallback(function (string $baseUrl, string $token, string $key): Result {
            $this->asked[] = 'refresh ' . $key;

            return Result::successWithBool(in_array($key, $this->held, true));
        });
        $api->method('refreshSectionPath')->willReturnCallback(function (string $baseUrl, string $token, string $section, string $path, bool $force = false): Result {
            $this->asked[] = 'scan ' . $section . ' ' . $path . ($force ? ' forced' : '');

            return Result::success();
        });
        $agents = self::createStub(PlexMetadataAgentClient::class);
        $agents->method('libraries')->willReturnCallback(fn(): Result => $this->answers ? Result::successWithArray([
            ['key' => '1', 'title' => 'NFO', 'type' => 'show', 'agent' => 'tv.plex.agents.nfo.series', 'agent_id' => 6],
            ['key' => '2', 'title' => 'Plex', 'type' => 'show', 'agent' => 'tv.plex.agents.series', 'agent_id' => 2],
            ['key' => '3', 'title' => 'Custom', 'type' => 'show', 'agent' => 'tv.plex.agents.custom.a', 'agent_id' => 9],
            ['key' => '4', 'title' => 'Custom without', 'type' => 'show', 'agent' => 'tv.plex.agents.custom.b', 'agent_id' => 10],
        ]) : Result::runtimeFailure('Plex did not answer.'));
        $agents->method('providers')->willReturn(Result::successWithArray([
            ['id' => 1, 'identifier' => 'tv.plex.agents.series', 'uri' => ''],
            ['id' => 2, 'identifier' => 'tv.plex.agents.nfo.series', 'uri' => ''],
        ]));
        $agents->method('agents')->willReturn(Result::successWithArray([
            new PlexMetadataAgent(9, 'Custom', 'tv.plex.agents.custom.a', false, [['item' => 1, 'provider' => 1], ['item' => 2, 'provider' => 2]]),
            new PlexMetadataAgent(10, 'Custom without', 'tv.plex.agents.custom.b', false, [['item' => 3, 'provider' => 1]]),
        ]));

        $index = new PlexSectionIndex($api, self::createStub(ResultHandler::class), $clock);

        return new PlexNfoReader($api, $index, new PlexFolderRefresh($api, $index, $this->logger), $agents, $clock, self::createStub(ResultHandler::class));
    }

    private static function connection(): Connection
    {
        return new Connection('plex', 'Office Plex', 'plex', true, 'plex', 32400, false, '', 'token', '', [['local' => '/media/tv', 'remote' => '/data/tv']]);
    }

    /** @param list<array{library: string, id: string}> $items */
    private static function title(array $items): NfoReadTitle
    {
        return new NfoReadTitle(1, MediaKind::Series, '/media/tv/Firefly', ['/media/tv/Firefly/tvshow.nfo'], $items);
    }

    public function testEachLibraryThatReadsNfoFilesRefreshesItsItem(): void
    {
        $answer = $this->reader()->read(self::connection(), 'http://plex', self::title([
            ['library' => '1', 'id' => '77'],
            ['library' => '2', 'id' => '80'],
            ['library' => '3', 'id' => '78'],
            ['library' => '4', 'id' => '81'],
        ]));

        self::assertTrue($answer->isSuccess());
        self::assertSame(NfoReadAnswer::Asked, $answer->getValue());
        self::assertSame(['refresh 77', 'refresh 78'], $this->asked, 'Plex Series alone and a custom agent without NFO read no file.');
    }

    /**
     * A plain scan of the folder adds a title Plex does not hold, with what its NFO file says. A forced
     * one would refresh every item of the library, so none is sent.
     */
    public function testALibraryWithoutTheTitleScansItsFolderPlain(): void
    {
        $answer = $this->reader()->read(self::connection(), 'http://plex', self::title([['library' => '1', 'id' => '99']]));

        self::assertTrue($answer->isSuccess());
        self::assertSame(NfoReadAnswer::Asked, $answer->getValue());
        self::assertSame(['refresh 99', 'scan 1 ' . self::SHOW, 'scan 3 ' . self::SHOW], $this->asked, 'An item Plex no longer holds is none.');
    }

    /**
     * A movie that shares its folder with others has the folder scanned as Plex scans for new files. A
     * library's own folder is not scanned at all, because a scan of it walks the whole library.
     */
    public function testAFolderThatIsNotTheTitlesOwnIsScannedPlain(): void
    {
        $loose = new NfoReadTitle(3, MediaKind::Movie, '/media/tv/Loose', ['/media/tv/Loose/Alien.nfo'], []);
        self::assertTrue($this->reader()->read(self::connection(), 'http://plex', $loose)->isSuccess());
        self::assertSame(['scan 1 /data/tv/Loose', 'scan 3 /data/tv/Loose'], $this->asked, 'Loose movies share the folder.');

        $this->asked = [];
        $root = new NfoReadTitle(4, MediaKind::Series, '/media/tv', ['/media/tv/tvshow.nfo'], []);
        self::assertTrue($this->reader()->read(self::connection(), 'http://plex', $root)->isSuccess());
        self::assertSame([], $this->asked, 'A library\'s own folder holds all of it.');
        self::assertCount(2, $this->logger->messagesAt(LogLevel::Info));
        self::assertStringContainsString('The request came from a read of NFO files.', $this->logger->messagesAt(LogLevel::Info)[0]);
    }

    public function testAServerWhoseLibrariesReadNoNfoFileIsNotAsked(): void
    {
        $connection = new Connection('plex', 'Office Plex', 'plex', true, 'plex', 32400, false, '', 'token', '', [['local' => '/media/movies', 'remote' => '/data/movies']]);
        $answer = $this->reader()->read($connection, 'http://plex', new NfoReadTitle(2, MediaKind::Movie, '/media/movies/Alien', ['/media/movies/Alien/movie.nfo'], []));

        self::assertTrue($answer->isSuccess());
        self::assertSame(NfoReadAnswer::NotRead, $answer->getValue());
        self::assertSame([], $this->asked);
    }

    public function testAServerThatDoesNotAnswerFails(): void
    {
        $this->answers = false;
        $answer = $this->reader()->read(self::connection(), 'http://plex', self::title([['library' => '1', 'id' => '77']]));

        self::assertTrue($answer->isFailure());
        self::assertSame(LogLevel::Warning, $answer->getLogLevel());
        self::assertSame([], $this->asked);
    }
}
