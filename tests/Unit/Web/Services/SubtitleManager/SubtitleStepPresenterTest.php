<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\SubtitleManager;

use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\MediaProcessing\Subtitles\Cover\CoverTaskOptions;
use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventory;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventoryFactory;
use App\MediaProcessing\Subtitles\Inventory\SubtitleNameParser;
use App\MediaProcessing\Subtitles\Inventory\SubtitleOrigin;
use App\MediaProcessing\Subtitles\Inventory\SubtitleSource;
use App\MediaProcessing\Subtitles\Inventory\VideoSubtitles;
use App\MediaProcessing\Subtitles\Inventory\WaitingVideoTrack;
use App\MediaProcessing\Subtitles\Naming\NameAndLanguagePreview;
use App\MediaProcessing\Subtitles\Naming\SubtitleFileNamer;
use App\MediaProcessing\Subtitles\Naming\SubtitleFlagChoice;
use App\MediaProcessing\Subtitles\Naming\SubtitleNameChange;
use App\Tasks\SubtitleApply\SubtitleApplyAction;
use App\Tasks\SubtitleApply\SubtitleApplyRoute;
use App\Tasks\SubtitleApply\SubtitleApplyRouter;
use App\Tasks\SubtitleApply\SubtitleApplyRouting;
use App\Tasks\User\Convert\EditTracks;
use App\Tasks\User\Manage\MoveToTrash;
use App\Tasks\User\Subtitles\CleanEmbeddedSubtitles;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use App\Tasks\User\Subtitles\EmbedSubtitles;
use App\Tasks\User\Subtitles\ExtractSubtitles;
use App\Tasks\User\Subtitles\FixSubtitleFiles;
use App\Tasks\User\Subtitles\RenameSubtitles;
use App\Web\Services\SubtitleManager\SubtitleStepPresenter;
use App\Web\ValueCatalogs\LanguageCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\SubtitleSourceBuilder;
use Tests\Support\Tasks\TaskKeys;

final class SubtitleStepPresenterTest extends TestCase
{
    private const string STEM = '/tv/Show/Season 01/Show - S01E04 - Tide';

    /** @return iterable<string, array{string, string, array{prefix: string, changed: string, suffix: string}}> */
    public static function highlights(): iterable
    {
        yield 'a tag added' => ['X.en.srt', 'X.en.sdh.srt', ['prefix' => 'X.en', 'changed' => '.sdh', 'suffix' => '.srt']];
        yield 'a language changed' => ['X.en.srt', 'X.fr.srt', ['prefix' => 'X', 'changed' => '.fr', 'suffix' => '.srt']];
        yield 'a case changed' => ['X.EN.srt', 'X.en.srt', ['prefix' => 'X', 'changed' => '.en', 'suffix' => '.srt']];
        yield 'a counter added' => ['X.en.srt', 'X.1.en.srt', ['prefix' => 'X', 'changed' => '.1', 'suffix' => '.en.srt']];
        yield 'a whole new name' => ['a.b.eng.srt', 'Show.en.sdh.srt', ['prefix' => '', 'changed' => 'Show.en.sdh', 'suffix' => '.srt']];
        yield 'no change' => ['X.en.srt', 'X.en.srt', ['prefix' => 'X.en.srt', 'changed' => '', 'suffix' => '']];
    }

    /** @param array{prefix: string, changed: string, suffix: string} $expected */
    #[DataProvider('highlights')]
    public function testTheChangedPartOfANameIsMarkedOnWholeSegments(string $before, string $after, array $expected): void
    {
        self::assertSame($expected, SubtitleStepPresenter::highlight($before, $after));
        self::assertSame($after, implode('', $expected));
    }

    /** The step names a subtitle that a save leaves out because no cue of it has text, before the person saves, and keeps its row. */
    public function testASubtitleWithNoCueLeftIsNamedBeforeTheSaveAndKeepsItsRow(): void
    {
        $file = SubtitleSourceBuilder::external(4, self::STEM . '.en.srt');
        $inventory = self::inventory([$file]);
        $routing = new SubtitleApplyRouting([], [['key' => $file->key(), 'reason' => SubtitleApplyRouter::REASON_NO_CUE_LEFT]], inventory: $inventory);
        $results = [$file->key() => ['chips' => [['text' => 'No Cue Left', 'kind' => 'warn']], 'changed' => false, 'fingerprint' => null]];

        $view = $this->presenter()->present(SubtitleApplyAction::Edit, $routing, $inventory, [$file->key()], [], [], [], null, $results, $file->key());

        self::assertSame([], $view['refused']);
        self::assertSame([$file->key()], array_column($view['groups'][0]['rows'], 'key'));
        self::assertSame('Nothing is saved.', $view['footerNote']);
        self::assertSame(['1 subtitle has no cue with text left, so Tabularr does not save it. Bring a cue back, or remove the whole subtitle with ' . NameMark::OPEN . 'Move to Trash' . NameMark::CLOSE . '.'], $view['footerWarnings']);
    }

