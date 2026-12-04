<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Deployment;

use App\Config\Deployment\ClaimCodeCommand;
use App\Core\Platform\HostPlatform;
use PHPUnit\Framework\TestCase;

/** The command that prints the claim code again, as each kind of install takes it. */
final class ClaimCodeCommandTest extends TestCase
{
    public function testEachSystemGetsItsOwnCommand(): void
    {
        self::assertSame(
            'sudo cat /var/lib/tabularr/claim-code.txt',
            ClaimCodeCommand::forFile(ClaimCodeCommand::LINUX_PACKAGE_FILE, HostPlatform::Linux, '/var/lib/tabularr'),
        );
        self::assertSame(
            'Get-Content C:\ProgramData\Tabularr\claim-code.txt',
            ClaimCodeCommand::forFile('C:\ProgramData\Tabularr/claim-code.txt', HostPlatform::Windows, ''),
        );
        self::assertSame(
            'cat ~/Library/Application\ Support/Tabularr/claim-code.txt',
            ClaimCodeCommand::forFile('/Users/you/Library/Application Support/Tabularr/claim-code.txt', HostPlatform::MacOs, '/Users/you'),
        );
    }

    /** A Linux account's home folder never shortens the path, because `sudo` reads `~` as root's. */
    public function testALinuxPathIsNeverShortenedToTheHomeFolder(): void
    {
        self::assertSame(
            'sudo cat /home/sam/data/claim-code.txt',
            ClaimCodeCommand::forFile('/home/sam/data/claim-code.txt', HostPlatform::Linux, '/home/sam'),
        );
    }

    /** A name in another language stays readable, and no quotation mark ends PowerShell's text early. */
    public function testAPathOutsideEnglishStaysACommandThatCanBeRead(): void
    {
        self::assertSame(
            'sudo cat /srv/médias/été\\ 1/claim-code.txt',
            ClaimCodeCommand::forFile('/srv/médias/été 1/claim-code.txt', HostPlatform::Linux, ''),
        );
        self::assertSame(
            "Get-Content 'D:\\My Data''s\\claim-code.txt'",
            ClaimCodeCommand::forFile("D:\\My Data's\\claim-code.txt", HostPlatform::Windows, ''),
        );
        self::assertSame(
            "Get-Content 'D:\\Bob''s \u{2019}\u{2019}box\\claim-code.txt'",
            ClaimCodeCommand::forFile("D:/Bob's \u{2019}box/claim-code.txt", HostPlatform::Windows, ''),
        );
    }

    /**
     * A line break stands inside single quotes, because a shell reads a backslash before a line
     * break as the end of nothing, a line that goes on. Every other control byte is printed by
     * `printf`, because a terminal that the command is pasted into reads a carriage return as a
     * line break and a byte such as Ctrl+C or Delete as a key.
     */
    public function testAControlCharacterInAFolderNameStandsInsideSingleQuotesOrIsPrinted(): void
    {
        self::assertSame("sudo cat /srv/a'\n'b/claim-code.txt", ClaimCodeCommand::forFile("/srv/a\nb/claim-code.txt", HostPlatform::Linux, ''));
        self::assertSame(
            "sudo cat /srv/x\"\$(printf '\\r')\"'\n'\"\$(printf '\\t')\"y\\ z/claim-code.txt",
            ClaimCodeCommand::forFile("/srv/x\r\n\ty z/claim-code.txt", HostPlatform::Linux, ''),
        );
        self::assertSame("cat ~/'\u{85}'\"\$(printf '\\177')\"/claim-code.txt", ClaimCodeCommand::forFile("/Users/you/\u{85}\x7F/claim-code.txt", HostPlatform::MacOs, '/Users/you'));
        self::assertSame("docker exec tabularr cat /d\"\$(printf '\\001')\"\\\xE9/claim-code.txt", ClaimCodeCommand::forContainer("/d\x01\xE9/claim-code.txt", false));
    }

    /**
     * A command pasted into a terminal holds no byte the terminal reads as a key, so the only
     * control character left in it is a line break inside single quotes.
     */
    public function testACommandHoldsNoControlByteButALineBreak(): void
    {
        $command = ClaimCodeCommand::forFile("/srv/\r\x01\x03\x15\x7F\t\n/claim-code.txt", HostPlatform::Linux, '');

        self::assertSame(0, preg_match('~[\x00-\x09\x0B-\x1F\x7F]~', $command), bin2hex($command));
        self::assertStringContainsString("'\n'", $command);
    }

    /**
     * Every command reads back as its path in the way `sh` reads a word, for hostile folder names
     * that mix every character a shell treats apart, control characters, and bytes that are not UTF-8.
     */
    public function testEveryHostileFolderNameReadsBackAsItsPath(): void
    {
        $odd = [' ', "'", '"', '$', '`', '\\', '!', '*', '?', '[', ']', '(', ')', '{', '}', '<', '>', '|', '&', ';', '#', '~', '=', '%', '^', ',', ':', '@', '+', "\t", "\n", "\r", "\x01", "\x1F", "\x7F", "\u{85}", 'é', '日', "\u{2019}", "\u{202E}", '-', '.', '_', 'a', "\xE9", "\xFF"];
        mt_srand(531);
        for ($i = 0; $i < 600; $i++) {
            $name = '';
            for ($j = mt_rand(1, 8); $j > 0; $j--) {
                $name .= $odd[mt_rand(0, count($odd) - 1)];
            }
            $path = '/tmp/claimtest/' . $name . '/claim-code.txt';
            self::assertSame(0, preg_match('~[\x00-\x09\x0B-\x1F\x7F]~', ClaimCodeCommand::forFile($path, HostPlatform::Linux, '')), 'a key in ' . bin2hex($name));
            self::assertSame($path, self::asShReadsIt(substr(ClaimCodeCommand::forFile($path, HostPlatform::Linux, ''), strlen('sudo cat '))), bin2hex($name));
            self::assertSame($path, self::asShReadsIt(substr(ClaimCodeCommand::forContainer($path, true), strlen('podman exec tabularr cat '))), bin2hex($name));
            $mac = ClaimCodeCommand::forFile($path, HostPlatform::MacOs, '/tmp/claimtest');
            self::assertSame(substr($path, strlen('/tmp/claimtest')), self::asShReadsIt(substr($mac, strlen('cat ~'))), bin2hex($name));
        }
    }

