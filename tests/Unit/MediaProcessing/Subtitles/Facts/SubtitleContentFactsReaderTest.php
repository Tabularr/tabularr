<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Facts;

use App\Config\Config;
use App\Core\Utils\DisplayUtils;
use App\Core\Utils\NameMark;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageEvidence;
use App\MediaProcessing\Subtitles\Facts\SubtitleContentCheck;
use App\MediaProcessing\Subtitles\Facts\SubtitleContentFactsReader;
use App\MediaProcessing\Subtitles\Facts\SubtitleContentFinding;
use App\MediaProcessing\Subtitles\Facts\SubtitleFactsRules;
use App\MediaProcessing\Subtitles\Facts\SubtitleFixChecks;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\CueListLoaderFactory;
use Tests\Support\Subtitles\DialogueInLanguages;
use Tests\Support\Subtitles\FixPreviewFactory;
use Tests\Support\Subtitles\SubtitleCleanerFactory;
use Tests\Support\Subtitles\TextLanguageDetectorFactory;

final class SubtitleContentFactsReaderTest extends TestCase
{
    private const string SRT = "1\n00:00:10,000 --> 00:00:11,000\nwww.opensubtitles.org\n\n"
        . "2\n00:00:30,000 --> 00:00:31,000\nSubtitles by explosiveskull\n\n"
        . "3\n00:05:00,000 --> 00:05:02,500\nA normal dialogue line.\n\n"
        . "4\n00:41:58,000 --> 00:42:01,250\nThe last thing anyone says.\n\n";

    private const string ASS = "[Script Info]\nTitle: Fixture\n\n[Events]\n"
        . "Format: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n"
        . "Dialogue: 0,0:00:10.00,0:00:11.00,Default,,0,0,0,,www.opensubtitles.org\n"
        . "Dialogue: 0,0:00:50.00,0:00:51.00,Default,,0,0,0,,A normal dialogue line.\n";

    /** A SubStation Alpha file as SSA writes it: version 4 styles and a Marked field in place of Layer. */
    private const string SSA = "[Script Info]\nTitle: Fixture\nScriptType: v4.00\n\n[V4 Styles]\n"
        . "Format: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, TertiaryColour, BackColour, Bold, Italic, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, AlphaLevel, Encoding\n"
        . "Style: Default,Arial,20,16777215,65535,65535,0,0,0,1,2,0,2,10,10,10,0,1\n\n[Events]\n"
        . "Format: Marked, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n"
        . "Dialogue: Marked=0,0:00:10.00,0:00:11.00,Default,,0000,0000,0000,,www.opensubtitles.org\n"
        . "Dialogue: Marked=0,0:00:50.00,0:00:51.00,Default,,0000,0000,0000,,A normal dialogue line.\n";

    private function reader(?string $appDir = null): SubtitleContentFactsReader
    {
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn($appDir ?? dirname(__DIR__, 5));
        [$preview] = SubtitleCleanerFactory::pipeline($config, self::createStub(DisplayUtils::class));

        return new SubtitleContentFactsReader(CueListLoaderFactory::real(), $preview, TextLanguageDetectorFactory::real(), new SubtitleFixChecks((new FixPreviewFactory($config, self::createStub(DisplayUtils::class)))->preview), new SubtitleFactsRules($config));
    }

    public function testAnSrtGivesItsCueExtentsAndTheCleanersCount(): void
    {
        $facts = $this->reader()->read(self::SRT, 'srt');

        self::assertSame(4, $facts->cueCount);
        self::assertSame(10_000, $facts->firstStartMs);
        self::assertSame(42 * 60_000 + 1_250, $facts->lastEndMs);
        self::assertSame(2, $facts->cleanRemovals);
        self::assertSame('The cleaner would remove 2 cues as advertisements, such as "www.opensubtitles.org". Clean in Edit Subtitles removes them.', $facts->cleanSentence());
        self::assertTrue($facts->cleanerWouldRemove());
        self::assertSame('', $facts->unreadable);
    }

