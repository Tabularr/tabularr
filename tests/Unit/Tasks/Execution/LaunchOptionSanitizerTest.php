<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Tasks\Execution\LaunchOptionSanitizer;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Check\CheckVideoTruncation;
use App\Tasks\User\Manage\DeleteTitle;
use App\Tasks\User\Manage\ImportFiles;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Tasks\TaskKeys;

/**
 * Launch-option sanitization: the task's own schema is the whitelist.
 *
 * A key the task does not declare never reaches Config, and every declared key reaches the
 * task as its declared type. TaskHandler and both CLI executors share this one step.
 */
final class LaunchOptionSanitizerTest extends TestCase
{
    public function testOnlyAdjustedNumbersProduceAClampWarning(): void
    {
        $logger = new SpyLogger();
        $sanitizer = new LaunchOptionSanitizer($logger);
        $definition = $this->definition([['key' => 'ratio', 'type' => 'number', 'step' => 0.25, 'min' => 0.5, 'max' => 2.5]], false);
        self::assertSame(['ratio' => 0.5], $sanitizer->sanitize(['ratio' => '0.1'], $definition));
        self::assertSame(['ratio' => 2.5], $sanitizer->sanitize(['ratio' => '3.1'], $definition));
        self::assertSame(['ratio' => 1.25], $sanitizer->sanitize(['ratio' => '1.25'], $definition));
        self::assertSame([
            'Clamped option "ratio" for task Demo: 0.1 -> 0.5.',
            'Clamped option "ratio" for task Demo: 3.1 -> 2.5.',
        ], $logger->messagesAt(LogLevel::Warning));
    }

    public function testSchemaKeysAndTypesAreTrimmedAndListsArePacked(): void
    {
        $schema = [
            9 => ['key' => ' count ', 'type' => ' number ', 'min' => 2, 'max' => 8],
            12 => ['key' => 'steps', 'type' => 'ordered-list'],
        ];
        self::assertSame(['count' => 8, 'steps' => ['First', 'Second']], $this->sanitize([
            'count' => '20', 'steps' => [4 => ' First ', 6 => '', 8 => 'Second'],
        ], $schema, sharedOptions: false));
    }

    public function testNumericKeysAreReportedAsStrings(): void
    {
        $sanitizer = new LaunchOptionSanitizer(self::createStub(LoggerInterface::class));
        $definition = $this->definition([['key' => '7', 'type' => 'text']], sharedOptions: false);
        self::assertSame(['7'], $sanitizer->declaredKeys($definition));
        self::assertSame(['9'], $sanitizer->undeclared([9 => 'unknown'], $definition));
        self::assertSame([7 => '123'], $sanitizer->sanitize([7 => 123], $definition));
    }

    /**
 * @param array<int|string, mixed> $optionsSchema
 * @param list<string> $acceptedSharedOptions
 */
    private function definition(array $optionsSchema, bool $sharedOptions = true, array $acceptedSharedOptions = []): TaskDefinition
    {
        return new TaskDefinition(
            'demo-task',
            'DemoTask',
            'Demo',
            '',
            true,
            false,
            1,
            TaskDefinition::SCOPE_USER,
            $optionsSchema,
            [],
            sharedOptions: $sharedOptions,
            acceptedSharedOptions: $acceptedSharedOptions,
        );
    }

    /**
 * @param array<mixed> $raw
 * @param array<int|string, mixed> $optionsSchema
 * @param list<string> $acceptedSharedOptions
 * @return array<string, mixed>
 */
    private function sanitize(array $raw, array $optionsSchema = [], bool $sharedOptions = true, array $acceptedSharedOptions = []): array
    {
        return (new LaunchOptionSanitizer(self::createStub(LoggerInterface::class)))
            ->sanitize($raw, $this->definition($optionsSchema, $sharedOptions, $acceptedSharedOptions));
    }

    /** The regression that motivated the whole plan: a declared option must survive. */
    public function testATaskDeclaredOptionReachesTheJob(): void
    {
        $schema = [['key' => 'bitrate_threshold_kbps', 'type' => 'number', 'label' => 'Threshold']];

        $this->assertSame(
            ['bitrate_threshold_kbps' => 5000],
            $this->sanitize(['bitrate_threshold_kbps' => '5000'], $schema),
        );
    }

