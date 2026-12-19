<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Facts;

use App\Config\Config;
use App\Core\Utils\DisplayUtils;
use App\Core\Utils\LanguageUtils;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageTagChecker;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageTagVerdict;
use App\MediaProcessing\Subtitles\Facts\SubtitleContentFacts;
use App\MediaProcessing\Subtitles\Facts\SubtitleContentFactsReader;
use App\MediaProcessing\Subtitles\Facts\SubtitleFactsRules;
use App\MediaProcessing\Subtitles\Facts\SubtitleFixChecks;
use App\MediaProcessing\Subtitles\Facts\SubtitleRowFacts;
use App\MediaProcessing\Subtitles\Facts\SubtitleTextLanguage;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\CueListLoaderFactory;
use Tests\Support\Subtitles\DialogueInLanguages;
use Tests\Support\Subtitles\FixPreviewFactory;
use Tests\Support\Subtitles\SubtitleCleanerFactory;
use Tests\Support\Subtitles\TextLanguageDetectorFactory;

/**
 * The New Subtitles page warns that a subtitle's text is not in the language of its tag exactly
 * when the task that checks subtitle languages lists it as mislabeled: the page keeps the
 * detection of the cues' text with the subtitle's facts and judges it against the tag when it draws
 * the row, and the task reads the same text and judges it at once, and both go through one
 * {@see LanguageTagChecker}.
 */
final class SubtitleTextLanguageTest extends TestCase
{
    private const string FIXTURES = __DIR__ . '/../../../../Fixtures/LanguageDetection/';

    /**
     * Every text with every tag form gets the same verdict on the page as in the task, which reads
     * the text from the cues at once rather than from kept facts.
     */
    public function testThePageJudgesEveryTextAndTagAsTheTaskDoes(): void
    {
        $checker = new LanguageTagChecker(TextLanguageDetectorFactory::real(), new LanguageUtils());
        $texts = [
            'english' => DialogueInLanguages::srt(DialogueInLanguages::ENGLISH),
            'french' => DialogueInLanguages::srt(DialogueInLanguages::FRENCH),
            'spanish' => DialogueInLanguages::srt(DialogueInLanguages::SPANISH),
            'spanish fixture' => (string) file_get_contents(self::FIXTURES . 'La Casa del Puerto (2020).fr.srt'),
            'english fixture' => (string) file_get_contents(self::FIXTURES . 'The Harbor House (2020).en.srt'),
            'half and half' => DialogueInLanguages::srt([...DialogueInLanguages::ENGLISH, ...DialogueInLanguages::FRENCH], 2),
            'too short' => "1\n00:00:01,000 --> 00:00:02,000\nOui.\n\n",
            'blank' => "1\n00:00:01,000 --> 00:00:02,000\n<i> </i>\n\n2\n00:00:03,000 --> 00:00:04,000\n\u{200B}\n\n",
        ];
        $tags = ['en', 'eng', 'EN', 'fr', 'fre', 'fra', 'es', 'spa', 'pt-BR', 'nb', 'no', 'und', '', 'xx', 'zz-Latn'];
        $seen = [];
        foreach ($texts as $name => $srt) {
            $facts = $this->reader()->read($srt, 'srt');
            $cues = CueListLoaderFactory::real()->fromText($srt, 'srt');
            self::assertTrue($cues->isSuccess(), $name);
            $detection = $facts->language;
            self::assertNotNull($detection, $name);
            foreach ($tags as $tag) {
                $task = $checker->checkCues($cues->getValue(), $tag)->verdict;
                $page = $checker->checkDetection($detection, $tag);
                self::assertSame($task, $page->verdict, $name . ' tagged "' . $tag . '"');
                $shown = SubtitleTextLanguage::of($page, static fn(string $t): string => $t, static fn(string $l): string => $l);
                self::assertSame($task === LanguageTagVerdict::Mislabeled, $shown->warns(), $name . ' tagged "' . $tag . '"');
                self::assertSame($task->isFlagged(), $shown->warns() || $shown->notes(), 'The page says something of every subtitle the task lists: ' . $name . ' tagged "' . $tag . '"');
                $seen[$task->value] = true;
            }
        }

        // The sample reaches every verdict, so the agreement above is not one verdict compared with itself.
        self::assertEqualsCanonicalizing(array_map(static fn(LanguageTagVerdict $v): string => $v->value, LanguageTagVerdict::cases()), array_keys($seen));
    }

    /**
     * A subtitle whose cues hold no visible text says Blank subtitle, muted in place of the green
     * check, and one with no cues at all says so in its timing fact alone.
     */
    public function testABlankSubtitleSaysSoOnce(): void
    {
        $labels = function (string $srt): array {
            $content = $this->reader()->read($srt, 'srt');
            $language = $content->language === null ? null : SubtitleTextLanguage::of(
                (new LanguageTagChecker(TextLanguageDetectorFactory::real(), new LanguageUtils()))->checkDetection($content->language, 'en'),
                static fn(string $t): string => 'English',
                static fn(string $l): string => $l,
            );

            return array_column(SubtitleRowFacts::describe($content, 12 * 30_000, 23.976, language: $language)->facts(), 'label');
        };

        self::assertContains('Blank subtitle', $labels("1\n00:00:01,000 --> 00:00:02,000\n<i> </i>\n\n"));
        $empty = $labels('');
        self::assertContains('No cues', $empty);
        self::assertNotContains('Blank subtitle', $empty);
    }

