<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Analysis\Language;

use App\MediaProcessing\Subtitles\Analysis\Language\LanguageLetters;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LanguageLettersTest extends TestCase
{
    /** @return array<string, array{string, list<string>, list<string>}> a list's key, words it may hold, and words with a letter it does not write */
    public static function letterProvider(): array
    {
        return [
            'Russian has ы and no і' => ['RU', ['ты', 'это'], ['він', 'быў']],
            'Ukrainian has і and no ы' => ['UK', ['він', 'її'], ['ты', 'это']],
            'Belarusian has ў beside both' => ['BE', ['быў', 'гэта', 'мы', 'ён'], ['щё', 'її']],
            'Dutch has no circumflex on i or u' => ['NL', ['één', 'zoë', "'t"], ['brûk', 'nû']],
            'Turkish has no ə' => ['TR', ['değil', 'şey'], ['mən', 'dəfə']],
            'Persian has no ٹ' => ['FA', ['چرا', 'گفت'], ['ٹھیک', 'ہے']],
            'Latvian writes names without y or w' => ['LV', ['viņš', 'viljams'], ['ryta', 'william']],
            'Bengali has no Assamese ra' => ['BN', ['আমার'], ['মোৰ', 'ৱা']],
            'Hebrew has no joined vav' => ['HE', ['שלום'], ['װאָס', 'הײַנט']],
            'Hindi has no Marathi la' => ['HI', ['लोग'], ['वेळ']],
        ];
    }

    /**
     * @param list<string> $own
     * @param list<string> $foreign
     */
    #[DataProvider('letterProvider')]
    public function testAWordWithALetterALanguageDoesNotWriteIsForeignToIt(string $key, array $own, array $foreign): void
    {
        $pattern = LanguageLetters::foreignTo($key);

        self::assertNotNull($pattern);
        foreach ($own as $word) {
            self::assertSame(0, preg_match($pattern, $word), $word);
        }
        foreach ($foreign as $word) {
            self::assertSame(1, preg_match($pattern, $word), $word);
        }
    }

    public function testALanguageWhoseLettersSayNothingHasNoPattern(): void
    {
        self::assertNull(LanguageLetters::foreignTo('TH'));
        self::assertNull(LanguageLetters::foreignTo(''));
    }
}
