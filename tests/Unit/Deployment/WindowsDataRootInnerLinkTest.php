<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Deployment\LocksDataRoots;

/**
 * Setup closes the folder an administrator's link below the data root leads to as it closes the
 * root, refuses it for the same reasons, and refuses a drive mounted in a folder.
 */
final class WindowsDataRootInnerLinkTest extends TestCase
{
    use LocksDataRoots;

    private const string ALREADY_CLOSED = 'the data root is already closed';

    private const string CLOSED = 'data root ACL restricted to SYSTEM + Administrators';

    /**
     * A folder a link below the data root leads to is closed as the root is, and what lies
     * beside it stays. The close after that, and the service's and the Desktop account's grant,
     * treat it as the root: a finished one is left alone and the app's account reaches it.
     */
    public function testAFolderALinkBelowTheDataRootLeadsToIsClosed(): void
    {
        [$root, $inner, $landing] = $this->dataRootWithAnInnerLink('inner');
        $drive = dirname($landing);
        file_put_contents($drive . '\\beside.txt', "beside\n");
        $outside = [$this->sddl($drive), $this->sddl($drive . '\\beside.txt'), $this->sddl($inner)];

        [$checkCode, $checkReport] = $this->check($root);
        [$prepareCode, $prepareReport] = $this->prepare($root);

        self::assertSame(0, $checkCode, $checkReport);
        self::assertSame(0, $prepareCode, $prepareReport);
        self::assertStringContainsString($inner . ' in the data root is a link to ' . $landing . ', so Setup closes that folder', $prepareReport);
        self::assertStringContainsString($landing . ': ' . self::CLOSED, $prepareReport);
        self::assertStringNotContainsString('warning', $prepareReport);
        self::assertSame('True', $this->protectedAcl($landing));
        self::assertSame('S-1-3-4 ReadPermissions|S-1-5-18 FullControl|S-1-5-32-544 FullControl', $this->entries($landing, explicit: true));
        self::assertStringNotContainsString(self::USERS, $this->entries($landing . '\\tabularr.db', explicit: false));
        self::assertSame(array_slice($outside, 0, 2), [$this->sddl($drive), $this->sddl($drive . '\\beside.txt')], 'The close changed something outside the folder.');

        self::assertSame('', $this->grantService($landing));
        $this->grantService($root);
        $stale = $this->staleFile($root, $landing . '\\tabularr.db');
        $before = [$this->sddl($landing), $this->sddl($stale)];
        [$closeCode, $closeReport] = $this->close($root);
        self::assertSame(0, $closeCode, $closeReport);
        self::assertStringContainsString($landing . ': ' . self::ALREADY_CLOSED, $closeReport);
        self::assertSame($before, [$this->sddl($landing), $this->sddl($stale)], 'A closed folder was written again.');

        $grant = dirname(__DIR__, 3) . '/deploy/windows/grant-data-root.ps1';
        self::assertSame($root . '|' . $landing, $this->ps(". '{$grant}'; (Get-TabularrDataRootFolders '{$root}') -join '|'"));
        $this->ps(". '{$grant}'; Grant-TabularrDataRootAccess -Account '*S-1-5-19' -DataDir '{$root}' -Rights 'M' 6>\$null | Out-Null; 'ok'");
        self::assertStringContainsString('S-1-5-19 Modify', $this->entries($landing . '\\tabularr.db', explicit: false));
        self::assertStringContainsString('S-1-5-19 Modify', $this->entries($root, explicit: true));

        $this->ps("& icacls.exe '{$landing}' /grant '*" . self::USERS . ":(OI)(CI)M' /C /Q | Out-Null; 'ok'");
        [, $reopened] = $this->close($root, '*S-1-5-19');
        self::assertStringContainsString($landing . ': removed a leftover data-root grant for ' . self::USERS, $reopened);
        self::assertStringNotContainsString(self::USERS, $this->entries($landing . '\\tabularr.db', explicit: false));
    }

