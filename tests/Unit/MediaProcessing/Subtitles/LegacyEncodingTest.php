<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles;

use App\MediaProcessing\Subtitles\LegacyEncoding;
use App\MediaProcessing\Subtitles\SubtitleTextNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;

/**
 * Subtitles saved in a code page before UTF-8 read back in their own alphabet.
 *
 * Each text is dialogue written for the test, saved in the code page its language used, and
 * read with no language in the file name unless the case says so.
 */
final class LegacyEncodingTest extends TestCase
{
    /** @return array<string, array{string, string, string}> text, code page as iconv names it, file name */
    public static function savedTexts(): array
    {
        return [
            'Russian in Windows-1251' => ["Привет, как дела?\nЧто ты здесь делаешь?\nЯ не знаю, где он.\nЭто было очень давно.\nМы все пойдём домой.", 'CP1251', 'Movie.srt'],
            'Ukrainian in Windows-1251' => ["Привіт, як справи?\nЩо ти тут робиш?\nЯ не знаю, де він.\nЦе було дуже давно.\nМи всі підемо додому.", 'CP1251', 'Movie.srt'],
            'Bulgarian in Windows-1251' => ["Здравей, как си?\nКакво правиш тук?\nНе знам къде е той.\nТова беше много отдавна.\nВсички ще си ходим вкъщи.", 'CP1251', 'Movie.srt'],
            'Russian in KOI8-R' => ["Привет, как дела?\nЧто ты здесь делаешь?\nЯ не знаю, где он.\nЭто было очень давно.", 'KOI8-R', 'Movie.srt'],
            'Polish in Windows-1250' => ["Dzień dobry, jak się masz?\nNie wiem, gdzie on jest.\nTo już było dawno temu.\nMuszę iść do domu.\nCzy możesz mi pomóc? Też tak myślę.", 'CP1250', 'Movie.srt'],
            'Czech in Windows-1250' => ["Dobrý den, jak se máš?\nNevím, kde je.\nTo už bylo dávno.\nMusím jít domů.\nMůžeš mi pomoct? Řekni mi, co chceš.", 'CP1250', 'Movie.srt'],
            'Hungarian in Windows-1250' => ["Szia, hogy vagy?\nNem tudom, hol van ő.\nEz nagyon régen volt.\nHaza kell mennem.\nTudsz nekem segíteni? Még nem, köszönöm. Ők itt vannak.", 'CP1250', 'Movie.srt'],
            'Turkish in Windows-1254' => ["Merhaba, nasılsın?\nNerede olduğunu bilmiyorum.\nBu çok uzun zaman önceydi.\nEve gitmem gerekiyor.\nBana yardım edebilir misin? Şey, değil mi?", 'CP1254', 'Movie.srt'],
            'Lithuanian in Windows-1257' => ["Labas, kaip sekasi?\nAš nežinau, kur jis yra.\nTai buvo seniai.\nMan reikia eiti namo.\nAr jūs galite man padėti? Ką tu darai?", 'CP1257', 'Movie.srt'],
            'Arabic in Windows-1256' => ["مرحبا، كيف حالك؟\nلا أعرف أين هو.\nهذا كان منذ زمن طويل.\nيجب أن أذهب إلى البيت.\nهل يمكنك مساعدتي؟ نعم، أنا هنا.", 'CP1256', 'Movie.srt'],
            'French in Windows-1252' => ["Bonjour, ça va ?\nJe ne sais pas où il est.\nC'était il y a très longtemps.\nJe dois rentrer à la maison.\nTu peux m'aider ? Déjà fait, même pas.", 'CP1252', 'Movie.srt'],
            'German in Windows-1252' => ["Hallo, wie geht's?\nIch weiß nicht, wo er ist.\nDas ist schon lange her.\nIch muss nach Hause gehen.\nKannst du mir helfen? Für dich, natürlich. Schön, dass du hier bist.", 'CP1252', 'Movie.srt'],
            'Spanish in Windows-1252' => ["Hola, ¿cómo estás?\nNo sé dónde está.\nEso fue hace mucho tiempo.\nTengo que irme a casa, señor.\n¿Me puedes ayudar? También, sí. Aquí está el niño.", 'CP1252', 'Movie.srt'],
            'Portuguese in Windows-1252' => ["Olá, tudo bem?\nNão sei onde ele está.\nIsso foi há muito tempo.\nPreciso ir para casa.\nVocê pode me ajudar? Então, também não.", 'CP1252', 'Movie.srt'],
            'Swedish in Windows-1252' => ["Hej, hur mår du?\nJag vet inte var han är.\nDet var länge sedan.\nJag måste gå hem.\nKan du hjälpa mig? Nä, inte än, för två år sedan.", 'CP1252', 'Movie.srt'],
            'Greek in Windows-1253 named in the file name' => ["Γεια σου, τι κάνεις;\nΔεν ξέρω πού είναι.\nΑυτό έγινε πριν πολύ καιρό.", 'CP1253', 'Movie.el.srt'],
            'Hebrew in Windows-1255 named in the file name' => ["שלום, מה שלומך?\nאני לא יודע איפה הוא.\nזה היה לפני הרבה זמן.", 'CP1255', 'Movie.he.forced.srt'],
            'Japanese in Shift_JIS named in the file name' => ["こんにちは、元気ですか？\n彼がどこにいるか分かりません。", 'SJIS', 'Movie.ja.srt'],
            'Thai in Windows-874 named in the file name' => ["สวัสดี คุณสบายดีไหม\nฉันไม่รู้ว่าเขาอยู่ที่ไหน", 'CP874', 'Movie.th.srt'],
        ];
    }

