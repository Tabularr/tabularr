<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Core\Platform\HostPlatform;
use App\Web\Presenters\ClaimCodePlace;
use PHPUnit\Framework\TestCase;

/** Where the claim page sends each visitor for the code, and the command it gives. */
final class ClaimCodePlaceTest extends TestCase
{
    private const string NO_COMMAND = "The code is in the file claim-code.txt in Tabularr's data folder, on the computer Tabularr runs on."
        . ' Open this page in a browser on that computer, and it shows the command that prints the code.';

    /**
     * A server that a package installed is most often opened from another computer, so that
     * visitor reads the command too. The package's path is in every guide and names no account.
     */
    public function testEveryVisitorOfALinuxPackageGetsTheCommand(): void
    {
        foreach ([true, false] as $visitorIsHere) {
            $place = ClaimCodePlace::for('/var/lib/tabularr/claim-code.txt', $visitorIsHere, HostPlatform::Linux, '/var/lib/tabularr', '');

            self::assertSame(
                'On the computer Tabularr runs on, open a terminal and run this command, which asks for your password and prints the code:',
                $place->sentence,
            );
            self::assertSame('sudo cat /var/lib/tabularr/claim-code.txt', $place->command);
        }
    }

    /**
     * The page holds the command as it is run, because a person copies it from there. A carriage
     * return and a tab are printed by the command rather than pasted, and the stylesheet keeps the
     * line break that a copy would make a space.
     */
    public function testTheCommandsHtmlKeepsEveryControlCharacter(): void
    {
        $place = ClaimCodePlace::for("/srv/a\r\nb\t<&>/claim-code.txt", true, HostPlatform::Linux, '', '');

        self::assertSame("sudo cat /srv/a&quot;\$(printf &#039;\\r&#039;)&quot;&#039;\n&#039;b&quot;\$(printf &#039;\\t&#039;)&quot;\\&lt;\\&amp;\\&gt;/claim-code.txt", $place->commandHtml());
        self::assertStringNotContainsString("\r", $place->commandHtml(), 'a carriage return is printed by the command, never pasted');
        self::assertSame('', ClaimCodePlace::for('/srv/x/claim-code.txt', false, HostPlatform::Linux, '', '')->commandHtml());
        self::assertMatchesRegularExpression('~\.auth-command \{[^}]*white-space: pre-wrap;~', (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/css/app/auth.css'));
    }

    /** Both separators of a joined Windows path come out as one, whatever the case of the folder's name. */
    public function testEveryVisitorOfAWindowsInstallGetsThePowerShellCommand(): void
    {
        foreach ([true, false] as $visitorIsHere) {
            $place = ClaimCodePlace::for('C:\ProgramData\Tabularr/claim-code.txt', $visitorIsHere, HostPlatform::Windows, '', 'c:\programdata');

            self::assertSame(
                'On the computer Tabularr runs on, open PowerShell as an administrator and run this command, which prints the code:',
                $place->sentence,
            );
            self::assertSame('Get-Content C:\ProgramData\Tabularr\claim-code.txt', $place->command);
        }
    }

    /** A Mac's path is shortened to the home folder, so it names no account to a visitor on another computer. */
    public function testEveryVisitorOfAMacGetsThePathUnderTheHomeFolder(): void
    {
        foreach ([true, false] as $visitorIsHere) {
            $place = ClaimCodePlace::for('/Users/you/Library/Application Support/Tabularr/claim-code.txt', $visitorIsHere, HostPlatform::MacOs, '/Users/you', '');

            self::assertSame('On the Mac Tabularr runs on, open Terminal and run this command, which prints the code:', $place->sentence);
            self::assertSame('cat ~/Library/Application\ Support/Tabularr/claim-code.txt', $place->command);
            self::assertStringNotContainsString('you', $place->command);
        }
    }

    /** @return iterable<string, array{string, HostPlatform, string, string}> */
    public static function privatePaths(): iterable
    {
        yield 'a home folder on Linux' => ['/home/sam/tabularr/data/claim-code.txt', HostPlatform::Linux, '/home/sam', ''];
        yield 'a folder of a person on Linux' => ['/srv/films of sam/claim-code.txt', HostPlatform::Linux, '', ''];
        yield 'an account on Windows' => ['C:\Users\Sam\AppData\Local\Tabularr\claim-code.txt', HostPlatform::Windows, '', 'C:\ProgramData'];
        yield 'Windows with no program data folder named' => ['C:\ProgramData\Tabularr\claim-code.txt', HostPlatform::Windows, '', ''];
        yield 'a Mac folder outside the home folder' => ['/Users/sam/data/claim-code.txt', HostPlatform::MacOs, '/Users/you', ''];
        yield 'a Mac with no home folder named' => ['/Users/sam/Library/Application Support/Tabularr/claim-code.txt', HostPlatform::MacOs, '', ''];
    }

    /** A path that could name an account or a folder is a command only for a browser on the computer itself. */
    #[\PHPUnit\Framework\Attributes\DataProvider('privatePaths')]
    public function testAVisitorOnAnotherComputerIsToldNoPrivatePath(string $file, HostPlatform $platform, string $home, string $programData): void
    {
        $away = ClaimCodePlace::for($file, false, $platform, $home, $programData);
        self::assertSame(self::NO_COMMAND, $away->sentence);
        self::assertSame('', $away->command);

        $here = ClaimCodePlace::for($file, true, $platform, $home, $programData);
        self::assertNotSame('', $here->command);
        self::assertStringContainsString('run this command', $here->sentence);
    }

    /** A container's file is inside the container, so the command is one for the computer that runs it. */
    public function testEveryVisitorOfAContainerGetsTheCommandOfItsEngine(): void
    {
        $docker = ClaimCodePlace::forContainer('/data/claim-code.txt', false);
        self::assertSame(
            'On the computer that runs the container, run this command, which prints the code.'
            . ' If you gave the container another name, put that name in place of tabularr:',
            $docker->sentence,
        );
        self::assertSame('docker exec tabularr cat /data/claim-code.txt', $docker->command);

        $podman = ClaimCodePlace::forContainer('/data/claim-code.txt', true);
        self::assertSame($docker->sentence, $podman->sentence);
        self::assertSame('podman exec tabularr cat /data/claim-code.txt', $podman->command);
    }
}