    /** A Save of the Edit step can write files, tracks of library videos, and tracks of waiting copies at once. */
    public function testTheFooterNamesEachOfThreeTasks(): void
    {
        $file = SubtitleSourceBuilder::external(4, self::STEM . '.en.srt');
        $inventory = self::inventory([$file]);
        $route = static fn(SubtitleOrigin $origin, string $label): SubtitleApplyRoute => new SubtitleApplyRoute($origin, 'aaaaaaaa', $label, [$file->key()], 1, []);
        $routing = new SubtitleApplyRouting(
            [$route(SubtitleOrigin::External, 'Edit Subtitle Files'), $route(SubtitleOrigin::Embedded, 'Edit Subtitle Tracks in Staged Files'), $route(SubtitleOrigin::Embedded, 'Edit Embedded Subtitles')],
            [],
            [],
            self::preview([], $inventory),
            $inventory,
        );

        $view = $this->presenter()->present(SubtitleApplyAction::Edit, $routing, $inventory, [$file->key()], [], [], []);

        self::assertStringStartsWith('Runs three tasks: Edit Subtitle Files on 1 file, Edit Subtitle Tracks in Staged Files on 1 video, and Edit Embedded Subtitles on 1 video.', $view['footerNote']);
    }

    public function testTheFrameGroupsBySubtitleFileListsRefusalsAndNamesTheTasks(): void
    {
        $file = SubtitleSourceBuilder::external(4, self::STEM . '.en.srt');
        $track = SubtitleSourceBuilder::embedded(4, self::STEM . '.mkv');
        $image = SubtitleSourceBuilder::embedded(4, self::STEM . '.avi', uniqueId: '555', streamOrder: 4, title: 'English SDH');
        $inventory = self::inventory([$file, $track, $image]);
        $changes = [$file->key() => new SubtitleNameChange(sdh: SubtitleFlagChoice::On), $track->key() => new SubtitleNameChange(language: 'fr')];
        $routing = new SubtitleApplyRouting(
            [
                new SubtitleApplyRoute(SubtitleOrigin::External, TaskKeys::of(RenameSubtitles::class), 'Rename Subtitle Files', [$file->key()], 1, []),
                new SubtitleApplyRoute(SubtitleOrigin::Embedded, TaskKeys::of(EditTracks::class), 'Edit Tracks', [$track->key()], 1, []),
            ],
            [['key' => $image->key(), 'reason' => 'Edit Tracks changes MKV and MP4 files only.']],
            [],
            self::preview([[$file, $changes[$file->key()]], [$track, $changes[$track->key()]]], $inventory),
            $inventory,
        );

        $view = $this->presenter()->present(SubtitleApplyAction::Name, $routing, $inventory, [$file->key(), $track->key(), $image->key()], [], [$track->key()], $changes);

        self::assertSame('3 subtitles in 1 file, and 1 can\'t be processed', $view['status']);
        self::assertSame('Runs two tasks: Rename Subtitle Files on 1 file and Edit Tracks on 1 video.', $view['footerNote']);
        self::assertSame('Apply to 2 files', $view['applyLabel']);
        self::assertSame(['S01E04, English SDH #4'], array_column($view['refused'], 'label'));
        self::assertSame(['.en.srt', 'English'], array_column($view['groups'][0]['rows'], 'name'));
        self::assertSame(['', '2'], array_column($view['groups'][0]['rows'], 'number'));
        $panel = $view['panel'];
        self::assertNotNull($panel);
        self::assertSame('Applies to 1 selected', $panel['applies']);
        self::assertSame(
            ['language' => 'fr', 'role' => 'keep', 'sdh' => 'keep', 'ad' => 'keep', 'commentary' => 'keep', 'original' => 'keep', 'file_name' => 'video'],
            $panel['controls'],
            'The controls show the selected row.',
        );
        self::assertSame('.sdh', $panel['rows'][0]['after']['changed']);
        self::assertSame(['field' => 'sdh', 'on' => true, 'changed' => true], $panel['rows'][0]['flags'][2]);
        self::assertSame(['2', 'SRT'], [$panel['rows'][1]['number'], $panel['rows'][1]['format']]);
        self::assertSame(['code' => 'fr', 'name' => 'French', 'changed' => true], $panel['rows'][1]['language']);
        self::assertSame(['value' => 'English', 'changed' => false], $panel['rows'][1]['title']);
        self::assertSame([], $view['footerWarnings']);
        self::assertSame('Written into the video\'s header. The video is not re-encoded.', $panel['rows'][1]['note']);
    }

