<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\MediaProcessing\Subtitles\Cleaning\CueTextCorrection;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaningOptions;
use App\Tasks\Execution\Models\SubtitleCleaningTaskOption;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Subtitles\CleanEmbeddedSubtitles;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use App\Tasks\User\Subtitles\ConvertAssToSrt;
use App\Tasks\User\Subtitles\ConvertVttToSrt;
use App\Tasks\User\Subtitles\EmbedSubtitles;
use App\Tasks\User\Subtitles\ExtractSubtitles;
use App\Tasks\User\Subtitles\FixEmbeddedSubtitles;
use App\Tasks\User\Subtitles\FixSubtitleFiles;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Tests\Support\Tasks\TaskKeys;

/**
 * Every task that reaches the cleaner offers the language gate.
 *
 * The ad profile is English and `SubtitleCleanerLanguageCorpusTest` measures what it does
 * to ordinary dialogue elsewhere. The gate itself lives in `SubtitleCleaner`, so a task
 * that forgets the field is still safe by default, and it is a task whose user cannot turn
 * the gate off for a library they curate by hand. This inventory keeps all seven
 * agree.
 */
final class SubtitleCleaningTaskOptionTest extends TestCase
{
    /**
     * The tasks the scan is meant to find, which is what stops the inventory below passing
     * because it found nothing. A new task that cleans belongs in this list and in the
     * field's docblock.
     */
    public function testTheScanFindsEveryTaskThatCleans(): void
    {
        self::assertEqualsCanonicalizing(
            [
                TaskKeys::of(CleanEmbeddedSubtitles::class),
                TaskKeys::of(CleanSubtitleFiles::class),
                TaskKeys::of(ConvertAssToSrt::class),
                TaskKeys::of(ConvertVttToSrt::class),
                TaskKeys::of(EmbedSubtitles::class),
                TaskKeys::of(ExtractSubtitles::class),
                TaskKeys::of(FixEmbeddedSubtitles::class),
                TaskKeys::of(FixSubtitleFiles::class),
            ],
            array_keys(self::tasksThatClean()),
        );
    }

    public function testEveryTaskThatCleansDeclaresTheGate(): void
    {
        $missing = [];
        foreach (self::tasksThatClean() as $id => $definition) {
            $keys = [];
            foreach ($definition->getOptionsSchema() as $field) {
                if (is_array($field) && isset($field['key']) && is_string($field['key'])) {
                    $keys[] = $field['key'];
                }
            }

            if (!in_array(SubtitleCleaningTaskOption::KEY, $keys, true)) {
                $missing[] = $id . ': optionsSchema';
            }
            if (!array_key_exists(SubtitleCleaningTaskOption::KEY, $definition->getDefaultOptions())) {
                $missing[] = $id . ': defaults';
            }
        }

        self::assertSame([], $missing, 'a task that cleans subtitles declares SubtitleCleaningTaskOption::FIELD and its default');
    }

    public function testTheSkippedNoteNamesTheFieldByItsLabel(): void
    {
        self::assertSame(
            'The subtitle is not cleaned. Its language is outside Subtitle Languages to Clean.',
            SubtitleCleaningTaskOption::skippedNote(),
        );
    }

    public function testTheLanguagesDefaultToEnglishAndUntaggedAndCanBeCleared(): void
    {
        self::assertSame(['en', 'enm', 'und'], SubtitleCleaningTaskOption::optionsFrom(self::runOptions([]))->languages);
        self::assertSame(['en', 'eng', 'und'], SubtitleCleaningTaskOption::optionsFrom(self::runOptions(['cleaning_languages' => ['en', 'eng', 'und']]))->languages);
        self::assertSame([], SubtitleCleaningTaskOption::optionsFrom(self::runOptions(['cleaning_languages' => []]))->languages);
    }

    /** A comma-separated value and a blank field keep their meaning through the run options. */
    public function testTextValuesSelectLanguagesOrAllowAll(): void
    {
        self::assertSame([], SubtitleCleaningTaskOption::optionsFrom(self::runOptions(['cleaning_languages' => '']))->languages);
        self::assertSame(['en', 'eng', 'und'], SubtitleCleaningTaskOption::optionsFrom(self::runOptions(['cleaning_languages' => 'en, eng, und']))->languages);
    }

