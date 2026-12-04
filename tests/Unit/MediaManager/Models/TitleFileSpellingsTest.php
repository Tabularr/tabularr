<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager\Models;

use App\Core\Platform\HostPlatform;
use App\MediaManager\Models\TitleFileSpellings;
use PHPUnit\Framework\TestCase;

/** Finds a title's stored file by its on-disk spelling, folded only where the host folds names. */
final class TitleFileSpellingsTest extends TestCase
{
    private const array EPISODE = ['media_file_id' => 7, 'media_title_id' => 3, 'file_path' => 'D:/TV/firefly (2002)/Season 01/Firefly - S01E01 - SERENITY.mkv'];
    private const array SECOND = ['media_file_id' => 8, 'media_title_id' => 3, 'file_path' => 'D:/TV/firefly (2002)/Season 01/Firefly - S01E02 - The Train Job.mkv'];

    /** A candidate in the old letter case names the stored file on Windows. */
    public function testAnotherLetterCaseFindsTheStoredFileOnWindows(): void
    {
        $spellings = TitleFileSpellings::fromFiles([self::EPISODE, self::SECOND], HostPlatform::Windows);

        self::assertSame(self::EPISODE, $spellings->find(['', 'D:\\TV\\Firefly (2002)\\Season 01\\Firefly - S01E01 - Serenity.mkv']));
        self::assertNull($spellings->find(['D:/TV/Firefly (2002)/Season 01/Firefly - S01E03 - Bushwhacked.mkv']));
    }

    /** On Linux two letter cases are two files, so only the stored bytes match. */
    public function testOnlyTheStoredSpellingMatchesOnLinux(): void
    {
        $spellings = TitleFileSpellings::fromFiles([self::EPISODE], HostPlatform::Linux);

        self::assertNull($spellings->find(['D:/TV/Firefly (2002)/Season 01/Firefly - S01E01 - Serenity.mkv']));
        self::assertSame(self::EPISODE, $spellings->find([self::EPISODE['file_path']]));
    }

    /**
     * Sonarr names a file under the composed series folder it built, while the disk holds the
     * folder decomposed, so the candidate finds the stored file on Linux and on a Mac.
     */
    public function testAnotherUnicodeFormFindsTheStoredFileOnEveryHost(): void
    {
        $stored = ['media_file_id' => 11, 'media_title_id' => 4, 'file_path' => "/tv/Poke\u{301}mon Concierge/Season 01/Poke\u{301}mon Concierge - S01E01.mkv"];
        $reported = "/tv/Pok\u{e9}mon Concierge/Season 01/Poke\u{301}mon Concierge - S01E01.mkv";

        foreach ([HostPlatform::Linux, HostPlatform::MacOs, HostPlatform::Windows] as $platform) {
            self::assertSame($stored, TitleFileSpellings::fromFiles([$stored], $platform)->find([$reported]), $platform->name);
        }
    }

    /** Both Unicode forms stored as two files on Linux leave a candidate ambiguous. */
    public function testBothUnicodeFormsStoredMatchNothing(): void
    {
        $decomposed = ['media_file_id' => 12, 'media_title_id' => 4, 'file_path' => "/tv/De\u{301}rapages/E01.mkv"];
        $composed = ['media_file_id' => 13, 'media_title_id' => 4, 'file_path' => "/tv/D\u{e9}rapages/E01.mkv"];

        self::assertNull(TitleFileSpellings::fromFiles([$decomposed, $composed], HostPlatform::Linux)->find([$composed['file_path']]));
    }

    /** Two stored files that fold to one key, or candidates naming two files, match nothing. */
    public function testAnAmbiguousSpellingMatchesNothing(): void
    {
        $twin = ['media_file_id' => 9, 'media_title_id' => 3, 'file_path' => 'D:/TV/Firefly (2002)/Season 01/Firefly - S01E01 - Serenity.mkv'];

        $collided = TitleFileSpellings::fromFiles([self::EPISODE, $twin, self::SECOND], HostPlatform::Windows);
        self::assertNull($collided->find([self::EPISODE['file_path']]));
        self::assertNull($collided->find([self::EPISODE['file_path'], self::SECOND['file_path']]), 'A shared name stays ambiguous beside another candidate.');

        $spellings = TitleFileSpellings::fromFiles([self::EPISODE, self::SECOND], HostPlatform::Windows);
        self::assertNull($spellings->find([self::EPISODE['file_path'], self::SECOND['file_path']]));
        self::assertSame(self::EPISODE, $spellings->find([self::EPISODE['file_path'], strtoupper(self::EPISODE['file_path'])]));
    }
}
