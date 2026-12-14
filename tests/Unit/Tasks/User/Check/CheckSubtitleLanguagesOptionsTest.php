<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Check;

use App\Core\Logging\LoggerInterface;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Subtitles\Metadata\SubtitleTrackProvider;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Contracts\Task;
use App\Tasks\User\Check\CheckSubtitleLanguages;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\BuildsMislabeledSubtitleTask;

/**
 * Each option of CheckSubtitleLanguages changes which subtitles are read or what a
 * flagged one leaves behind.
 */
final class CheckSubtitleLanguagesOptionsTest extends TestCase
{
    use BuildsMislabeledSubtitleTask;

    private static function summary(?ProcessOutcome $outcome): ?string
    {
        return $outcome !== null && $outcome->matched ? $outcome->report?->summary : null;
    }

    public function testTheDefaultsArePinned(): void
    {
        $attribute = (new \ReflectionClass(CheckSubtitleLanguages::class))->getAttributes(Task::class)[0]->newInstance();

        self::assertSame(['en', 'und'], $attribute->defaults['languages']);
        self::assertSame(['srt', 'ass', 'ssa', 'vtt'], $attribute->defaults['subtitle_formats']);
        self::assertSame('both', $attribute->defaults['subtitle_source']);
        self::assertSame(['@video', '@subtitle'], $attribute->defaults['include_extensions']);
        self::assertFalse($attribute->defaults['backup_to_trash'], 'Copying is more than a check, so a run copies only when a person turns it on.');
        self::assertSame(5, $attribute->defaults['preview_lines']);
        $labels = array_column($attribute->optionsSchema, 'label', 'key');
        self::assertSame('Logged Cues Per Subtitle', $labels['preview_lines']);
        self::assertStringNotContainsString('trash', $attribute->description, 'The task lists what it finds, and its description promises nothing more.');
    }

    // subtitle_source

    /** A video with a Spanish track tagged English and a Spanish sidecar named English. */
    private function videoWithBothSources(): string
    {
        $this->file('Movie.en.srt', self::spanish());

        return $this->file('Movie.mkv');
    }

    public function testBothSourcesAreCheckedByDefault(): void
    {
        $video = $this->videoWithBothSources();
        $task = $this->task(tracks: [$this->track(2, 'eng', self::spanish())]);

        self::assertSame('Movie.en.srt: Tagged English, but the text reads as Spanish; Track 2: Tagged English, but the text reads as Spanish', self::summary($this->runOne($task, $video)));
    }

    public function testEmbeddedChecksTracksOnly(): void
    {
        $video = $this->videoWithBothSources();
        $task = $this->task(['subtitle_source' => 'embedded'], [$this->track(2, 'eng', self::spanish())]);

        self::assertSame('Track 2: Tagged English, but the text reads as Spanish', self::summary($this->runOne($task, $video)));
    }

    public function testEmbeddedSkipsASubtitleFileItem(): void
    {
        $subtitle = $this->file('Movie.en.srt', self::spanish());

        self::assertNull(self::summary($this->runOne($this->task(['subtitle_source' => 'embedded']), $subtitle)));
    }

    public function testExternalChecksSubtitleFilesOnlyAndNeverReadsTheVideo(): void
    {
        $video = $this->videoWithBothSources();
        $provider = $this->createMock(SubtitleTrackProvider::class);
        $provider->expects(self::never())->method('getTrackCollection');

        self::assertSame(
            'Movie.en.srt: Tagged English, but the text reads as Spanish',
            self::summary($this->runOne($this->task(['subtitle_source' => 'external'], trackProvider: $provider), $video)),
        );
    }

    public function testAnUnknownSourceChecksBoth(): void
    {
        $video = $this->videoWithBothSources();
        $task = $this->task(['subtitle_source' => 'sideways'], [$this->track(2, 'eng', self::spanish())]);

        self::assertSame('Movie.en.srt: Tagged English, but the text reads as Spanish; Track 2: Tagged English, but the text reads as Spanish', self::summary($this->runOne($task, $video)));
    }

    // languages

    public function testATwoLetterLanguageSelectsTheThreeLetterTag(): void
    {
        $video = $this->file('Movie.mkv');
        $task = $this->task(['languages' => ['en']], [$this->track(2, 'eng', self::spanish())]);

        self::assertSame('Track 2: Tagged English, but the text reads as Spanish', self::summary($this->runOne($task, $video)));
    }

    public function testOnlyTheListedLanguagesAreChecked(): void
    {
        $video = $this->file('Movie.mkv');
        $tracks = [$this->track(2, 'eng', self::spanish()), $this->track(3, 'fre', self::english())];

        self::assertSame('Track 3: Tagged French, but the text reads as English', self::summary($this->runOne($this->task(['languages' => ['fr']], $tracks), $video)));
    }