    public function testTheOptionsObjectCarriesTheGateAndTheCleanerDefaults(): void
    {
        $options = SubtitleCleaningTaskOption::optionsFrom(self::runOptions(['cleaning_languages' => []]));

        self::assertSame([], $options->languages);
        self::assertSame(SubtitleCleaningOptions::DEFAULT_PURGE_THRESHOLD, $options->purgeThreshold);
        self::assertSame(SubtitleCleaningOptions::DEFAULT_AD_BLOCK_GAP_SECONDS, $options->adBlockGapSeconds);
        self::assertSame(SubtitleCleaningOptions::DEFAULT_OPENING_GRACE_SECONDS, $options->openingGraceSeconds);
        self::assertSame(CueTextCorrection::cases(), $options->corrections);
        self::assertSame(
            [CueTextCorrection::MusicNotes],
            SubtitleCleaningTaskOption::optionsFrom(self::runOptions([
                'repair_broken_characters' => false,
                'remove_escape_codes' => false,
                'remove_stray_cue_numbers' => false,
                'remove_malformed_timing_lines' => false,
            ]))->corrections,
        );
    }

    /**
     * Clean Subtitle Files, Clean Embedded Subtitles and both Fix tasks declare one checkbox per
     * correction, on by default. Fix keeps them in the closed fold of its Cleaning heading.
     */
    public function testTheCleanAndFixTasksDeclareEveryCorrection(): void
    {
        $registry = new TaskRegistry();
        $keys = array_map(static fn(CueTextCorrection $case): string => $case->value, CueTextCorrection::cases());
        foreach ([TaskKeys::of(CleanSubtitleFiles::class) => 'Text Corrections', TaskKeys::of(CleanEmbeddedSubtitles::class) => 'Text Corrections', TaskKeys::of(FixSubtitleFiles::class) => 'Cleaning', TaskKeys::of(FixEmbeddedSubtitles::class) => 'Cleaning'] as $taskKey => $heading) {
            $definition = $registry->get($taskKey);
            self::assertNotNull($definition, $taskKey);
            $fields = array_values(array_filter(
                $definition->getOptionsSchema(),
                static fn(mixed $field): bool => is_array($field) && in_array($field['key'] ?? null, $keys, true),
            ));

            self::assertSame($keys, array_column($fields, 'key'), $taskKey);
            self::assertSame(array_fill(0, count($keys), 'checkbox'), array_column($fields, 'type'), $taskKey);
            self::assertSame(array_fill(0, count($keys), $heading), array_column($fields, 'heading'), $taskKey);
            self::assertSame($heading === 'Cleaning' ? array_fill(0, count($keys), true) : [], array_column($fields, 'folded'), $taskKey);
            foreach ($keys as $key) {
                self::assertTrue($definition->getDefaultOptions()[$key] ?? null, $taskKey . ' ' . $key);
            }
        }
    }