    public function testAnUncheckedSubtitleLeavesTheTableAndTheControlsShowMixedValues(): void
    {
        $first = SubtitleSourceBuilder::external(4, self::STEM . '.en.srt');
        $second = SubtitleSourceBuilder::external(4, self::STEM . '.fr.srt', 'fr');
        $third = SubtitleSourceBuilder::external(4, self::STEM . '.de.srt', 'de');
        $inventory = self::inventory([$first, $second, $third]);
        $changes = [$first->key() => new SubtitleNameChange(sdh: SubtitleFlagChoice::On), $second->key() => new SubtitleNameChange()];
        $routing = new SubtitleApplyRouting([], [], [], self::preview([[$first, $changes[$first->key()]], [$second, $changes[$second->key()]]], $inventory), $inventory);

        $view = $this->presenter()->present(SubtitleApplyAction::Name, $routing, $inventory, [$first->key(), $second->key(), $third->key()], [$third->key()], [], $changes);

        self::assertFalse($view['groups'][0]['rows'][2]['included']);
        $panel = $view['panel'];
        self::assertNotNull($panel);
        self::assertCount(2, $panel['rows']);
        self::assertSame('mixed', $panel['controls']['sdh']);
        self::assertSame('Applies to all 2', $panel['applies']);
        self::assertSame('Nothing changes. Change a language, a flag, a title, or the file name.', $view['footerNote']);
        self::assertSame(0, $view['applyCount']);
    }

    public function testWhatAFileCannotHoldIsNamedOnceAboveApply(): void
    {
        $first = SubtitleSourceBuilder::external(4, self::STEM . '.en.srt');
        $second = SubtitleSourceBuilder::external(4, self::STEM . '.fr.srt', 'fr');
        $track = SubtitleSourceBuilder::embedded(4, self::STEM . '.mp4');
        $inventory = self::inventory([$first, $second, $track]);
        $ad = new SubtitleNameChange(ad: SubtitleFlagChoice::On);
        $both = new SubtitleNameChange(ad: SubtitleFlagChoice::On, original: SubtitleFlagChoice::On);
        $changes = [$first->key() => $ad, $second->key() => $both, $track->key() => new SubtitleNameChange(original: SubtitleFlagChoice::On)];
        $routing = new SubtitleApplyRouting([], [], [], self::preview([[$first, $ad], [$second, $both], [$track, $changes[$track->key()]]], $inventory), $inventory);

        $view = $this->presenter()->present(SubtitleApplyAction::Name, $routing, $inventory, [$first->key(), $second->key(), $track->key()], [], [], $changes);

        self::assertSame(
            ["File names can't hold AD (2) or original (1), so they are left out.", "MP4 tracks can't hold original (1), so it is left out."],
            $view['footerWarnings'],
        );
    }

    public function testAPreviewedActionMarksTheFocusShowsItsResultAndNamesItsVerb(): void
    {
        $file = SubtitleSourceBuilder::external(4, self::STEM . '.en.srt');
        $track = SubtitleSourceBuilder::embedded(4, self::STEM . '.mkv');
        $inventory = self::inventory([$file, $track]);
        $routing = new SubtitleApplyRouting(
            [
                new SubtitleApplyRoute(SubtitleOrigin::External, TaskKeys::of(CleanSubtitleFiles::class), 'Clean Subtitle Files', [$file->key()], 1, []),
                new SubtitleApplyRoute(SubtitleOrigin::Embedded, TaskKeys::of(CleanEmbeddedSubtitles::class), 'Clean Embedded Subtitles', [$track->key()], 1, []),
            ],
            [],
            inventory: $inventory,
        );
        $results = [$file->key() => ['chips' => [['text' => '2 removed', 'kind' => 'danger']], 'changed' => true, 'fingerprint' => ['size' => 41, 'mtime' => 7]]];
        $panel = ['focus' => $file->key()];

        $view = $this->presenter()->present(SubtitleApplyAction::Clean, $routing, $inventory, [$file->key(), $track->key()], [], [], [], $panel, $results, $file->key());

        self::assertTrue($view['previewable']);
        self::assertSame($panel, $view['actionPanel']);
        self::assertNull($view['panel']);
        self::assertSame('Clean 2 files', $view['applyLabel']);
        self::assertSame('Runs two tasks: Clean Subtitle Files on 1 file and Clean Embedded Subtitles on 1 video. Each original is kept in the trash once it is replaced.', $view['footerNote']);
        [$fileRow, $trackRow] = $view['groups'][0]['rows'];
        self::assertTrue($fileRow['focused']);
        self::assertSame([['text' => '2 removed', 'kind' => 'danger']], $fileRow['chips']);
        self::assertTrue($fileRow['changed']);
        self::assertSame('{"size":41,"mtime":7}', $fileRow['fingerprint']);
        self::assertFalse($trackRow['focused']);
        self::assertNull($trackRow['changed'], 'A subtitle this request did not preview has no result.');
        self::assertSame('', $trackRow['fingerprint']);
    }

