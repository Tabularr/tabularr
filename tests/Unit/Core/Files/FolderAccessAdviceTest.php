<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\FolderAccessAdvice;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FakeFilePermissions;

/**
 * The owning account, the group and the commands a Linux package user runs to give the
 * service a folder's group, and the silence everywhere else.
 */
final class FolderAccessAdviceTest extends TestCase
{
    public function testItNamesTheOwnerAndTheGroup(): void
    {
        $permissions = (new FakeFilePermissions())->name(1001, 'sonarr', 'sonarr')->name(1500, 'media', 'media');
        $permissions->set('/media/tv', 02775, 1001, 1500);

        self::assertSame('sonarr and group media', (new FolderAccessAdvice($permissions, true))->ownerAndGroup('/media/tv'));
        self::assertSame('', (new FolderAccessAdvice($permissions, true))->ownerAndGroup('/media/absent'));
    }

    /** An account with no name is shown by number, which is what `ls -n` would show. */
    public function testAnUnnamedOwnerIsShownByNumber(): void
    {
        $permissions = new FakeFilePermissions();
        $permissions->set('/media/tv', 02775, 1234, 4321);

        self::assertSame('1234 and group 4321', (new FolderAccessAdvice($permissions, true))->ownerAndGroup('/media/tv'));
    }

    /** A group the service already holds is not one to join, and each group is named once. */
    public function testOnlyTheGroupsTheServiceLacksAreToBeJoined(): void
    {
        $permissions = (new FakeFilePermissions(heldGroups: [1600]))->name(1500, 'media', 'media')->name(1600, 'music', 'music');
        $permissions->set('/media/tv', 02775, 1500, 1500)
            ->set('/media/movies', 02775, 1500, 1500)
            ->set('/media/music', 02775, 1600, 1600);

        $groups = (new FolderAccessAdvice($permissions, true))->groupsToJoin(['/media/tv', '/media/movies', '/media/music', '/media/absent']);

        self::assertSame(['media'], $groups);
    }

    public function testOnALinuxPackageTheCommandsJoinTheGroupsAndRestart(): void
    {
        $advice = new FolderAccessAdvice(new FakeFilePermissions(), true);

        self::assertSame(
            'Run "sudo usermod -aG media,music tabularr" and then "sudo systemctl restart tabularr".',
            $advice->joinCommands(['media', 'music']),
        );
        self::assertSame('', $advice->joinCommands([]));
    }

    /** A container, Windows and a checkout run as accounts no command here can name. */
    public function testOffALinuxPackageThereAreNoCommands(): void
    {
        $advice = new FolderAccessAdvice(new FakeFilePermissions(), false);

        self::assertFalse($advice->isLinuxPackage());
        self::assertSame('', $advice->joinCommands(['media']));
    }

    /** This development host is never a Linux package, whatever account runs the test. */
    public function testThisHostIsNotALinuxPackageUnlessItRunsAsTheServiceAccount(): void
    {
        $permissions = new FakeFilePermissions(processUid: 4242);

        self::assertFalse(FolderAccessAdvice::runsAsLinuxPackage($permissions));
    }
}