    /** A linked data root's own links are followed, and so are the links in a folder one leads to. */
    public function testLinksBelowALinkedDataRootAndBelowThemAreFollowed(): void
    {
        [$root, $landing] = $this->linkedDataRoot('nested');
        $first = $this->openFolderOnADrive('nested-first');
        $second = $this->openFolderOnADrive('nested-second');
        $this->administratorsJunction($landing . '\\cache', $first);
        $this->administratorsJunction($first . '\\artwork', $second);
        // A link back into the root and a second one to the same folder add nothing.
        $this->administratorsJunction($second . '\\back', $landing . '\\databases');
        $this->administratorsJunction($landing . '\\again', $second . '\\below');

        [$code, $report] = $this->prepare($root);

        self::assertSame(0, $code, $report);
        self::assertStringNotContainsString('warning', $report);
        self::assertSame(2, substr_count($report, ' in the data root is a link to '), $report);
        foreach ([$landing, $first, $second] as $folder) {
            self::assertSame('S-1-3-4 ReadPermissions|S-1-5-18 FullControl|S-1-5-32-544 FullControl', $this->entries($folder, explicit: true), $folder);
        }
        self::assertSame('', $this->entries($second . '\\below', explicit: true), 'A folder in one that is closed gets no entries of its own.');
        self::assertStringNotContainsString(self::USERS, $this->entries($second . '\\below', explicit: false));
    }

    /**
     * Each reason Setup refuses the folder the data root's own link leads to refuses one a link
     * below it leads to, in the check, the prepare, and the close, with nothing changed.
     *
     * @param 'planted'|'hop'|'movable'|'owned'|'nowhere'|'holds' $case
     */
    #[DataProvider('innerRefusals')]
    public function testALinkBelowTheDataRootIsRefusedForTheSameReasons(string $case, string $expected): void
    {
        [$root, $inner, $landing] = $this->dataRootWithAnInnerLink('refused-' . $case, $case === 'movable' || $case === 'owned' ? 'Apps' : '');
        $named = $landing;
        if ($case === 'planted') {
            $named = $landing . '\\planted';
            $this->junction($named, $this->protectedFolder());
            $this->ps("& icacls.exe '{$named}' /setowner '*" . self::USERS . "' /L /C /Q | Out-Null; 'ok'");
        } elseif ($case === 'hop') {
            $named = dirname($landing) . '\\hop';
            $this->junction($named, $landing);
            $this->ps("& icacls.exe '{$named}' /setowner '*" . self::USERS . "' /L /C /Q | Out-Null; 'ok'");
            @rmdir($inner);
            $this->administratorsJunction($inner, $named);
        } elseif ($case === 'movable') {
            $named = dirname($landing);
        } elseif ($case === 'owned') {
            $named = dirname($landing);
            $this->ps("& icacls.exe '{$named}' /inheritance:r /grant:r '*S-1-5-18:(OI)(CI)F' '*S-1-5-32-544:(OI)(CI)F' /C /Q | Out-Null; & icacls.exe '{$named}' /setowner '*" . self::USERS . "' /C /Q | Out-Null; 'ok'");
        } elseif ($case === 'nowhere') {
            rename($landing, $landing . '-moved');
        } else {
            $named = dirname($root);
            @rmdir($inner);
            $this->administratorsJunction($inner, $named);
        }
        $before = [$this->sddl($root), $case === 'nowhere' ? '' : $this->sddl($landing), $this->sddl(dirname($root))];

        [$checkCode, $checkReport] = $this->check($root);
        [$prepareCode, $prepareReport] = $this->prepare($root);
        [$closeCode, $closeReport] = $this->close($root);

        self::assertSame([1, 1, 2], [$checkCode, $prepareCode, $closeCode], $checkReport . $prepareReport . $closeReport);
        foreach ([$checkReport, $prepareReport, $closeReport] as $report) {
            self::assertStringContainsString('in the data folder', $report);
            self::assertStringContainsString(str_replace(['%s', '{users}'], [$named, $this->usersName()], $expected), $report);
        }
        self::assertDirectoryDoesNotExist($root . '\\logs');
        self::assertSame($before, [$this->sddl($root), $case === 'nowhere' ? '' : $this->sddl($landing), $this->sddl(dirname($root))], 'A refusal changed a folder.');
    }

