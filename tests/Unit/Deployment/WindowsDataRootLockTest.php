<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Deployment\LocksDataRoots;

/**
 * Setup refuses a data root another account owns when it holds a link, and closes every other
 * data root to SYSTEM and Administrators without changing what a link in it names.
 *
 * The behavioral half runs `deploy/windows/installer/lock-data-root.ps1` under Windows
 * PowerShell on folders it makes, elevated, since only an administrator may hand a folder to
 * Administrators. The wiring half reads the installer scripts.
 */
final class WindowsDataRootLockTest extends TestCase
{
    use LocksDataRoots;

    private const string ALREADY_CLOSED = 'the data root is already closed';

    private const string CLOSED = 'data root ACL restricted to SYSTEM + Administrators';

    /** A data root that does not exist yet, or that Administrators own, may be installed into. */
    public function testAMissingDataRootOrOneAdministratorsOwnIsSafe(): void
    {
        $root = $this->folder('admins');
        $elsewhere = $this->protectedFolder();
        $this->junction($root . '\\linked', $elsewhere);
        $this->giveToAdministrators($root);

        self::assertSame(0, $this->check($root . '\\missing')[0]);
        [$code, $report] = $this->check($root);
        self::assertSame(0, $code, $report);
        self::assertStringContainsString('is safe to install into', $report);
    }

    /** Another account's data root without a link may be installed into, and Setup takes it over. */
    public function testAnotherAccountsDataRootWithoutALinkIsSafe(): void
    {
        $root = $this->folder('users');
        file_put_contents($root . '\\config.json', "{}\n");
        $this->ps("& icacls.exe '{$root}' /setowner '*" . self::USERS . "' /T /C /Q | Out-Null; 'ok'");

        [$code, $report] = $this->check($root);

        self::assertSame(0, $code, $report);
    }

    /**
     * Another account's data root holding a link, however deep, is refused before anything
     * changes, and the refusal names the folder and the link.
     */
    public function testAnotherAccountsDataRootHoldingALinkIsRefusedAndNamed(): void
    {
        $root = $this->folder('planted');
        $elsewhere = $this->protectedFolder();
        mkdir($root . '\\sub');
        $this->junction($root . '\\sub\\deeper', $elsewhere);
        $this->ps("& icacls.exe '{$root}' /setowner '*" . self::USERS . "' /C /Q | Out-Null; 'ok'");
        $rootBefore = $this->sddl($root);

        [$code, $report] = $this->check($root);

        self::assertSame(1, $code, $report);
        self::assertStringContainsString('The data folder ' . $root . ' belongs to another account (' . $this->usersName() . ')', $report);
        self::assertStringContainsString($root . '\\sub\\deeper', $report);
        self::assertSame($rootBefore, $this->sddl($root), 'The check changed the data root.');
    }

    /** A data root that is itself a link another account made is refused by the check and by the close. */
    public function testADataRootThatIsALinkAnotherAccountMadeIsRefused(): void
    {
        $parent = $this->folder('parent');
        $elsewhere = $this->protectedFolder();
        $root = $parent . '\\Tabularr';
        $this->junction($root, $elsewhere);
        $this->ps("& icacls.exe '{$root}' /setowner '*" . self::USERS . "' /L /C /Q | Out-Null; 'ok'");
        $before = $this->targetState($elsewhere);

        [$checkCode, $checkReport] = $this->check($root);
        [$closeCode, $closeReport] = $this->close($root);

        self::assertSame(1, $checkCode, $checkReport);
        self::assertStringContainsString($root, $checkReport);
        self::assertSame(2, $closeCode, $closeReport);
        self::assertStringContainsString('is a link that another account (' . $this->usersName() . ') made', $closeReport);
        self::assertSame($before, $this->targetState($elsewhere), 'The close changed the folder the data root names.');
    }

    /**
     * Closing a data root that holds a link a standard account made stops with the link named
     * and nothing changed, because the service would otherwise use the folder it names.
     */
    public function testClosingADataRootHoldingAStandardAccountsLinkIsRefused(): void
    {
        $root = $this->folder('standard-link');
        $elsewhere = $this->protectedFolder();
        mkdir($root . '\\sub');
        $this->junction($root . '\\sub\\deeper', $elsewhere);
        $this->ps("& icacls.exe '{$root}\\sub\\deeper' /setowner '*" . self::USERS . "' /L /C /Q | Out-Null; & icacls.exe '{$root}' /setowner '*" . self::USERS . "' /C /Q | Out-Null; 'ok'");
        $rootBefore = $this->sddl($root);
        $targetBefore = $this->targetState($elsewhere);

        [$code, $report] = $this->close($root);

        self::assertSame(2, $code, $report);
        self::assertStringContainsString('holds links a standard account made', $report);
        self::assertStringContainsString($root . '\\sub\\deeper (' . $this->usersName() . ')', $report);
        self::assertSame($rootBefore, $this->sddl($root), 'The refused close changed the data root.');
        self::assertSame($targetBefore, $this->targetState($elsewhere), 'The refused close changed the folder a link names.');
    }

    /**
     * Closing another account's data root makes Administrators own what it holds and resets it
     * to the root's entries. A folder an administrator's link leads to is closed as the root
     * is, the link itself stays, and the folder a file link names stays as it is.
     */
    public function testClosingADataRootClosesWhereAnAdministratorsLinkLeads(): void
    {
        $root = $this->folder('hostile');
        $elsewhere = $this->protectedFolder();
        $named = $this->protectedFolder();
        $config = $root . '\\config.json';
        $database = $root . '\\databases\\tabularr.db';
        mkdir(dirname($database));
        file_put_contents($config, "{}\n");
        file_put_contents($database, "db\n");
        mkdir($root . '\\sub');
        $this->junction($root . '\\linked', $elsewhere);
        $this->junction($root . '\\sub\\deeper', $elsewhere);
        $this->ps("New-Item -ItemType SymbolicLink -Path '{$root}\\sub\\secret.lnk' -Target '{$named}\\inner\\secret.txt' | Out-Null; 'ok'");
        // The links are the Administrators group's, so the close does not refuse.
        $this->giveToAdministrators($root . '\\linked');
        $this->giveToAdministrators($root . '\\sub\\deeper');
        $this->ps("& icacls.exe '{$root}\\sub\\secret.lnk' /setowner '*S-1-5-32-544' /L /C /Q | Out-Null; 'ok'");
        $this->ps("& icacls.exe '{$root}' /grant '*S-1-5-11:(OI)(CI)M' /C /Q | Out-Null; & icacls.exe '{$database}' /grant '*" . self::USERS . ":F' /C /Q | Out-Null; & icacls.exe '{$root}' /setowner '*" . self::USERS . "' /C /Q | Out-Null; 'ok'");
        foreach ([$config, $database, $root . '\\databases', $root . '\\sub'] as $path) {
            $this->ps("& icacls.exe '{$path}' /setowner '*" . self::USERS . "' /C /Q | Out-Null; 'ok'");
        }
        $before = $this->targetState($named);

        [$code, $report] = $this->close($root);

        self::assertSame(0, $code, $report);
        self::assertSame($before, $this->targetState($named), 'A file link led the close into another folder.');
        self::assertStringContainsString('made Administrators own the data root', $report);
        foreach (['\\linked', '\\sub\\deeper', '\\sub\\secret.lnk'] as $link) {
            self::assertStringContainsString('left the link ' . $root . $link . ' itself as it is', $report);
            self::assertTrue(is_link($root . $link) || file_exists($root . $link));
        }
        self::assertStringContainsString($root . '\\linked in the data root is a link to ' . $elsewhere . ', so Setup closes that folder', $report);
        self::assertStringNotContainsString('warning', $report);
        self::assertSame('S-1-3-4 ReadPermissions|S-1-5-18 FullControl|S-1-5-32-544 FullControl', $this->entries($elsewhere, explicit: true));
        self::assertStringNotContainsString('S-1-1-0', $this->entries($elsewhere . '\\inner\\secret.txt', explicit: false));
        self::assertSame(
            'S-1-3-4 ReadPermissions|S-1-5-18 FullControl|S-1-5-32-544 FullControl',
            $this->entries($root, explicit: true),
        );
        foreach ([$root, $config, $database, $root . '\\databases', $root . '\\sub', $root . '\\linked', $root . '\\sub\\deeper'] as $path) {
            self::assertSame('S-1-5-32-544', $this->owner($path), $path);
        }
        foreach ([$config, $database] as $path) {
            self::assertSame('', $this->entries($path, explicit: true), $path . ' keeps an entry of its own.');
            self::assertStringNotContainsString(self::USERS, $this->entries($path, explicit: false), $path);
            self::assertStringNotContainsString('S-1-5-11', $this->entries($path, explicit: false), $path);
        }
    }

