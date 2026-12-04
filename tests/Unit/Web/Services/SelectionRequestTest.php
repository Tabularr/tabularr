<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Config\AppSettingsRepository;
use App\Core\Models\Result;
use App\MediaTable\Presets\MediaControlRegistry;
use App\Web\Http\Request;
use App\Web\Services\SelectionRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Pins remembered library scope and normalized selection bodies. */
final class SelectionRequestTest extends TestCase
{
    public function testBodyValuesAreFilteredDeduplicatedAndReindexed(): void
    {
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturn(Result::successWithArray([]));
        $request = new Request('POST', '/selection', body: [
            'files' => [9 => '10', 3 => 2, 4 => '2', 5 => 0, 6 => -1, 7 => null, 8 => 'invalid'],
            'folders' => [8 => ' /media/a ', 3 => '/media/a', 4 => '', 5 => ' ', 6 => '/media/b'],
        ]);

        self::assertSame(['files' => [10, 2], 'folders' => ['/media/a', '/media/b']], SelectionRequest::read($request, $settings));
    }

    /** @return iterable<string, array{?string, bool, ?string}> */
    public static function libraries(): iterable
    {
        yield 'remembered' => [' 2,7 ', false, '2,7'];
        yield 'all libraries' => ['__all__', false, null];
        yield 'blank' => [' ', false, null];
        yield 'missing' => [null, false, null];
        yield 'failed read' => [null, true, null];
    }

    #[DataProvider('libraries')]
    public function testRequestWithoutALibraryTakesAUsableRememberedOne(?string $value, bool $fails, ?string $expected): void
    {
        $descriptor = MediaControlRegistry::descriptor('library');
        self::assertNotNull($descriptor);
        $settings = $this->createMock(AppSettingsRepository::class);
        $settings->expects(self::once())->method('getByKey')->with($descriptor['settingKey'])
            ->willReturn($fails ? Result::databaseFailure('Unavailable') : Result::successWithArray(['value' => $value]));
        $request = new Request('POST', '/selection');

        self::assertSame(['files' => [], 'folders' => []], SelectionRequest::read($request, $settings));
        self::assertSame($expected, $request->getQueryParam('library_ids'));
    }

    /** @return iterable<string, array{string}> */
    public static function namedLibraries(): iterable
    {
        yield 'another library' => ['5'];
        yield 'every library' => [''];
        yield 'all libraries' => ['__all__'];
    }

    /** The library the table sends is the one it shows, so the remembered one never replaces it. */
    #[DataProvider('namedLibraries')]
    public function testRequestThatNamesALibraryKeepsIt(string $libraryIds): void
    {
        $settings = $this->createMock(AppSettingsRepository::class);
        $settings->expects(self::never())->method('getByKey');
        $request = new Request('POST', '/selection', ['library_ids' => $libraryIds]);

        SelectionRequest::read($request, $settings);
        SelectionRequest::applyRememberedLibrary($request, '2,7');

        self::assertSame($libraryIds, $request->getQueryParam('library_ids'));
    }

    /** Each list is cut to its cap before a value is read, so a value past the cap is never read. */
    public function testCappedCutsEachListToItsCapBeforeCleaningIt(): void
    {
        $request = new Request('POST', '/selection', body: [
            'files' => ['7', 7, ' 7', 8, 9],
            'folders' => ['/media/a', ' /media/a', '/media/b'],
        ]);

        $selection = SelectionRequest::capped($request, 3, 2);

        self::assertTrue($selection->isSuccess());
        self::assertSame(['files' => [7], 'folders' => ['/media/a']], $selection->getValue());
    }

    /** A list up to four times its cap is cut and read, and one past that is refused unread. */
    public function testCappedRefusesAListPastFourTimesItsCap(): void
    {
        $folders = static fn(int $count): array => array_map(static fn(int $n): string => '/media/' . $n, range(1, $count));
        $atLimit = SelectionRequest::capped(new Request('POST', '/selection', body: ['files' => range(1, 12), 'folders' => $folders(8)]), 3, 2);
        $pastFiles = SelectionRequest::capped(new Request('POST', '/selection', body: ['files' => range(1, 13)]), 3, 2);
        $pastFolders = SelectionRequest::capped(new Request('POST', '/selection', body: ['folders' => $folders(9)]), 3, 2);

        self::assertTrue($atLimit->isSuccess());
        self::assertSame(['files' => [1, 2, 3], 'folders' => ['/media/1', '/media/2']], $atLimit->getValue());
        self::assertTrue($pastFiles->isInvalidArgumentFailure());
        self::assertTrue($pastFolders->isInvalidArgumentFailure());
    }
}
