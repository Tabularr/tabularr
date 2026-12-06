<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Identity\MediaIdentityRepository;
use App\Web\Services\MediaTableService;
use App\Web\Services\TitleModalArt;
use PHPUnit\Framework\TestCase;

/** Pins which title a dialog's artwork header is read for, and when there is none. */
final class TitleModalArtTest extends TestCase
{
    public function testATitleGivesItsNameItsYearAndItsFacts(): void
    {
        $art = $this->titleArt()->forTitle(7, 'Show', ['Sonarr Main']);

        self::assertSame(['Show', ['2007', 'Sonarr Main'], '/poster', '/fanart'], [$art?->name, $art?->meta, $art?->poster, $art?->backdrop]);
    }

    public function testTheStoredNameStandsInForAMissingOne(): void
    {
        self::assertSame('Stored Name', $this->titleArt()->forTitle(7)?->name);
    }

    /** Only a title's own folder is the title, so any other folder has no header. */
    public function testAFolderIsATitleOnlyAtItsOwnPath(): void
    {
        self::assertSame('Stored Name', $this->titleArt()->forFolder('/media/tv/Show/')?->name);
        self::assertNull($this->titleArt()->forFolder('/media/tv/Show/Season 01'));
        self::assertNull($this->titleArt()->forFolder('/media/tv'));
    }

    public function testATitleThatCannotBeReadHasNoHeader(): void
    {
        self::assertNull($this->titleArt()->forTitle(0));
        self::assertNull($this->titleArt()->forTitle(8));
    }

    private function titleArt(): TitleModalArt
    {
        $titles = self::createStub(MediaTableService::class);
        $titles->method('fetchTitleArtwork')->willReturnCallback(static fn(int $id): Result => $id === 7
            ? Result::successWithArray(['title' => 'Stored Name', 'release_year' => 2007, 'poster' => '/poster', 'fanart' => '/fanart'])
            : Result::fileNotFoundFailure('No media title with id=' . $id . '.'));
        $identity = self::createStub(MediaIdentityRepository::class);
        $identity->method('findTitleByPath')->willReturnCallback(static fn(string $path): Result => $path === '/media/tv/Show' ? Result::successWithArray(['id' => 7]) : Result::success());

        return new TitleModalArt($titles, $identity, new ResultHandler(self::createStub(LoggerInterface::class)));
    }
}
