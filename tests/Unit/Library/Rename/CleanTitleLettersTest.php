<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Rename;

use App\Library\Rename\ArrNameFormatter;
use App\Library\Rename\CleanTitleLetters;
use PHPUnit\Framework\TestCase;

/**
 * A clean title has the letters Sonarr 5 and Radarr gave the same title in the lab. Each of the 4,280
 * letters of the fixture was asked of both, and Sonarr 4 gave every one of them back as it was.
 */
final class CleanTitleLettersTest extends TestCase
{
    public function testEachLetterIsWrittenAsTheMediaManagersWroteIt(): void
    {
        $json = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/Fixtures/clean-title-letters.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($json);
        self::assertIsString($json['asked']);
        self::assertIsArray($json['radarr']);
        self::assertIsArray($json['sonarr5_only']);
        $asked = mb_str_split($json['asked']);
        self::assertCount(4280, $asked);
        $wrong = [];
        foreach ($asked as $letter) {
            $radarr = $json['radarr'][$letter] ?? $letter;
            $sonarr = $json['sonarr5_only'][$letter] ?? $radarr;
            $written = [CleanTitleLetters::Radarr->write($letter), CleanTitleLetters::Sonarr5->write($letter), CleanTitleLetters::AsWritten->write($letter)];
            if ($written !== [$radarr, $sonarr, $letter]) {
                $wrong[] = $letter . ' ' . implode(' ', $written);
            }
        }

        self::assertSame([], $wrong);
    }

    /** The letters change after the punctuation goes, as in Sonarr, so a letter that becomes two changes no other rule. */
    public function testAWholeTitleIsWrittenAsTheMediaManagersWroteIt(): void
    {
        self::assertSame('Cafe Societe and Uber-Strasse', ArrNameFormatter::cleanTitle('Café Société & Über-Straße'));
        self::assertSame('Café Société and Über-Straße', ArrNameFormatter::cleanTitle('Café Société & Über-Straße', CleanTitleLetters::AsWritten));
        self::assertSame('ΟΔΥΣΣΕΥΣ Ёлка 進撃の巨人', ArrNameFormatter::cleanTitle('ΟΔΥΣΣΕΥΣ Ёлка 進撃の巨人'));
        self::assertSame("e\u{301}te\u{301}", ArrNameFormatter::cleanTitle("e\u{301}te\u{301}"), 'A mark of its own stays, as Sonarr 5 and Radarr leave it.');
    }
}
