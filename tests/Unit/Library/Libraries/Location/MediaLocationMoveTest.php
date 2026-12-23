<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Libraries\Location;

use App\Library\Libraries\Location\MediaLocationMove;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

final class MediaLocationMoveTest extends TestCase
{
    use AssertsResults;

    /** @return iterable<string, array{string, string}> */
    public static function refusedInputs(): iterable
    {
        yield 'blank old' => ['  ', 'Z:'];
        yield 'blank new' => ['/media', ''];
        yield 'posix root' => ['/', 'Z:'];
        yield 'relative old' => ['media/library', 'Z:'];
        yield 'relative new' => ['/media/library', 'library'];
        yield 'same location' => ['/media/library/', '/media/library'];
        yield 'new inside old' => ['/media', '/media/library'];
        yield 'old inside new' => ['Z:/library', 'z:'];
    }

    #[DataProvider('refusedInputs')]
    public function testRefusesInputThatNamesNoMove(string $old, string $new): void
    {
        $result = MediaLocationMove::fromInput($old, $new);

        self::assertTrue($result->isInvalidArgumentFailure(), $result->getMessage());
    }

    public function testNormalizesBothPrefixes(): void
    {
        $move = self::assertSucceeded(MediaLocationMove::fromInput(' /srv/library/media/ ', 'Z:\\'));

        self::assertSame(['/srv/library/media', 'Z:'], [$move->oldPrefix, $move->newPrefix]);
    }

    public function testRewritesThePrefixAndPathsUnderItOnly(): void
    {
        $move = self::assertSucceeded(MediaLocationMove::fromInput('/srv/library/media', 'Z:'));

        self::assertSame([
            'Z:',
            'Z:/Music/Album/01.flac',
            // On Linux and macOS a backslash is part of a name, so that path lies elsewhere.
            DIRECTORY_SEPARATOR === '\\' ? 'Z:/Music' : null,
            null,
            null,
            null,
        ], [
            $move->rewrite('/srv/library/media'),
            $move->rewrite('/srv/library/media/Music/Album/01.flac'),
            $move->rewrite('\\srv\\library\\media\\Music\\'),
            $move->rewrite('/srv/library/media2/Music'),
            $move->rewrite('/srv/library/MEDIA/Music'),
            $move->rewrite(''),
        ]);
        self::assertTrue($move->covers('/srv/library/media/Videos'));
        self::assertFalse($move->covers('/srv/library/mediaX'));
    }

    /** A stored value keeps its tail as written, and on Windows one spelled with backslashes is normalized. */
    public function testAStoredValueKeepsItsTailAsWritten(): void
    {
        $move = self::assertSucceeded(MediaLocationMove::fromInput('/srv/library/media', 'Z:'));

        self::assertSame([
            'Z:',
            'Z:/Music/.*\\.flac$',
            'Z:/Music/',
            DIRECTORY_SEPARATOR === '\\' ? 'Z:/Music' : null,
            null,
        ], [
            $move->rewriteStored('/srv/library/media'),
            $move->rewriteStored('/srv/library/media/Music/.*\\.flac$'),
            $move->rewriteStored('/srv/library/media/Music/'),
            $move->rewriteStored('\\srv\\library\\media\\Music'),
            $move->rewriteStored('/srv/library/media2/Music'),
        ]);
    }

    public function testRewritesAWindowsLocationToALinuxOne(): void
    {
        $move = self::assertSucceeded(MediaLocationMove::fromInput('Z:', '/srv/library/media'));

        self::assertSame('/srv/library/media/Videos/Movie (2020)/Movie.mkv', $move->rewrite('Z:/Videos/Movie (2020)/Movie.mkv'));
        self::assertFalse($move->targetsWindows());
    }

    /** The dialog's suggestion is the deepest folder every library path shares, and never a root. */
    public function testSharedFolderIsTheDeepestCommonFolder(): void
    {
        self::assertSame([
            '/srv/library/media',
            '/srv/library/media/TV',
            'Z:',
            '//nas/media',
            '',
            '',
            '',
            '',
        ], [
            MediaLocationMove::sharedFolder(['/srv/library/media/TV', '/srv/library/media/Movies/', '/srv/library/media/Music']),
            MediaLocationMove::sharedFolder(['/srv/library/media/TV']),
            MediaLocationMove::sharedFolder(['Z:\TV', 'Z:/Movies']),
            MediaLocationMove::sharedFolder(['//nas/media/TV', '\\\\nas\\media\\Movies']),
            MediaLocationMove::sharedFolder(['/media/TV', '/srv/Movies']),
            MediaLocationMove::sharedFolder(['//nas/media', '//nas/other']),
            MediaLocationMove::sharedFolder(['Z:/TV', 'Y:/TV']),
            MediaLocationMove::sharedFolder([]),
        ]);
    }

    public function testTailStartCountsCharactersNotBytes(): void
    {
        $move = self::assertSucceeded(MediaLocationMove::fromInput('/médiа/库', '/media'));

        self::assertSame(9, $move->tailStart());
    }

    public function testTargetsWindowsForADriveOrAShare(): void
    {
        self::assertTrue(self::assertSucceeded(MediaLocationMove::fromInput('/media', 'Z:'))->targetsWindows());
        self::assertTrue(self::assertSucceeded(MediaLocationMove::fromInput('/media', '\\\\nas\\media'))->targetsWindows());
        self::assertFalse(self::assertSucceeded(MediaLocationMove::fromInput('Z:', '/mnt/media'))->targetsWindows());
    }
}
