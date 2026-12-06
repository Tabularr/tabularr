<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Http;

use App\Web\Http\ContentDisposition;
use PHPUnit\Framework\TestCase;

final class ContentDispositionTest extends TestCase
{
    public function testAPlainNameIsCarriedAsIs(): void
    {
        self::assertSame("attachment; filename=\"E01.mkv\"; filename*=UTF-8''E01.mkv", ContentDisposition::attachment('E01.mkv'));
    }

    /** A name outside ASCII keeps its letters in the UTF-8 name, and the fallback can break no header. */
    public function testAnyOtherNameKeepsItsLettersAndAHarmlessFallback(): void
    {
        self::assertSame(
            "attachment; filename=\"Am_lie _x__.mkv\"; filename*=UTF-8''Am%C3%A9lie%20%22x%5C%22.mkv",
            ContentDisposition::attachment('Amélie "x\\".mkv'),
        );
    }

    public function testANameThatIsNotUtf8IsOfferedCleaned(): void
    {
        self::assertSame("attachment; filename=\"Film _.mkv\"; filename*=UTF-8''Film%20%EF%BF%BD.mkv", ContentDisposition::attachment("Film \xE9.mkv"));
    }

    /**
     * A file name made of a series and its order loses what Windows and macOS refuse in a file
     * name, so the browser saves it as it is named, and an empty one takes the fallback.
     */
    public function testAFileNameOfWordsLosesWhatAFileSystemRefuses(): void
    {
        self::assertSame('Lab Show (2020) - TheTVDB (Absolute).csv', ContentDisposition::fileName('Lab Show (2020) - TheTVDB (Absolute)', 'csv', 'episodes'));
        self::assertSame('AC DC What Now.csv', ContentDisposition::fileName("AC/DC: \"What\" <Now>?\x01", 'csv', 'episodes'));
        self::assertSame('episodes.csv', ContentDisposition::fileName(' ..?? ', 'csv', 'episodes'));
        self::assertSame(120, mb_strlen(ContentDisposition::fileName(str_repeat('é', 300), 'csv', 'episodes')) - 4, 'A long name is cut to 120 characters before its extension.');
    }

    /** Windows refuses a backslash in a file name as it refuses a slash, so a browser there would save the file under a name of its own. */
    public function testAFileNameOfWordsLosesABackslash(): void
    {
        self::assertSame('AC DC - Aired.csv', ContentDisposition::fileName('AC\\DC - Aired', 'csv', 'episodes'));
    }

    /**
     * A character that only turns the text around, such as a right-to-left override, would show
     * the saved name with its end first, so the extension a person reads would not be the file's.
     */
    public function testAFileNameOfWordsLosesTheCharactersThatTurnTextAround(): void
    {
        self::assertSame('Show cod.exe - Aired.csv', ContentDisposition::fileName("Show \u{202E}cod.exe\u{202C} - Aired", 'csv', 'episodes'));
        self::assertSame('Show - Aired.csv', ContentDisposition::fileName("Show \u{2066}\u{200F} - Aired", 'csv', 'episodes'));
    }
}
