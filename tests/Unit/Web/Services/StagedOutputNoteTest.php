<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Config\Config;
use App\MediaProcessing\Subtitles\Inventory\SubtitleOrigin;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\SubtitleApply\SubtitleApplyAction;
use App\Tasks\SubtitleApply\SubtitleApplyRoute;
use App\Tasks\User\Audio\FixAudioDelay;
use App\Tasks\User\Convert\EditTracks;
use App\Tasks\User\Manage\JoinVideoParts;
use App\Web\Presenters\OptionName;
use App\Web\Services\StagedOutputNote;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Web\CheckedViewRenderer;

final class StagedOutputNoteTest extends TestCase
{
    /**
     * Which files each action's own tasks hold, so a task that starts or stops staging fails here.
     *
     * @return iterable<string, array{SubtitleApplyAction, list<SubtitleOrigin>, list<string>, string}>
     */
    public static function applies(): iterable
    {
        $file = SubtitleOrigin::External;
        $track = SubtitleOrigin::Embedded;
        yield 'clean files' => [SubtitleApplyAction::Clean, [$file], [], 'file'];
        yield 'clean tracks' => [SubtitleApplyAction::Clean, [$track], ['mkv'], 'video'];
        yield 'clean both' => [SubtitleApplyAction::Clean, [$file, $track], ['mkv'], 'file'];
        yield 'fix files' => [SubtitleApplyAction::Fix, [$file], [], 'file'];
        yield 'fix both' => [SubtitleApplyAction::Fix, [$file, $track], ['mkv'], 'file'];
        yield 'sync files' => [SubtitleApplyAction::Sync, [$file], [], 'file'];
        yield 'sync tracks' => [SubtitleApplyAction::Sync, [$track], ['mp4'], 'video'];
        yield 'convert files' => [SubtitleApplyAction::Convert, [$file], [], 'file'];
        yield 'convert tracks' => [SubtitleApplyAction::Convert, [$track], ['mkv'], 'video'];
        yield 'cover' => [SubtitleApplyAction::Cover, [$file], [], 'file'];
        yield 'extract' => [SubtitleApplyAction::Extract, [$track], ['mkv'], ''];
        yield 'embed' => [SubtitleApplyAction::Embed, [$file], [], 'file'];
        yield 'label files' => [SubtitleApplyAction::Name, [$file], [], ''];
        yield 'label tracks of an MKV, changed in place' => [SubtitleApplyAction::Name, [$track], ['mkv'], ''];
        yield 'label tracks of an MP4' => [SubtitleApplyAction::Name, [$track], ['mkv', 'mp4'], 'video'];
        yield 'label tracks of an M4V' => [SubtitleApplyAction::Name, [$track], ['m4v'], 'video'];
        yield 'label tracks of an AVI, which becomes an MKV' => [SubtitleApplyAction::Name, [$track], ['avi'], 'video'];
        yield 'trash files' => [SubtitleApplyAction::Trash, [$file], [], ''];
        yield 'trash tracks of an MKV' => [SubtitleApplyAction::Trash, [$track], ['mkv'], 'video'];
        yield 'nothing' => [SubtitleApplyAction::Fix, [], [], ''];
    }

    /**
     * @param list<SubtitleOrigin> $kinds
     * @param list<string> $containers
     */
    #[DataProvider('applies')]
    public function testTheNounNamesWhatWaits(SubtitleApplyAction $action, array $kinds, array $containers, string $expected): void
    {
        $routes = array_map(static fn(SubtitleOrigin $kind): SubtitleApplyRoute => new SubtitleApplyRoute(
            $kind,
            TaskKeys::of($action->taskClass($kind)),
            'Task',
            ['key'],
            1,
            $kind === SubtitleOrigin::Embedded ? ['entries' => array_map(static fn(string $container): array => ['container' => $container], $containers)] : [],
        ), $kinds);

        self::assertSame($expected, self::note(false)->noun($action, $routes));
        self::assertSame('', self::note(true)->noun($action, $routes), 'With Finished Output set to Install nothing waits.');
        // An Apply that Open in Edit Subtitles opened runs Always Wait whatever the setting says.
        self::assertSame($expected, self::note(true)->noun($action, $routes, replacesStaged: true));
    }

    public function testEditTracksCanStage(): void
    {
        self::assertTrue((new TaskRegistry())->forClass(EditTracks::class)?->stagesOutput());
        self::assertSame([true, false], [self::note(false)->isOn(), self::note(true)->isOn()]);
    }

    /**
     * A task's declared Finished Output default comes after the setting, so Join Video Parts, which
     * declares it off, keeps its joined file in Staged Files whatever the setting is, a task that
     * declares none follows the setting, and a task that stages nothing holds nothing.
     */
    public function testATasksOwnDefaultComesAfterTheSetting(): void
    {
        $registry = new TaskRegistry();
        $join = $registry->keyFor(\App\Tasks\User\Manage\JoinVideoParts::class);
        $tracks = $registry->keyFor(EditTracks::class);

        self::assertTrue(self::note(true)->holdsOutputOf($join));
        self::assertTrue(self::note(false)->holdsOutputOf($join));
        self::assertFalse(self::note(true)->holdsOutputOf($tracks));
        self::assertTrue(self::note(false)->holdsOutputOf($tracks));
        self::assertFalse(self::note(false)->holdsOutputOf($registry->keyFor(\App\Tasks\User\Rename\RenameToEpisodeOrder::class)));
    }

