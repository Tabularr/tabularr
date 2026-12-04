<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\AppFileBoundary;
use App\Core\Files\SignInFolders;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The folders and files the system runs or trusts at sign-in, read from a path's spelling and
 * from this account's environment.
 */
final class SignInFoldersTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function signInPaths(): iterable
    {
        yield 'the all-users Startup folder' => ['C:/ProgramData/Microsoft/Windows/Start Menu/Programs/StartUp'];
        yield 'a program in it' => ['C:/ProgramData/Microsoft/Windows/Start Menu/Programs/StartUp/x.cmd'];
        yield 'another account\'s Startup folder' => ['C:/Users/bob/AppData/Roaming/Microsoft/Windows/Start Menu/Programs/Startup/x.lnk'];
        yield 'a Startup folder through a share' => ['//server/users/bob/AppData/Roaming/Microsoft/Windows/Start Menu/Programs/Startup/x.cmd'];
        yield 'a Windows PowerShell profile' => ['C:/Users/bob/Documents/WindowsPowerShell/profile.ps1'];
        yield 'a PowerShell profile in a synced Documents folder' => ['C:/Users/bob/OneDrive/Documents/PowerShell/Microsoft.PowerShell_profile.ps1'];
        yield 'a key in a Windows profile' => ['C:/Users/bob/.ssh/authorized_keys'];
        yield 'the Linux service home\'s keys' => ['/var/lib/tabularr/.ssh/authorized_keys'];
        yield 'a launch agent' => ['/Users/bob/Library/LaunchAgents/com.example.plist'];
        yield 'a zsh profile' => ['/Users/bob/.zshrc'];
        yield 'a bash profile' => ['/home/bob/.bash_profile'];
        yield 'a Linux desktop autostart entry' => ['/home/bob/.config/autostart/x.desktop'];
        yield 'a systemd user service in the service home' => ['/var/lib/tabularr/.config/systemd/user/x.service'];
    }

    #[DataProvider('signInPaths')]
    public function testASignInFolderOrFileIsReadFromItsSpelling(string $path): void
    {
        self::assertTrue(SignInFolders::holdsSpelling(AppFileBoundary::comparisonKey($path)));
    }

    /** @return iterable<string, array{string}> */
    public static function ordinaryPaths(): iterable
    {
        yield 'a folder named Startup alone' => ['/mnt/media/Startup/Film.mkv'];
        yield 'a Documents folder' => ['D:/Documents/Film.mkv'];
        yield 'a name that only starts like the key folder' => ['/mnt/media/.sshow/Film.mkv'];
        yield 'a name that only ends like a profile' => ['/mnt/media/Film.profile.mkv'];
        yield 'a Library folder' => ['/Users/bob/Library/Application Support/Tabularr/media/Film.mkv'];
        yield 'another folder in .config' => ['/home/bob/.config/mpv/mpv.conf'];
        yield 'a filesystem root' => ['/'];
        yield 'nothing' => [''];
    }

    #[DataProvider('ordinaryPaths')]
    public function testAnOrdinaryPathIsNotOne(string $path): void
    {
        self::assertFalse(SignInFolders::holdsSpelling(AppFileBoundary::comparisonKey($path)));
    }

    /** The folders no spelling rule covers come from the environment, under its own names. */
    public function testTheHostFoldersFollowTheEnvironment(): void
    {
        $originals = ['ProgramData' => getenv('ProgramData'), 'HOME' => getenv('HOME')];
        putenv('ProgramData=/srv/pd');
        putenv('HOME=/srv/home/bob');

        try {
            $folders = SignInFolders::hostFolders();
        } finally {
            foreach ($originals as $name => $value) {
                putenv($value === false ? $name : $name . '=' . $value);
            }
        }

        self::assertContains('/srv/pd/ssh', $folders);
        self::assertContains('C:/ProgramData/ssh', $folders);
        self::assertContains('/srv/home/bob/.ssh', $folders);
        self::assertContains('/srv/home/bob/Library/LaunchAgents', $folders);
        self::assertContains('/srv/home/bob/.zshrc', $folders);
        self::assertContains('/srv/home/bob/.config/autostart', $folders);
    }

    /** A root or a relative value in the environment protects nothing, since it would hold every path. */
    public function testARootOrARelativeHomeAddsNoFolder(): void
    {
        $original = getenv('HOME');
        putenv('HOME=/');
        try {
            $atRoot = SignInFolders::hostFolders();
            putenv('HOME=relative/home');
            $relative = SignInFolders::hostFolders();
        } finally {
            putenv($original === false ? 'HOME' : 'HOME=' . $original);
        }

        self::assertNotContains('/.ssh', $atRoot);
        self::assertNotContains('relative/home/.ssh', $relative);
    }
}
