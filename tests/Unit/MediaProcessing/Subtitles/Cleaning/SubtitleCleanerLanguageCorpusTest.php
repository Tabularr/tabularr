<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Cleaning;

use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaningOptions;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleRegexProfile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SubcleanerScoring;
use Tests\Support\Subtitles\SubtitleCleanerCorpus;
use Tests\Support\Subtitles\SubtitleCleanerStressCorpus;

require_once __DIR__ . '/../../../../../tools/subcleaner-scoring.php';

/**
 * Checks the shipped profile against labeled subtitle dialogue and advertisements.
 *
 * The corpus is synthetic, so these assertions cover its known collisions rather than
 * measuring an error rate in a real library. The scorer runs the production cleaner.
 */
final class SubtitleCleanerLanguageCorpusTest extends TestCase
{
    private SubcleanerScoring $scoring;

    protected function setUp(): void
    {
        $this->scoring = SubcleanerScoring::fromProfile(
            dirname(__DIR__, 5) . '/' . SubtitleRegexProfile::SHIPPED,
        );

        self::assertGreaterThan(0, $this->scoring->patternCounts()['PURGE_REGEX']);
    }

    #[DataProvider('dialogueCases')]
    public function testDialogueSurvives(string $language, string $text): void
    {
        $line = $this->scoring->judge(
            [['text' => $text, 'start' => 10.0, 'end' => 12.0]],
            'srt',
            new SubtitleCleaningOptions(languages: []),
        )[0];

        self::assertNotSame('DELETE', $line['verdict'], $language . ': ' . $text);
        self::assertNull($line['disagreement'], $language . ': ' . $text);
    }

    /** @return iterable<string, array{string, string}> */
    public static function dialogueCases(): iterable
    {
        foreach (SubtitleCleanerCorpus::DIALOGUE as $language => $texts) {
            foreach ($texts as $index => $text) {
                yield $language . ' dialogue ' . ($index + 1) => [$language, $text];
            }
        }
    }

    #[DataProvider('adCases')]
    public function testAdsAreDeleted(string $language, string $text): void
    {
        $line = $this->scoring->judge(
            [['text' => $text, 'start' => 10.0, 'end' => 12.0]],
            'srt',
            new SubtitleCleaningOptions(languages: []),
        )[0];

        self::assertSame('DELETE', $line['verdict'], $language . ': ' . $text);
        self::assertNull($line['disagreement'], $language . ': ' . $text);
    }

    /** @return iterable<string, array{string, string}> */
    public static function adCases(): iterable
    {
        foreach (SubtitleCleanerCorpus::ADS as $language => $texts) {
            foreach ($texts as $index => $text) {
                yield $language . ' ad ' . ($index + 1) => [$language, $text];
            }
        }
    }

    #[DataProvider('generatedDialogueCases')]
    public function testGeneratedDialogueSurvives(string $language, string $text, float $start): void
    {
        $line = $this->scoring->judge(
            [['text' => $text, 'start' => $start, 'end' => $start + 2.0]],
            'srt',
            new SubtitleCleaningOptions(languages: []),
        )[0];

        self::assertNotSame('DELETE', $line['verdict'], $language . ': ' . $text);
        self::assertNull($line['disagreement'], $language . ': ' . $text);
    }

    /** @return iterable<string, array{string, string, float}> */
    public static function generatedDialogueCases(): iterable
    {
        yield from SubtitleCleanerStressCorpus::dialogue();
    }

    #[DataProvider('generatedAdCases')]
    public function testGeneratedAdCreditsAreDeleted(string $language, string $text, float $start): void
    {
        $line = $this->scoring->judge(
            [['text' => $text, 'start' => $start, 'end' => $start + 2.0]],
            'srt',
            new SubtitleCleaningOptions(languages: []),
        )[0];

        self::assertSame('DELETE', $line['verdict'], $language . ': ' . $text);
        self::assertNull($line['disagreement'], $language . ': ' . $text);
    }

    /** @return iterable<string, array{string, string, float}> */
    public static function generatedAdCases(): iterable
    {
        yield from SubtitleCleanerStressCorpus::ads();
    }

    /**
     * Nearby cues and the opening grace are judged as a timed subtitle sequence.
     *
     * @param list<array{string, bool}> $cues
     */
    #[DataProvider('sceneCases')]
    public function testSceneKeepsItsExpectedCues(string $language, float $start, array $cues): void
    {
        $input = [];
        foreach ($cues as [$text]) {
            $input[] = ['text' => $text, 'start' => $start, 'end' => $start + 2.0];
            $start += 2.5;
        }

        $report = $this->scoring->judge($input, 'srt', new SubtitleCleaningOptions(languages: []));
        foreach ($cues as $index => [$text, $delete]) {
            self::assertSame($delete, $report[$index]['verdict'] === 'DELETE', $language . ': ' . $text);
            self::assertNull($report[$index]['disagreement'], $language . ': ' . $text);
        }
    }

    /** @return iterable<string, array{string, float, list<array{string, bool}>}> */
    public static function sceneCases(): iterable
    {
        foreach (SubtitleCleanerCorpus::SCENES as $label => $scene) {
            yield $label => [$scene['language'], $scene['start'], $scene['cues']];
        }
    }
}