    /**
     * The footer says where the originals go, from the options the tasks run with.
     *
     * @param array<string, mixed> $values
     */
    #[DataProvider('originals')]
    public function testTheFooterSaysWhereTheOriginalsGo(SubtitleApplyAction $action, bool $external, bool $embedded, array $values, string $expected): void
    {
        $file = SubtitleSourceBuilder::external(4, self::STEM . '.en.srt');
        $track = SubtitleSourceBuilder::embedded(4, self::STEM . '.mkv');
        $inventory = self::inventory([$file, $track]);
        $routes = [
            ...($external ? [new SubtitleApplyRoute(SubtitleOrigin::External, 'a', 'Files', [$file->key()], 1, [])] : []),
            ...($embedded ? [new SubtitleApplyRoute(SubtitleOrigin::Embedded, 'b', 'Tracks', [$track->key()], 1, [])] : []),
        ];

        $view = $this->presenter()->present($action, new SubtitleApplyRouting($routes, [], inventory: $inventory), $inventory, [$file->key(), $track->key()], [], [], [], ['options' => ['values' => $values]]);

        $lead = $external && $embedded ? 'Runs two tasks: Files on 1 file and Tracks on 1 video.' : 'Runs Files on 1 file.';
        self::assertSame(trim($lead . ' ' . $expected), $view['footerNote']);
    }

    /**
     * Save in the Edit step of a track of a copy that waits in Staged Files says that the edited copy
     * takes the waiting copy's place, because nothing is kept in the trash and the video in the
     * library is not touched.
     */
    public function testAnEditOfATrackOfAWaitingCopySaysTheEditedCopyTakesItsPlace(): void
    {
        $track = (new SubtitleInventoryFactory())->waitingTrack(new WaitingVideoTrack(41, 4, self::STEM . '.mkv', '/tv/.tmp/copy.mkv', 2, 'Converted from ASS', 'eng', 'en', 'srt', false, false, new SourceFingerprint(10, 1)));
        $inventory = self::inventory([$track]);
        $routes = [new SubtitleApplyRoute(SubtitleOrigin::Embedded, 'c', 'Edit Subtitle Tracks in Staged Files', [$track->key()], 1, [])];

        $view = $this->presenter()->present(SubtitleApplyAction::Edit, new SubtitleApplyRouting($routes, [], inventory: $inventory), $inventory, [$track->key()], [], [], [], null);

        self::assertSame('Runs Edit Subtitle Tracks in Staged Files on 1 video. The edited copy takes the place of the copy that waits to be accepted, and the video in the library stays as it is.', $view['footerNote']);
    }

    /** @return iterable<string, array{SubtitleApplyAction, bool, bool, array<string, mixed>, string}> */
    public static function originals(): iterable
    {
        $trash = 'Each original is kept in the trash once it is replaced.';
        yield 'fix' => [SubtitleApplyAction::Fix, true, false, [], $trash];
        yield 'sync' => [SubtitleApplyAction::Sync, true, false, [], $trash];
        yield 'convert as the task defaults' => [SubtitleApplyAction::Convert, true, false, [], $trash];
        yield 'convert, kept' => [SubtitleApplyAction::Convert, true, false, ['keep_original' => true], 'Each original stays beside the new file.'];
        yield 'convert files and tracks, kept' => [SubtitleApplyAction::Convert, true, true, ['keep_original' => true],
            'Each original subtitle file stays, and each original video is kept in the trash once it is replaced.'];
        yield 'cover as the task defaults' => [SubtitleApplyAction::Cover, true, false, [], CoverTaskOptions::keepOriginal([]) ? 'Each original stays beside the new file.' : $trash];
        yield 'cover, not kept' => [SubtitleApplyAction::Cover, true, false, [CoverTaskOptions::KEEP_ORIGINAL => false], $trash];
        yield 'extract' => [SubtitleApplyAction::Extract, true, false, [], ''];
    }

