<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Fixing;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Utils\DisplayUtils;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\FixPreviewFactory;

/**
 * The fix turns a lone `l` before an apostrophe into `I` and capitalizes a lone `i` only in
 * English text. French and Italian write both as words, so `l'homme` and `i ragazzi` stay as
 * written. A subtitle too short for its text to tell its language goes by its name, as an
 * extracted track's name carries its language tag, and one whose name claims no language gets
 * no repair of a language.
 */
#[AllowMockObjectsWithoutExpectations]
final class EnglishOcrRepairsTest extends TestCase
{
    /** @return iterable<string, array{string, string, string}> */
    public static function lines(): iterable
    {
        yield 'French keeps l\'' => ['Show - S01E01.fr.srt', "C'est l'homme. L'heure est venue.", "C'est l'homme. L'heure est venue."];
        yield 'French keeps il l\'a' => ['Show - S01E01.fr.srt', "Il l'a dit.", "Il l'a dit."];
        yield 'Italian keeps l\'' => ['Show - S01E01.it.srt', "Dov'è l'uscita?", "Dov'è l'uscita?"];
        yield 'Italian keeps a lone i' => ['Show - S01E01.it.srt', 'Dove sono i ragazzi?', 'Dove sono i ragazzi?'];
        yield 'an extracted French track keeps l\'' => ['Show - S01E01_track3_[fre].srt', "C'est l'homme.", "C'est l'homme."];
        yield 'English repairs l\'m' => ['Show - S01E01.en.srt', "Wait, l'm coming.", "Wait, I'm coming."];
        yield 'English capitalizes a lone i' => ['Show - S01E01.en.srt', 'Then i saw it.', 'Then I saw it.'];
        yield 'a short subtitle with no language keeps l\'m' => ['Show - S01E01.srt', "Wait, l'm coming.", "Wait, l'm coming."];
        yield 'a short subtitle with no language keeps a lone i' => ['Show - S01E01.srt', 'Then i saw it.', 'Then i saw it.'];
    }

    #[DataProvider('lines')]
    public function testTheRepairFollowsTheSubtitlesLanguage(string $name, string $line, string $expected): void
    {
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn(dirname(__DIR__, 5));
        $config->method('runOptions')->willReturn(new RunOptions([]));
        $preview = (new FixPreviewFactory($config, self::createStub(DisplayUtils::class)))->preview;
        $text = "1\n00:00:01,000 --> 00:00:04,000\n" . $line . "\n\n2\n00:00:10,000 --> 00:00:13,000\nOk.\n";

        $result = $preview->fromText($text, $name, ['clean_first' => false]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertStringContainsString("\n" . $expected . "\n", $result->getValue()['afterText']);
    }

    /**
     * A subtitle whose name claims no language gets the English repairs only when its text reads
     * as English, so a Polish or an Italian subtitle named `Movie.srt` keeps every "i" that is a
     * word.
     *
     * @return iterable<string, array{list<string>, string, string}>
     */
    public static function namelessTexts(): iterable
    {
        yield 'Polish keeps a lone i' => [self::POLISH, 'Ty i ja pójdziemy razem do domu.', 'Ty i ja pójdziemy razem do domu.'];
        yield 'Italian keeps a lone i' => [self::ITALIAN, 'Dove sono i ragazzi adesso?', 'Dove sono i ragazzi adesso?'];
        yield 'English capitalizes a lone i' => [self::ENGLISH, 'Then i saw it with my own eyes.', 'Then I saw it with my own eyes.'];
        yield 'English repairs l\'m' => [self::ENGLISH, "Wait, l'm coming with you.", "Wait, I'm coming with you."];
    }

    /** @param list<string> $dialogue */
    #[DataProvider('namelessTexts')]
    public function testANamelessSubtitleGetsTheEnglishRepairsOnlyWhenItsTextReadsAsEnglish(array $dialogue, string $line, string $expected): void
    {
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn(dirname(__DIR__, 5));
        $config->method('runOptions')->willReturn(new RunOptions([]));
        $preview = (new FixPreviewFactory($config, self::createStub(DisplayUtils::class)))->preview;
        $text = "1\n00:00:01,000 --> 00:00:04,000\n" . $line . "\n\n";
        foreach ($dialogue as $i => $row) {
            $second = 10 + 5 * $i;
            $text .= ($i + 2) . "\n00:00:" . $second . ",000 --> 00:00:" . ($second + 3) . ",000\n" . $row . "\n\n";
        }

        $result = $preview->fromText($text, 'Movie.srt', ['clean_first' => false]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertStringContainsString("\n" . $expected . "\n", $result->getValue()['afterText']);
    }

    /** Polish dialogue written for this test, long enough for the detector to name the language. */
    private const array POLISH = [
        'Nie wiem, co mam teraz zrobić.', 'Czy możesz mi pomóc z tym wszystkim?', 'To jest bardzo ważne dla nas.',
        'Gdzie jest twój brat i siostra?', 'Musimy iść, zanim będzie za późno.', 'On nigdy nie mówił mi prawdy.',
        'Dlaczego tak bardzo się boisz?', 'Jutro rano pojedziemy do miasta.', 'Wszystko będzie dobrze, obiecuję.',
        'Nie chcę o tym więcej rozmawiać.', 'Ona była tutaj wczoraj wieczorem.', 'Proszę, powiedz mi, co się stało.',
    ];

    /** Italian dialogue written for this test, long enough for the detector to name the language. */
    private const array ITALIAN = [
        'Non so cosa devo fare adesso.', 'Puoi aiutarmi con tutto questo?', 'Questo è molto importante per noi.',
        'Dove sono tuo fratello e tua sorella?', 'Dobbiamo andare prima che sia tardi.', 'Lui non mi ha mai detto la verità.',
        'Perché hai così tanta paura?', 'Domani mattina andiamo in città.', 'Andrà tutto bene, te lo prometto.',
        'Non voglio più parlarne.', 'Lei era qui ieri sera.', 'Per favore, dimmi cosa è successo.',
    ];

    /** English dialogue written for this test, long enough for the detector to name the language. */
    private const array ENGLISH = [
        'I do not know what to do now.', 'Can you help me with all of this?', 'This is very important to us.',
        'Where are your brother and your sister?', 'We have to go before it is too late.', 'He never told me the truth.',
        'Why are you so afraid of them?', 'Tomorrow morning we will drive to the city.', 'Everything will be fine, I promise.',
        'I do not want to talk about it anymore.', 'She was here last night with him.', 'Please tell me what happened there.',
    ];
}