    /**
     * Closing a data root Administrators own keeps its owners and removes a grant an earlier
     * install shape left, from the root and from what inherited it.
     */
    public function testClosingAnAdministratorsDataRootRemovesALeftoverGrant(): void
    {
        $root = $this->folder('upgrade');
        $config = $root . '\\config.json';
        file_put_contents($config, "{}\n");
        $this->ps("& icacls.exe '{$root}' /setowner '*S-1-5-32-544' /C /Q | Out-Null; & icacls.exe '{$root}' /grant '*" . self::USERS . ":(OI)(CI)M' /C /Q | Out-Null; 'ok'");
        $this->ps("& icacls.exe '{$config}' /setowner '*" . self::USERS . "' /C /Q | Out-Null; 'ok'");

        [$code, $report] = $this->close($root);

        self::assertSame(0, $code, $report);
        self::assertStringContainsString('removed a leftover data-root grant for ' . self::USERS, $report);
        self::assertStringNotContainsString('made Administrators own', $report);
        self::assertSame(self::USERS, $this->owner($config), 'A data root Administrators own keeps the owners of what it holds.');
        self::assertStringNotContainsString(self::USERS, $this->entries($config, explicit: false));
        self::assertStringContainsString('S-1-3-4 ReadPermissions', $this->entries($config, explicit: false));
    }

    /**
     * Preparing a data root that does not exist yet creates it, and its logs and runtime
     * subfolders, closed to every account but SYSTEM and Administrators, before any file lands.
     */
    public function testPreparingAMissingDataRootCreatesItClosed(): void
    {
        $parent = $this->folder('fresh');
        $root = $parent . '\\Tabularr';

        [$code, $report] = $this->prepare($root);

        self::assertSame(0, $code, $report);
        self::assertStringContainsString('created the data root closed', $report);
        self::assertDirectoryExists($root);
        self::assertDirectoryExists($root . '\\logs');
        self::assertDirectoryExists($root . '\\runtime');
        self::assertSame('S-1-5-32-544', $this->owner($root));
        self::assertSame('True', $this->protectedAcl($root), 'The data root still inherits its parent entries.');
        self::assertSame(
            'S-1-3-4 ReadPermissions|S-1-5-18 FullControl|S-1-5-32-544 FullControl',
            $this->entries($root, explicit: true),
        );
        foreach ([$root . '\\logs', $root . '\\runtime'] as $sub) {
            self::assertStringContainsString('S-1-3-4 ReadPermissions', $this->entries($sub, explicit: false), $sub);
            self::assertStringNotContainsString(self::USERS, $this->entries($sub, explicit: false), $sub);
        }
    }

    /** Preparing an open data root another account owns closes it before any file lands. */
    public function testPreparingClosesAnOpenDataRoot(): void
    {
        $root = $this->folder('open');
        $config = $root . '\\config.json';
        file_put_contents($config, "{}\n");
        $this->ps("& icacls.exe '{$root}' /grant '*" . self::USERS . ":(OI)(CI)M' /C /Q | Out-Null; & icacls.exe '{$root}' /setowner '*" . self::USERS . "' /T /C /Q | Out-Null; 'ok'");

        [$code, $report] = $this->prepare($root);

        self::assertSame(0, $code, $report);
        self::assertStringContainsString('made Administrators own the data root', $report);
        self::assertSame('True', $this->protectedAcl($root), 'The data root still inherits its parent entries.');
        self::assertSame(
            'S-1-3-4 ReadPermissions|S-1-5-18 FullControl|S-1-5-32-544 FullControl',
            $this->entries($root, explicit: true),
        );
        self::assertSame('S-1-5-32-544', $this->owner($config));
        self::assertStringNotContainsString(self::USERS, $this->entries($config, explicit: false));
    }

    /**
     * An open data root is walked, and a file in it with an entry of its own loses that entry.
     * The close then finds the root the prepare finished and writes nothing in it: a file keeps
     * an entry of its own, and a file short of an inherited entry stays short of it, which
     * writing the root's entries again would give back.
     */
    public function testAnOpenDataRootIsWalkedAndAClosedOneIsNot(): void
    {
        $root = $this->openDataRoot('walked');
        $own = $root . '\\cache\\own.jpg';
        $this->ps("& icacls.exe '{$own}' /grant '*" . self::USERS . ":F' /C /Q | Out-Null; 'ok'");
        self::assertStringContainsString(self::USERS . ' FullControl', $this->entries($own, explicit: true));

        [$code, $report] = $this->prepare($root);

        self::assertSame(0, $code, $report);
        self::assertStringContainsString(self::CLOSED, $report);
        self::assertStringNotContainsString(self::ALREADY_CLOSED, $report);
        self::assertSame('', $this->entries($own, explicit: true), 'The walk left a file its own entry.');
        self::assertStringNotContainsString(self::USERS, $this->entries($own, explicit: false));
        self::assertStringContainsString('S-1-3-4 ReadPermissions', $this->entries($own, explicit: false));

        $this->ps("& icacls.exe '{$own}' /grant '*" . self::USERS . ":R' /C /Q | Out-Null; 'ok'");
        $stale = $this->staleFile($root);
        $before = [$this->sddl($root), $this->sddl($own), $this->sddl($stale)];

        foreach ([$this->close($root), $this->prepare($root)] as [$code, $report]) {
            self::assertSame(0, $code, $report);
            self::assertStringContainsString(self::ALREADY_CLOSED, $report);
            self::assertStringNotContainsString(self::CLOSED, $report);
            self::assertSame($before, [$this->sddl($root), $this->sddl($own), $this->sddl($stale)], 'A closed data root was written again.');
        }
    }