    /**
     * Sync to Audio on one subtitle that its check refused, or found in sync, has nothing to
     * write, so its Sync button is off and the footer says only that nothing changes.
     */
    public function testSyncToSpeechWithNothingToChangeOffersNothingToApply(): void
    {
        $file = SubtitleSourceBuilder::external(4, self::STEM . '.en.srt');
        $inventory = self::inventory([$file]);
        $routes = [new SubtitleApplyRoute(SubtitleOrigin::External, 'a', 'Retime Subtitle Files', [$file->key()], 1, [])];

        $view = $this->presenter()->present(SubtitleApplyAction::Sync, new SubtitleApplyRouting($routes, [], inventory: $inventory), $inventory, [$file->key()], [], [], [], ['noChange' => true, 'idleNote' => 'Nothing changes.']);

        self::assertSame(0, $view['applyCount']);
        self::assertSame('Nothing changes.', $view['footerNote']);
    }

    public function testAPreviewedActionWithNothingToProcessSaysSoWithItsVerb(): void
    {
        $file = SubtitleSourceBuilder::external(4, self::STEM . '.en.srt');
        $inventory = self::inventory([$file]);

        $view = $this->presenter()->present(SubtitleApplyAction::Clean, new SubtitleApplyRouting([], [], inventory: $inventory), $inventory, [$file->key()], [$file->key()], [], []);

        self::assertSame('Clean', $view['applyLabel']);
        self::assertSame('Nothing can be cleaned. Check a subtitle on the left.', $view['footerNote']);
        self::assertNull($view['actionPanel']);
    }

    /** Move to Trash names the subtitles it destroys, and the other bar actions count files. */
    public function testTheBarActionsNameTheirVerbAndMoveToTrashCountsSubtitles(): void
    {
        $file = SubtitleSourceBuilder::external(4, self::STEM . '.en.srt');
        $english = SubtitleSourceBuilder::embedded(4, self::STEM . '.mkv');
        $sdh = SubtitleSourceBuilder::embedded(4, self::STEM . '.mkv', uniqueId: '222', streamOrder: 3);
        $inventory = self::inventory([$file, $english, $sdh]);
        $keys = [$file->key(), $english->key(), $sdh->key()];
        $trash = new SubtitleApplyRouting([
            new SubtitleApplyRoute(SubtitleOrigin::External, TaskKeys::of(MoveToTrash::class), 'Move To Trash', [$file->key()], 1, [], targetPaths: [$file->path]),
            new SubtitleApplyRoute(SubtitleOrigin::Embedded, TaskKeys::of(EditTracks::class), 'Edit Tracks', [$english->key(), $sdh->key()], 1, []),
        ], [], inventory: $inventory);
        $extract = new SubtitleApplyRouting([
            new SubtitleApplyRoute(SubtitleOrigin::Embedded, TaskKeys::of(ExtractSubtitles::class), 'Extract Subtitles', [$english->key(), $sdh->key()], 1, []),
        ], [], inventory: $inventory);
        $embed = new SubtitleApplyRouting([
            new SubtitleApplyRoute(SubtitleOrigin::External, TaskKeys::of(EmbedSubtitles::class), 'Embed Subtitles', [$file->key()], 1, [], countsVideos: true),
        ], [], inventory: $inventory);

        $trashView = $this->presenter()->present(SubtitleApplyAction::Trash, $trash, $inventory, $keys, [], [], []);
        $extractView = $this->presenter()->present(SubtitleApplyAction::Extract, $extract, $inventory, $keys, [], [], []);
        $embedView = $this->presenter()->present(SubtitleApplyAction::Embed, $embed, $inventory, $keys, [], [], []);

        self::assertSame('Trash 3 subtitles', $trashView['applyLabel']);
        self::assertSame(2, $trashView['applyCount'], 'The file and the video are what the Apply changes.');
        self::assertFalse($trashView['previewable']);
        self::assertSame('Runs two tasks: Move To Trash on 1 file and Edit Tracks on 1 video.', $trashView['footerNote']);
        self::assertSame('Extract from 1 file', $extractView['applyLabel']);
        self::assertSame('Embed in 1 file', $embedView['applyLabel']);
        self::assertSame('Runs Embed Subtitles on 1 video.', $embedView['footerNote']);
    }