    /**
     * A credit of the people or the company that made the subtitle is no advertisement, and a
     * subtitle from a disc or a streaming service holds one, so Ads found leaves it out, as the Fix
     * tasks keep it, and the cleaner's sentence names it, because Clean removes it.
     */
    public function testACreditIsLeftOutOfAdsFoundAndNamedInTheSentence(): void
    {
        $srt = "1
00:00:30,000 --> 00:00:31,000
Subtitling: Example Media Group

"
            . "2
00:05:00,000 --> 00:05:02,500
A normal dialogue line.

";

        $facts = $this->reader()->read($srt, 'srt');

        self::assertSame(0, $facts->cleanRemovals);
        self::assertFalse($facts->cleanerWouldRemove());
        self::assertNull($facts->finding(SubtitleContentCheck::Ads));
        self::assertSame(1, $facts->finding(SubtitleContentCheck::Credits)?->count);
        self::assertSame([], $facts->fixFindings());
        self::assertSame(
            NameMark::fromStars('The cleaner found no advertisements. The subtitle credits the people or the company that made it in 1 cue, such as "Subtitling: Example Media Group", which Clean in Edit Subtitles removes and Fix keeps unless *Remove Subtitle Credits* is on.'),
            $facts->cleanSentence(),
        );
    }

    /** Beside an advertisement, the credit is counted apart, after the advertisements' sentence. */
    public function testACreditBesideAnAdvertisementIsCountedApart(): void
    {
        $srt = self::SRT . "5
00:43:00,000 --> 00:43:02,000
Subtitling: Example Media Group

";

        $facts = $this->reader()->read($srt, 'srt');

        self::assertSame(2, $facts->cleanRemovals);
        self::assertSame(
            'The cleaner would remove 2 cues as advertisements, such as "www.opensubtitles.org". Clean in Edit Subtitles removes them. '
            . NameMark::fromStars('The subtitle credits the people or the company that made it in 1 cue, such as "Subtitling: Example Media Group", which Clean in Edit Subtitles removes and Fix keeps unless *Remove Subtitle Credits* is on.'),
            $facts->cleanSentence(),
        );
        // The strip of Edit Subtitles says the same without naming the dialog the person is in.
        self::assertSame(
            'The cleaner would remove 2 cues as advertisements, such as "www.opensubtitles.org". Clean removes them. '
            . NameMark::fromStars('The subtitle credits the people or the company that made it in 1 cue, such as "Subtitling: Example Media Group", which Clean removes and Fix keeps unless *Remove Subtitle Credits* is on.'),
            $facts->cleanSentence(inEditSubtitles: true),
        );
    }

    /**
     * A cue that the cleaner's text corrections change, a cue that Repair Text Errors repairs,
     * and a cue that both change are three text errors, because a cue both change counts once.
     */
    public function testTheCleanersCorrectionsAndTheFixersRepairsAreTextErrorsCountedOncePerCue(): void
    {
        $srt = "1\n00:00:10,000 --> 00:00:11,000\nCaf\u{0393}\u{00A9} au lait\n\n"
            . "2\n00:00:20,000 --> 00:00:21,000\nTom &amp; Jerry\n\n"
            . "3\n00:00:30,000 --> 00:00:31,000\n\u{00E2}\u{2122}\u{00AA} Sing along \u{00E2}\u{2122}\u{00AA}\n\n"
            . "4\n00:00:40,000 --> 00:00:41,000\nA normal dialogue line.\n\n";

        $findings = array_values(array_filter(
            $this->reader()->read($srt, 'srt')->findings,
            static fn(SubtitleContentFinding $finding): bool => $finding->check === SubtitleContentCheck::TextErrors,
        ));

        self::assertCount(1, $findings);
        self::assertSame(3, $findings[0]->count);
    }

    /** The reader takes the format alone, written as a file's extension in any case and with or without its dot. */
    /**
     * The tooltip of Long lines shows one cue as its example. A long advertisement is a cue that
     * Ads found already names and that Clean removes, so the example is the first long cue the
     * cleaner keeps, and the count still holds every cue with a long line.
     */
    public function testTheExampleOfLongLinesIsACueTheCleanerKeeps(): void
    {
        $ad = 'Subtitles downloaded from www.opensubtitles.org, support us and become a VIP member to remove all ads from the site today.';
        $long = 'This single line of dialogue runs on far past any length that a subtitle line should ever have on a screen.';
        $srt = "1\n00:00:01,000 --> 00:00:04,000\n" . $ad . "\n\n"
            . "2\n00:00:10,000 --> 00:00:13,000\nWhere were you last night?\n\n"
            . "3\n00:00:20,000 --> 00:00:23,000\n" . $long . "\n\n";

        $facts = $this->reader()->read($srt, 'srt');

        self::assertSame(1, $facts->cleanRemovals, 'The cleaner removes the advertisement.');
        $longLines = $facts->finding(SubtitleContentCheck::LongLines);
        self::assertNotNull($longLines);
        self::assertSame(2, $longLines->count);
        self::assertSame(SubtitleContentFinding::of(SubtitleContentCheck::LongLines, 2, $long)->example, $longLines->example);
    }