    /**
     * Where a link leads to a library, to a folder that holds one, or to one inside one, the check,
     * the prepare, and the close change no entry, and the close says so. The service and the Desktop
     * account are granted nothing there.
     *
     * @param 'library'|'holds'|'inside'|'linked'|'unplugged' $case
     */
    #[DataProvider('libraryLinks')]
    public function testALinkToALibraryIsLeftAsItIs(string $case): void
    {
        [$root, $inner, $landing] = $this->dataRootWithAnInnerLink('library-' . $case);
        $library = match ($case) {
            'library', 'linked', 'unplugged' => $landing,
            'holds' => $landing . '\\below',
            'inside' => dirname($landing),
        };
        // A standard account's link in the library is the library's own affair.
        $this->junction($landing . '\\season', $this->folder('library-' . $case . '-elsewhere'));
        $this->ps("& icacls.exe '{$landing}\\season' /setowner '*" . self::USERS . "' /L /C /Q | Out-Null; 'ok'");
        if ($case === 'linked') {
            $library = dirname($landing) . '\\movies';
            $this->administratorsJunction($library, $landing);
        }
        $this->libraries($root, [str_replace('\\', '/', $library)]);
        if ($case === 'unplugged') {
            rename($landing, $landing . '-away');
        }
        $there = $case === 'unplugged' ? $landing . '-away' : $landing;
        $before = [$this->targetState($there), $this->sddl(dirname($landing))];

        // One case runs all three steps, and the rest the close.
        [$checkCode, $checkReport] = $case === 'library' ? $this->check($root) : [0, ''];
        [$closeCode, $closeReport] = $this->close($root);
        [$prepareCode, $prepareReport] = $case === 'library' ? $this->prepare($root) : [0, $closeReport];

        self::assertSame([0, 0, 0], [$checkCode, $prepareCode, $closeCode], $checkReport . $prepareReport . $closeReport);
        foreach ([$prepareReport, $closeReport] as $report) {
            self::assertStringContainsString("left {$landing} as it is, where {$inner} leads, because the library folder ", $report);
            self::assertStringNotContainsString('warning', $report);
        }
        $grant = dirname(__DIR__, 3) . '/deploy/windows/grant-data-root.ps1';
        self::assertSame($root, $this->ps(". '{$grant}'; (Get-TabularrDataRootFolders '{$root}') -join '|'"));
        $this->ps(". '{$grant}'; Grant-TabularrDataRootAccess -Account '*S-1-5-19' -DataDir '{$root}' -Rights 'M' 6>\$null | Out-Null; 'ok'");
        self::assertSame($before, [$this->targetState($there), $this->sddl(dirname($landing))], 'Setup changed an entry where the library is.');
        if ($there !== $landing) {
            rename($there, $landing);
        }
        self::assertSame('True', $this->protectedAcl($root));
    }

    /** @return array<string, array{string}> */
    public static function libraryLinks(): array
    {
        return [
            'the library itself' => ['library'],
            'a folder that holds a library' => ['holds'],
            'a folder inside a library' => ['inside'],
            'a library path that is a link to the same folder' => ['linked'],
            'a library that is not there now' => ['unplugged'],
        ];
    }

    /** A library elsewhere changes nothing, and a standard account's link to a library is still refused. */
    public function testOnlyALinkThatMeetsALibraryIsLeftAlone(): void
    {
        [$root, $inner, $landing] = $this->dataRootWithAnInnerLink('library-elsewhere');
        $this->libraries($root, [$landing . '-2', $this->folder('library-elsewhere-movies'), '\\\\nas\\media', 'Q:\\media']);

        [$code, $report] = $this->prepare($root);

        self::assertSame(0, $code, $report);
        self::assertStringContainsString($inner . ' in the data root is a link to ' . $landing . ', so Setup closes that folder', $report);
        self::assertSame('True', $this->protectedAcl($landing));

        $this->libraries($root, [$landing]);
        $this->ps("& icacls.exe '{$inner}' /setowner '*" . self::USERS . "' /L /C /Q | Out-Null; 'ok'");
        self::assertSame(1, $this->check($root)[0], 'A standard account chose where this link leads.');
    }