    /**
     * A root with the closed entries whose walk never finished, as a Setup stopped partway and
     * every version before this one leaves it, is walked.
     */
    public function testAClosedDataRootWhoseWalkNeverFinishedIsWalked(): void
    {
        $root = $this->openDataRoot('unfinished');
        $own = $root . '\\cache\\own.jpg';
        $this->ps("& icacls.exe '{$own}' /grant '*" . self::USERS . ":F' /C /Q | Out-Null; & icacls.exe '{$root}' /setowner '*S-1-5-32-544' /C /Q | Out-Null; & icacls.exe '{$root}' /inheritance:r /grant:r '*S-1-5-18:(OI)(CI)F' '*S-1-5-32-544:(OI)(CI)F' '*S-1-3-4:(OI)(CI)(RC)' /remove:g '*" . self::USERS . "' /C /Q | Out-Null; 'ok'");
        self::assertSame(
            'S-1-3-4 ReadPermissions|S-1-5-18 FullControl|S-1-5-32-544 FullControl',
            $this->entries($root, explicit: true),
        );

        [$code, $report] = $this->close($root);

        self::assertSame(0, $code, $report);
        self::assertStringContainsString(self::CLOSED, $report);
        self::assertSame('', $this->entries($own, explicit: true), 'The walk left a file its own entry.');
    }

    /** A walk that could not reset everything leaves a root the next close walks. */
    public function testADataRootWithAnItemTheWalkCouldNotResetIsWalkedAgain(): void
    {
        $root = $this->openDataRoot('failed');

        $closed = $this->ps("function Invoke-TabularrIcaclsInside { return @{ Links = @(); Failures = @('icacls /reset exit 5') } }; (Close-TabularrDataRoot '{$root}' '') -join '|'");

        self::assertStringContainsString('could not tighten the data root ACL', $closed);
        self::assertSame('False', $this->ps("Test-TabularrDataRootClosed '{$root}' ''"));
        [, $report] = $this->close($root);
        self::assertStringContainsString(self::CLOSED, $report);
        self::assertSame('True', $this->ps("Test-TabularrDataRootClosed '{$root}' ''"));
    }

    /** The grant of the app being installed leaves a root closed and in place, and any other account's has it walked. */
    public function testOnlyTheAppsOwnGrantLeavesADataRootClosed(): void
    {
        $service = $this->openDataRoot('service');
        $this->close($service);
        $this->grantService($service);
        [, $asService] = $this->close($service);
        self::assertStringContainsString(self::ALREADY_CLOSED, $asService);
        self::assertStringContainsString(self::SERVICE . ' FullControl', $this->entries($service, explicit: true));
        [, $asDesktop] = $this->prepare($service, '*' . self::USERS);
        self::assertStringContainsString(self::CLOSED, $asDesktop, "The service's grant is not the Desktop account's.");

        $desktop = $this->openDataRoot('desktop');
        $this->close($desktop);
        $this->letUsersChange($desktop, 'None');
        [, $asDesktop] = $this->prepare($desktop, '*' . self::USERS);
        self::assertStringContainsString(self::ALREADY_CLOSED, $asDesktop);
        self::assertStringContainsString(self::USERS . ' Modify', $this->entries($desktop, explicit: true));
        [, $asOther] = $this->close($desktop, '*S-1-5-19');
        self::assertStringContainsString('removed a leftover data-root grant for ' . self::USERS, $asOther);
        self::assertStringContainsString(self::CLOSED, $asOther);

        $this->ps("& icacls.exe '{$desktop}' /grant '*" . self::USERS . ":(OI)(CI)F' /C /Q | Out-Null; 'ok'");
        [, $wider] = $this->close($desktop, '*' . self::USERS);
        self::assertStringContainsString(self::CLOSED, $wider, 'More than Modify is not the grant the Desktop shape gives.');
    }

    /** A closed root another account owns, or that inherits again, or that lost an entry, or whose config.json is damaged, is closed again. */
    public function testAClosedDataRootSomeoneChangedIsClosedAgain(): void
    {
        $root = $this->openDataRoot('changed');
        $users = self::USERS;
        $changes = [
            'owner' => "'{$root}' /setowner '*{$users}'",
            'inherits' => "'{$root}' /inheritance:e",
            'no OWNER RIGHTS' => "'{$root}' /remove:g '*S-1-3-4'",
            'another account' => "'{$root}' /grant '*{$users}:(OI)(CI)R'",
            'Local Service' => "'{$root}' /grant '*S-1-5-19:(OI)(CI)M'",
            'config.json has its own entry' => "'{$root}\\config.json' /grant '*{$users}:R'",
            'config.json is protected' => "'{$root}\\config.json' /inheritance:d",
            'config.json has no entries' => "'{$root}\\config.json' /inheritance:r",
        ];
        $script = "\$null = Close-TabularrDataRoot '{$root}' ''; \$lines = @()";
        foreach ($changes as $name => $change) {
            $script .= "; & icacls.exe {$change} /C /Q | Out-Null; \$changed = Test-TabularrDataRootClosed '{$root}' ''; \$null = Close-TabularrDataRoot '{$root}' ''; \$lines += '{$name} ' + \$changed + ' ' + (Test-TabularrDataRootClosed '{$root}' '')";
        }

        self::assertSame(
            array_map(static fn(string $name): string => $name . ' False True', array_keys($changes)),
            explode('|', $this->ps("\$({$script}; \$lines -join '|')")),
        );
        self::assertSame('', $this->entries($root . '\\config.json', explicit: true));
    }

    /**
     * A close stopped after it took a finished root over from another account leaves one the
     * next close walks, because that account could have changed anything in it. Windows drops
     * the finished mark, an OWNER RIGHTS entry, when a folder's owner changes.
     */
    public function testACloseStoppedWhileTakingARootOverIsWalkedNextTime(): void
    {
        $root = $this->openDataRoot('taken-over');
        $this->close($root);
        $this->ps("& icacls.exe '{$root}' /setowner '*" . self::USERS . "' /C /Q | Out-Null; 'ok'");

        $stopped = $this->ps("function icacls.exe { if (\$args -contains '/inheritance:r') { throw 'stopped' }; & \"\$env:SystemRoot\\System32\\icacls.exe\" @args }; \$(try { \$null = Close-TabularrDataRoot '{$root}' ''; 'finished' } catch { \$_.Exception.Message })");

        self::assertSame('stopped', $stopped);
        self::assertSame('S-1-5-32-544', $this->owner($root));
        self::assertSame('False', $this->ps("Test-TabularrDataRootClosed '{$root}' ''"));
        [, $report] = $this->close($root);
        self::assertStringContainsString(self::CLOSED, $report);
        self::assertSame('True', $this->ps("Test-TabularrDataRootClosed '{$root}' ''"));
    }