    /**
     * A Label change writes the labels of an MKV into the file at once and any other video anew, so
     * the note says how many files each is.
     */
    public function testALabelChangeCountsTheVideosThatWaitAndThoseWrittenAtOnce(): void
    {
        $routes = [self::labels(['mkv', 'mp4', 'mkv'])];

        self::assertSame(['waits' => 1, 'atOnce' => 2], self::note(false)->labelCounts(SubtitleApplyAction::Name, $routes));
        self::assertSame(['waits' => 0, 'atOnce' => 1], self::note(false)->labelCounts(SubtitleApplyAction::Name, [self::labels(['mkv'])]));
        self::assertSame(['waits' => 0, 'atOnce' => 0], self::note(true)->labelCounts(SubtitleApplyAction::Name, $routes), 'Nothing waits under Automatic, so there is nothing to except.');
        self::assertSame(['waits' => 0, 'atOnce' => 0], self::note(false)->labelCounts(SubtitleApplyAction::Name, $routes, replacesStaged: true));
        self::assertSame(['waits' => 0, 'atOnce' => 0], self::note(false)->labelCounts(SubtitleApplyAction::Trash, $routes));
    }

    /** @param list<string> $containers */
    private static function labels(array $containers): SubtitleApplyRoute
    {
        return new SubtitleApplyRoute(SubtitleOrigin::Embedded, TaskKeys::of(EditTracks::class), 'Edit Tracks', ['key'], count($containers), ['entries' => array_map(static fn(string $container): array => ['container' => $container], $containers)]);
    }

    /** @return iterable<string, array{string, int, int, string}> */
    public static function sentences(): iterable
    {
        yield 'one kind that waits needs no count' => ['video', 0, 0, 'Each new video waits in Staged Files, because Finished Output is Always Wait.'];
        yield 'one kind written at once' => ['', 0, 3, 'Edits that change only the titles, languages, or flags of an MKV are written into the file right away. File History can restore the old ones.'];
        yield 'one of each' => ['video', 1, 1, '1 new video waits in Staged Files, because Finished Output is Always Wait. 1 MKV gets only new titles, languages, or flags, which are written into the file right away. File History can restore the old ones.'];
        yield 'several of each' => ['video', 2, 3, '2 new videos wait in Staged Files, because Finished Output is Always Wait. 3 MKV files get only new titles, languages, or flags, which are written into the files right away. File History can restore the old ones.'];
    }

    #[DataProvider('sentences')]
    public function testTheNoteSaysWhatWaitsAndWhatIsWrittenAtOnce(string $noun, int $waits, int $atOnce, string $expected): void
    {
        self::assertSame($expected, OptionName::plain(StagedOutputNote::html($noun, $waits, $atOnce)));
    }

    /** Edit Tracks draws every form at once, each number in an element its script writes. */
    public function testEditTracksGetsEveryFormWithItsNumbersMarked(): void
    {
        $forms = StagedOutputNote::forms(false);

        self::assertSame(['waits', 'at-once', 'waits-one-at-once-one', 'waits-one-at-once-many', 'waits-many-at-once-one', 'waits-many-at-once-many'], array_keys($forms));
        foreach (array_slice($forms, 2) as $name => $html) {
            self::assertStringContainsString('<span data-staged-waits>', $html, $name);
            self::assertStringContainsString('<span data-staged-at-once>', $html, $name);
        }
        self::assertSame(['waits' => StagedOutputNote::html('video', replaces: true)], StagedOutputNote::forms(true), 'A dialog opened from Staged Files says no more than before.');
    }

    /** Join Video Parts keeps Always Wait, and Fix Audio Sync Delay takes it from a stricter setting. */
    public function testATaskTakesTheStricterValue(): void
    {
        $registry = new TaskRegistry();

        self::assertTrue(self::note(false)->holdsOutputOf($registry->keyFor(FixAudioDelay::class)));
        self::assertFalse(self::note(true)->holdsOutputOf($registry->keyFor(FixAudioDelay::class)));
        self::assertTrue(self::note(true)->holdsOutputOf($registry->keyFor(JoinVideoParts::class)));
    }

    public function testTheSentenceNamesThePageAndTheOption(): void
    {
        self::assertSame(
            'Each new video waits in <span class="option-name">Staged Files</span>, because <span class="option-name">Finished Output</span> is <span class="option-name">Always Wait</span>.',
            (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/_staged-output-note.php', ['stagedNoun' => 'video']),
        );
    }

    /** An Apply that Open in Edit Subtitles opened replaces the output it was opened from. */
    public function testTheSentenceOfAnApplyThatReplacesAStagedOutput(): void
    {
        self::assertSame(
            'The new file takes the place of the output waiting in <span class="option-name">Staged Files</span>.',
            (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/_staged-output-note.php', ['stagedNoun' => 'file', 'stagedReplaces' => true]),
        );
    }

    private static function note(bool $autoAccept): StagedOutputNote
    {
        $config = self::createStub(Config::class);
        $config->method('settingString')->willReturnCallback(static fn(string $key): string => $key === 'tasks.default_finished_output' ? ($autoAccept ? 'install' : 'always-wait') : '');

        return new StagedOutputNote($config, new TaskRegistry());
    }
}