    /** A regional code selects the track whose IETF tag carries that region, and no other. */
    public function testARegionalCodeSelectsTheTrackByItsIetfTag(): void
    {
        $video = $this->file('Movie.mkv');
        $us = $this->track(2, 'eng', self::spanish());
        $us->setLanguageIetf('en-US');
        $gb = $this->track(3, 'eng', self::spanish());
        $gb->setLanguageIetf('en-GB');

        self::assertSame('Track 2: Tagged English, but the text reads as Spanish', self::summary($this->runOne($this->task(['languages' => ['en-US']], [$us, $gb]), $video)));
    }

    public function testABlankListChecksEveryTag(): void
    {
        $video = $this->file('Movie.mkv');
        $tracks = [$this->track(2, 'eng', self::spanish()), $this->track(3, 'fre', self::english())];

        self::assertSame(
            'Track 2: Tagged English, but the text reads as Spanish; Track 3: Tagged French, but the text reads as English',
            self::summary($this->runOne($this->task(['languages' => []], $tracks), $video)),
        );
    }

    public function testAnUntaggedTrackIsCheckedOnlyWhileUndIsListed(): void
    {
        $video = $this->file('Movie.mkv');
        $tracks = [$this->track(2, 'und', self::english())];

        self::assertSame('Track 2: Has no language tag, and the text reads as English', self::summary($this->runOne($this->task(tracks: $tracks), $video)));
        self::assertNull(self::summary($this->runOne($this->task(['languages' => ['en', 'eng']], $tracks), $video)));
    }

    /**
     * A code with no ISO2 form is compared as written, so it can still be selected.
     *
     * The track is then reported as unchecked, because no detection can agree with `qaa`.
     */
    public function testACodeWithNoIsoFormIsComparedAsWritten(): void
    {
        $video = $this->file('Movie.mkv');
        $tracks = [$this->track(2, 'qaa', self::english())];

        self::assertContains('Track 2 qaa is tagged qaa, a language the check cannot read.', $this->verboseLines(['languages' => ['QAA']], $tracks, $video));
        self::assertNotContains('Track 2 qaa is tagged qaa, a language the check cannot read.', $this->verboseLines(['languages' => ['en']], $tracks, $video));
    }

    /**
     * @param array<string, mixed> $options
     * @param list<SubtitleTrack> $tracks
     * @return list<string>
     */
    private function verboseLines(array $options, array $tracks, string $video): array
    {
        $lines = [];
        $logger = self::createStub(LoggerInterface::class);
        $logger->method('verbose')->willReturnCallback(static function (mixed $message) use (&$lines): void {
            $lines[] = is_string($message) ? $message : '';
        });
        $this->runOne($this->task($options, $tracks, logger: $logger), $video);

        return $lines;
    }

    // subtitle_formats

    public function testTheFormatsApplyToTracksAndSubtitleFiles(): void
    {
        $this->file('Movie.en.srt', self::spanish());
        $this->file('Movie.en.ass', '');
        $video = $this->file('Movie.mkv');
        $tracks = [$this->track(2, 'eng', self::spanish()), $this->track(3, 'eng', self::spanish(), 'vtt')];

        self::assertSame(
            'Track 3: Tagged English, but the text reads as Spanish',
            self::summary($this->runOne($this->task(['subtitle_formats' => ['vtt']], $tracks), $video)),
        );
        self::assertSame(
            'Movie.en.srt: Tagged English, but the text reads as Spanish; Track 2: Tagged English, but the text reads as Spanish',
            self::summary($this->runOne($this->task(['subtitle_formats' => ['srt']], $tracks), $video)),
        );
    }

    // backup_to_trash

    public function testTurningTheCopyOffStillFlagsTheTrackButCopiesNothing(): void
    {
        $trash = $this->createTemporaryDirectory('mislabeled-trash');
        $item = new TaskRunFile($this->file('Movie.mkv'));
        $task = $this->task(['backup_to_trash' => false], [$this->track(2, 'eng', self::spanish())], trashDir: $trash);
        $batch = new BatchContext([$item]);

        $task->processBatch($batch);

        self::assertTrue($batch->getOutcome($item)?->matched);
        self::assertNull($item->getItemDataValue('__trash_files'));
        self::assertSame([], array_values(array_diff(scandir($trash) ?: [], ['.', '..'])));
    }

    // preview_lines

    /** @param array<string, mixed> $options */
    private function previewLinesLogged(array $options): int
    {
        $lines = 0;
        $logger = self::createStub(LoggerInterface::class);
        $logger->method('info')->willReturnCallback(static function (mixed $message) use (&$lines): void {
            if (is_string($message) && preg_match('/^\d{2}:\d{2}:\d{2},\d{3}: /', $message) === 1) {
                $lines++;
            }
        });

        $this->runOne($this->task($options, [$this->track(2, 'eng', self::spanish())], logger: $logger), $this->file('Movie.mkv'));

        return $lines;
    }

    public function testFiveLinesArePreviewedByDefault(): void
    {
        self::assertSame(5, $this->previewLinesLogged([]));
    }

    public function testThePreviewLinesOptionSetsHowManyAreLogged(): void
    {
        self::assertSame(2, $this->previewLinesLogged(['preview_lines' => 2]));
        self::assertSame(0, $this->previewLinesLogged(['preview_lines' => 0]));
    }
}