    /**
     * An item moved into a closed root from another folder on the drive keeps what that folder
     * gave it, as entries it inherits from nowhere, so the root is closed again.
     */
    public function testAnItemMovedIntoAClosedRootIsClosed(): void
    {
        $root = $this->openDataRoot('moved-in');
        $this->close($root);
        $open = $this->folder('open');
        $this->letUsersChange($open, 'None');
        file_put_contents($open . '\\restored.json', "{}\n");
        $moved = $root . '\\restored.json';
        $this->ps("Move-Item -LiteralPath '{$open}\\restored.json' -Destination '{$moved}'; 'ok'");
        self::assertSame('', $this->entries($moved, explicit: true));
        self::assertStringContainsString(self::USERS . ' Modify', $this->entries($moved, explicit: false));

        [$code, $report] = $this->close($root);

        self::assertSame(0, $code, $report);
        self::assertStringContainsString(self::CLOSED, $report);
        self::assertStringNotContainsString(self::USERS, $this->entries($moved, explicit: false));
    }

    /**
     * A closed root is still refused when a standard account's link appears in it, and a closed
     * folder behind a link when a folder above it becomes one another account may move.
     */
    public function testAClosedDataRootIsStillCheckedForLinksAndFoldersAbove(): void
    {
        $root = $this->openDataRoot('closed-then-linked');
        $this->close($root);
        $this->junction($root . '\\cache\\planted', $this->protectedFolder());
        $this->ps("& icacls.exe '{$root}\\cache\\planted' /setowner '*" . self::USERS . "' /L /C /Q | Out-Null; 'ok'");
        self::assertSame('True', $this->ps("Test-TabularrDataRootClosed '{$root}' ''"));
        self::assertSame(1, $this->check($root)[0]);
        self::assertSame(1, $this->prepare($root)[0]);
        self::assertSame(2, $this->close($root)[0]);

        [$linked, $landing] = $this->linkedDataRoot('closed-then-movable', below: 'Apps');
        $apps = dirname($landing);
        $this->ps("& icacls.exe '{$apps}' /inheritance:r /grant:r '*S-1-5-18:(OI)(CI)F' '*S-1-5-32-544:(OI)(CI)F' /C /Q | Out-Null; 'ok'");
        self::assertSame(0, $this->prepare($linked)[0]);
        self::assertSame('True', $this->ps("Test-TabularrDataRootClosed '{$landing}' ''"));
        $this->ps("& icacls.exe '{$apps}' /grant '*" . self::USERS . ":M' /C /Q | Out-Null; 'ok'");
        [$code, $report] = $this->check($linked);
        self::assertSame(1, $code, $report);
        self::assertStringContainsString($apps . ' (' . $this->usersName() . ' may move it)', $report);
    }

    /** @return array<string, array{list<string>, int}> */
    public static function refusingRuns(): array
    {
        return ['the check' => [[], 1], 'the close' => [['-Close'], 2]];
    }

    /**
     * Setup and post-install start the script as a process of its own, which answers as the
     * process this class shares does.
     *
     * @param list<string> $mode
     */
    #[DataProvider('refusingRuns')]
    public function testAProcessOfItsOwnRefusesTheSame(array $mode, int $code): void
    {
        [$root, $landing] = $this->linkedDataRoot('own-process');
        $this->junction($landing . '\planted', $landing . '\databases');
        $this->ps("& icacls.exe '{$landing}\planted' /setowner '*" . self::USERS . "' /L /C /Q | Out-Null; 'ok'");

        $answer = $this->runScriptInItsOwnProcess(['-DataDir', $root, ...$mode]);

        self::assertSame($code, $answer[0], $answer[1]);
        self::assertStringContainsString($landing . '\planted (' . $this->usersName() . ')', $answer[1]);
        self::assertSame($answer, $this->runScript(['-DataDir', $root, ...$mode]));
    }

    /** A prepare in a process of its own reads every argument, closes the root where it leads, and exits 0. */
    public function testAProcessOfItsOwnClosesALinkedDataRoot(): void
    {
        [$root, $landing] = $this->linkedDataRoot('own-process-prepare');

        [$code, $report] = $this->runScriptInItsOwnProcess(['-DataDir', $root, '-Prepare', '-Account', '*' . self::USERS]);

        self::assertSame(0, $code, $report);
        self::assertStringContainsString(self::CLOSED, $report);
        self::assertStringNotContainsString('warning', $report);
        self::assertSame('True', $this->protectedAcl($landing));
        $this->letUsersChange($landing, 'None');
        self::assertStringContainsString(self::ALREADY_CLOSED, $this->close($root, '*' . self::USERS)[1]);
    }

    /** A folder Windows keeps for every program is no data folder, and a folder of the app's own beside it is. */
    public function testAFolderWindowsKeepsForEveryProgramIsNotClosed(): void
    {
        $this->requireElevatedWindows();
        $windows = (string) getenv('SystemRoot');
        $programData = (string) getenv('ProgramData');
        foreach ([$windows, $windows . '\\Fonts', $programData, (string) getenv('ProgramFiles'), dirname((string) getenv('PUBLIC'))] as $folder) {
            self::assertSame('True', $this->ps("Test-TabularrSystemFolder '{$folder}'"), $folder);
        }
        foreach ([$programData . '\\Other', 'D:\\TabularrData', dirname($windows) . '\\Data'] as $folder) {
            self::assertSame('False', $this->ps("Test-TabularrSystemFolder '{$folder}'"), $folder);
        }
    }

    /**
     * The service's and the Desktop account's grant is written once. A second one leaves the
     * root and every file in it alone, which is seen on a file short of an inherited entry.
     */
    public function testAGrantTheDataRootCarriesIsNotWrittenAgain(): void
    {
        $grant = dirname(__DIR__, 3) . '/deploy/windows/grant-data-root.ps1';
        $asDesktop = fn(string $root): string => $this->ps(". '{$grant}'; Grant-TabularrDataRootAccess -Account '*" . self::USERS . "' -DataDir '{$root}' -Rights 'M' 6>\$null | Out-Null; 'ok'");

        foreach ([$this->grantService(...), $asDesktop] as $give) {
            $root = $this->openDataRoot('granted-once');
            $this->close($root);
            $stale = $this->staleFile($root);
            $staleBefore = $this->sddl($stale);
            $give($root);
            self::assertNotSame($staleBefore, $this->sddl($stale), 'The first grant reaches every file.');

            $stale = $this->staleFile($root);
            $staleBefore = $this->sddl($stale);
            $rootBefore = $this->sddl($root);
            $give($root);
            self::assertSame($rootBefore, $this->sddl($root));
            self::assertSame($staleBefore, $this->sddl($stale), 'The second grant wrote every file again.');
        }
    }