    #[DataProvider('savedTexts')]
    public function testASubtitleInALegacyCodePageReadsInItsOwnAlphabet(string $text, string $codePage, string $fileName): void
    {
        $bytes = (string) iconv('UTF-8', $codePage, $text);
        self::assertFalse(mb_check_encoding($bytes, 'UTF-8'));

        $read = LegacyEncoding::decode($bytes, $fileName);

        self::assertSame($text, $read->text);
        self::assertTrue($read->isSure);
    }

    #[DataProvider('savedTexts')]
    public function testTheNormalizerReadsTheSameText(string $text, string $codePage, string $fileName): void
    {
        $normalizer = new SubtitleTextNormalizer(FileTransferFactory::silentLogger());

        $normalized = $normalizer->normalizeWithReasons("1\r\n00:00:01,000 --> 00:00:02,000\r\n" . iconv('UTF-8', $codePage, $text) . "\r\n", $fileName);

        self::assertSame("1\n00:00:01,000 --> 00:00:02,000\n" . $text . "\n", $normalized->text);
        self::assertTrue($normalized->encodingIsSure);
    }

    /** @return iterable<string, array{string, string}> the language's dialogue, and the code page it used */
    public static function dialogueInItsCodePage(): iterable
    {
        $pages = [
            'CP1250' => ['pl', 'cs', 'sk', 'hu', 'hr', 'sl', 'bs', 'sr', 'ro', 'sq'],
            'CP1251' => ['ru', 'uk', 'be', 'bg', 'mk', 'sr-cyrl'],
            'KOI8-R' => ['ru'],
            'CP1252' => ['es', 'pt', 'gl', 'ca', 'fr', 'it', 'fi', 'sv', 'da', 'nb', 'nn', 'is', 'fo', 'de', 'lb', 'nl', 'af', 'eu', 'ga', 'br', 'et', 'ht'],
            'CP1254' => ['tr'],
            'CP1255' => ['he'],
            'CP1256' => ['ar', 'fa'],
            'CP1257' => ['lt', 'lv'],
        ];
        foreach ($pages as $page => $languages) {
            foreach ($languages as $language) {
                yield "$language in $page" => [__DIR__ . '/../../../Fixtures/LanguageDetection/Dialogue/' . $language . '.txt', $page];
            }
        }
    }

    /** Twenty lines name their code page by their own words, with no language in the file name. */
    #[DataProvider('dialogueInItsCodePage')]
    public function testTwentyLinesInALanguageNameTheirOwnCodePage(string $path, string $codePage): void
    {
        // Windows-1250 has no Romanian comma letters, and old files hold the cedilla ones in their place.
        $text = strtr((string) file_get_contents($path), ['ș' => 'ş', 'ț' => 'ţ', 'Ș' => 'Ş', 'Ț' => 'Ţ', "\u{200C}" => ' ', 'ی' => 'ي']);
        $bytes = iconv('UTF-8', $codePage, $text);
        self::assertIsString($bytes);

        $read = LegacyEncoding::decode($bytes, 'Movie.srt');

        self::assertSame($text, $read->text);
        self::assertTrue($read->isSure);
    }

    public function testAGreekSubtitleWithNoLanguageInItsNameIsAGuess(): void
    {
        $bytes = (string) iconv('UTF-8', 'CP1253', "Γεια σου, τι κάνεις;\nΔεν ξέρω πού είναι.\nΑυτό έγινε πριν πολύ καιρό.");

        self::assertFalse(LegacyEncoding::decode($bytes, 'Movie.srt')->isSure);
    }

    public function testValidUtf8BesideWindows1252BytesStaysAsItIs(): void
    {
        $read = LegacyEncoding::decode("Café, très bien.\n" . "Caf\xE9 cr\xE8me", 'Movie.srt');

        self::assertSame("Café, très bien.\nCafé crème", $read->text);
        self::assertSame(LegacyEncoding::WINDOWS_1252, $read->encoding);
        self::assertTrue($read->isSure);
    }

    public function testAnEnglishSubtitleWithCurlyQuotesIsWindows1252(): void
    {
        $read = LegacyEncoding::decode("I don\x92t know.\n\x93Hello,\x94 she said. \x85", 'Movie.en.srt');

        self::assertSame("I don’t know.\n“Hello,” she said. …", $read->text);
        self::assertTrue($read->isSure);
    }
}