    /** When every cue with a long line is one the cleaner removes, the example is still one of them. */
    public function testTheExampleIsARemovedCueWhenNoKeptCueHasALongLine(): void
    {
        $ad = 'Subtitles downloaded from www.opensubtitles.org, support us and become a VIP member to remove all ads from the site today.';
        $srt = "1\n00:00:01,000 --> 00:00:04,000\n" . $ad . "\n\n2\n00:00:10,000 --> 00:00:13,000\nWhere were you last night?\n\n";

        $longLines = $this->reader()->read($srt, 'srt')->finding(SubtitleContentCheck::LongLines);

        self::assertNotNull($longLines);
        self::assertSame(1, $longLines->count);
        self::assertStringStartsWith('Subtitles downloaded', $longLines->example);
    }

    /**
     * The fixer repairs letters that a scan of English text misread, such as a lone lowercase i,
     * and the Fix tasks run those repairs only on a subtitle whose name claims English or no
     * language. The facts belong to the bytes and know no name, so the check goes by the language
     * the text reads as: Italian writes "i" as a word of its own, and a correct Italian subtitle
     * has no text error.
     */
    public function testACorrectSubtitleInAnotherLanguageHasNoTextError(): void
    {
        $italian = [
            'Dove sono i ragazzi stasera?',
            'Hanno preso i libri e sono andati via.',
            'Non capisco perché i treni siano sempre in ritardo.',
            'Domani porteremo i bambini al mare con noi.',
            'Mi piacciono i film che finiscono bene.',
            'Abbiamo visto i tuoi amici al mercato questa mattina.',
            'Perché non mi hai detto che eri già tornato a casa?',
            'Questa è la strada più lunga che abbia mai visto.',
            'Non voglio parlare di quello che è successo ieri sera.',
            'Andiamo a mangiare qualcosa prima che chiudano tutto.',
            'Sono sicuro che i nostri vicini lo sanno già.',
            'Ti ho detto mille volte di non toccare i miei attrezzi.',
        ];

        $facts = $this->reader()->read(DialogueInLanguages::srt($italian), 'srt');

        self::assertNotNull($facts->language);
        self::assertSame('IT', $facts->language->language);
        self::assertTrue($facts->language->isReliable());
        self::assertNull($facts->finding(SubtitleContentCheck::TextErrors));
    }

    /**
     * Croatian and Serbian read so alike that the detector names one of them without being sure
     * of it, so Fix goes by the language the file's name claims, and in a file whose name claims
     * Croatian, which has no list of repairs, or claims no language, the Croatian word "i" is no
     * text error.
     */
    public function testATextTheDetectorNamesWithoutBeingSureIsNotReadAsEnglish(): void
    {
        $croatian = [
            'Ja i ti smo ovdje danas.',
            'On i ona su bili tamo.',
            'Što je to bilo sinoć?',
            'Ne znam i ne mogu reći.',
            'Dobro je i sada idemo.',
            'Gdje si bio i što si radio?',
            'Nisam ništa vidio i čuo.',
            'Hvala ti i vidimo se sutra.',
        ];

        $facts = $this->reader()->read(DialogueInLanguages::srt($croatian), 'srt');

        self::assertNotNull($facts->language);
        self::assertSame('HR', $facts->language->language);
        self::assertFalse($facts->language->isReliable());
        self::assertNull($facts->forName('')->finding(SubtitleContentCheck::TextErrors));
    }

    /** English text keeps the repairs of misread letters, so a lone lowercase l that stands for I is a text error. */
    public function testEnglishTextKeepsTheRepairsOfMisreadLetters(): void
    {
        $facts = $this->reader()->read(DialogueInLanguages::srt([...DialogueInLanguages::ENGLISH, 'l believe you were there that night.']), 'srt');

        self::assertSame('EN', $facts->language?->language);
        self::assertNotNull($facts->finding(SubtitleContentCheck::TextErrors));
    }

    /**
     * A text of a few words cannot say its language, as "Wait, l'm coming." reads as Catalan by
     * chance, so Fix Subtitle Files repairs it by the language its file's name claims. The facts
     * keep the text errors for each name: a file whose name claims English has l'm as a text
     * error, and one whose name claims French, Italian, or no language has none.
     */
    public function testATextTooShortToNameALanguageCountsTheRepairsItsNameGets(): void
    {
        $facts = $this->reader()->read("1\n00:00:01,000 --> 00:00:04,000\nWait, l'm coming.\n\n2\n00:00:10,000 --> 00:00:13,000\nOk.\n\n", 'srt');

        self::assertNotNull($facts->language);
        self::assertFalse($facts->language->isReliable());
        self::assertSame(1, $facts->forName('eng')->finding(SubtitleContentCheck::TextErrors)?->count);
        self::assertNull($facts->forName('fra')->finding(SubtitleContentCheck::TextErrors));
        self::assertNull($facts->forName('')->finding(SubtitleContentCheck::TextErrors));
    }