    /** The service SID the script writes out is the one the service scripts derive. */
    public function testTheServiceSidIsTheOneTheServiceScriptsDerive(): void
    {
        $account = dirname(__DIR__, 3) . '/deploy/windows/service-account.ps1';

        self::assertSame(self::SERVICE, $this->ps(". '{$account}'; Get-TabularrServiceSid"));
        self::assertSame(self::SERVICE, $this->ps('$TabularrDataRootServiceSid'));
    }

    /** Setup and post-install name the Desktop shape's account, whose grant a closed root carries. */
    public function testSetupNamesTheDesktopAccountToThePrepareAndTheClose(): void
    {
        $iss = $this->read('deploy/windows/installer/tabularr.iss');
        $postInstall = $this->read('deploy/windows/installer/post-install.ps1');

        self::assertMatchesRegularExpression(
            "/if SelectedShapeIsTask\(\) and \(SelectedLogonUser\(\) <> ''\) then\s+AccountParam := ' -Account \"' \+ SelectedLogonUser\(\) \+ '\"';/",
            $iss,
        );
        self::assertStringContainsString("+ ' -Prepare' + AccountParam", $iss);
        self::assertMatchesRegularExpression('/if \(\$isDesktopShape\) \{\s+\$aclAccount = @\(\'-Account\', \$LogonUser\)/', $postInstall);
        self::assertStringContainsString('-Close -Report $aclReport @aclAccount', $postInstall);
    }

    /** Preparing refuses another account's data root that holds a link, creating nothing. */
    public function testPreparingRefusesAnotherAccountsDataRootHoldingALink(): void
    {
        $root = $this->folder('planted-prepare');
        $elsewhere = $this->protectedFolder();
        $this->junction($root . '\\linked', $elsewhere);
        $this->ps("& icacls.exe '{$root}' /setowner '*" . self::USERS . "' /C /Q | Out-Null; 'ok'");
        $rootBefore = $this->sddl($root);

        [$code, $report] = $this->prepare($root);

        self::assertSame(1, $code, $report);
        self::assertStringContainsString($root . '\\linked', $report);
        self::assertDirectoryDoesNotExist($root . '\\logs');
        self::assertSame($rootBefore, $this->sddl($root), 'The refused prepare changed the data root.');
    }

    /**
     * A data root Administrators own that holds a link a standard account made is refused by
     * the check and by the prepare, so Setup stops before it stops the app or copies a file.
     */
    public function testTheCheckRefusesAStandardAccountsLinkInAnAdministratorsDataRoot(): void
    {
        $root = $this->folder('admins-standard-link');
        $elsewhere = $this->protectedFolder();
        mkdir($root . '\\runtime');
        $this->junction($root . '\\runtime\\planted', $elsewhere);
        $this->ps("& icacls.exe '{$root}\\runtime\\planted' /setowner '*" . self::USERS . "' /L /C /Q | Out-Null; & icacls.exe '{$root}' /setowner '*S-1-5-32-544' /C /Q | Out-Null; 'ok'");
        $rootBefore = $this->sddl($root);

        [$checkCode, $checkReport] = $this->check($root);
        [$prepareCode, $prepareReport] = $this->prepare($root);

        self::assertSame(1, $checkCode, $checkReport);
        self::assertStringContainsString('holds links a standard account made', $checkReport);
        self::assertStringContainsString($root . '\\runtime\\planted (' . $this->usersName() . ')', $checkReport);
        self::assertSame(1, $prepareCode, $prepareReport);
        self::assertStringContainsString($root . '\\runtime\\planted (' . $this->usersName() . ')', $prepareReport);
        self::assertDirectoryDoesNotExist($root . '\\logs');
        self::assertSame($rootBefore, $this->sddl($root), 'The refused check or prepare changed the data root.');
    }

    /**
     * A data root that is an administrator's link to a folder open to other accounts, as a
     * second drive's folders are, passes the check and is closed where it leads by the prepare
     * and by the close, with the logs and runtime folders made there.
     */
    public function testALinkedDataRootIsClosedWhereItLeads(): void
    {
        [$root, $landing] = $this->linkedDataRoot('closed');
        $config = $landing . '\\config.json';
        $database = $landing . '\\databases\\tabularr.db';

        [$checkCode, $checkReport] = $this->check($root);
        [$prepareCode, $prepareReport] = $this->prepare($root);
        $this->letUsersChange($landing, 'None');
        [$closeCode, $closeReport] = $this->close($root);

        self::assertSame(0, $checkCode, $checkReport);
        self::assertSame(0, $prepareCode, $prepareReport);
        self::assertSame(0, $closeCode, $closeReport);
        foreach ([$prepareReport, $closeReport] as $report) {
            self::assertStringContainsString('the data root ' . $root . ' is a link to ' . $landing . ', so Setup closes that folder', $report);
            self::assertStringNotContainsString('warning', $report);
        }
        self::assertDirectoryExists($landing . '\\logs');
        self::assertDirectoryExists($landing . '\\runtime');
        self::assertSame('True', $this->protectedAcl($landing), 'The folder the data root leads to still inherits its parent entries.');
        self::assertSame(
            'S-1-3-4 ReadPermissions|S-1-5-18 FullControl|S-1-5-32-544 FullControl',
            $this->entries($landing, explicit: true),
        );
        foreach ([$config, $database, $landing . '\\logs'] as $path) {
            self::assertStringNotContainsString(self::USERS, $this->entries($path, explicit: false), $path);
            self::assertStringContainsString('S-1-3-4 ReadPermissions', $this->entries($path, explicit: false), $path);
        }
    }

    /**
     * An administrator's link to a folder without Setup's own entries is refused, and nothing changes.
     * A folder with them is taken, unless another account owns it.
     */
    public function testALinkedDataRootWithoutSetupsEntriesIsRefused(): void
    {
        [$root, $landing] = $this->linkedDataRoot('not-closed', closed: false);
        $landingBefore = $this->sddl($landing);
        $linkBefore = $this->sddl($root);

        [$checkCode, $checkReport] = $this->check($root);
        [$prepareCode, $prepareReport] = $this->prepare($root);
        [$closeCode, $closeReport] = $this->close($root);

        self::assertSame(1, $checkCode, $checkReport);
        self::assertSame(1, $prepareCode, $prepareReport);
        self::assertSame(2, $closeCode, $closeReport);
        foreach ([$checkReport, $prepareReport, $closeReport] as $report) {
            self::assertStringContainsString('The data folder ' . $root . ' is a link to ' . $landing . ', a folder Setup has not closed to other accounts.', $report);
        }
        self::assertDirectoryDoesNotExist($landing . '\\logs');
        self::assertSame($landingBefore, $this->sddl($landing), 'A refusal changed the folder the data root leads to.');
        self::assertSame($linkBefore, $this->sddl($root), 'A refusal changed the link.');

        // The same entries from another owner, which only an administrator could have changed.
        $this->markClosed($landing);
        self::assertSame(0, $this->check($root)[0]);
        $this->ps("& icacls.exe '{$landing}' /setowner '*" . self::USERS . "' /C /Q | Out-Null; 'ok'");
        self::assertSame(1, $this->check($root)[0], 'Entries another account may write are not Setup\'s.');
    }

