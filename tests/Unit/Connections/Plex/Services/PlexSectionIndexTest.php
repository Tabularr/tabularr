<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Plex\Services;

use App\Connections\Plex\Clients\PlexApiClient;
use App\Connections\Plex\Services\PlexSectionIndex;
use App\Connections\Registry\Connection;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;

final class PlexSectionIndexTest extends TestCase
{
    private SettableMonotonicClock $clock;

    protected function setUp(): void
    {
        $this->clock = new SettableMonotonicClock();
    }

    /** Section matching includes later locations and returns each matching section once. */
    public function testMultipleSectionsAndLaterLocationsRemainAvailable(): void
    {
        $sections = [
            ['key' => '1', 'Location' => [['path' => '/other'], ['path' => '/media']]],
            ['key' => '2', 'Location' => [['path' => '/media']]],
        ];
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray($sections));
        $index = new PlexSectionIndex($api, self::createStub(ResultHandler::class), $this->clock);
        $mapped = $index->sections($this->connection(), 'https://plex.invalid');
        self::assertSame([
            ['key' => '1', 'locations' => ['/other', '/media']],
            ['key' => '2', 'locations' => ['/media']],
        ], $mapped);
        self::assertSame(['1', '2'], PlexSectionIndex::matchingSectionKeys('/media/', $mapped));
        self::assertSame(['1'], PlexSectionIndex::matchingSectionKeys('/media/', [
            ['key' => '1', 'locations' => ['/media']], ['key' => '1', 'locations' => ['/media']],
        ]));
    }

    private function connection(bool $enabled = true, string $key = 'token'): Connection
    {
        return new Connection(
            id: 'plex',
            name: 'Plex',
            type: 'plex',
            enabled: $enabled,
            address: 'plex',
            port: 1,
            ssl: false,
            baseUrl: '',
            apiKey: $key,
            webUrl: '',
        );
    }

    public function testSectionsKeepKeysWithLocationsAndDropTheRest(): void
    {
        $plex = $this->createMock(PlexApiClient::class);
        $plex->expects(self::once())->method('getSections')->with('http://plex', 'token')
            ->willReturn(Result::successWithArray([
                ['key' => ' 7 ', 'Location' => [['path' => ' /srv/tv '], ['path' => ''], 'bad']],
                ['key' => '8', 'Location' => []],
                ['key' => '', 'Location' => [['path' => '/srv/movies']]],
                ['key' => '9', 'Location' => 'not a list'],
            ]));
        $index = new PlexSectionIndex($plex, self::createStub(ResultHandler::class), $this->clock);

        self::assertSame(
            [['key' => '7', 'locations' => ['/srv/tv']]],
            $index->sections($this->connection(), 'http://plex'),
        );
    }

    /** A changed address or key is another server or another account, and a connection that is off has no list. */
    public function testAChangedConnectionIsReadAgainAndOneThatIsOffIsNot(): void
    {
        $plex = $this->createMock(PlexApiClient::class);
        $plex->expects(self::exactly(4))->method('getSections')
            ->willReturn(Result::successWithArray([['key' => '7', 'Location' => [['path' => '/srv']]]]));
        $index = new PlexSectionIndex($plex, self::createStub(ResultHandler::class), $this->clock);
        $read = [['key' => '7', 'locations' => ['/srv']]];

        self::assertSame($read, $index->sections($this->connection(), 'http://plex'));
        self::assertSame($read, $index->sections($this->connection(), 'http://plex'));
        self::assertSame($read, $index->sections($this->connection(), 'http://plex-moved'));
        self::assertSame($read, $index->sections($this->connection(key: 'another'), 'http://plex-moved'));
        self::assertSame([], $index->sections($this->connection(enabled: false, key: 'another'), 'http://plex-moved'));
        self::assertFalse($index->holds($this->connection(enabled: false), 'http://plex-moved', '7'));
        self::assertSame($read, $index->sections($this->connection(key: 'another'), 'http://plex-moved'), 'turned on again');
    }

    /**
     * An index whose Plex answers what `$answers` gives for each read, the last one for ever.
     *
     * @param list<array<array-key, list<string>>|null> $answers folders by section key, or null for no answer
     * @param int $reads counts them
     */
    private function index(array $answers, int &$reads): PlexSectionIndex
    {
        $plex = self::createStub(PlexApiClient::class);
        $plex->method('getSections')->willReturnCallback(static function () use ($answers, &$reads): Result {
            $answer = $answers[min($reads++, count($answers) - 1)];
            if ($answer === null) {
                return Result::runtimeFailure('offline');
            }
            $sections = [];
            foreach ($answer as $key => $folders) {
                $sections[] = ['key' => (string) $key, 'Location' => array_map(static fn(string $folder): array => ['path' => $folder], $folders)];
            }

            return Result::successWithArray($sections);
        });

        return new PlexSectionIndex($plex, self::createStub(ResultHandler::class), $this->clock);
    }

    /** A folder moved or removed in Plex is followed once the list is five minutes old. */
    public function testTheListIsReadAgainAfterFiveMinutes(): void
    {
        $reads = 0;
        $index = $this->index([['7' => ['/srv/old'], '8' => ['/srv/gone']], ['7' => ['/srv/new']]], $reads);
        $index->sections($this->connection(), 'http://plex');
        $this->clock->advance(299.0);
        self::assertTrue($index->holds($this->connection(), 'http://plex', '8'));
        self::assertSame(1, $reads);

        $this->clock->advance(1.0);
        self::assertSame([['key' => '7', 'locations' => ['/srv/new']]], $index->sections($this->connection(), 'http://plex'));
        self::assertFalse($index->holds($this->connection(), 'http://plex', '8'));
        self::assertSame(2, $reads);
    }

    /** A folder added in Plex is found at once by the first path in it. */
    public function testAPathNoSectionHoldsHasTheListReadAtOnce(): void
    {
        $reads = 0;
        $index = $this->index([['7' => ['/srv/tv']], ['7' => ['/srv/tv'], '8' => ['/srv/new']]], $reads);
        $index->sections($this->connection(), 'http://plex', ['/srv/tv/Show']);
        $this->clock->advance(1.0);
        self::assertSame(1, $reads);

        $sections = $index->sections($this->connection(), 'http://plex', ['/srv/tv/Show', '/srv/new/Film']);

        self::assertSame(['7', '8'], array_column($sections ?? [], 'key'));
        self::assertSame(2, $reads);
    }

    /** A path Plex holds nowhere costs one read in five minutes, however many files are in it. */
    public function testPathsPlexHoldsNowhereCostNoReadEach(): void
    {
        $reads = 0;
        $index = $this->index([['7' => ['/srv/tv']]], $reads);
        for ($file = 0; $file < 1000; $file++) {
            $index->sections($this->connection(), 'http://plex', ['/elsewhere/' . $file]);
        }
        self::assertSame(2, $reads, 'the first, and one for the first path that no section holds');

        $this->clock->advance(300.0);
        $index->sections($this->connection(), 'http://plex', ['/elsewhere/1']);
        $index->sections($this->connection(), 'http://plex', ['/elsewhere/2']);
        self::assertSame(4, $reads);
    }

    /**
     * 10,000 files, each its own change, at the gap of a second the app keeps between two requests
     * to one server.
     */
    public function testTenThousandChangesReadTheListEveryFiveMinutes(): void
    {
        foreach (['/srv/tv' => 34, '/elsewhere' => 68] as $folder => $expected) {
            $reads = 0;
            $index = $this->index([['7' => ['/srv/tv']]], $reads);
            for ($file = 0; $file < 10_000; $file++) {
                $index->sections($this->connection(), 'http://plex', [$folder . '/' . $file]);
                $this->clock->advance(1.0);
            }
            self::assertSame($expected, $reads, $folder);
        }
    }

    /** A Plex that restarts costs nothing, and one that stays away is not guessed about. */
    public function testAReadThatFailsKeepsTheListForTenMinutes(): void
    {
        $reads = 0;
        $index = $this->index([['7' => ['/srv']], null], $reads);
        $index->sections($this->connection(), 'http://plex');
        self::assertTrue($index->wasAnswered($this->connection()));

        $this->clock->advance(300.0);
        self::assertNotNull($index->sections($this->connection(), 'http://plex'));
        self::assertFalse($index->wasAnswered($this->connection()));
        self::assertSame(2, $reads);
        $this->clock->advance(9.0);
        self::assertNotNull($index->sections($this->connection(), 'http://plex'));
        self::assertSame(2, $reads, 'a failed read is not tried at every change');
        $this->clock->advance(290.0);
        self::assertTrue($index->holds($this->connection(), 'http://plex', '7'));
        self::assertSame(3, $reads);

        $this->clock->advance(1.0);
        self::assertNull($index->sections($this->connection(), 'http://plex'));
        self::assertFalse($index->holds($this->connection(), 'http://plex', '7'));
    }

    /** A read that fails for a path no section holds uses up nothing, so the next one soon asks again. */
    public function testAFailedReadForAPathIsTriedAgain(): void
    {
        $reads = 0;
        $index = $this->index([['7' => ['/srv/tv']], null, ['7' => ['/srv/tv', '/srv/new']]], $reads);
        $index->sections($this->connection(), 'http://plex');
        self::assertSame([['key' => '7', 'locations' => ['/srv/tv']]], $index->sections($this->connection(), 'http://plex', ['/srv/new/Film']));
        $this->clock->advance(10.0);

        self::assertSame([['key' => '7', 'locations' => ['/srv/tv', '/srv/new']]], $index->sections($this->connection(), 'http://plex', ['/srv/new/Film']));
        self::assertSame(3, $reads);
        self::assertTrue($index->wasAnswered($this->connection()));
    }

    public function testAFirstReadThatFailsIsTriedAgainAfterTenSeconds(): void
    {
        $reads = 0;
        $index = $this->index([null, ['7' => ['/srv']]], $reads);
        self::assertNull($index->sections($this->connection(), 'http://plex'));
        self::assertNull($index->sections($this->connection(), 'http://plex'));
        self::assertSame(1, $reads);
        $this->clock->advance(10.0);

        self::assertSame([['key' => '7', 'locations' => ['/srv']]], $index->sections($this->connection(), 'http://plex'));
    }

    public function testEveryContainingSectionMatches(): void
    {
        $sections = [
            ['key' => 'all', 'locations' => ['/srv']],
            ['key' => 'tv', 'locations' => ['/srv/tv/']],
            ['key' => 'anime', 'locations' => ['/srv/tv/anime']],
        ];

        self::assertSame(['all', 'tv'], PlexSectionIndex::matchingSectionKeys('/srv/tv/Show', $sections));
        self::assertSame(['all', 'tv', 'anime'], PlexSectionIndex::matchingSectionKeys('/srv/tv/anime/', $sections));
        self::assertSame(['all'], PlexSectionIndex::matchingSectionKeys('/srv/tvshows/Show', $sections));
        self::assertSame([], PlexSectionIndex::matchingSectionKeys('/other/Show', $sections));
    }

    public function testDuplicateLocationsReturnOneKeyPerSection(): void
    {
        $sections = [
            ['key' => '7', 'locations' => ['/srv/media', '/srv/media/FOREIGN']],
            ['key' => '8', 'locations' => ['/srv/media/FOREIGN']],
        ];

        self::assertSame(['7', '8'], PlexSectionIndex::matchingSectionKeys('/srv/media/FOREIGN/Title', $sections));
    }

    /** A path that is or holds one of a section's folders is the whole section, so it is not below it. */
    public function testOnlyAPathBelowEveryFolderOfASectionIsBelowTheSection(): void
    {
        $sections = [
            ['key' => 'all', 'locations' => ['/srv']],
            ['key' => 'tv', 'locations' => ['/srv/tv/', '/mnt/tv']],
            ['key' => 'win', 'locations' => ['D:\\TV']],
        ];

        self::assertSame(['all', 'tv'], PlexSectionIndex::sectionKeysAbove('/srv/tv/Show', $sections));
        self::assertSame(['all'], PlexSectionIndex::sectionKeysAbove('/srv/tv', $sections));
        self::assertSame([], PlexSectionIndex::sectionKeysAbove('/srv', $sections));
        self::assertSame(['win'], PlexSectionIndex::sectionKeysAbove('d:/tv/Show', $sections));
        self::assertSame([], PlexSectionIndex::sectionKeysAbove('d:/tv/', $sections));
    }

    public function testWindowsSeparatorsMatchForwardSlashLocations(): void
    {
        $sections = [['key' => '3', 'locations' => ['D:\\Media\\Movies']]];

        self::assertSame(['3'], PlexSectionIndex::matchingSectionKeys('D:/Media/Movies/Heat (1995)', $sections));
        self::assertSame(['3'], PlexSectionIndex::matchingSectionKeys('D:\\Media\\Movies', $sections));
    }

    /** A Windows location holds a path in any letter case, and a POSIX location only in its own. */
    public function testAWindowsLocationMatchesAPathInAnotherLetterCase(): void
    {
        $sections = [
            ['key' => '3', 'locations' => ['D:\\Media\\Movies']],
            ['key' => '4', 'locations' => ['/srv/Movies']],
        ];

        self::assertSame(['3'], PlexSectionIndex::matchingSectionKeys('d:/media/movies/Heat (1995)', $sections));
        self::assertSame([], PlexSectionIndex::matchingSectionKeys('/srv/movies/Heat (1995)', $sections));
    }
}
