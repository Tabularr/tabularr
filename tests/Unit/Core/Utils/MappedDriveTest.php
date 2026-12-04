<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Utils\MappedDrive;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * {@see MappedDrive::rewrite()} produces the value a user is invited to put in the path
 * box, so what is pinned here is the *presentation* contract: the share verbatim as
 * Windows recorded it, backslashes throughout, and no separator invention of its own.
 * What finally gets STORED is {@see \App\Core\Utils\PathNormalizer::normalize()}'s and
 * {@see \App\Config\LibraryPathSpelling}'s business, applied by the save pipeline to this
 * string exactly as it would be to a hand-typed one.
 */
final class MappedDriveTest extends TestCase
{
    private function drive(): MappedDrive
    {
        return new MappedDrive('T:', '\\\\192.168.1.4\\downloads', 'Microsoft Windows Network');
    }

    /**
     * The whole point of the class: the letter goes, the share arrives, the tail is
     * untouched.
     */
    #[DataProvider('spellings')]
    public function testTheDriveLetterIsReplacedByTheShareItStandsFor(string $typed): void
    {
        self::assertSame('\\\\192.168.1.4\\downloads\\Videos\\Anime', $this->drive()->rewrite($typed));
    }

    /**
     * Both spellings are the same path, and a user pastes whichever Explorer gave them.
     *
     * @return array<string, array{string}>
     */
    public static function spellings(): array
    {
        return [
            'backslashes'  => ['T:\\Videos\\Anime'],
            'forward'      => ['T:/Videos/Anime'],
            'mixed'        => ['T:\\Videos/Anime'],
            'trailing'     => ['T:\\Videos\\Anime\\'],
        ];
    }

    /** The drive root itself rewrites to the bare share, with nothing dangling. */
    #[DataProvider('driveRoots')]
    public function testTheDriveRootRewritesToTheShareAlone(string $typed): void
    {
        self::assertSame('\\\\192.168.1.4\\downloads', $this->drive()->rewrite($typed));
    }

    /** @return array<string, array{string}> */
    public static function driveRoots(): array
    {
        return [
            'bare'       => ['T:'],
            'backslash'  => ['T:\\'],
            'forward'    => ['T:/'],
        ];
    }

    /**
     * A share recorded with a trailing separator would otherwise double it. The registry
     * has never been seen to store one; the guard costs a `rtrim` and removes the class
     * of bug where the suggestion is subtly unopenable.
     */
    public function testATrailingSeparatorOnTheShareIsNotDoubled(): void
    {
        $drive = new MappedDrive('T:', '\\\\192.168.1.4\\downloads\\', 'Microsoft Windows Network');

        self::assertSame('\\\\192.168.1.4\\downloads\\Videos', $drive->rewrite('T:\\Videos'));
    }

    /**
     * Spaces and the characters a share name may legally carry pass through untouched.
     * this string is offered to a human, and mangling it would be its own bug.
     */
    public function testAShareAndFolderWithSpacesSurviveIntact(): void
    {
        $drive = new MappedDrive('M:', '\\\\nas-01\\Film Library', 'Microsoft Windows Network');

        self::assertSame(
            '\\\\nas-01\\Film Library\\TV Shows\\Your Name. (2016)',
            $drive->rewrite('M:\\TV Shows\\Your Name. (2016)'),
        );
    }
}