    /**
     * The close leaves the link to SYSTEM and Administrators, and lets Users read it, without which the
     * app cannot open its files. An entry for another account goes.
     */
    public function testTheCloseClosesTheLinkItself(): void
    {
        [$root] = $this->linkedDataRoot('link-entries');
        $this->ps("& icacls.exe '{$root}' /grant '*" . self::USERS . ":M' '*S-1-5-11:M' /L /C /Q | Out-Null; 'ok'");
        self::assertStringContainsString(self::USERS, $this->entries($root, explicit: false));

        [$code, $report] = $this->close($root);

        self::assertSame(0, $code, $report);
        self::assertSame(
            'S-1-5-18 FullControl|S-1-5-32-544 FullControl|' . self::USERS . ' ReadAndExecute, Synchronize',
            $this->entries($root, explicit: false),
        );
    }

    /**
     * A data root that is an administrator's link to a folder holding a link a standard account
     * made is refused by the check, the prepare and the close, each naming that link, and the
     * folder keeps its entries.
     */
    public function testALinkedDataRootLeadingToAStandardAccountsLinkIsRefused(): void
    {
        [$root, $landing] = $this->linkedDataRoot('planted-landing');
        $elsewhere = $this->protectedFolder();
        $this->junction($landing . '\\databases\\planted', $elsewhere);
        $this->ps("& icacls.exe '{$landing}\\databases\\planted' /setowner '*" . self::USERS . "' /L /C /Q | Out-Null; 'ok'");
        $landingBefore = $this->sddl($landing);
        $targetBefore = $this->targetState($elsewhere);

        [$checkCode, $checkReport] = $this->check($root);
        [$prepareCode, $prepareReport] = $this->prepare($root);
        [$closeCode, $closeReport] = $this->close($root);

        self::assertSame(1, $checkCode, $checkReport);
        self::assertSame(1, $prepareCode, $prepareReport);
        self::assertSame(2, $closeCode, $closeReport);
        foreach ([$checkReport, $prepareReport, $closeReport] as $report) {
            self::assertStringContainsString('The data folder ' . $root . ' is a link to ' . $landing . '.', $report);
            self::assertStringContainsString($landing . '\\databases\\planted (' . $this->usersName() . ')', $report);
        }
        self::assertDirectoryDoesNotExist($landing . '\\logs');
        self::assertSame($landingBefore, $this->sddl($landing), 'A refusal changed the folder the data root leads to.');
        self::assertSame($targetBefore, $this->targetState($elsewhere), 'A refusal changed the folder a link names.');
    }

    /**
     * A data root that is an administrator's link leading on through a link a standard account
     * made is refused with that link named, because that account chooses where it leads.
     */
    public function testALinkedDataRootLeadingThroughAStandardAccountsLinkIsRefused(): void
    {
        [$root, $landing] = $this->linkedDataRoot('hop');
        $hop = dirname($root) . '\\hop';
        $this->junction($hop, dirname($landing));
        $this->ps("& icacls.exe '{$hop}' /setowner '*" . self::USERS . "' /L /C /Q | Out-Null; 'ok'");
        @rmdir($root);
        $this->junction($root, $hop . '\\' . basename($landing));
        $this->giveToAdministrators($root);
        $landingBefore = $this->sddl($landing);

        [$checkCode, $checkReport] = $this->check($root);
        [$closeCode, $closeReport] = $this->close($root);

        self::assertSame(1, $checkCode, $checkReport);
        self::assertSame(2, $closeCode, $closeReport);
        foreach ([$checkReport, $closeReport] as $report) {
            self::assertStringContainsString('The data folder ' . $root . ' leads through links a standard account made', $report);
            self::assertStringContainsString($hop . ' (' . $this->usersName() . ')', $report);
        }
        self::assertSame($landingBefore, $this->sddl($landing), 'A refusal changed the folder the data root leads to.');
    }

    /**
     * A data root that is an administrator's link to a folder below one another account may
     * rename is refused by the check, the prepare, and the close, each naming the folder above.
     */
    public function testALinkedDataRootBelowAFolderAnotherAccountMayRenameIsRefused(): void
    {
        [$root, $landing] = $this->linkedDataRoot('movable', below: 'Apps');
        $apps = dirname($landing);
        $landingBefore = $this->sddl($landing);
        $appsBefore = $this->sddl($apps);

        [$checkCode, $checkReport] = $this->check($root);
        [$prepareCode, $prepareReport] = $this->prepare($root);
        [$closeCode, $closeReport] = $this->close($root);

        self::assertSame(1, $checkCode, $checkReport);
        self::assertSame(1, $prepareCode, $prepareReport);
        self::assertSame(2, $closeCode, $closeReport);
        foreach ([$checkReport, $prepareReport, $closeReport] as $report) {
            self::assertStringContainsString('The data folder ' . $root . ' is a link to ' . $landing . '.', $report);
            self::assertStringContainsString($apps . ' (' . $this->usersName() . ' may move it)', $report);
            self::assertStringContainsString('such as D:\\TabularrData', $report);
            self::assertStringNotContainsString('Remove the links', $report);
        }
        self::assertDirectoryDoesNotExist($landing . '\\logs');
        self::assertSame($landingBefore, $this->sddl($landing), 'A refusal changed the folder the data root leads to.');
        self::assertSame($appsBefore, $this->sddl($apps), 'A refusal changed the folder above.');
    }

    /** A folder above that another account owns is refused too, since an owner may give itself any right. */
    public function testALinkedDataRootBelowAFolderAnotherAccountOwnsIsRefused(): void
    {
        [$root, $landing] = $this->linkedDataRoot('owned', below: 'Apps');
        $apps = dirname($landing);
        $this->ps("& icacls.exe '{$apps}' /inheritance:r /grant:r '*S-1-5-18:(OI)(CI)F' '*S-1-5-32-544:(OI)(CI)F' /C /Q | Out-Null; & icacls.exe '{$apps}' /setowner '*" . self::USERS . "' /C /Q | Out-Null; 'ok'");

        [$code, $report] = $this->check($root);

        self::assertSame(1, $code, $report);
        self::assertStringContainsString($apps . ' (' . $this->usersName() . ' owns it)', $report);
    }

    /**
     * A folder above a link on the way, which another account may rename, is refused though the
     * folder the data root leads to has none, because that account may put its own link there.
     */
    public function testALinkOnTheWayBelowAFolderAnotherAccountMayRenameIsRefused(): void
    {
        [$root, $landing] = $this->linkedDataRoot('hop-parent');
        $apps = dirname($root) . '\\Apps';
        mkdir($apps);
        $this->ps("& icacls.exe '{$apps}' /grant '*" . self::USERS . ":M' /C /Q | Out-Null; 'ok'");
        $this->junction($apps . '\\hop', $landing);
        @rmdir($root);
        $this->junction($root, $apps . '\\hop');
        foreach ([$root, $apps . '\\hop'] as $link) {
            $this->giveToAdministrators($link);
        }

        [$code, $report] = $this->check($root);

        self::assertSame(1, $code, $report);
        self::assertStringContainsString($apps . ' (' . $this->usersName() . ' may move it)', $report);
    }

