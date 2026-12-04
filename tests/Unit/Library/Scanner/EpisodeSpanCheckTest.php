<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Config\Model\MediaKind;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Paths\MediaTypeClassifier;
use App\Library\Scanner\EpisodeSpanCheck;
use App\Library\Scanner\MediaKindEntryParsers;
use App\Library\ValueObjects\EntryNumbers;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Only a file of several episodes whose item holds the first of them and no other is moved, and
 * a name with no second episode costs no query.
 */
final class EpisodeSpanCheckTest extends TestCase
{
    private const string FILE = '/media/Shows/Show (2020)/Season 01/Show (2020) - S01E04E05 - Storm.mkv';

    /** @param list<int> $stored */
    #[DataProvider('storedEntries')]
    public function testOnlyAnItemOfTheFirstEpisodeAloneIsTakenForTheEarlierReading(array $stored, bool $moves): void
    {
        self::assertSame($moves, $this->check(MediaKind::Series, [4, 5], Result::successWithArray(array_map(
            static fn(int $number): array => ['id' => $number * 10, 'number' => $number],
            $stored,
        )))->sitsOnItsFirstEpisodeAlone(self::FILE, 7));
    }

    /** @return iterable<string, array{list<int>, bool}> */
    public static function storedEntries(): iterable
    {
        yield 'the first episode alone' => [[4], true];
        yield 'both episodes' => [[4, 5], false];
        yield 'another episode, as Plex or a person placed it' => [[9], false];
        yield 'the second episode alone' => [[5], false];
        yield 'no episode' => [[], false];
    }

    public function testAReadTheDatabaseDidNotAnswerMovesNothing(): void
    {
        self::assertFalse($this->check(MediaKind::Series, [4, 5], Result::databaseFailure('The database is locked.'))->sitsOnItsFirstEpisodeAlone(self::FILE, 7));
    }

    public function testAFilmOrANameOfOneEpisodeIsNotRead(): void
    {
        $repository = $this->createMock(MediaIdentityRepository::class);
        $repository->expects(self::never())->method('findMediaEntriesForFile');
        $parsers = self::createStub(MediaKindEntryParsers::class);
        $parsers->method('parse')->willReturn(new EntryNumbers(1, [4], []));
        $logger = self::createStub(LoggerInterface::class);

        $single = new EpisodeSpanCheck($this->classifier(MediaKind::Series), $parsers, $repository, new ResultHandler($logger));
        $film = new EpisodeSpanCheck($this->classifier(MediaKind::Movie), $parsers, $repository, new ResultHandler($logger));

        self::assertSame(
            [false, false, false, false],
            [
                $single->sitsOnItsFirstEpisodeAlone('/media/Shows/Show/Season 01/Show - S01E04 - WEBDL-1080p.mkv', 7),
                $single->sitsOnItsFirstEpisodeAlone(self::FILE, 7),
                $film->sitsOnItsFirstEpisodeAlone(self::FILE, 7),
                $single->sitsOnItsFirstEpisodeAlone(self::FILE, 0),
            ],
        );
    }

    /** The check reads the name quietly, because the scan said a refused range when it found the file. */
    public function testTheCheckReadsTheNameQuietly(): void
    {
        $parsers = $this->createMock(MediaKindEntryParsers::class);
        $parsers->expects(self::once())->method('parse')->with(MediaKind::Series, self::FILE, true)->willReturn(new EntryNumbers(1, [4], []));
        $repository = self::createStub(MediaIdentityRepository::class);

        $check = new EpisodeSpanCheck($this->classifier(MediaKind::Series), $parsers, $repository, new ResultHandler(self::createStub(LoggerInterface::class)));

        self::assertFalse($check->sitsOnItsFirstEpisodeAlone(self::FILE, 7));
    }

    /**
     * @param list<int> $episodes
     * @param Result<list<array{id: int, number: int}>> $stored
     */
    private function check(MediaKind $kind, array $episodes, Result $stored): EpisodeSpanCheck
    {
        $parsers = self::createStub(MediaKindEntryParsers::class);
        $parsers->method('parse')->willReturn(new EntryNumbers(1, $episodes, []));
        $repository = self::createStub(MediaIdentityRepository::class);
        $repository->method('findMediaEntriesForFile')->willReturn($stored);

        return new EpisodeSpanCheck($this->classifier($kind), $parsers, $repository, new ResultHandler(self::createStub(LoggerInterface::class)));
    }

    private function classifier(MediaKind $kind): MediaTypeClassifier
    {
        $classifier = self::createStub(MediaTypeClassifier::class);
        $classifier->method('getMediaKind')->willReturn($kind);

        return $classifier;
    }
}