    /** A mislabeled subtitle's row says what its text reads as, as a warning with its whole sentence. */
    public function testAMislabeledSubtitleWarnsWithTheLanguageItReadsAs(): void
    {
        $facts = SubtitleRowFacts::describe(
            $this->reader()->read(DialogueInLanguages::srt(DialogueInLanguages::FRENCH), 'srt'),
            12 * 30_000,
            23.976,
            language: $this->judged(DialogueInLanguages::FRENCH, 'en'),
        );

        $language = array_values(array_filter($facts->facts(), static fn(array $fact): bool => $fact['kind'] === SubtitleRowFacts::LANGUAGE_KIND));
        self::assertCount(1, $language);
        self::assertSame('Reads as French', $language[0]['label']);
        self::assertSame('This subtitle is tagged English, but its text reads as French.', $language[0]['sentence']);
        self::assertTrue($language[0]['warns']);
    }

    /**
     * A subtitle with no language tag whose text reads clearly as one language, which the task lists
     * as having no language tag, has a note on its row that says it has no tag and names the
     * language, in the color of a note, because a missing tag asks for no look as a wrong one does.
     * Its label is not the "Reads as French" of a subtitle tagged with another language, so the row
     * never looks like one that Reads as Another Language holds.
     */
    public function testAnUntaggedSubtitleNotesTheLanguageItReadsAs(): void
    {
        foreach (['', 'und'] as $tag) {
            $facts = SubtitleRowFacts::describe(
                $this->reader()->read(DialogueInLanguages::srt(DialogueInLanguages::FRENCH), 'srt'),
                12 * 30_000,
                23.976,
                language: $this->judged(DialogueInLanguages::FRENCH, $tag),
            );

            $language = array_values(array_filter($facts->facts(), static fn(array $fact): bool => $fact['kind'] === SubtitleRowFacts::LANGUAGE_KIND));
            self::assertCount(1, $language, 'tagged "' . $tag . '"');
            self::assertSame('French, no tag', $language[0]['label']);
            self::assertSame('This subtitle has no language tag, and its text reads as French.', $language[0]['sentence']);
            self::assertFalse($language[0]['warns']);
            self::assertTrue($language[0]['notes']);
        }
    }

    /**
     * A text in the language of its tag, one too short to tell, with a tag or without one, and one
     * whose tag names a language the detector cannot read say nothing about language, as the task
     * lists none of them.
     */
    public function testOnlyAFlaggedSubtitleSaysAnythingAboutLanguage(): void
    {
        foreach ([[DialogueInLanguages::ENGLISH, 'en'], [['Oui.'], 'en'], [['Oui.'], ''], [DialogueInLanguages::FRENCH, 'xx']] as [$lines, $tag]) {
            $facts = SubtitleRowFacts::describe(new SubtitleContentFacts(12, 0, 360_000, 0, '', ''), 360_000, 23.976, language: $this->judged($lines, $tag));

            self::assertSame([], array_filter($facts->facts(), static fn(array $fact): bool => $fact['kind'] === SubtitleRowFacts::LANGUAGE_KIND), 'tagged "' . $tag . '"');
        }
    }

    /** @param list<string> $lines */
    private function judged(array $lines, string $tag): SubtitleTextLanguage
    {
        $detection = $this->reader()->read(DialogueInLanguages::srt($lines), 'srt')->language;
        self::assertNotNull($detection);
        $languages = new LanguageUtils();
        $name = static fn(string $iso2): string => $languages->getNameFromIso2($iso2) ?? $iso2;

        return SubtitleTextLanguage::of(
            (new LanguageTagChecker(TextLanguageDetectorFactory::real(), $languages))->checkDetection($detection, $tag),
            static fn(string $t): string => ($iso2 = $languages->normalizeToIso2($t)) !== null ? $name($iso2) : $t,
            $name,
        );
    }

    private function reader(): SubtitleContentFactsReader
    {
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn(dirname(__DIR__, 5));
        [$preview] = SubtitleCleanerFactory::pipeline($config, self::createStub(DisplayUtils::class));

        return new SubtitleContentFactsReader(CueListLoaderFactory::real(), $preview, TextLanguageDetectorFactory::real(), new SubtitleFixChecks((new FixPreviewFactory($config, self::createStub(DisplayUtils::class)))->preview), new SubtitleFactsRules($config));
    }

    /**
     * A language whose name leaves the label of an untagged subtitle past the limits of an alert
     * label, such as one of two words, reads No language tag, and a mislabeled one Wrong language,
     * and the sentence names the language.
     */
    public function testALongLanguageNameFallsBackToTheKindOfTheAlert(): void
    {
        self::assertSame('Azerbaijani, no tag', (new SubtitleTextLanguage(LanguageTagVerdict::Untagged, '', 'Azerbaijani'))->label());
        self::assertSame('No language tag', (new SubtitleTextLanguage(LanguageTagVerdict::Untagged, '', 'Luxembourgish'))->label());
        self::assertSame('No language tag', (new SubtitleTextLanguage(LanguageTagVerdict::Untagged, '', 'Scottish Gaelic'))->label());
        self::assertSame('Reads as Romanian', (new SubtitleTextLanguage(LanguageTagVerdict::Mislabeled, 'English', 'Romanian'))->label());
        self::assertSame('Wrong language', (new SubtitleTextLanguage(LanguageTagVerdict::Mislabeled, 'English', 'Scottish Gaelic'))->label());
    }
}
