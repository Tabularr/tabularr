<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\AppFileBoundary;
use App\Core\Files\PrivateFolders;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The folders Import Files never reads, by a path's spelling and by this account's home. */
final class PrivateFoldersTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function privatePaths(): iterable
    {
        yield 'a key in a Linux home' => ['/home/bob/.ssh/id_ed25519'];
        yield 'the service home\'s keys' => ['/var/lib/tabularr/.ssh/authorized_keys'];
        yield 'a key in a Windows profile' => ['C:\\Users\\bob\\.ssh\\id_rsa'];
        yield 'the machine\'s SSH folder' => ['C:\\ProgramData\\ssh\\ssh_host_ed25519_key'];
        yield 'a GnuPG folder anywhere' => ['/srv/backup/.gnupg/secring.gpg'];
        yield '/etc itself' => ['/etc'];
        yield 'a file in /etc' => ['/etc/passwd'];
        yield 'Chrome on Windows' => ['C:/Users/bob/AppData/Local/Google/Chrome/User Data/Default/Login Data'];
        yield 'Edge on Windows' => ['C:/Users/bob/AppData/Local/Microsoft/Edge/User Data/Default/Cookies'];
        yield 'Firefox on Windows' => ['C:/Users/bob/AppData/Roaming/Mozilla/Firefox/Profiles/x/logins.json'];
        yield 'Chrome on a Mac' => ['/Users/bob/Library/Application Support/Google/Chrome/Default/Cookies'];
        yield 'Safari' => ['/Users/bob/Library/Safari/History.db'];
        yield 'Firefox as a snap' => ['/home/bob/snap/firefox/common/x/logins.json'];
        yield 'a hidden folder in a Linux home' => ['/home/bob/.config/google-chrome/Default/Cookies'];
        yield 'a hidden file in a Mac home' => ['/Users/bob/.netrc'];
        yield 'a hidden folder in root\'s home' => ['/root/.aws/credentials'];
        yield 'a hidden folder in a Windows profile' => ['D:/Users/bob/.aws/credentials'];
    }

    #[DataProvider('privatePaths')]
    public function testAPrivatePathIsOne(string $path): void
    {
        self::assertTrue(PrivateFolders::holds(AppFileBoundary::comparisonKey($path)), $path);
    }

    /** @return iterable<string, array{string}> */
    public static function ordinaryPaths(): iterable
    {
        yield 'a home folder' => ['/home/bob'];
        yield 'Downloads in a Linux home' => ['/home/bob/Downloads/Film.mkv'];
        yield 'Downloads in a Windows profile' => ['C:/Users/bob/Downloads/Film.mkv'];
        yield 'a folder named like etc elsewhere' => ['/srv/etc/Film.mkv'];
        yield 'a folder that only starts like /etc' => ['/etcetera/Film.mkv'];
        yield 'a hidden folder deeper in a library' => ['/mnt/media/Show/.thumbnails/x.jpg'];
        yield 'a Library folder' => ['/Users/bob/Library/Mobile Documents/Film.mkv'];
        yield 'a media share' => ['//nas/media/Film.mkv'];
        yield 'a filesystem root' => ['/'];
    }

    #[DataProvider('ordinaryPaths')]
    public function testAnOrdinaryPathIsNotOne(string $path): void
    {
        self::assertFalse(PrivateFolders::holds(AppFileBoundary::comparisonKey($path)), $path);
    }

    /** A home folder on a path no spelling rule knows comes from the environment. */
    public function testAHiddenFolderInThisAccountsHomeIsOne(): void
    {
        $original = getenv('HOME');
        putenv('HOME=/srv/people/bob');
        try {
            $hidden = PrivateFolders::holds(AppFileBoundary::comparisonKey('/srv/people/bob/.aws/credentials'));
            $shown = PrivateFolders::holds(AppFileBoundary::comparisonKey('/srv/people/bob/Downloads/Film.mkv'));
        } finally {
            putenv($original === false ? 'HOME' : 'HOME=' . $original);
        }

        self::assertTrue($hidden);
        self::assertFalse($shown);
    }
}
