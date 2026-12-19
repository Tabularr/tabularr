<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackSelection;

use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\ValueCatalog;
use App\MediaProcessing\Subtitles\PlannedTracks;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;
use App\Tasks\Contracts\Task;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\TrackEdit\TrackRoleDetector;
use App\Tasks\TrackSelection\SubtitleTrackSelectionFactory;
use App\Tasks\TrackSelection\TrackSelector;
use App\Tasks\TrackSelection\TrackTaskOption;
use App\Tasks\User\Audio\ExtractAudio;
use App\Tasks\User\Subtitles\CleanEmbeddedSubtitles;
use App\Tasks\User\Subtitles\ConvertAssToSrt;
use App\Tasks\User\Subtitles\ConvertVttToSrt;
use App\Tasks\User\Subtitles\ExtractSubtitles;
use App\Tasks\User\Subtitles\FixEmbeddedSubtitles;
use App\Tasks\User\Subtitles\RemoveAssTagsFromEmbeddedSrt;
use App\Tasks\User\Subtitles\TrimSubtitlesToVideoDuration;
use App\Web\ValueCatalogs\TrackRoleCatalogProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/** Checks shared declarations, live options and source ordinals across task boundaries. */
final class TrackTaskOptionTest extends TestCase
{
    public function testEightTasksDeclareTheSameGroupAndDefaultsAndRoleCatalog(): void
    {
        $classes = [ConvertAssToSrt::class, ConvertVttToSrt::class, ExtractSubtitles::class, TrimSubtitlesToVideoDuration::class,
            CleanEmbeddedSubtitles::class, FixEmbeddedSubtitles::class, RemoveAssTagsFromEmbeddedSrt::class, ExtractAudio::class];
        foreach ($classes as $class) {
            $task = (new ReflectionClass($class))->getAttributes(Task::class)[0]->newInstance();
            $start = null;
            foreach ($task->optionsSchema as $index => $field) {
                if (is_array($field) && ($field['key'] ?? null) === TrackTaskOption::REQUIRED_ROLES) {
                    $start = $index;
                    break;
                }
            }
            self::assertIsInt($start, $class);
            $declared = array_map(static function (mixed $field): mixed {
                // A task with a long list folds the fields, which changes their place and not their meaning.
                if (is_array($field)) {
                    unset($field['folded']);
                }

                return $field;
            }, array_slice($task->optionsSchema, $start, count(TrackTaskOption::FIELDS)));
            self::assertSame(TrackTaskOption::FIELDS, $declared, $class);
            foreach (TrackTaskOption::DEFAULTS as $key => $value) {
                self::assertSame($value, $task->defaults[$key], $class . ' ' . $key);
            }
        }
        $catalog = new TrackRoleCatalogProvider();
        self::assertSame(ValueCatalog::TrackRole, $catalog->catalog());
        self::assertTrue(ValueCatalog::TrackRole->hidesValues());
        self::assertNull($catalog->library());
        self::assertSame(array_keys(TrackSelector::ROLES), array_map(static fn($entry): string => $entry->value, $catalog->supplied()));
    }

    public function testCsvAndIntegerPositionsNormalizeAndExplicitEmptyListsClearTheRule(): void
    {
        $options = new TaskRunOptions();
        $options->initialize(['track_roles' => ' FORCED , SDH ', 'excluded_track_roles' => ['Commentary'], 'track_positions' => [2, ' LAST ', 2]]);
        $rule = TrackTaskOption::rule($options);
        self::assertSame(['forced', 'sdh'], $rule->requiredRoles);
        self::assertSame(['commentary'], $rule->excludedRoles);
        self::assertSame(['2', 'last'], $rule->positions);
        $options->initialize(['track_roles' => [], 'excluded_track_roles' => [], 'track_positions' => '']);
        self::assertFalse(TrackTaskOption::rule($options)->isActive());
    }

    public function testSourcePositionsSurviveMissingFormatsAndOptionsAreReadForEveryFile(): void
    {
        $track = new SubtitleTrack();
        $track->setId(1);
        $track->setStreamOrder(8);
        $track->setSourcePosition(1, 3);
        $track->setLanguage('en');
        $track->setExtension('srt');
        $tracks = new SubtitleTrackCollection([$track]);
        $options = new TaskRunOptions();
        $factory = new SubtitleTrackSelectionFactory($options, new TrackSelector(new TrackRoleDetector(), new LanguageMatcher(new LanguageUtils()), new LanguageUtils()));
        $options->initialize(['track_positions' => ['1']]);
        self::assertTrue($factory->select($tracks)->tracks->isEmpty());
        $options->initialize(['track_positions' => ['2']]);
        self::assertSame([$track], $factory->select($tracks)->tracks->toArray());
        $options->initialize(['track_positions' => ['last']]);
        self::assertTrue($factory->select($tracks)->tracks->isEmpty());
        $plan = new PlannedTracks([8 => []]);
        self::assertSame([$track], $factory->select($tracks, $plan)->tracks->toArray());
        self::assertStringContainsString(NameMark::fromStars('because the plan *Edit Subtitles* made for this video includes it'), $factory->select($tracks, $plan)->report('Chosen')->toLogLine());
    }

    public function testMalformedRoleAndPositionValuesCannotBroadenTheSelection(): void
    {
        $track = new SubtitleTrack();
        $options = new TaskRunOptions();
        $factory = new SubtitleTrackSelectionFactory($options, new TrackSelector(new TrackRoleDetector(), new LanguageMatcher(new LanguageUtils()), new LanguageUtils()));
        foreach (['track_roles', 'excluded_track_roles', 'track_positions'] as $key) {
            foreach ([true, [[]], ['unknown']] as $raw) {
                $options->initialize([$key => $raw]);
                self::assertTrue($factory->select(new SubtitleTrackCollection([$track]))->tracks->isEmpty());
            }
        }
    }
}