    public function testFixPreviewRefusalMovesTheSubtitleOutOfApply(): void
    {
        $file = SubtitleSourceBuilder::external(4, self::STEM . '.en.srt');
        $inventory = self::inventory([$file]);
        $routing = new SubtitleApplyRouting(
            [new SubtitleApplyRoute(SubtitleOrigin::External, TaskKeys::of(FixSubtitleFiles::class), 'Fix Subtitle Files', [$file->key()], 1, [])],
            [],
            inventory: $inventory,
        );

        $view = $this->presenter()->present(
            SubtitleApplyAction::Fix,
            $routing,
            $inventory,
            [$file->key()],
            [],
            [],
            [],
            ['focus' => $file->key()],
            [],
            $file->key(),
            [$file->key() => 'The fix would leave an empty subtitle.'],
        );

        self::assertSame(0, $view['applyCount']);
        self::assertSame('Fix', $view['applyLabel']);
        self::assertSame('The fix would leave an empty subtitle.', $view['refused'][0]['reason']);
        self::assertSame('Nothing can be fixed. Check a subtitle on the left.', $view['footerNote']);
        self::assertSame([], $view['groups']);
    }

    /** @param list<SubtitleSource> $sources */
    private static function inventory(array $sources): SubtitleInventory
    {
        return new SubtitleInventory([new VideoSubtitles(4, self::STEM . '.mkv', 'Show', 1, [4], 'Tide', 3000.0, new SourceFingerprint(1, 1), $sources)], [], [], false);
    }

    /**
     * A movie is named by its title in the list of subtitles that cannot be processed, and a
     * right-to-left title keeps its own direction there, so "סרטים בעברית 4K" reads whole and the
     * track's own label stays after it.
     */
    public function testARefusedTrackOfAMovieIsolatesTheMovieTitle(): void
    {
        $image = SubtitleSourceBuilder::embedded(4, self::STEM . '.avi', uniqueId: '555', streamOrder: 4, title: 'English SDH');
        $movie = new VideoSubtitles(4, '/media/Movies/movie.mkv', 'סרטים בעברית 4K', null, [], '', 3000.0, new SourceFingerprint(1, 1), [$image]);
        $inventory = new SubtitleInventory([$movie], [], [], false);
        $routing = new SubtitleApplyRouting([], [['key' => $image->key(), 'reason' => 'Edit Tracks changes MKV and MP4 files only.']], [], [], $inventory);

        $view = $this->presenter()->present(SubtitleApplyAction::Name, $routing, $inventory, [$image->key()], [], [], []);

        self::assertSame(["\u{2068}סרטים בעברית 4K\u{2069}, English SDH #4"], array_column($view['refused'], 'label'));
        self::assertSame([], $view['groups'], 'The movie has nothing left to process.');
    }

    /**
     * @param list<array{SubtitleSource, SubtitleNameChange}> $items
     * @return array<string, \App\MediaProcessing\Subtitles\Naming\SubtitleNameOutcome>
     */
    private static function preview(array $items, SubtitleInventory $inventory): array
    {
        return (new NameAndLanguagePreview(new SubtitleFileNamer(new SubtitleNameParser(new LanguageUtils()))))->preview($items, $inventory);
    }

    private function presenter(): SubtitleStepPresenter
    {
        return new SubtitleStepPresenter(new LanguageUtils(), new LanguageCatalog(new LanguageUtils()));
    }

    /** An Apply that starts nothing stages nothing. */
    public function testTheStagedNounIsKeptOnlyWhileTheApplyStartsSomething(): void
    {
        $file = SubtitleSourceBuilder::external(4, self::STEM . '.en.srt');
        $inventory = self::inventory([$file]);
        $route = new SubtitleApplyRoute(SubtitleOrigin::External, TaskKeys::of(FixSubtitleFiles::class), 'Fix Subtitle Files', [$file->key()], 1, []);
        $noun = fn(SubtitleApplyRoute ...$routes): string => $this->presenter()->present(
            SubtitleApplyAction::Fix,
            new SubtitleApplyRouting(array_values($routes), [], inventory: $inventory),
            $inventory,
            [$file->key()],
            [],
            [],
            [],
            stagedNoun: 'file',
        )['stagedNoun'];

        self::assertSame(['file', ''], [$noun($route), $noun()]);
    }
}