    /** Master keys are accepted for any task that has the master section. */
    public function testMasterOptionsAreAcceptedWithoutTheTaskDeclaringThem(): void
    {
        $clean = $this->sanitize(['dry_run' => '1', 'delay_seconds' => '5', 'include_extensions' => ['mkv', 'mp4']]);

        $this->assertSame(['dry_run' => true, 'delay_seconds' => 5, 'include_extensions' => ['mkv', 'mp4']], $clean);
    }

    /** The Run Task panel and a preset set File List Source as a master option, kept as its text. */
    public function testFileSourceReachesTheJobAsAMasterOption(): void
    {
        $this->assertSame(['file_source' => 'disk'], $this->sanitize(['file_source' => 'disk']));
        $this->assertSame([], $this->sanitize(['file_source' => 'disk'], [], sharedOptions: false));
    }

    /** …and rejected for a task that opted out, since they would do nothing there. */
    public function testMasterOptionsAreRejectedWhenTheTaskOptedOut(): void
    {
        $this->assertSame([], $this->sanitize(['dry_run' => '1'], [], sharedOptions: false));
    }

    /**
 * A task with the master section off may still opt into individual master keys.
 * The plan-driven file ops (move/copy/rename) need exactly this: the filter knobs
 * are meaningless against a validated plan, but "skip files another program is
 * still writing" is not.
 */
    public function testAnOptedOutTaskStillAcceptsTheMasterKeysItNamed(): void
    {
        $clean = $this->sanitize(
            ['check_file_use' => '0', 'dry_run' => '1', 'include_extensions' => ['mkv']],
            [],
            sharedOptions: false,
            acceptedSharedOptions: ['check_file_use'],
        );

        $this->assertSame(
            ['check_file_use' => false],
            $clean,
            'only the named key gets through — the rest of the master section stays out',
        );
    }

    /** Opting in must not reintroduce master keys for a task that has the whole section. */
    public function testAcceptedMasterOptionsAreIrrelevantWhenTheSectionIsOn(): void
    {
        $clean = $this->sanitize(
            ['dry_run' => '1'],
            [],
            sharedOptions: true,
            acceptedSharedOptions: ['check_file_use'],
        );

        $this->assertSame(['dry_run' => true], $clean);
    }

    /** Webhook &rename=0. The one key the old whitelist allowed. Still works. */
    public function testRenameStringIsTypedToBool(): void
    {
        $this->assertSame(['update_version_tag' => false], $this->sanitize(['update_version_tag' => '0']));
        $this->assertSame(['update_version_tag' => true], $this->sanitize(['update_version_tag' => '1']));
        $this->assertSame(['update_version_tag' => true], $this->sanitize(['update_version_tag' => 'true']));
        $this->assertSame(['update_version_tag' => false], $this->sanitize(['update_version_tag' => false]));
    }

    /** The property the old whitelist protected: undeclared keys cannot reach Config. */
    public function testUndeclaredKeysAreDropped(): void
    {
        $this->assertSame(
            ['update_version_tag' => true],
            $this->sanitize(['update_version_tag' => '1', 'evil' => 'rm -rf', 'not_a_real_option' => 99]),
        );
    }

    public function testNumbersClampToTheDeclaredRange(): void
    {
        $schema = [['key' => 'threshold', 'type' => 'number', 'label' => 'T', 'min' => 10, 'max' => 100]];

        // A preset or API caller can post a value the UI's min/max never constrained;
        // clamping keeps the launch alive rather than failing a user action mid-flow.
        $this->assertSame(['threshold' => 100], $this->sanitize(['threshold' => 5000], $schema));
        $this->assertSame(['threshold' => 10], $this->sanitize(['threshold' => -1], $schema));
        $this->assertSame(['threshold' => 42], $this->sanitize(['threshold' => 42], $schema));
    }

    /** A fractional `step` is what declares a knob to be a ratio rather than a count. */
    public function testFractionalStepFieldsKeepTheirPrecision(): void
    {
        $ratio = [['key' => 'size_diff_ratio', 'type' => 'number', 'label' => 'R', 'step' => 0.005]];
        $this->assertSame(['size_diff_ratio' => 0.025], $this->sanitize(['size_diff_ratio' => '0.025'], $ratio));

        // Without a fractional step the field is a count, so 0.9 is 0. Not 0.9.
        $count = [['key' => 'passes', 'type' => 'number', 'label' => 'P']];
        $this->assertSame(['passes' => 0], $this->sanitize(['passes' => '0.9'], $count));
    }

