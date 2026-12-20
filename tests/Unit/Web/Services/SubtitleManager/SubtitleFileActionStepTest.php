<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\SubtitleManager;

use App\Core\Utils\LanguageUtils;
use App\MediaProcessing\Subtitles\Extraction\ExtractedSubtitlePathPlanner;
use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventory;
use App\MediaProcessing\Subtitles\Inventory\SubtitleOrigin;
use App\MediaProcessing\Subtitles\Inventory\SubtitleSource;
use App\MediaProcessing\Subtitles\Inventory\VideoSubtitles;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\SubtitleApply\SubtitleApplyAction;
use App\Tasks\SubtitleApply\SubtitleApplyRequest;
use App\Tasks\SubtitleApply\SubtitleApplyRoute;
use App\Tasks\SubtitleApply\SubtitleApplyRouting;
use App\Tasks\User\Convert\EditTracks;
use App\Tasks\User\Manage\MoveToTrash;
use App\Web\Services\SubtitleManager\SubtitleFileActionStep;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\BuildsSubtitleCleanStep;
use Tests\Support\Subtitles\SubtitleSourceBuilder;
use Tests\Support\Tasks\TaskKeys;

/** @phpstan-import-type FilePanel from SubtitleFileActionStep */
final class SubtitleFileActionStepTest extends TestCase
{
    use BuildsSubtitleCleanStep;

    private const string STEM = '/tv/Show/Season 01/Show - S01E04 - Tide';

    public function testExtractNamesEachFileAsTheTaskWillAgainstTheListedFiles(): void
    {
        $listed = SubtitleSourceBuilder::external(4, self::STEM . '.en.srt');
        $english = SubtitleSourceBuilder::embedded(4, self::STEM . '.mkv', title: '');
        $sdh = SubtitleSourceBuilder::embedded(4, self::STEM . '.mkv', uniqueId: '222', streamOrder: 3, title: 'English SDH', hearingImpaired: true);
        $pgs = SubtitleSourceBuilder::embedded(4, self::STEM . '.mkv', SubtitleFormat::Pgs, uniqueId: '333', streamOrder: 4, title: '');
        $inventory = self::inventory([$listed, $english, $sdh, $pgs]);

        $panel = $this->panel(SubtitleApplyAction::Extract, $inventory, [$english, $sdh, $pgs], SubtitleOrigin::Embedded);

        self::assertSame('extract', $panel['action']);
        self::assertSame('S01E04', $panel['groups'][0]['videoName']);
        self::assertSame(
            ['Show - S01E04 - Tide.track2.en.srt', 'Show - S01E04 - Tide.en.sdh.srt', 'Show - S01E04 - Tide.en.sup'],
            array_column($panel['groups'][0]['lines'], 'result'),
            'The listed .en.srt takes the plain name, so the first track carries its number.',
        );
        self::assertSame('English, SDH, SRT', $panel['groups'][0]['lines'][1]['about']);
        self::assertTrue($panel['groups'][0]['lines'][0]['resultIsFile']);
        $keys = array_column($panel['options']['fields'] ?? [], 'key');
        self::assertContains('track_numbers', $keys);
        self::assertNotContains('languages', $keys, 'A plan names the tracks, so the lists are not offered.');
        self::assertNotContains('subtitle_formats', $keys);
    }

    public function testExtractWithOverwriteReplacesTheListedFileAndSaysSo(): void
    {
        $listed = SubtitleSourceBuilder::external(4, self::STEM . '.en.srt');
        $english = SubtitleSourceBuilder::embedded(4, self::STEM . '.mkv', title: '');

        $panel = $this->panel(SubtitleApplyAction::Extract, self::inventory([$listed, $english]), [$english], SubtitleOrigin::Embedded, ['overwrite_existing' => true]);

        $line = $panel['groups'][0]['lines'][0];
        self::assertSame('Show - S01E04 - Tide.en.srt', $line['result']);
        self::assertSame('Moves the file that has this name to the trash.', $line['resultNote']);
        self::assertTrue($line['warn']);
    }

    public function testEmbedSaysWhatBecomesOfTheFileAndOfTheVideosOwnTracks(): void
    {
        $file = SubtitleSourceBuilder::external(4, self::STEM . '.en.srt');
        $track = SubtitleSourceBuilder::embedded(4, self::STEM . '.mkv');
        $inventory = self::inventory([$file, $track]);

        $kept = $this->panel(SubtitleApplyAction::Embed, $inventory, [$file], SubtitleOrigin::External);
        $replaced = $this->panel(SubtitleApplyAction::Embed, $inventory, [$file], SubtitleOrigin::External, ['keep_existing_subtitles' => false, 'keep_subtitle_files' => true]);

        self::assertSame('English, SRT', $kept['groups'][0]['lines'][0]['result']);
        self::assertSame('The file moves to the trash.', $kept['groups'][0]['lines'][0]['resultNote']);
        self::assertSame(['text' => 'Keeps its 1 embedded subtitle track.', 'warn' => false], $kept['groups'][0]['notes'][0], 'Keep embedded subtitles is on by default.');
        self::assertSame('The file stays beside the video.', $replaced['groups'][0]['lines'][0]['resultNote']);
        self::assertTrue($replaced['groups'][0]['notes'][0]['warn']);
        self::assertStringStartsWith('Removes its 1 embedded subtitle track.', $replaced['groups'][0]['notes'][0]['text']);
        self::assertNotContains('subtitle_extensions', array_column($kept['options']['fields'] ?? [], 'key'));
    }

