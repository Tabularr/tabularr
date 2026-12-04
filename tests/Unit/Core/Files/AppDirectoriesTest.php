<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\AppDirectories;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedDirectoriesConfig;

/**
 * Which directories the app owns, which is the first question {@see
 * \App\Core\Files\WritePolicy} asks and the list the boot-time directory check walks.
 *
 * Two entries decide most of the behavior. The data root is absent, so a library configured
 * beneath it stays the user's. Trash is in the configured list and out of the owned one, so
 * boot still requires it to exist while read-only access still protects what is in it.
 */
final class AppDirectoriesTest extends TestCase
{
    private const string DATA_ROOT = '/srv/appdata';

    public function testTheFixedSubdirectoriesAreOwned(): void
    {
        $config = new FixedDirectoriesConfig(self::DATA_ROOT);

        foreach (AppDirectories::DATA_SUBDIRS as $subdirectory) {
            self::assertTrue(
                AppDirectories::contains($config, self::DATA_ROOT . '/' . $subdirectory . '/anything'),
                $subdirectory . ' is one of the app\'s own directories',
            );
        }
    }

    public function testTheSupportExportDirectoryIsOwnedWithoutBeingCreatedAtBoot(): void
    {
        $config = new FixedDirectoriesConfig(self::DATA_ROOT);

        self::assertTrue(AppDirectories::contains($config, self::DATA_ROOT . '/support/export.zip'));
        self::assertNotContains('support', AppDirectories::DATA_SUBDIRS);
    }

    public function testTheDataRootItselfIsNotOwned(): void
    {
        $config = new FixedDirectoriesConfig(self::DATA_ROOT);

        self::assertFalse(
            AppDirectories::contains($config, self::DATA_ROOT . '/media/Dune (2021)/Dune.mkv'),
            'a library configured inside the data root holds the user\'s files',
        );
    }

    public function testAConfiguredDirectoryOutsideTheDataRootIsOwned(): void
    {
        $config = new FixedDirectoriesConfig(self::DATA_ROOT, directories: ['log' => '/var/log/tabularr']);

        self::assertTrue(AppDirectories::contains($config, '/var/log/tabularr/app.log'));
    }

    public function testTheTrashDirectoryIsConfiguredButNotOwned(): void
    {
        $config = new FixedDirectoriesConfig(self::DATA_ROOT, directories: ['trash' => '/data/.trash']);

        self::assertArrayHasKey('Trash', AppDirectories::configured($config));
        self::assertFalse(
            AppDirectories::contains($config, '/data/.trash/Dune.mkv'),
            'trash holds the user\'s files on the user\'s filesystem',
        );
    }

    public function testASiblingPrefixIsNotInsideAnAppDirectory(): void
    {
        $config = new FixedDirectoriesConfig(self::DATA_ROOT);

        self::assertFalse(AppDirectories::contains($config, self::DATA_ROOT . '/logs2/app.log'));
        self::assertTrue(AppDirectories::contains($config, self::DATA_ROOT . '/logs'));
    }

    /** An edit in place reaches the temp and transcode directories and no other the app owns. */
    public function testOnlyTheTempAndTranscodeDirectoriesTakeAnEditInPlace(): void
    {
        self::assertSame(
            [self::DATA_ROOT . '/temp', self::DATA_ROOT . '/transcode'],
            AppDirectories::inPlaceEditPaths(new FixedDirectoriesConfig(self::DATA_ROOT)),
        );
        self::assertSame(
            ['/scratch', self::DATA_ROOT . '/transcode'],
            AppDirectories::inPlaceEditPaths(new FixedDirectoriesConfig(self::DATA_ROOT, directories: ['temp' => '/scratch/'])),
        );
    }

    public function testAnEmptyPathIsInsideNothing(): void
    {
        self::assertFalse(AppDirectories::contains(new FixedDirectoriesConfig(self::DATA_ROOT), ''));
    }
}