    /**
     * A subtitle with no visible text gets no repairs of a language under any name, so its checks
     * run once, and the cleaner's sentence that it is empty is logged once, not once for each name.
     */
    public function testASubtitleWithNoVisibleTextIsCheckedOnce(): void
    {
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn(dirname(__DIR__, 5));
        [$preview] = SubtitleCleanerFactory::pipeline($config, self::createStub(DisplayUtils::class));
        $checks = new class ((new FixPreviewFactory($config, self::createStub(DisplayUtils::class)))->preview) extends SubtitleFixChecks {
            public int $calls = 0;

            public function findings(string $text, string $extension, array $corrected = [], array $removed = [], ?string $language = null): array
            {
                $this->calls++;

                return parent::findings($text, $extension, $corrected, $removed, $language);
            }
        };
        $reader = new SubtitleContentFactsReader(CueListLoaderFactory::real(), $preview, TextLanguageDetectorFactory::real(), $checks, new SubtitleFactsRules($config));

        $facts = $reader->read("1\n00:00:01,000 --> 00:00:02,000\n<i></i>\n\n2\n00:00:03,000 --> 00:00:04,000\n{\\an8}\n\n", 'srt');

        self::assertSame(LanguageEvidence::Blank, $facts->language?->evidence);
        self::assertSame(1, $checks->calls);
    }

    /**
     * A text the detector reads surely is repaired by its own language whatever its name claims,
     * so its findings hold for every name, and the English text errors count in a file whose name
     * claims French or no language too.
     */
    public function testATextReadSurelyCountsTheSameForEveryName(): void
    {
        $facts = $this->reader()->read(DialogueInLanguages::srt([...DialogueInLanguages::ENGLISH, 'l believe you were there that night.']), 'srt');

        self::assertTrue($facts->language?->isReliable());
        $english = $facts->forName('eng')->finding(SubtitleContentCheck::TextErrors);
        self::assertNotNull($english);
        foreach (['fra', ''] as $name) {
            self::assertEquals($english, $facts->forName($name)->finding(SubtitleContentCheck::TextErrors), 'For the name ' . $name . '.');
        }
    }

    /**
     * A finding that is the same for every name is kept once, for every name, so a short subtitle
     * whose long line no language changes keeps one finding of long lines.
     */
    public function testAFindingTheSameForEveryNameIsKeptOnce(): void
    {
        $long = str_repeat('word ', 30);
        $facts = $this->reader()->read("1\n00:00:01,000 --> 00:00:04,000\n" . $long . "\n\n", 'srt');

        self::assertFalse($facts->language?->isReliable());
        $longLines = array_values(array_filter($facts->findings, static fn(SubtitleContentFinding $finding): bool => $finding->check === SubtitleContentCheck::LongLines));
        self::assertCount(1, $longLines);
        self::assertNull($longLines[0]->nameLanguage);
    }

    public function testTheFormatIsReadFromAnExtensionInAnyCase(): void
    {
        self::assertSame(2, $this->reader()->read(self::SRT, '.SRT')->cleanRemovals);
    }

    public function testAnAssIsCleanedAsAss(): void
    {
        $facts = $this->reader()->read(self::ASS, 'ass');

        self::assertSame(2, $facts->cueCount);
        self::assertSame(1, $facts->cleanRemovals);
        self::assertSame('The cleaner would remove 1 cue as an advertisement, such as "www.opensubtitles.org". Clean in Edit Subtitles removes it.', $facts->cleanSentence());
    }

    /**
     * The count follows SubtitleFormat::canClean(), which Clean in Edit Subtitles and Clean Subtitle
     * Files ask too, and the cleaner reads an SSA by the ASS rules, so an SSA row counts what Clean
     * removes from it.
     */
    public function testAnSsaIsCountedAsTheCleanerReadsIt(): void
    {
        $facts = $this->reader()->read(self::SSA, 'ssa');

        self::assertSame(2, $facts->cueCount);
        self::assertSame(1, $facts->cleanRemovals);
        self::assertSame('The cleaner would remove 1 cue as an advertisement, such as "www.opensubtitles.org". Clean in Edit Subtitles removes it.', $facts->cleanSentence());
    }