    /**
     * A data root that is an administrator's link to a missing folder is refused, as another
     * account could make that folder once Setup has finished.
     */
    public function testALinkedDataRootThatLeadsNowhereIsRefused(): void
    {
        [$root, $landing] = $this->linkedDataRoot('nowhere', below: 'Apps');
        rename(dirname($landing), dirname($landing) . '-moved');

        [$checkCode, $checkReport] = $this->check($root);
        [$prepareCode, $prepareReport] = $this->prepare($root);

        self::assertSame(1, $checkCode, $checkReport);
        self::assertSame(1, $prepareCode, $prepareReport);
        foreach ([$checkReport, $prepareReport] as $report) {
            self::assertStringContainsString('is a link to a folder Setup cannot open (' . $landing . ')', $report);
        }
        self::assertDirectoryDoesNotExist(dirname($landing));
    }

    /**
     * The root of a drive cannot be renamed, so Modify there is no reason to refuse. The right
     * to delete what it holds is, since that account could move a folder directly on the drive.
     * A folder stands in for the drive root, whose entries a test must not change.
     */
    public function testADriveRootIsTestedForTheRightToMoveWhatItHolds(): void
    {
        $drive = $this->folder('drive-root');
        $openings = fn(string $volumeRoot): string => $this->ps("@(Get-TabularrMoveOpenings '{$drive}' @(Get-TabularrTrustedFolderSids) -VolumeRoot:\${$volumeRoot}) -join '|'");
        $grant = fn(string $rights): string => $this->ps("& icacls.exe '{$drive}' /grant:r '*" . self::USERS . ":{$rights}' /C /Q | Out-Null; 'ok'");

        $grant('(OI)(CI)(IO)M');
        self::assertSame('', $openings('false'), 'An entry only what the folder holds inherits counts for the folder itself.');
        $grant('(WD,AD)');
        self::assertSame('', $openings('false'), 'The right to create in a folder counts as the right to move it.');
        $grant('M');
        self::assertSame('', $openings('true'), 'A drive root with Modify is refused.');
        self::assertSame($drive . ' (' . $this->usersName() . ' may move it)', $openings('false'));
        foreach (['(DC)', '(WDAC)', '(WO)', 'F'] as $rights) {
            $grant($rights);
            self::assertSame($drive . ' (' . $this->usersName() . ' may move what it holds)', $openings('true'), $rights);
        }
        self::assertSame('S-1-5-21-1-2-3-4', $this->ps("Get-TabularrAccountName 'S-1-5-21-1-2-3-4'"));
        self::assertSame(
            $drive . '\\missing (Setup cannot read its permissions)',
            $this->ps("@(Get-TabularrMoveOpenings '{$drive}\\missing' @()) -join '|'"),
        );
    }

    /** The folders above a path end at the root of its drive, share, or volume, nearest first. */
    public function testTheFoldersAboveAPathEndAtItsVolumeRoot(): void
    {
        $this->requireElevatedWindows();
        $volume = '\\\\?\\Volume{0f1e2d3c-4b5a-6978-8796-a5b4c3d2e1f0}';
        $cases = [
            'D:\\TabularrData' => 'D:\\',
            'D:\\Apps\\Media\\TabularrData' => 'D:\\Apps\\Media|D:\\Apps|D:\\',
            '\\\\server\\share\\Apps\\TabularrData' => '\\\\server\\share\\Apps|\\\\server\\share',
            $volume . '\\Apps\\TabularrData' => $volume . '\\Apps|' . $volume . '\\',
        ];
        foreach ($cases as $path => $expected) {
            self::assertSame($expected, $this->ps("@(Get-TabularrFoldersAbove '{$path}') -join '|'"), $path);
        }
    }

    /**
     * A grant on a data root that is a link, as the Desktop shape gives its account and the
     * service shape its identity, goes to the folder the link leads to, which the close left
     * to SYSTEM and Administrators alone, and not to the link, which reaches nothing in it.
     */
    public function testAGrantOnALinkedDataRootReachesTheFolderItLeadsTo(): void
    {
        [$root, $landing] = $this->linkedDataRoot('granted');
        [$closeCode, $closeReport] = $this->close($root);
        $grant = dirname(__DIR__, 3) . '/deploy/windows/grant-data-root.ps1';

        $this->ps(". '{$grant}'; Grant-TabularrDataRootAccess -Account '*" . self::USERS . "' -DataDir '{$root}' -Rights 'M' 6>\$null | Out-Null; 'ok'");

        self::assertSame(0, $closeCode, $closeReport);
        self::assertStringContainsString(self::USERS . ' Modify', $this->entries($landing, explicit: true), 'The grant did not reach the folder the data root leads to.');
        self::assertStringContainsString(self::USERS . ' Modify', $this->entries($landing . '\\config.json', explicit: false));
        self::assertStringNotContainsString(self::USERS . ' Modify', $this->entries($root, explicit: true), 'The grant went to the link itself.');
        self::assertSame($landing, $this->ps(". '{$grant}'; Get-TabularrDataRootFolder '{$root}'"));
        self::assertSame($landing, $this->ps(". '{$grant}'; Get-TabularrDataRootFolder '{$landing}'"));
    }

    /** install-service.ps1 grants and records the service's data root where it leads, and the Desktop shape proves its grant there. */
    public function testTheServiceAndDesktopGrantsGoWhereTheDataRootLeads(): void
    {
        $service = $this->read('deploy/windows/install-service.ps1');
        $logonTask = $this->read('deploy/windows/install-logon-task.ps1');

        self::assertStringContainsString('foreach ($dataRootFolder in $dataRootFolders)', $service);
        self::assertStringContainsString('$dataRootFolders = @(Get-TabularrDataRootFolders $DataDir)', $service);
        self::assertStringContainsString("Add-TabularrFolderRule \$dataRootFolder \$serviceSid 'FullControl' \$true", $service);
        self::assertStringContainsString('Add-TabularrGrantRecord -Record $grantRecord -Paths ($dataRootFolders +', $service);
        self::assertStringContainsString('foreach ($dataRootFolder in @(Get-TabularrDataRootFolders $DataDir))', $logonTask);
        self::assertStringContainsString('(Get-Acl -LiteralPath $dataRootFolder).Access', $logonTask);
    }

