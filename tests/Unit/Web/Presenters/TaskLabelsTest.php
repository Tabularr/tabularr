<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Connections\Registry\ConnectionRole;
use App\Core\Utils\NameMark;
use App\Tasks\Contracts\Task;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\Models\TaskEffect;
use App\Tasks\Execution\Models\TaskOrigin;
use App\Tasks\Execution\TaskClassScanner;
use App\Tasks\Execution\TaskConnectionPreflight;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Convert\EditTracks;
use App\Tasks\User\Fix\RebuildFrameCountMetadata;
use App\Tasks\User\Manage\RenameFiles;
use App\Tasks\User\Manage\UpdateMediaManagerFileLanguages;
use App\Tasks\User\Metadata\RemovePlexmatchFiles;
use App\Tasks\User\Rename\RenameFromMediaInfo;
use App\Tasks\User\Rename\RenameFromTemplate;
use App\Web\Presenters\ScriptTaskBadge;
use App\Web\Presenters\TaskDefinitionPresenter;
use App\Web\Presenters\TaskLabels;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\RunOptionsFactory;
use Tests\Support\StubConnectionRegistry;

/**
 * A task's labels lead with its effect, add the markers that apply, and reach Run Task in
 * both the summary and the panel payload.
 */
final class TaskLabelsTest extends TestCase
{
    public function testAnIrreversibleLossyExperimentalScriptCarriesEveryLabelInOrder(): void
    {
        $labels = TaskLabels::of(self::definition(keepsNoCopy: true, lossy: true, experimental: 'New cut detection.', script: true));

        self::assertSame([
            ['text' => 'Irreversible', 'tone' => 'danger', 'title' => TaskEffect::Irreversible->description()],
            ['text' => TaskLabels::LOSSY, 'tone' => 'warning', 'title' => TaskLabels::LOSSY_TITLE],
            ['text' => TaskLabels::EXPERIMENTAL, 'tone' => 'warning', 'title' => 'New cut detection.'],
            ['text' => ScriptTaskBadge::TEXT, 'tone' => 'muted', 'title' => ScriptTaskBadge::TITLE],
        ], $labels);
    }

    /**
     * A deprecated task says so after Experimental, with its reason on hover, so a person sees
     * before running it that it is kept only for those who already use it.
     */
    public function testADeprecatedTaskCarriesTheDeprecatedLabelAfterExperimental(): void
    {
        $labels = TaskLabels::of(self::definition(experimental: 'New.', deprecated: 'Nothing hands it back.'));

        self::assertSame(
            [['text' => TaskLabels::EXPERIMENTAL, 'tone' => 'warning', 'title' => 'New.'], ['text' => TaskLabels::DEPRECATED, 'tone' => 'warning', 'title' => 'Nothing hands it back.']],
            array_slice($labels, 1),
        );
        self::assertSame('Deprecated', TaskLabels::DEPRECATED);
    }

    /** The task that sets audio languages by hand in Sonarr or Radarr is deprecated, because nothing can hand them back to the file. */
    public function testSetAudioLanguagesInMediaManagerIsDeprecated(): void
    {
        $task = new \ReflectionClass(UpdateMediaManagerFileLanguages::class)->getAttributes(Task::class)[0]->newInstance();

        self::assertSame('Sonarr and Radarr keep a hand-set language, and no request hands it back to the file.', $task->deprecated);
    }

    public function testReportOnlyRecedesAndAPlainEffectReadsNeutral(): void
    {
        self::assertSame('muted', TaskLabels::of(self::definition(writesFiles: false))[0]['tone']);
        self::assertSame(['Modifies', 'neutral'], [TaskLabels::of(self::definition())[0]['text'], TaskLabels::of(self::definition())[0]['tone']]);
    }

    /**
     * A task that deletes only files Tabularr wrote says so in its effect, and no file of the
     * library goes, so it shows no red Removes Files, even where it names the files it takes out.
     */
    public function testATaskThatDeletesOnlyTabularrsOwnFilesShowsNoRedRemovesFiles(): void
    {
        $texts = array_column(TaskLabels::of(self::definition(deletesWrittenFiles: true, takesFilesOut: true)), 'text');

        self::assertSame([TaskEffect::RemovesFiles->label()], $texts);
        self::assertContains(TaskLabels::REMOVES_FILES, array_column(TaskLabels::of(self::definition(takesFilesOut: true)), 'text'));
        self::assertContains(TaskLabels::REMOVES_FILES, array_column(TaskLabels::of(self::definition(deletesWrittenFiles: true, removesFiles: true)), 'text'));
    }