    public function testACleanSubtitleSaysNoCues(): void
    {
        $facts = $this->reader()->read("1\n00:00:01,000 --> 00:00:02,000\nHello there.\n\n", 'srt');

        self::assertSame(0, $facts->cleanRemovals);
        self::assertSame('The cleaner would remove no cues.', $facts->cleanSentence());
        self::assertFalse($facts->cleanerWouldRemove());
    }

    public function testAWebVttHasCuesButNoCleanCount(): void
    {
        $facts = $this->reader()->read("WEBVTT\n\n00:00:01.000 --> 00:00:02.000\nHello there.\n\n", 'vtt');

        self::assertSame(1, $facts->cueCount);
        self::assertNull($facts->cleanRemovals);
        self::assertSame('The cleaner works on SRT, ASS, and SSA subtitles, so it was not run on this WebVTT subtitle.', $facts->cleanSentence());
    }

    public function testAPictureSubtitleSaysWhyItsCuesCannotBeRead(): void
    {
        $facts = $this->reader()->read("\x50\x47\x00\x00", 'sup');

        self::assertSame(0, $facts->cueCount);
        self::assertSame('Tabularr reads the cues of SRT, ASS, SSA, and WebVTT subtitles, and this subtitle is a .sup file.', $facts->unreadable);
        self::assertNull($facts->cleanRemovals);
    }

    public function testAnEmptySubtitleHasNoCues(): void
    {
        $facts = $this->reader()->read('', 'srt');

        self::assertSame(0, $facts->cueCount);
        self::assertNull($facts->firstStartMs);
        self::assertSame('', $facts->unreadable);
    }

    /** A cue past the 128 KB the edge hash reads whole still counts, because the reader takes the whole text. */
    public function testALongSubtitleIsReadToItsLastCue(): void
    {
        $text = '';
        for ($i = 1; $i <= 3000; $i++) {
            $start = $i * 1_000;
            $text .= $i . "\n" . self::stamp($start) . ' --> ' . self::stamp($start + 800) . "\nCue number " . $i . " says something long enough to fill the file.\n\n";
        }
        self::assertGreaterThan(128 * 1024, strlen($text));

        $facts = $this->reader()->read($text, 'srt');

        self::assertSame(3000, $facts->cueCount);
        self::assertSame(3_000_800, $facts->lastEndMs);
    }

    /** The rules key changes with the shipped patterns, so an update with other patterns reads every subtitle again. */
    public function testTheRulesKeyFollowsTheShippedPatterns(): void
    {
        $key = $this->reader()->rulesKey();

        self::assertStringStartsWith(SubtitleFactsRules::VERSION . ':', $key);
        self::assertSame($key, $this->reader()->rulesKey());
        self::assertSame(SubtitleFactsRules::VERSION . ':none', $this->reader(sys_get_temp_dir() . '/no-such-app-' . bin2hex(random_bytes(4)))->rulesKey());
    }

    /**
     * The facts keep the language the cues' text reads as, from the same text and detector the
     * task that checks subtitle languages reads, so the page can compare it with the tag later.
     */
    public function testTheFactsKeepTheLanguageTheTextReadsAs(): void
    {
        $french = $this->reader()->read(DialogueInLanguages::srt(DialogueInLanguages::FRENCH), 'srt')->language;
        $english = $this->reader()->read(DialogueInLanguages::srt(DialogueInLanguages::ENGLISH), 'srt')->language;

        self::assertNotNull($french);
        self::assertSame('FR', $french->language);
        self::assertTrue($french->isReliable());
        self::assertNotNull($english);
        self::assertSame('EN', $english->language);
        self::assertTrue($english->isReliable());
    }

    /** A few words are too little to tell a language, so the facts keep an answer that is not sure. */
    public function testAShortSubtitleKeepsAnAnswerThatIsNotSure(): void
    {
        $language = $this->reader()->read("1\n00:00:01,000 --> 00:00:02,000\nHello there.\n\n", 'srt')->language;

        self::assertNotNull($language);
        self::assertFalse($language->isReliable());
    }

    /** An image subtitle has no text, so its facts keep no language. */
    public function testAPictureSubtitleKeepsNoLanguage(): void
    {
        self::assertNull($this->reader()->read("\x50\x47\x00\x00", 'sup')->language);
    }

    private static function stamp(int $ms): string
    {
        return sprintf('%02d:%02d:%02d,%03d', intdiv($ms, 3_600_000), intdiv($ms, 60_000) % 60, intdiv($ms, 1000) % 60, $ms % 1000);
    }
}
