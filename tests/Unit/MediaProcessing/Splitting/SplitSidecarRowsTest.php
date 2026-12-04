<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Splitting;

use App\Library\Paths\TitlePathResolver;
use App\Library\Services\LiveFileRegistrar;
use App\MediaProcessing\Splitting\SplitSidecarRows;
use PHPUnit\Framework\TestCase;

/** Each sidecar file of a video about to be split gets its row under the title it belongs to. */
final class SplitSidecarRowsTest extends TestCase
{
    public function testEachSidecarIsRegisteredUnderItsTitle(): void
    {
        $titlePaths = self::createStub(TitlePathResolver::class);
        $titlePaths->method('getTitlePath')->willReturn('/tv/Show');
        $registered = [];
        $registrar = self::createStub(LiveFileRegistrar::class);
        $registrar->method('register')->willReturnCallback(static function (string $path, string $titlePath) use (&$registered): array {
            $registered[] = [$path, $titlePath];

            return ['media_file_id' => 7];
        });

        (new SplitSidecarRows($registrar, $titlePaths))->track([
            '/tv/Show/Season 01/Show - S01E01-E02.en.srt',
            '/tv/Show/Season 01/Show - S01E01-E02.en.idx',
            '/tv/Show/Season 01/Show - S01E01-E02.nfo',
        ]);

        self::assertSame([
            ['/tv/Show/Season 01/Show - S01E01-E02.en.srt', '/tv/Show'],
            ['/tv/Show/Season 01/Show - S01E01-E02.en.idx', '/tv/Show'],
            ['/tv/Show/Season 01/Show - S01E01-E02.nfo', '/tv/Show'],
        ], $registered);
    }

    /** A work folder outside every library has no title, so nothing is registered there. */
    public function testASidecarOutsideEveryLibraryIsLeftAsItIs(): void
    {
        $titlePaths = self::createStub(TitlePathResolver::class);
        $titlePaths->method('getTitlePath')->willReturn('');
        $registrar = $this->createMock(LiveFileRegistrar::class);
        $registrar->expects($this->never())->method('register');

        (new SplitSidecarRows($registrar, $titlePaths))->track(['/work/Show - S01E01-E02.en.srt']);
    }
}