    public function testTagInputAcceptsBothAnArrayAndACommaString(): void
    {
        // The picker posts an array; a webhook query string posts "en,eng".
        $this->assertSame(['include_extensions' => ['en', 'eng']], $this->sanitize(['include_extensions' => 'en, eng']));
        $this->assertSame(['include_extensions' => ['mkv']], $this->sanitize(['include_extensions' => ['mkv']]));
        $this->assertSame(['include_extensions' => []], $this->sanitize(['include_extensions' => ' , ']));
    }

    public function testADateKeepsACalendarDateOrBlankAndClearsAnythingElse(): void
    {
        $logger = new SpyLogger();
        $schema = [['key' => 'as_of', 'type' => 'date', 'label' => 'Date']];
        $sanitizer = new LaunchOptionSanitizer($logger);
        $run = fn(mixed $value): array => $sanitizer->sanitize(['as_of' => $value], $this->definition($schema));

        $this->assertSame(['as_of' => '2026-10-25'], $run(' 2026-10-25 '));
        $this->assertSame(['as_of' => ''], $run(''));
        $this->assertSame([], $logger->entries);
        $this->assertSame(['as_of' => ''], $run('2026-02-30'));
        $this->assertSame(['as_of' => ''], $run('25/10/2026'));
        $this->assertSame(['as_of' => ''], $run('2026-10-25T10:00'));
        $this->assertCount(3, $logger->entries);
    }

    public function testAFieldWithoutATypeIsTreatedAsText(): void
    {
        // Mirrors the picker, which renders a missing `type` as a text box.
        $schema = [['key' => 'note', 'label' => 'Note']];
        $this->assertSame(['note' => 'hello'], $this->sanitize(['note' => 'hello'], $schema));
    }

    public function testEmptyInputYieldsEmptyOptions(): void
    {
        $this->assertSame([], $this->sanitize([]));
    }

    /**
 * `--option connection_ids=3` parses to the int 3. A list field turns it into `["3"]`,
 * because a task reading an array treats a scalar as absent and widens its scope.
 */
    public function testAScalarForAListFieldBecomesAOneItemList(): void
    {
        $schema = [['key' => 'connection_ids', 'type' => 'tag-input', 'label' => 'Connections']];

        $this->assertSame(['connection_ids' => ['3']], $this->sanitize(['connection_ids' => 3], $schema));
        $this->assertSame(['connection_ids' => ['3', '5']], $this->sanitize(['connection_ids' => [3, 5]], $schema));
    }

    public function testADroppedKeyIsLoggedAsAWarningNamingTheKeyAndTask(): void
    {
        $logger = new SpyLogger();

        (new LaunchOptionSanitizer($logger))->sanitize(['update_version_tag' => '1', 'typo_key' => 'x'], $this->definition([]));

        $warnings = array_values(array_filter(
            $logger->entries,
            static fn(array $e): bool => $e['level'] === LogLevel::Warning,
        ));
        $this->assertCount(1, $warnings);
        $this->assertSame('Dropping option "typo_key": task Demo does not declare it.', $warnings[0]['message']);
    }

    // The two outbound-push options, against the REAL task declarations

    // The tests above build a synthetic `demo-task`, which is right for exercising the
    // coercion rules but cannot tell you whether a shipped task's attribute actually says
    // what it needs to. These read the real registry, so an attribute edited later is
    // caught here rather than in production.

    /**
 * Run raw options through the real cleaning step for a task the registry actually
 * ships, rather than a fixture definition.
 *
 * @param array<mixed> $raw
 * @return array<string, mixed>
 */
    private function sanitizeForRealTask(string $taskKey, array $raw): array
    {
        $definition = (new TaskRegistry())->get($taskKey);
        self::assertNotNull($definition, 'Unknown task key: ' . $taskKey);

        return (new LaunchOptionSanitizer(self::createStub(LoggerInterface::class)))->sanitize($raw, $definition);
    }

