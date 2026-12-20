<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution\Models;

use App\Config\Cli\OptionSpec;
use App\Config\Cli\OptionSpecRegistry;
use App\Core\Logging\LoggerInterface;
use App\Tasks\Execution\LaunchOptionSanitizer;
use App\Tasks\Execution\Models\MasterOptions;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\SavedTaskOptions;
use App\Tasks\Execution\TaskOptionHistory;
use App\Tasks\Execution\TaskPresetOptionsValidator;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Manage\SplitMultiEpisodeFile;
use App\Web\Presenters\TaskDefinitionPresenter;
use PHPUnit\Framework\TestCase;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Tasks\TaskKeys;

/**
 * Only Split Multi-Episode Files has Split Evenly When No Break Is Found, as an option of its own.
 * Its key is the one it had as Allow Unconfirmed Cuts, so a saved set of options and a script that
 * calls the API keep it on.
 */
final class SplitEvenlyOptionTest extends TestCase
{
    private const string KEY = 'allow_unconfirmed_cuts';

    /** The option Search for Weaker Signs had, which every run does by itself now. */
    private const string RETIRED_KEY = 'search_for_weaker_signs';

    public function testOnlySplitMultiEpisodeFileDeclaresIt(): void
    {
        $presenter = new TaskDefinitionPresenter(RunOptionsFactory::with([]));
        $declaring = [];
        foreach ((new TaskRegistry())->all() as $key => $definition) {
            if (array_key_exists(self::KEY, LaunchOptionSanitizer::fieldsByKey($definition))) {
                $declaring[] = $key;
            }
            self::assertSame(
                array_key_exists(self::KEY, LaunchOptionSanitizer::fieldsByKey($definition)),
                in_array(self::KEY, self::keysOf($presenter->presentForApi($definition)), true),
                $definition->getLabel(),
            );
        }

        self::assertSame([TaskKeys::of(SplitMultiEpisodeFile::class)], $declaring);
    }

    /** It is off until a person turns it on, and the panel folds it away. */
    public function testItIsOffAndFoldedOnSplitMultiEpisodeFile(): void
    {
        $split = (new TaskRegistry())->get(TaskKeys::of(SplitMultiEpisodeFile::class));
        self::assertInstanceOf(TaskDefinition::class, $split);
        $field = LaunchOptionSanitizer::fieldsByKey($split)[self::KEY];

        self::assertSame('Split Evenly When No Break Is Found', $field['label'] ?? null);
        self::assertTrue($field['folded'] ?? null);
        self::assertFalse($split->getDefaultOptions()[self::KEY] ?? null);
        self::assertSame(
            'A file where the task finds no place to cut is split into equal parts, such as in half for two episodes. Where it finds only some of the cuts, only the missing ones are placed evenly. When this is off, the file is not split, and you can choose the cuts yourself from its row.',
            $field['description'] ?? null,
        );
    }

    /** A launch and a preset of Split keep it, and no other task takes it. */
    public function testALaunchOfAnotherTaskDropsIt(): void
    {
        $sanitizer = new LaunchOptionSanitizer(self::createStub(LoggerInterface::class));
        $validator = new TaskPresetOptionsValidator();
        foreach ((new TaskRegistry())->all() as $key => $definition) {
            $isSplit = $key === TaskKeys::of(SplitMultiEpisodeFile::class);

            self::assertSame($isSplit ? [self::KEY => true] : [], $sanitizer->sanitize([self::KEY => 'true'], $definition), $definition->getLabel());
            self::assertSame($isSplit ? [self::KEY => true] : [], $validator->check([self::KEY => true], $definition)->options, $definition->getLabel());
        }
    }

    /** The panel, the API, and the command line offer no option for the weaker signs. */
    public function testNoTaskDeclaresTheOptionForTheWeakerSigns(): void
    {
        foreach ((new TaskRegistry())->all() as $definition) {
            self::assertArrayNotHasKey(self::RETIRED_KEY, LaunchOptionSanitizer::fieldsByKey($definition), $definition->getLabel());
            self::assertArrayNotHasKey(self::RETIRED_KEY, $definition->getDefaultOptions(), $definition->getLabel());
        }
    }

    /**
     * A preset, a schedule, a trigger, and a queued run read their saved options with forRun(), a
     * run in the history and its defaults with the other two, so each is read without the option
     * that went away and keeps the even split it was saved with.
     */
    public function testASavedSetReadsWithoutTheRetiredOptionAndKeepsTheEvenSplit(): void
    {
        $split = (new TaskRegistry())->get(TaskKeys::of(SplitMultiEpisodeFile::class));
        self::assertInstanceOf(TaskDefinition::class, $split);
        $saved = [self::KEY => true, self::RETIRED_KEY => true, 'intro_padding_seconds' => 10];
        $read = [self::KEY => true, 'intro_padding_seconds' => 10];

        self::assertSame($read, SavedTaskOptions::forRun($split, $saved, TaskOptionHistory::VERSION));
        self::assertSame($read, SavedTaskOptions::forRun($split, $saved, TaskOptionHistory::VERSION, false), 'A schedule that runs presets reads the same.');
        self::assertSame($read, SavedTaskOptions::asRan($split, $saved));
        self::assertSame([], SavedTaskOptions::forRun($split, [self::RETIRED_KEY => false], 0));
        self::assertSame(
            [self::KEY => ['value' => false, 'source' => 'task']],
            SavedTaskOptions::recordedDefaults($split, [self::KEY => ['value' => false, 'source' => 'task'], self::RETIRED_KEY => ['value' => false, 'source' => 'task']]),
        );
    }

    /** The old shared option is gone from the panel, the API, and the command line. */
    public function testNoSharedForceOptionIsLeft(): void
    {
        self::assertNotContains('force', MasterOptions::keys());
        self::assertNotContains('force', array_map(static fn(OptionSpec $spec): string => $spec->cliKey, (new OptionSpecRegistry())->all()));
        foreach ((new TaskRegistry())->all() as $definition) {
            self::assertArrayNotHasKey('force', LaunchOptionSanitizer::fieldsByKey($definition), $definition->getLabel());
        }
    }

    /**
     * @param array<array-key, mixed> $payload
     * @return list<string>
     */
    private static function keysOf(array $payload): array
    {
        $schema = is_array($payload['options_schema'] ?? null) ? $payload['options_schema'] : [];

        return array_values(array_filter(array_column($schema, 'key'), is_string(...)));
    }
}