    /**
     * Advertisements is the first option under Text Corrections in both Clean tasks, in view,
     * and every option of the ad cleaning folds away under it: the patterns, the two string
     * lists, and the removal score, gap, and grace where a task shows them. In both Fix tasks every cleaning option
     * folds away under Subtitle Cleaning as well.
     */
    public function testEveryAdOptionFoldsAwayUnderAdvertisements(): void
    {
        $registry = new TaskRegistry();
        $adKeys = [
            ...array_column(SubtitleCleaningTaskOption::REGEX_CATEGORY_FIELDS, 'key'),
            SubtitleCleaningOptions::STRINGS_TO_KEEP,
            SubtitleCleaningOptions::STRINGS_TO_REMOVE,
        ];
        foreach ([CleanSubtitleFiles::class, CleanEmbeddedSubtitles::class, FixSubtitleFiles::class, FixEmbeddedSubtitles::class] as $class) {
            $definition = $registry->get(TaskKeys::of($class));
            self::assertNotNull($definition, $class);
            $schema = array_values(array_filter($definition->getOptionsSchema(), is_array(...)));
            $dependsOn = [];
            $schemaKeys = [];
            foreach ($schema as $field) {
                $key = is_string($field['key'] ?? null) ? $field['key'] : '';
                $schemaKeys[] = $key;
                if (is_string($field['depends_on'] ?? null)) {
                    $dependsOn[$key] = $field['depends_on'];
                }
            }
            $isFix = in_array($class, [FixSubtitleFiles::class, FixEmbeddedSubtitles::class], true);
            // Clean Subtitle Files alone shows the removal score, gap, and grace.
            $thresholds = array_values(array_intersect(['purge_threshold', 'ad_block_gap_seconds', 'opening_grace_seconds'], $schemaKeys));
            $keys = [...$adKeys, ...$thresholds];

            foreach ($keys as $key) {
                self::assertContains(SubtitleCleaningOptions::ADVERTISEMENTS, self::switchesOver($key, $dependsOn), $class . ' ' . $key);
            }
            $ads = array_values(array_filter($schema, static fn(array $field): bool => ($field['key'] ?? null) === SubtitleCleaningOptions::ADVERTISEMENTS))[0] ?? [];
            self::assertSame('Advertisements', $ads['label'] ?? null, $class);
            // A fix cleans only when a person turns Subtitle Cleaning on, so its Advertisements is off and in Advanced.
            self::assertSame($isFix, $ads['folded'] ?? false, $class . ($isFix ? ' folds' : ' keeps') . ' Advertisements ' . ($isFix ? 'into Advanced.' : 'in view.'));
            self::assertSame(!$isFix, $definition->getDefaultOptions()[SubtitleCleaningOptions::ADVERTISEMENTS] ?? null, $class);
            if ($isFix) {
                $cleaning = [...$keys, SubtitleCleaningOptions::ADVERTISEMENTS, SubtitleCleaningTaskOption::KEY,
                    ...array_map(static fn(CueTextCorrection $case): string => $case->value, CueTextCorrection::cases())];
                foreach ($cleaning as $key) {
                    self::assertContains(SubtitleCleaningTaskOption::FIX_MASTER, self::switchesOver($key, $dependsOn), $class . ' ' . $key);
                }
                continue;
            }
            $corrections = array_values(array_filter($schema, static fn(array $field): bool => ($field['heading'] ?? null) === 'Text Corrections'));
            self::assertSame(SubtitleCleaningOptions::ADVERTISEMENTS, $corrections[0]['key'] ?? null, $class . ' puts Advertisements first.');
        }
    }

    /**
     * The switches a field hangs under, nearest first.
     *
     * @param array<string, string> $dependsOn
     * @return list<string>
     */
    private static function switchesOver(string $key, array $dependsOn): array
    {
        $chain = [];
        $parent = $dependsOn[$key] ?? null;
        while ($parent !== null && !in_array($parent, $chain, true)) {
            $chain[] = $parent;
            $parent = $dependsOn[$parent] ?? null;
        }

        return $chain;
    }

    /**
     * The registered tasks whose source calls the cleaner, by any of the routes: the cleaner
     * itself, the workflow's sidecar method, or one of the three extract pipelines. The fix
     * pipeline cleans through the Fix preview when Clean Before Fixing is on.
     *
     * @return array<string, TaskDefinition>
     */
    private static function tasksThatClean(): array
    {
        $found = [];
        foreach ((new TaskRegistry())->all() as $id => $definition) {
            $className = $definition->getClassName();
            if (!class_exists($className)) {
                continue;
            }

            $file = (new ReflectionClass($className))->getFileName();
            if ($file === false) {
                continue;
            }

            $source = (string) file_get_contents($file);
            if (self::sourceCleans($source)) {
                $found[$id] = $definition;
            }
        }

        ksort($found);

        return $found;
    }

    /** An extraction callback chooses its processing, so only the fixer callback implies cleaning. */
    public function testAnExtractionCallbackDoesNotImplyCleaning(): void
    {
        self::assertFalse(self::sourceCleans('$workflow->extractFixEmbed($file, $tracks, null, $converter->convert(...));'));
        self::assertTrue(self::sourceCleans('use App\\MediaProcessing\\Subtitles\\Fixing\\EmbeddedSubtitleFixer; $workflow->extractFixEmbed($file, $tracks, null, $fixer->fix(...));'));
        self::assertTrue(self::sourceCleans('$workflow->extractCleanEmbed($file);'));
    }

    /** The direct cleaning routes and the extraction route whose callback uses the subtitle fixer. */
    private static function sourceCleans(string $source): bool
    {
        return preg_match('/->(cleanSubtitle|extractCleanEmbed|extractConvertCleanEmbed)\(/', $source) === 1
            || (str_contains($source, '->extractFixEmbed(') && str_contains($source, 'App\\MediaProcessing\\Subtitles\\Fixing\\EmbeddedSubtitleFixer'));
    }

    /** @param array<string, mixed> $options */
    private static function runOptions(array $options): TaskRunOptions
    {
        $runOptions = new TaskRunOptions();
        $runOptions->initialize($options);

        return $runOptions;
    }
}
