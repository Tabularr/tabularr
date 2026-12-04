<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Resolution;

use App\Connections\Servarr\Clients\ServarrItemClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Connections\Servarr\Resolution\ServarrTitleHolder;
use App\Connections\Servarr\Services\ServarrContextProcessor;
use App\Core\Models\Result;
use App\Core\Models\ResultStatus;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\ResultHandler;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\Servarr\NoOwedPathSender;
use Tests\Support\Logging\SpyLogger;

/**
 * Covers {@see ServarrTitleHolder}, the question every write from a title asks first.
 *
 * The reference library held 45 Sonarr ids on two titles on 2026-11-11, one series kept in
 * two root folders. Only the folder Sonarr holds may act on the series.
 */
final class ServarrTitleHolderTest extends TestCase
{
    private const string COMPOSED = "/local/Pok\u{e9}mon (2023)";
    private const string DECOMPOSED = "/local/Poke\u{301}mon (2023)";

    /** @return iterable<string, array{string, list<string>, bool}> */
    public static function folders(): iterable
    {
        yield 'the title folder' => ['/remote/ANIME/Show', ['/local/ANIME/Show'], true];
        yield 'a copy in another root folder' => ['/remote/ANIME/Show', ['/local/ANIME-DUB/Show'], false];
        yield 'the new folder of a move the service already took' => ['/remote/New', ['/local/Old', '/local/New'], true];
        yield 'neither folder of a move' => ['/remote/Other', ['/local/Old', '/local/New'], false];
    }

    /** @param non-empty-list<string> $titlePaths */
    #[DataProvider('folders')]
    public function testTheItemIsHeldOnlyAtTheFolderTheServiceNames(string $servicePath, array $titlePaths, bool $held): void
    {
        $holder = self::holder(Result::successWithArray(['id' => 5, 'path' => $servicePath]));

        $read = $holder->readHeldItem(self::context(), 5, $titlePaths);

        self::assertSame($held ? ResultStatus::Success : ResultStatus::NoOp, $read->getStatus());
        if (!$held) {
            self::assertSame(
                sprintf('Sonarr holds series 5 at "%s", which is another folder than "%s".', $servicePath, $titlePaths[0]),
                $read->getMessage(),
            );
        }
    }

    public function testAnItemTheServiceNoLongerHoldsIsANoOp(): void
    {
        $read = self::holder(Result::noOp('Main no longer holds series 5.'))->readHeldItem(self::context(), 5, ['/local/Show']);

        self::assertTrue($read->isNoOp());
        self::assertSame('Main no longer holds series 5.', $read->getMessage());
    }

    public function testAnUnansweredReadIsAFailure(): void
    {
        $read = self::holder(Result::dependencyFailure('Main did not answer series 5: timed out'))->readHeldItem(self::context(), 5, ['/local/Show']);

        self::assertSame(ResultStatus::Failure, $read->getStatus());
    }

    /** One read answers every title that keeps the id, the copy with the folder Sonarr holds. */
    public function testOneReadSaysWhereEachTitleOfASharedIdStands(): void
    {
        $items = $this->createMock(ServarrItemClient::class);
        $items->expects(self::once())->method('findItem')->willReturn(Result::successWithArray(['id' => 5, 'path' => '/remote/ANIME/Show']));
        $holder = new ServarrTitleHolder($items, self::createStub(ServarrContextProcessor::class), self::createStub(MediaManagerSatelliteRepository::class), new ResultHandler(new SpyLogger()), new NoOwedPathSender());

        $where = $holder->whereHeld(self::context(), 5, [10 => '/local/ANIME-DUB/Show', 11 => '/local/ANIME/Show']);

        self::assertTrue($where->isSuccess(), $where->getMessage());
        self::assertSame([
            10 => 'Sonarr holds series 5 at "/remote/ANIME/Show", which is another folder than "/local/ANIME-DUB/Show".',
            11 => null,
        ], $where->getValue());
    }

    /** @return iterable<string, array{Result<array<string, mixed>>, ResultStatus}> */
    public static function unheldReads(): iterable
    {
        yield 'the service no longer holds it' => [Result::noOp('Main no longer holds series 5.'), ResultStatus::NoOp];
        yield 'the read goes unanswered' => [Result::dependencyFailure('Main did not answer series 5: timed out'), ResultStatus::Failure];
        yield 'the item has no path' => [Result::successWithArray(['id' => 5]), ResultStatus::Failure];
    }

