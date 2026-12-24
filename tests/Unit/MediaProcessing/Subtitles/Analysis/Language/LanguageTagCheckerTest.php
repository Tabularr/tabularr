<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Analysis\Language;

use App\Core\Utils\LanguageUtils;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageEvidence;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageTagChecker;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageTagVerdict;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageVocabulary;
use App\MediaProcessing\Subtitles\Analysis\Language\SubtitleTextStripper;
use App\MediaProcessing\Subtitles\Analysis\Language\TextLanguageDetector;
use App\MediaProcessing\Subtitles\Cues\Cue;
use App\MediaProcessing\Subtitles\Cues\CueList;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LanguageTagCheckerTest extends TestCase
{
    private const string SPANISH = __DIR__ . '/../../../../../Fixtures/LanguageDetection/La Casa del Puerto (2020).fr.srt';
    private const string ENGLISH = __DIR__ . '/../../../../../Fixtures/LanguageDetection/The Harbor House (2020).en.srt';

    private LanguageTagChecker $checker;

    protected function setUp(): void
    {
        $this->checker = new LanguageTagChecker(
            new TextLanguageDetector(new SubtitleTextStripper(), new LanguageVocabulary()),
            new LanguageUtils(),
        );
    }

    /** @return array<string, array{string, string, LanguageTagVerdict}> */
    public static function verdictProvider(): array
    {
        return [
            'Spanish tagged English' => [self::SPANISH, 'eng', LanguageTagVerdict::Mislabeled],
            'Spanish tagged with a two-letter code' => [self::SPANISH, 'en', LanguageTagVerdict::Mislabeled],
            'Spanish tagged Spanish' => [self::SPANISH, 'spa', LanguageTagVerdict::Matches],
            'Spanish tagged with a region' => [self::SPANISH, 'es-419', LanguageTagVerdict::Matches],
            'English tagged English' => [self::ENGLISH, 'eng', LanguageTagVerdict::Matches],
            'English tagged French' => [self::ENGLISH, 'fre', LanguageTagVerdict::Mislabeled],
            'English with no tag' => [self::ENGLISH, '', LanguageTagVerdict::Untagged],
            'English tagged und' => [self::ENGLISH, 'und', LanguageTagVerdict::Untagged],
            'English tagged with a language the detector cannot read' => [self::ENGLISH, 'zul', LanguageTagVerdict::Unchecked],
            'English tagged with a code that names no language' => [self::ENGLISH, 'mul', LanguageTagVerdict::Unchecked],
        ];
    }

    #[DataProvider('verdictProvider')]
    public function testTheVerdictComparesTheTagWithTheText(string $fixture, string $tag, LanguageTagVerdict $expected): void
    {
        $check = $this->checker->check(file_get_contents($fixture) ?: '', $tag);

        self::assertSame($expected, $check->verdict);
        self::assertSame($tag, $check->tag);
    }

    /**
     * A tag in a language the detector reads matches a text in that language, for every form of the
     * tag that names it, so a language that gets a word list does not make its right tags wrong.
     */
    public function testATagThatNamesTheLanguageOfItsTextIsNeverCalledWrong(): void
    {
        $languages = new LanguageUtils();
        $dialogues = __DIR__ . '/../../../../../Fixtures/LanguageDetection/Dialogue';
        foreach (glob($dialogues . '/*.txt') ?: [] as $path) {
            $code = explode('-', basename($path, '.txt'))[0];
            $tags = [$code, $languages->iso639Code($code) ?? $code, $languages->getNameFromIso2($code) ?? $code];
            foreach (in_array($code, ['nb', 'nn'], true) ? [...$tags, 'no', 'nor'] : $tags as $tag) {
                foreach ([1, 10] as $times) {
                    $verdict = $this->checker->check(str_repeat((string) file_get_contents($path), $times), $tag)->verdict;

                    self::assertContains($verdict, [LanguageTagVerdict::Matches, LanguageTagVerdict::Undetermined], "$tag on $path, $times times");
                }
            }
        }
    }

    /** Afrikaans read as Dutch before it had a list, so its right tag was called wrong. */
    public function testAfrikaansTaggedDutchIsMislabeled(): void
    {
        $text = (string) file_get_contents(__DIR__ . '/../../../../../Fixtures/LanguageDetection/Dialogue/af.txt');

        self::assertSame(LanguageTagVerdict::Matches, $this->checker->check($text, 'afr')->verdict);
        self::assertSame(LanguageTagVerdict::Mislabeled, $this->checker->check($text, 'dut')->verdict);
    }

    public function testShortTextIsUndeterminedWhateverTheTag(): void
    {
        foreach (['eng', 'fre', 'und'] as $tag) {
            $check = $this->checker->check("Hello there.\nHow are you?", $tag);

            self::assertSame(LanguageTagVerdict::Undetermined, $check->verdict, $tag);
            self::assertNotNull($check->detection, $tag);
        }
    }

    public function testAnUncheckedTagIsNotRead(): void
    {
        self::assertNull($this->checker->check(file_get_contents(self::ENGLISH) ?: '', 'zul')->detection);
    }

    public function testAFlaggedCheckCarriesTheDetection(): void
    {
        $check = $this->checker->check(file_get_contents(self::SPANISH) ?: '', 'eng');

        self::assertSame('ES', $check->detection?->language);
        self::assertTrue($check->verdict->isFlagged());
    }

    public function testUntaggedMeansBlankOrUnd(): void
    {
        self::assertTrue(LanguageTagChecker::isUntagged(''));
        self::assertTrue(LanguageTagChecker::isUntagged(' UND '));
        self::assertFalse(LanguageTagChecker::isUntagged('eng'));
        self::assertFalse(LanguageTagChecker::isUntagged('mul'));
    }

    /** A subtitle with no visible text has nothing that can disagree with its tag, so it is never judged. */
    public function testABlankSubtitleIsBlankWhateverItsTag(): void
    {
        $blank = new CueList([new Cue(1, 0, 3000, "\u{200B}", "\u{200B}", false, false, false)]);
        foreach (['eng', 'und', 'zul'] as $tag) {
            $check = $this->checker->checkCues($blank, $tag);
            self::assertSame(LanguageTagVerdict::Blank, $check->verdict, $tag);
            self::assertSame(LanguageEvidence::Blank, $check->detection?->evidence, 'The language detection ran on a blank subtitle.');
            self::assertFalse($check->verdict->isFlagged());
        }
        $spoken = new CueList([new Cue(1, 0, 3000, 'Hello there.', 'Hello there.', false, false, false)]);
        self::assertSame(LanguageTagVerdict::Undetermined, $this->checker->checkCues($spoken, 'eng')->verdict);
    }
}