    /** @return iterable<string, array{string, string, array<string, mixed>, string}> */
    public static function embeddedVideos(): iterable
    {
        $kept = 'The old video moves to the trash.';
        $converted = 'The video becomes MKV, and the old video moves to the trash.';
        $agreed = ['convert_to_mkv' => true, 'convert_only_needed' => true];
        yield 'an AVI after the yes' => ['avi', 'srt', $agreed, $converted];
        yield 'an MP4 beside it' => ['mp4', 'srt', $agreed, $kept];
        yield 'an MP4 with an image file' => ['mp4', 'sup', $agreed, $converted];
        yield 'an MKV' => ['mkv', 'srt', $agreed, $kept];
        yield 'an MP4 with the option set by hand' => ['mp4', 'srt', ['convert_to_mkv' => true], $converted];
    }

    /** @param array<string, mixed> $options */
    #[\PHPUnit\Framework\Attributes\DataProvider('embeddedVideos')]
    public function testEmbedSaysWhichVideoBecomesAnMkv(string $container, string $file, array $options, string $note): void
    {
        $source = SubtitleSourceBuilder::external(4, self::STEM . '.en.' . $file);

        $panel = $this->panel(SubtitleApplyAction::Embed, self::inventory([$source], $container), [$source], SubtitleOrigin::External, $options);

        self::assertContains($note, array_column($panel['groups'][0]['notes'], 'text'));
    }

    public function testRemovingATrackSaysTheVideoBecomesAnMkvOnceThePersonAgreed(): void
    {
        $track = SubtitleSourceBuilder::embedded(4, self::STEM . '.avi');

        $panel = $this->panel(SubtitleApplyAction::Trash, self::inventory([$track], 'avi'), [$track], SubtitleOrigin::Embedded, ['convert_to_mkv' => true]);

        self::assertSame('The video becomes MKV without this track. It is not re-encoded, and the old video moves to the trash.', $panel['groups'][0]['notes'][0]['text']);
    }

    public function testMoveToTrashNamesEveryFileAndTrackInTheTreesOrder(): void
    {
        $track = SubtitleSourceBuilder::embedded(4, self::STEM . '.mkv');
        $file = SubtitleSourceBuilder::external(4, self::STEM . '.en.idx');
        $inventory = self::inventory([$track, $file]);
        $routing = new SubtitleApplyRouting([
            new SubtitleApplyRoute(SubtitleOrigin::External, TaskKeys::of(MoveToTrash::class), 'Move To Trash', [$file->key()], 1, []),
            new SubtitleApplyRoute(SubtitleOrigin::Embedded, TaskKeys::of(EditTracks::class), 'Edit Tracks', [$track->key()], 1, []),
        ], [], inventory: $inventory);

        $panel = $this->step()->panel(SubtitleApplyAction::Trash, self::request([$track, $file]), $routing, $inventory, '');

        self::assertNull($panel['options']);
        self::assertSame(['Removed from the video', 'Moves to the trash with its .sub'], array_column($panel['groups'][0]['lines'], 'result'));
        self::assertSame('The video is copied without this track. It is not re-encoded, and the old video moves to the trash.', $panel['groups'][0]['notes'][0]['text']);
    }

    /**
     * @param list<SubtitleSource> $routed
     * @param array<string, mixed> $options
     * @return FilePanel
     */
    private function panel(SubtitleApplyAction $action, SubtitleInventory $inventory, array $routed, SubtitleOrigin $kind, array $options = []): array
    {
        $keys = array_map(static fn(SubtitleSource $source): string => $source->key(), $routed);
        $routing = new SubtitleApplyRouting([new SubtitleApplyRoute($kind, (new TaskRegistry())->keyFor($action->taskClass($kind)), 'Task', $keys, 1, [])], [], inventory: $inventory);

        return $this->step()->panel($action, self::request($routed, $options), $routing, $inventory, '');
    }

    /**
     * @param list<SubtitleSource> $sources
     * @param array<string, mixed> $options
     */
    private static function request(array $sources, array $options = []): SubtitleApplyRequest
    {
        $request = SubtitleApplyRequest::fromArray([
            'sources' => array_map(static fn(SubtitleSource $source): array => ['key' => $source->key()], $sources),
            'options' => $options,
        ]);
        self::assertTrue($request->isSuccess(), $request->getMessage());

        return $request->getValue();
    }

    /** @param list<SubtitleSource> $sources */
    private static function inventory(array $sources, string $container = 'mkv'): SubtitleInventory
    {
        return new SubtitleInventory([new VideoSubtitles(4, self::STEM . '.' . $container, 'Show', [[1, 4]], 'Tide', 3000.0, new SourceFingerprint(1, 1), $sources)], [], [], false);
    }

    private function step(): SubtitleFileActionStep
    {
        return new SubtitleFileActionStep($this->subtitleStepOptions(), new ExtractedSubtitlePathPlanner(new LanguageUtils(), policy: \Tests\Support\Config\FixedLongNameConfig::policy(), resultHandler: self::createStub(\App\Core\Utils\ResultHandler::class)), new LanguageUtils());
    }
}
