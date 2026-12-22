<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\SubtitleTrackReadsGoThroughTheReaderRule;

/**
 * @extends RuleTestCase<SubtitleTrackReadsGoThroughTheReaderRule>
 */
final class SubtitleTrackReadsGoThroughTheReaderRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new SubtitleTrackReadsGoThroughTheReaderRule(
            namespacePrefix: 'App\\',
            allowlistedClasses: ['App\\MediaProcessing\\Subtitles\\Extraction\\FakeEmbeddedSubtitleReader'],
        );
    }

    public function testANewExtractorBesideTheReaderFailsHoweverItBuildsTheRead(): void
    {
        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/subtitle-track-reads.php'],
            [
                [$this->message('NewSubtitleExtractor'), 18],
                [$this->message('NewSubtitlePipe'), 28],
                [$this->message('NewSubtitleCopy'), 38],
                [$this->message('NewSubtitleMuxer'), 48],
                [$this->message('NewSubtitleMkvmergeCopy'), 58],
                [$this->message('NewSubtitleOverlay'), 68],
            ],
        );
    }

    /**
     * The other ways code can write the same read: a codec option with a stream specifier, a selector
     * inside an interpolated string, a mode named by a constant, a tool made in one method and the read
     * added in another, mkvmerge's long options, and a selector of a second input.
     */
    public function testAReadWrittenInEveryOtherWayFailsToo(): void
    {
        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/subtitle-track-reads-other-ways.php'],
            [
                [$this->message('ExtractorWithAStreamSpecifier'), 18],
                [$this->message('ExtractorWithAnInterpolatedSelector'), 29],
                [$this->message('ExtractorWithAConstant'), 36],
                [$this->message('ExtractorBuiltInTwoMethods'), 53],
                [$this->message('ExtractorWithMkvmergesLongOptions'), 69],
                [$this->message('ExtractorOfASecondInput'), 80],
            ],
        );
    }

    public function testTheReaderADroppedTrackAToolListAnAudioReadAndCodeOutsideTheAppPass(): void
    {
        $this->analyse([__DIR__ . '/../../PHPStan/data/subtitle-track-reads-allowed.php'], []);
    }

    private function message(string $class): string
    {
        return sprintf(
            '%s builds a command line that reads a subtitle track out of a video. Read embedded subtitle tracks through '
            . 'App\MediaProcessing\Subtitles\Extraction\EmbeddedSubtitleReader, which reads a Matroska track by its index where it can. '
            . 'A class that copies subtitle tracks into a new video, burns them into a picture, or reads a track of another kind '
            . 'is allowlisted in phpstan.neon with its reason.',
            'App\\MediaProcessing\\Subtitles\\Extraction\\' . $class,
        );
    }
}