    /** A script that says only that it takes files out keeps its label with a plain sentence, and one that says more shows its own. */
    public function testAScriptThatTakesFilesOutShowsAGeneralSentenceUntilItDeclaresItsOwn(): void
    {
        $general = array_column(TaskLabels::of(self::definition(script: true, takesFilesOut: true)), 'title', 'text');
        $own = array_column(TaskLabels::of(self::definition(script: true, takesFilesOut: true, removesFilesTitle: 'Moves the samples to the trash.')), 'title', 'text');

        self::assertSame('Can remove files or folders from the library.', $general[TaskLabels::REMOVES_FILES]);
        self::assertSame('Moves the samples to the trash.', $own[TaskLabels::REMOVES_FILES]);
    }

    public function testRemovePlexmatchFilesShowsItsEffectAndNoRedRemovesFiles(): void
    {
        $scanner = new TaskClassScanner();
        $attribute = $scanner->getAttribute(RemovePlexmatchFiles::class);
        self::assertNotNull($attribute);

        self::assertSame(
            [['text' => 'Removes files', 'tone' => 'neutral', 'title' => 'Deletes files that Tabularr wrote and leaves the videos as they are.']],
            TaskLabels::of(TaskRegistry::fromAttribute(RemovePlexmatchFiles::class, $attribute)),
        );
    }

    public function testASystemTaskHasNoEffectLabel(): void
    {
        self::assertSame([], TaskLabels::of(self::definition(scope: TaskDefinition::SCOPE_SYSTEM)));
    }

    public function testThePanelAndTheSummaryCarryTheLabels(): void
    {
        $presenter = new TaskDefinitionPresenter(RunOptionsFactory::with([]));
        $definition = self::definition(lossy: true);

        self::assertSame(TaskLabels::of($definition), $presenter->present($definition)['labels']);
        self::assertSame(TaskLabels::of($definition), $presenter->presentSummaries([$definition])[0]['labels']);
        self::assertArrayNotHasKey('labels', $presenter->presentForApi($definition));
    }

    public function testTheConnectedServicesFollowTheOtherLabelsInTheirOwnColor(): void
    {
        $labels = TaskLabels::of(self::definition(lossy: true), [
            ['type' => 'sonarr', 'label' => 'Sonarr'],
            ['type' => 'radarr', 'label' => 'Radarr'],
        ]);

        self::assertSame([TaskLabels::LOSSY, 'Sonarr', 'Radarr'], array_slice(array_column($labels, 'text'), 1));
        self::assertSame(['text' => 'Sonarr', 'tone' => 'neutral', 'title' => 'Works through your Sonarr connection.', 'color' => 'sonarr'], $labels[2]);
        self::assertArrayNotHasKey('color', $labels[1]);
    }

    public function testThePickerReadsTheConnectedLabelsAndWhyATaskCannotRun(): void
    {
        $definition = self::definition(connections: [ConnectionRole::MediaManager]);
        $connected = new TaskDefinitionPresenter(
            RunOptionsFactory::with([]),
            connectionPreflight: new TaskConnectionPreflight(StubConnectionRegistry::withTypes('radarr')->providers()),
        );
        $missing = new TaskDefinitionPresenter(
            RunOptionsFactory::with([]),
            connectionPreflight: new TaskConnectionPreflight(StubConnectionRegistry::empty()->providers()),
        );

        $labels = $connected->presentSummaries([$definition])[0]['labels'];
        self::assertIsArray($labels);
        self::assertContains(['text' => 'Radarr', 'tone' => 'neutral', 'title' => 'Works through your Radarr connection.', 'color' => 'radarr'], $labels);
        self::assertSame('', $connected->present($definition)['connection_refusal']);
        self::assertSame('', $connected->present($definition)['connection_fix']);
        self::assertSame('No Radarr, Sonarr, or Lidarr is connected', $missing->presentSummaries([$definition])[0]['connection_refusal']);
        self::assertSame('Add one', $missing->presentSummaries([$definition])[0]['connection_fix']);
    }