    /** @param Result<array<string, mixed>> $read */
    #[DataProvider('unheldReads')]
    public function testWhereHeldAnswersNoTitleWithoutAnItemPath(Result $read, ResultStatus $status): void
    {
        $where = self::holder($read)->whereHeld(self::context(), 5, [10 => '/local/ANIME-DUB/Show']);

        self::assertSame($status, $where->getStatus());
    }

    public function testAnItemWithoutAPathIsAFailure(): void
    {
        $held = self::holder()->holdsAt(self::context(), ['id' => 5], '/local/Show');

        self::assertSame(ResultStatus::Failure, $held->getStatus());
        self::assertSame('Sonarr did not say which folder holds series 5.', $held->getMessage());
    }

    /** @return iterable<string, array{Result<bool>, ResultStatus, bool}> */
    public static function titlesAtTheServiceSpelling(): iterable
    {
        yield 'a title stands at the service spelling' => [Result::successWithBool(true), ResultStatus::Success, false];
        yield 'the copy is the only folder' => [Result::successWithBool(false), ResultStatus::Success, true];
        yield 'the database read fails' => [Result::databaseFailure('locked'), ResultStatus::Failure, false];
    }

    /**
     * A copy in decomposed form beside the composed folder Sonarr holds is another folder on
     * Linux and Windows. It holds the series only when no title stands at Sonarr's spelling.
     *
     * @param Result<bool> $standing
     */
    #[DataProvider('titlesAtTheServiceSpelling')]
    public function testACopyInAnotherUnicodeFormHoldsTheItemOnlyAlone(Result $standing, ResultStatus $status, bool $held): void
    {
        if (HostPlatform::current() === HostPlatform::MacOs) {
            self::markTestSkipped('APFS holds one folder for both forms.');
        }
        $asked = [];
        $satellites = self::createStub(MediaManagerSatelliteRepository::class);
        $satellites->method('holdsTitleAmongPaths')->willReturnCallback(static function (array $paths) use (&$asked, $standing): Result {
            $asked[] = $paths;

            return $standing;
        });

        $answer = self::holder(satellites: $satellites)->holdsAt(self::context(), ['id' => 5, 'path' => "/remote/Pok\u{e9}mon (2023)"], self::DECOMPOSED);

        self::assertSame($status, $answer->getStatus());
        self::assertSame([[self::COMPOSED]], $asked);
        if ($status === ResultStatus::Success) {
            self::assertSame($held, $answer->getValue());
        }
    }

    /** The title at the service's own spelling never asks about the others. */
    public function testTheTitleAtTheServiceSpellingHoldsTheItemWithoutAQuery(): void
    {
        $satellites = $this->createMock(MediaManagerSatelliteRepository::class);
        $satellites->expects(self::never())->method('holdsTitleAmongPaths');

        $held = self::holder(satellites: $satellites)->holdsAt(self::context(), ['id' => 5, 'path' => "/remote/Pok\u{e9}mon (2023)"], self::COMPOSED);

        self::assertTrue($held->isSuccess());
        self::assertTrue($held->getValue());
    }

    /** @param Result<array<string, mixed>>|null $read */
    private static function holder(?Result $read = null, ?MediaManagerSatelliteRepository $satellites = null): ServarrTitleHolder
    {
        $items = self::createStub(ServarrItemClient::class);
        $items->method('findItem')->willReturn($read ?? Result::noOp('Not asked.'));
        $logger = new SpyLogger();

        return new ServarrTitleHolder(
            $items,
            self::createStub(ServarrContextProcessor::class),
            $satellites ?? self::createStub(MediaManagerSatelliteRepository::class),
            new ResultHandler($logger),
            new NoOwedPathSender(),
        );
    }

    private static function context(): ServarrContext
    {
        $meta = ServarrTypeMeta::forType('sonarr');
        self::assertNotNull($meta);

        return new ServarrContext($meta, '/local/Show', 'http://service', 'key', 7, 'Main', [
            ['remote' => '/remote', 'local' => '/local'],
        ]);
    }
}