    /** With a config.json that cannot be read nothing shows where a library is, so no linked folder is closed. */
    public function testAnUnreadableConfigLeavesLinkedFoldersAsTheyAre(): void
    {
        [$root, $inner, $landing] = $this->dataRootWithAnInnerLink('unreadable');
        file_put_contents($root . '\\config.json', '{"libraries": [');
        $before = $this->targetState($landing);

        [$code, $report] = $this->close($root);

        self::assertSame(0, $code, $report);
        self::assertStringContainsString("left {$landing} as it is, where {$inner} leads, because the file that names the libraries cannot be read", $report);
        self::assertSame($before, $this->targetState($landing));
    }

    /** @param list<string> $paths */
    private function libraries(string $root, array $paths): void
    {
        file_put_contents($root . '\\config.json', (string) json_encode([
            'libraries' => [['name' => 'Movies', 'paths' => array_map(static fn(string $path): array => ['path' => $path], $paths)]],
        ]));
    }

    /** @return array<string, array{string, string}> */
    public static function innerRefusals(): array
    {
        return [
            'a standard account\'s link in it' => ['planted', 'leads through links a standard account made, which Setup does not follow: %s ({users})'],
            'a standard account\'s link on the way' => ['hop', 'leads through links a standard account made, which Setup does not follow: %s ({users})'],
            'a folder above it another account may move' => ['movable', '%s ('],
            'a folder above it another account owns' => ['owned', '%s ('],
            'a link that leads nowhere' => ['nowhere', 'is a link to a folder Setup cannot open (%s)'],
            'a folder that holds the data root' => ['holds', 'is a link to %s, which holds the data folder itself'],
        ];
    }

    /**
     * A drive mounted in a folder is refused as the root of a drive is, as the data root and
     * below it. The mount is a stand-in, because a failed teardown of a real one would walk the
     * drive.
     */
    public function testADriveMountedInAFolderIsRefused(): void
    {
        [$root, $landing] = $this->linkedDataRoot('mounted');
        $volume = '\\\\?\\Volume{0f1e2d3c-4b5a-6978-8796-a5b4c3d2e1f0}\\';
        $mounted = static fn(string $folder): string => "function Get-TabularrMountedVolume([string] \$Path) { if (\$Path -eq '{$folder}') { '{$volume}' } else { '' } }; ";

        $refusal = $this->ps($mounted($landing) . "Get-TabularrInstallRefusal '{$root}'");
        self::assertStringContainsString('The data folder ' . $root . ' is the root of a drive mounted in the folder ' . $landing, $refusal);

        [$plain, $inner, $target] = $this->dataRootWithAnInnerLink('mounted-inner');
        $refusal = $this->ps($mounted($target) . "Get-TabularrInstallRefusal '{$plain}'");
        self::assertStringContainsString('The folder ' . $inner . ' in the data folder is the root of a drive mounted in the folder ' . $target, $refusal);
        self::assertSame('', $this->ps("Get-TabularrInstallRefusal '{$plain}'"));
        self::assertSame('', $this->ps("Get-TabularrMountedVolume '{$inner}'"), 'A junction to a folder is no mount point.');
    }

    /** A drive mounted in a folder above where a link leads is checked as a drive's root, whose own entries its path hides. */
    public function testADriveMountedAboveWhereALinkLeadsIsCheckedAsADrive(): void
    {
        [, $landing] = $this->linkedDataRoot('mounted-above');
        $drive = dirname($landing);
        $volume = $this->folder('mounted-volume');
        $this->ps("& icacls.exe '{$volume}' /grant '*" . self::USERS . ":(DC)' /C /Q | Out-Null; 'ok'");

        $refusal = $this->ps("function Get-TabularrMountedVolume([string] \$Path) { if (\$Path -eq '{$drive}') { '{$volume}' } else { '' } }; Get-TabularrFoldersAboveRefusal 'The data folder' @() '{$landing}'");

        self::assertStringContainsString($drive . ' (' . $this->usersName() . ' may move what it holds)', $refusal);
        self::assertSame('', $this->ps("Get-TabularrFoldersAboveRefusal 'The data folder' @() '{$landing}'"));
    }
}
