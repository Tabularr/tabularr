<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Resolution;

use App\Connections\Servarr\Resolution\ServarrTitlePath;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

final class ServarrTitlePathTest extends TestCase
{
    public function testTheServiceHoldsATitleAtItsOwnPath(): void
    {
        $paths = new ServarrTitlePath([['remote' => '/tv', 'local' => '/mnt/tv']], [], new ResultHandler(new SpyLogger()));

        self::assertTrue($paths->serviceHoldsTitleAt('/tv/Show (2020)', '/mnt/tv/Show (2020)'));
        self::assertFalse($paths->serviceHoldsTitleAt('/tv/Other (2020)', '/mnt/tv/Show (2020)'));
    }

    /** Sonarr on the same Windows host reports the drive in its own casing. */
    public function testAWindowsServicePathHoldsATitleStoredInAnotherCase(): void
    {
        $paths = new ServarrTitlePath([], [], new ResultHandler(new SpyLogger()));

        self::assertTrue($paths->serviceHoldsTitleAt('D:\\Media\\TV\\Show (2020)', 'd:/Media/TV/Show (2020)'));
    }

    /** A Windows Sonarr reaching a Linux share can hold a folder in a casing the disk does not use. */
    public function testAMappedWindowsServicePathHoldsATitleWhoseFolderCaseDiffers(): void
    {
        $paths = new ServarrTitlePath([['remote' => 'D:/Media/TV', 'local' => '/mnt/tv']], [], new ResultHandler(new SpyLogger()));

        self::assertTrue($paths->serviceHoldsTitleAt('D:\\Media\\TV\\show (2020)', '/mnt/tv/Show (2020)'));
        self::assertFalse($paths->serviceHoldsTitleAt('D:\\Media\\TV\\Other (2020)', '/mnt/tv/Show (2020)'));
    }

    /**
     * The service's own spelling is named only when the title matches it in another spelling.
     * Linux and Windows keep both Unicode forms as two folders, so the caller then asks
     * whether a title stands at the service's folder. A Mac keeps one folder for both.
     */
    public function testTheServiceSpellingIsNamedOnlyForATitleInAnotherSpelling(): void
    {
        $paths = new ServarrTitlePath([['remote' => '/tv', 'local' => '/mnt/tv']], [], new ResultHandler(new SpyLogger()));
        $composed = "/tv/Pok\u{e9}mon Concierge";
        $decomposed = "/mnt/tv/Poke\u{301}mon Concierge";

        self::assertSame([], $paths->otherSpellingsOf($composed, "/mnt/tv/Pok\u{e9}mon Concierge"));
        self::assertSame(
            HostPlatform::current() === HostPlatform::MacOs ? [] : ["/mnt/tv/Pok\u{e9}mon Concierge"],
            $paths->otherSpellingsOf($composed, $decomposed),
        );
        self::assertSame([], $paths->otherSpellingsOf('/tv/Other', $decomposed));
    }

    /** A POSIX service path folds case only where this host's filesystem does. */
    public function testAPosixServicePathFollowsThisHostsFilesystem(): void
    {
        $paths = new ServarrTitlePath([], [], new ResultHandler(new SpyLogger()));

        self::assertSame(
            HostPlatform::current()->isWindows(),
            $paths->serviceHoldsTitleAt('/media/tv/show (2020)', '/media/tv/Show (2020)'),
        );
    }

    /**
     * Sonarr reports the composed folder it built from the title, and the disk holds the
     * folder Finder made, decomposed. They are one folder on every host, in either direction.
     */
    public function testAServicePathInAnotherUnicodeFormHoldsTheTitle(): void
    {
        $paths = new ServarrTitlePath([], [], new ResultHandler(new SpyLogger()));

        self::assertTrue($paths->serviceHoldsTitleAt("/tv/Pok\u{e9}mon Concierge", "/tv/Poke\u{301}mon Concierge"));
        self::assertTrue($paths->serviceHoldsTitleAt("/tv/De\u{301}rapages", "/tv/D\u{e9}rapages"));
        self::assertFalse($paths->serviceHoldsTitleAt('/tv/Pokemon Concierge', "/tv/Pok\u{e9}mon Concierge"));
    }

    /**
     * A file Sonarr on the same Windows host reports takes the library path's spelling, which
     * is the one `media_files` stores. Linux keeps the two spellings apart.
     */
    public function testAFileCandidateTakesTheLibraryPathSpellingWhereNamesFold(): void
    {
        $paths = new ServarrTitlePath([], ['d:/Media/TV'], new ResultHandler(new SpyLogger()));

        self::assertSame(
            [HostPlatform::current()->isWindows() ? 'd:/Media/TV/Show (2020)/Show.mkv' : 'D:\\MEDIA\\TV\\Show (2020)\\Show.mkv'],
            $paths->mapper->toLocalCandidates('D:\\MEDIA\\TV\\Show (2020)\\Show.mkv'),
        );
    }
}