    /**
     * Each task that waits for a file's Detailed MediaInfo, with the tooltip its own class
     * declares, which says when it waits.
     *
     * @return iterable<string, array{class-string, string}>
     */
    public static function tasksThatWaitForDetailedMediaInfo(): iterable
    {
        yield 'Edit Tracks' => [EditTracks::class, NameMark::fromStars("Waits for a file's *Detailed MediaInfo* before it edits the file, because a recipe can pick a track by its codec, channels, bit rate, or HDR format, and a fast read can get those wrong.")];
        yield 'Rebuild Frame Count Metadata' => [RebuildFrameCountMetadata::class, NameMark::fromStars("Waits for a file's *Detailed MediaInfo* before it rebuilds the file, because a fast read can leave the frame count empty for a file that has one.")];
        yield 'Rename from Template' => [RenameFromTemplate::class, "Waits for a file's Detailed MediaInfo before it renames the file when the template has an audio codec, audio channels, or dynamic range token, because a fast read can get those wrong. A token that names a column, such as the frame rate, waits too."];
        yield 'Rename Files' => [RenameFiles::class, "Waits for a file's Detailed MediaInfo before it renames the file by a template that has an audio codec, audio channels, or dynamic range token, because a fast read can get those wrong. A token that names a column, such as the frame rate, waits too."];
        yield 'Rename from MediaInfo' => [RenameFromMediaInfo::class, NameMark::fromStars("Waits for a file's *Detailed MediaInfo* before it renames the file while *Update Audio Tag* is on, because a fast read can give DTS for a DTS-HD Master Audio track and TrueHD for a TrueHD track with Atmos.")];
    }

    /**
     * The label informs and warns of nothing, so it takes the Script label's muted tone, and it
     * comes from the class through the interface the class implements, so no list is kept by hand.
     *
     * @param class-string $class
     */
    #[DataProvider('tasksThatWaitForDetailedMediaInfo')]
    public function testATaskThatWaitsForDetailedMediaInfoSaysSoWithItsOwnTooltip(string $class, string $title): void
    {
        $labels = TaskLabels::of(self::definition(className: $class), [['type' => 'sonarr', 'label' => 'Sonarr']]);

        self::assertSame(['text' => 'Detailed MediaInfo', 'tone' => 'muted', 'title' => $title], $labels[1]);
        self::assertSame('Sonarr', $labels[2]['text'], 'The connected services follow the label.');
    }

    public function testATaskThatNeverWaitsForDetailedMediaInfoHasNoSuchLabel(): void
    {
        self::assertNotContains(TaskLabels::DETAILED_MEDIAINFO, array_column(TaskLabels::of(self::definition(className: UpdateMediaManagerFileLanguages::class)), 'text'));
        self::assertNotContains(TaskLabels::DETAILED_MEDIAINFO, array_column(TaskLabels::of(self::definition()), 'text'));
    }

    /** @param list<ConnectionRole> $connections */
    private static function definition(
        bool $writesFiles = true,
        bool $keepsNoCopy = false,
        bool $lossy = false,
        string $experimental = '',
        string $deprecated = '',
        bool $script = false,
        string $scope = TaskDefinition::SCOPE_USER,
        array $connections = [],
        string $className = 'App\Tasks\User\MyTask',
        bool $deletesWrittenFiles = false,
        bool $takesFilesOut = false,
        bool $removesFiles = false,
        string $removesFilesTitle = '',
    ): TaskDefinition {
        return new TaskDefinition(
            key: 'a1b2c3d4',
            className: $className,
            label: 'My Task',
            description: '',
            canRunParallel: false,
            allowDuplicateWhileRunning: false,
            parallelLimit: 1,
            scope: $scope,
            optionsSchema: [],
            defaultOptions: [],
            mutatesFiles: $writesFiles,
            writesFiles: $writesFiles,
            origin: $script ? TaskOrigin::Script : TaskOrigin::BuiltIn,
            scriptFile: $script ? 'MyTask.php' : null,
            lossy: $lossy,
            keepsNoCopy: $keepsNoCopy,
            experimental: $experimental,
            deprecated: $deprecated,
            requiredConnections: $connections,
            deletesWrittenFiles: $deletesWrittenFiles,
            removesFiles: $removesFiles,
            takesFilesOut: $takesFilesOut,
            removesFilesTitle: $removesFilesTitle,
        );
    }
}