    /**
     * One word as POSIX `sh` reads it, for the quoting the command uses: a backslash keeps the byte
     * after it, but a backslash before a line break removes both, and single quotes keep every byte
     * up to the next one. Any other byte a shell treats apart fails the test, because it would.
     */
    private static function asShReadsIt(string $word): string
    {
        $read = '';
        for ($i = 0, $length = strlen($word); $i < $length; $i++) {
            $byte = $word[$i];
            if ($byte === '\\') {
                $i++;
                $read .= ($word[$i] ?? '') === "\n" ? '' : ($word[$i] ?? '');
            } elseif ($byte === '"') {
                // The one double-quoted form the command uses: `"$(printf '...')"`, whose format
                // holds `\r`, `\t`, and three-digit octal escapes.
                if (preg_match('~\G"\$\(printf \'((?:\\\\[rt]|\\\\[0-7]{3})+)\'\)"~', $word, $printf, 0, $i) !== 1) {
                    self::fail('a bare double quote in ' . bin2hex($word));
                }
                $read .= preg_replace_callback('~\\\\([rt]|[0-7]{3})~', static fn(array $m): string => match ($m[1]) {
                    'r'     => "\r",
                    't'     => "\t",
                    default => chr((int) octdec($m[1]) & 0xFF),
                }, $printf[1]);
                $i += strlen($printf[0]) - 1;
            } elseif ($byte === "'") {
                $end = strpos($word, "'", $i + 1);
                self::assertNotFalse($end, 'an unclosed quote in ' . bin2hex($word));
                $read .= substr($word, $i + 1, $end - $i - 1);
                $i = $end;
            } else {
                self::assertSame(1, preg_match('~^[A-Za-z0-9_/.\-\x80-\xFF]$~', $byte), 'a bare ' . bin2hex($byte) . ' in ' . bin2hex($word));
                $read .= $byte;
            }
        }

        return $read;
    }

    public function testAContainersCommandNamesItsEngineAndTheFileInside(): void
    {
        self::assertSame('docker exec tabularr cat /data/claim-code.txt', ClaimCodeCommand::forContainer('/data/claim-code.txt', false));
        self::assertSame('podman exec tabularr cat /data/claim-code.txt', ClaimCodeCommand::forContainer('/data/claim-code.txt', true));
        self::assertSame('docker exec tabularr cat /my\ data/claim-code.txt', ClaimCodeCommand::forContainer('/my data/claim-code.txt', false));
    }

    /** @return iterable<string, array{bool, string, HostPlatform, string, string}> */
    public static function files(): iterable
    {
        yield 'the place a Linux package keeps it' => [true, '/var/lib/tabularr/claim-code.txt', HostPlatform::Linux, '', ''];
        yield 'a home folder on Linux' => [false, '/home/sam/data/claim-code.txt', HostPlatform::Linux, '/home/sam', ''];
        yield 'another folder on Linux' => [false, '/srv/tabularr/claim-code.txt', HostPlatform::Linux, '', ''];
        yield 'the place Windows Setup keeps it' => [true, 'C:\ProgramData\Tabularr\claim-code.txt', HostPlatform::Windows, '', 'C:\ProgramData'];
        yield 'the same place with mixed separators and case' => [true, 'c:/programdata/Tabularr/claim-code.txt', HostPlatform::Windows, '', 'C:\ProgramData\\'];
        yield 'an account on Windows' => [false, 'C:\Users\Sam\Tabularr\claim-code.txt', HostPlatform::Windows, '', 'C:\ProgramData'];
        yield 'Windows with no program data folder' => [false, 'C:\ProgramData\Tabularr\claim-code.txt', HostPlatform::Windows, '', ''];
        yield 'a Mac file under the home folder' => [true, '/Users/you/Library/Application Support/Tabularr/claim-code.txt', HostPlatform::MacOs, '/Users/you/', ''];
        yield 'a Mac file outside the home folder' => [false, '/Users/sam/claim-code.txt', HostPlatform::MacOs, '/Users/you', ''];
        yield 'a Mac with no home folder' => [false, '/Users/you/claim-code.txt', HostPlatform::MacOs, '', ''];
        yield 'a Mac whose home folder is the root' => [false, '/Users/you/claim-code.txt', HostPlatform::MacOs, '/', ''];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('files')]
    public function testOnlyAPathThatNamesNothingPrivateIsForEveryVisitor(bool $expected, string $file, HostPlatform $platform, string $home, string $programData): void
    {
        self::assertSame($expected, ClaimCodeCommand::namesNothingPrivate($file, $platform, $home, $programData));
    }
}