    /**
 * An import honors both push options at tier 5.
 *
 * `import-files` runs with the master section OFF (its input is a validated plan, so
 * the filter knobs are meaningless), and `LaunchOptionSanitizer` drops every master key
 * a task in that state has not explicitly accepted. `ImportFiles::afterRun()` READS
 * both flags off RunOptions. So without them in `acceptedSharedOptions` a webhook or
 * API launch that posted them would have them silently discarded here, and the import
 * would answer from `tasks.default_*` no matter what the caller asked for.
 *
 * Asserted through the real cleaning step rather than a stubbed RunOptions, because
 * the drop happens in this class and nowhere else.
 */
    public function testAnImportHonorsBothPushOptionsFromTheLaunchPayload(): void
    {
        $clean = $this->sanitizeForRealTask(TaskKeys::of(ImportFiles::class), [
            'ask_connections_to_rescan' => '1',
        ]);

        $this->assertSame(['ask_connections_to_rescan' => true], $clean);
    }

    /** The same path carries an explicit "no" rather than dropping it back to tier 2. */
    public function testAnImportCarriesAnExplicitNoForBothPushOptions(): void
    {
        $clean = $this->sanitizeForRealTask(TaskKeys::of(ImportFiles::class), [
            'ask_connections_to_rescan' => '0',
        ]);

        $this->assertSame(['ask_connections_to_rescan' => false], $clean);
    }

    /**
 * The import's opt-in is narrow, not a re-opening of the whole master section: a
 * filter knob it never accepted is still dropped.
 */
    public function testAnImportStillRejectsTheMasterKeysItDidNotAcceptFor(): void
    {
        $this->assertSame([], $this->sanitizeForRealTask(TaskKeys::of(ImportFiles::class), ['include_extensions' => ['mkv']]));
    }

    /**
 * A hidden master option is refused at the launch door, not merely left off the
 * panel. `delete-title` passes a hard-coded false for updateMediaManager, so an API or
 * webhook caller that posts `ask_connections_to_rescan` must not have it quietly accepted and
 * recorded on the job as though it meant something.
 *
 * `ask_connections_to_rescan` is NOT hidden there and rides through, which is what makes
 * this assertion about the hide rather than about master keys in general.
 */
    public function testAHiddenPushOptionIsDroppedAtLaunchWhileTheVisibleOneSurvives(): void
    {
        $clean = $this->sanitizeForRealTask(TaskKeys::of(DeleteTitle::class), [
            'ask_connections_to_rescan' => '1',
        ]);

        $this->assertSame(['ask_connections_to_rescan' => true], $clean);
    }

    /**
 * And for a task that cannot broadcast at all, both are refused. The derived hide in
 * {@see \App\Tasks\Execution\Models\TaskDefinition::getHiddenMasterOptions()} reaches
 * the launch door too, not just the panel.
 */
    public function testBothPushOptionsAreDroppedForATaskThatNeverBroadcasts(): void
    {
        $clean = $this->sanitizeForRealTask(TaskKeys::of(CheckVideoTruncation::class), [
            'ask_connections_to_rescan' => '1',
            'dry_run'              => '1',
        ]);

        $this->assertSame(['dry_run' => true], $clean);
    }

    /**
     * `undeclared()` names the keys `sanitize()` would drop, which is what the CLI refuses
     * on. Clean Subtitle Files declares the master `dry_run`, and the flag's own spelling
     * `dry-run` is not a key.
     */
    public function testUndeclaredNamesTheKeysSanitizeWouldDrop(): void
    {
        $definition = (new TaskRegistry())->get(TaskKeys::of(CleanSubtitleFiles::class));
        self::assertNotNull($definition);
        $sanitizer = new LaunchOptionSanitizer(self::createStub(LoggerInterface::class));

        $this->assertSame([], $sanitizer->undeclared(['dry_run' => true], $definition));
        $this->assertSame(['dry-run', 'no_such_knob'], $sanitizer->undeclared(
            ['dry-run' => true, 'dry_run' => true, 'no_such_knob' => 1],
            $definition,
        ));
    }

    /** `declaredKeys()` lists the task's own keys and the master keys, sorted. */
    public function testDeclaredKeysListsOwnAndMasterKeysSorted(): void
    {
        $sanitizer = new LaunchOptionSanitizer(self::createStub(LoggerInterface::class));

        $withMaster = $sanitizer->declaredKeys($this->definition([['key' => 'zeta', 'type' => 'text']]));
        $this->assertContains('zeta', $withMaster);
        $this->assertContains('dry_run', $withMaster);
        $sorted = $withMaster;
        sort($sorted);
        $this->assertSame($sorted, $withMaster);

        $this->assertSame(['zeta'], $sanitizer->declaredKeys(
            $this->definition([['key' => 'zeta', 'type' => 'text']], sharedOptions: false),
        ));
    }
}