    /** The walk follows a link whose target names its volume by GUID, and finds the links below it. */
    public function testTheLinkWalkFollowsATargetThatNamesItsVolume(): void
    {
        $drive = $this->folder('volume-name');
        mkdir($drive . '\\real\\inner', 0777, true);
        $this->createDirectoryLink('junction', $drive . '\\real', $drive . '\\hop');
        $this->createVolumeNameJunction($drive . '\\hop\\inner', $drive . '\\root');

        self::assertSame($drive . '\\root|' . $drive . '\\hop', $this->ps("(Get-TabularrLinkChain '{$drive}\\root') -join '|'"));
        self::assertSame($drive . '\\real\\inner', $this->ps("Get-TabularrLinkLanding '{$drive}\\root'"));
    }

    /**
     * The root of a drive, a share or a volume is one Setup refuses to close as a data root.
     * A real junction to a drive root is left out, because a failed teardown would walk the drive.
     */
    public function testTheRootOfADriveOrShareIsNotADataRootSetupCloses(): void
    {
        $this->requireElevatedWindows();
        $cases = [
            'D:\\' => 'True',
            'D:' => 'True',
            '\\\\server\\share' => 'True',
            '\\\\server\\share\\' => 'True',
            '\\\\?\\Volume{0f1e2d3c-4b5a-6978-8796-a5b4c3d2e1f0}\\' => 'True',
            'D:\\TabularrData' => 'False',
            '\\\\server\\share\\TabularrData' => 'False',
        ];
        foreach ($cases as $path => $expected) {
            self::assertSame($expected, $this->ps("Test-TabularrVolumeRoot '{$path}'"), $path);
        }
    }

    /**
     * Setup checks the data root right after the program folder and before anything runs from
     * either, and closes it last, once the downgrade check has passed and the app has stopped.
     */
    public function testSetupChecksTheDataRootBeforeItCopiesAnything(): void
    {
        $iss = $this->read('deploy/windows/installer/tabularr.iss');

        self::assertMatchesRegularExpression(
            '~Source: "\{#StageDir\}\\\\deploy\\\\windows\\\\installer\\\\lock-data-root\.ps1"; DestName: "setup-lock-data-root\.ps1"; Flags: dontcopy~',
            $iss,
        );
        preg_match('/function StopAndPrepare.*?\nbegin\n(?<body>.*?)\nend;/s', $iss, $matches);
        $prepare = (string) ($matches['body'] ?? '');
        $lockAt = strpos($prepare, 'LockProgramFolder()');
        $dataRootAt = strpos($prepare, 'DataRootRefusal()');
        $prepareAt = strpos($prepare, 'DataRootPrepare()');
        $downgradeAt = strpos($prepare, 'DowngradeCompatibilityError()');
        $stopAt = strpos($prepare, 'Stop-Service');
        $sweepAt = strrpos($prepare, '-StopIn');
        self::assertIsInt($lockAt);
        self::assertIsInt($dataRootAt);
        self::assertIsInt($prepareAt);
        self::assertIsInt($downgradeAt);
        self::assertIsInt($stopAt);
        self::assertIsInt($sweepAt);
        self::assertLessThan($dataRootAt, $lockAt);
        self::assertLessThan($downgradeAt, $dataRootAt, 'The data root is checked before the downgrade check.');
        // The close removes the running app's grant, so a refusal after it would leave the app
        // running without access to its data.
        foreach ([$downgradeAt, $stopAt, $sweepAt] as $before) {
            self::assertLessThan($prepareAt, $before, 'The data root is closed after the downgrade check and after the app stops.');
        }
        self::assertMatchesRegularExpression('/DataRootRefusal\(\);\s+if Result <> \'\' then\s+Exit;/', $prepare);
        self::assertMatchesRegularExpression('/Result := DataRootPrepare\(\);\s*$/', $prepare, 'Closing the data root is the last step.');
        self::assertStringContainsString('-Prepare', $iss, 'DataRootPrepare runs the script with -Prepare.');
    }

    /**
     * Setup writes 'checked' to the outcome file before it stops anything, and the reason for
     * every refusal after it, and starts the service it stopped again.
     */
    public function testSetupReportsItsOutcomeToTheUpdater(): void
    {
        $iss = $this->read('deploy/windows/installer/tabularr.iss');
        preg_match('/function StopAndPrepare.*?\nbegin\n(?<body>.*?)\nend;/s', $iss, $stopAndPrepare);
        preg_match('/function PrepareToInstall.*?\nbegin\n(?<body>.*?)\nend;/s', $iss, $prepareToInstall);
        $steps = (string) ($stopAndPrepare['body'] ?? '');
        $prepare = (string) ($prepareToInstall['body'] ?? '');

        $checkedAt = strpos($steps, "ReportUpdateOutcome('checked', '');");
        $downgradeAt = strpos($steps, 'DowngradeCompatibilityError()');
        $trayAt = strpos($steps, '-IconsAlone');
        self::assertIsInt($checkedAt);
        self::assertIsInt($downgradeAt);
        self::assertIsInt($trayAt);
        self::assertLessThan($checkedAt, $downgradeAt);
        self::assertLessThan($trayAt, $checkedAt);
        self::assertMatchesRegularExpression(
            "/Result := StopAndPrepare\(\);\s+if Result = '' then\s+Exit;\s+ReportUpdateOutcome\('refused', Result\);\s+if ServiceStoppedHere and ServiceIsRegistered\(\) then/",
            $prepare,
        );
        self::assertStringContainsString('Start-Service -Name {#ServiceName}', $prepare);
        self::assertStringContainsString("ExpandConstant('{param:UPDATEOUTCOME|}')", $iss);
    }

    /** post-install closes the data root through the script before its transcript starts, and stops on a refusal. */
    public function testPostInstallClosesTheDataRootThroughTheScript(): void
    {
        $postInstall = $this->read('deploy/windows/installer/post-install.ps1');

        self::assertStringContainsString("'deploy\\windows\\installer\\lock-data-root.ps1') -DataDir \$DataDir -Close -Report \$aclReport", $postInstall);
        self::assertMatchesRegularExpression('/if \(\$aclExit -ne 0\) \{\s+throw /', $postInstall);
        $closeAt = strpos($postInstall, 'lock-data-root.ps1');
        $transcriptAt = strpos($postInstall, 'Start-Transcript');
        self::assertIsInt($closeAt);
        self::assertIsInt($transcriptAt);
        self::assertLessThan($transcriptAt, $closeAt);
        self::assertStringNotContainsString('/T', implode("\n", array_filter(
            explode("\n", $postInstall),
            static fn(string $line): bool => str_contains($line, 'icacls') && str_contains($line, '$DataDir') && !str_starts_with(ltrim($line), '#'),
        )));
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{int, string} the exit code and the report
     */
    private function runScriptInItsOwnProcess(array $arguments): array
    {
        $report = $this->createTemporaryDirectory('data-root-report') . '\\report.txt';
        $process = new Process([
            'powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File',
            dirname(__DIR__, 3) . '/' . self::SCRIPT, ...$arguments, '-Report', $report,
        ]);
        $process->setTimeout(null);
        $process->run();
        $text = is_file($report) ? (string) file_get_contents($report) : '';

        return [(int) $process->getExitCode(), $text . $process->getErrorOutput()];
    }
}
