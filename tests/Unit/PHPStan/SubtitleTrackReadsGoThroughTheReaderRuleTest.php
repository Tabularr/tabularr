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
