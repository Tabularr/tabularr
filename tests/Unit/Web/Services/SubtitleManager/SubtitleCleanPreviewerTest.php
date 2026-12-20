<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\SubtitleManager;

use App\Config\Config;
use App\Core\Utils\DisplayUtils;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaningOptions;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextTrack;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextTrackKind;
use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;
use App\Web\Services\SubtitleManager\SubtitleStepPreview;
use App\Web\Services\Subtitles\LocatedSubtitleSource;
use App\Web\Services\Subtitles\SubtitlePreviewState;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\BuildsSubtitleCleanStep;
use Tests\Support\Subtitles\BuildsSubtitlePreview;
use Tests\Support\Subtitles\SubtitleCleanerFactory;

/**
 * Covers {@see \App\Web\Services\SubtitleManager\SubtitleCleanPreviewer}: each kind is
 * cleaned with the options and the name its task uses.
 */
final class SubtitleCleanPreviewerTest extends TestCase
{
    use BuildsSubtitleCleanStep;
    use BuildsSubtitlePreview;

    /** An ad, a cue that scores 2, and dialogue. */
    private const string ADS = "1\n00:00:10,000 --> 00:00:11,000\nwww.opensubtitles.org\n\n"
        . "2\n00:00:30,000 --> 00:00:31,000\nwww.example.com\n\n"
        . "3\n00:00:50,000 --> 00:00:51,000\nA normal dialogue line.\n\n";

    protected function setUp(): void
    {
        $this->buildLibrary();
    }

    protected function tearDown(): void
    {
        $this->closeLibraryDatabases();
    }

    public function testAnExternalFileIsCleanedWithTheRunsOptionsAndDatedAsItWasRead(): void
    {
        $path = $this->season . '/Harbor Lights - S01E04 - The Tide Table.en.srt';
        file_put_contents($path, self::ADS);
        clearstatcache();

        $preview = $this->preview($this->externalKey('.en.srt'), ['purge_threshold' => 2]);

        self::assertSame(SubtitlePreviewState::Ready, $preview->state);
        self::assertNotNull($preview->clean);
        self::assertSame(['removed', 'removed'], array_column($preview->clean['changes'], 'kind'), 'At 2 the scored cue goes too.');
        self::assertSame($this->direct(self::ADS, $path, ['purge_threshold' => 2], true), $preview->clean['afterText']);
        self::assertTrue($preview->fingerprint?->equals(new SourceFingerprint((int) filesize($path), (int) filemtime($path))) ?? false);
        self::assertSame($path, $preview->name);
    }

    public function testTheLanguageSelectionSkipsAFileAsTheTaskDoesUnlessSelectedOrBlank(): void
    {
        $skipped = $this->preview($this->externalKey('.fr.srt'), []);
        $cleaned = $this->preview($this->externalKey('.fr.srt'), ['cleaning_languages' => []]);
        $selected = $this->preview($this->externalKey('.fr.srt'), ['cleaning_languages' => 'fra']);
        $blank = $this->preview($this->externalKey('.fr.srt'), ['cleaning_languages' => '']);

        self::assertNotSame('', $skipped->clean['skipped'] ?? '');
        self::assertSame('', $cleaned->clean['skipped'] ?? null);
        self::assertSame('', $selected->clean['skipped'] ?? null);
        self::assertSame('', $blank->clean['skipped'] ?? null);
    }

    public function testATrackNotExtractedYetIsPendingAndStartsTheExtraction(): void
    {
        $preview = $this->preview($this->embeddedKey('333'), []);

        self::assertSame(SubtitlePreviewState::Pending, $preview->state);
        self::assertCount(1, $this->extractionsStarted);
    }

    /** Clean Embedded Subtitles declares the language gate alone, so a threshold never reaches a track. */
    public function testAnExtractedTrackIsCleanedUnderItsExtractedNameWithTheDefaultThresholds(): void
    {
        $this->extracted([new EmbeddedTextTrack(2, '333', 'S_TEXT/UTF8', EmbeddedTextTrackKind::Text, 't2.srt', 'srt')], ['t2.srt' => self::ADS]);

        $preview = $this->preview($this->embeddedKey('333'), ['purge_threshold' => 2]);

        self::assertSame(SubtitlePreviewState::Ready, $preview->state);
        self::assertSame('Harbor Lights - S01E04 - The Tide Table_track2_[en].srt', $preview->name);
        self::assertSame(['removed', 'warning'], array_column($preview->clean['changes'] ?? [], 'kind'));
        self::assertSame($this->direct(self::ADS, $preview->name, [], false), $preview->clean['afterText'] ?? null);
        self::assertNotNull($preview->fingerprint, 'A track is dated by its video.');
    }

    public function testAFileGoneFromBesideItsVideoCannotBePreviewed(): void
    {
        $located = $this->located($this->externalKey('.en.srt'));
        unlink($located->source->path);

        $preview = $this->cleanPreviewer($this->reader(), $this->library)->preview($located->video, $located->source, [], []);

        self::assertSame(SubtitlePreviewState::Failed, $preview->state);
        self::assertSame('The file is no longer beside the video.', $preview->reason);
    }

    /** @param array<string, mixed> $options */
    private function preview(string $key, array $options): SubtitleStepPreview
    {
        $located = $this->located($key);

        return $this->cleanPreviewer($this->reader(), $this->library)->preview($located->video, $located->source, $options, []);
    }

    /**
     * The After text the clean preview gives the same text directly.
     *
     * @param array<string, mixed> $values
     */
    private function direct(string $text, string $name, array $values, bool $withThresholds): string
    {
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn(dirname(__DIR__, 5));
        [$preview] = SubtitleCleanerFactory::pipeline($config, self::createStub(DisplayUtils::class));
        $result = $preview->fromText($text, $name, SubtitleCleaningOptions::fromValues($values, $withThresholds));
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue()['afterText'];
    }

    private function located(string $key): LocatedSubtitleSource
    {
        $located = $this->locator()->locate($key);
        self::assertTrue($located->isSuccess(), $located->getMessage());

        return $located->getValue();
    }
}
