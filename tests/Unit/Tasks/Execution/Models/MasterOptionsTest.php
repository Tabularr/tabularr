<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution\Models;

use App\Config\Cli\FinishedOutput;
use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Tasks\Execution\Models\MasterOptions;
use App\Tasks\Execution\TaskOptionHistory;
use PHPUnit\Framework\TestCase;

/**
 * Covers {@see MasterOptions}. The master-option schema helpers.
 *
 * Pinned: keys() lists every schema key in order and isMasterKey() agrees with it; schemaFor()
 * returns the whole schema for no-hidden and drops exactly the hidden keys otherwise; and
 * resolveDefaults() applies the precedence chain. A task's attribute default wins where it
 * states one, otherwise the Config baseline getter is read. And never emits a hidden key.
 */
final class MasterOptionsTest extends TestCase
{
    public function testKeysListsTheSchemaInOrder(): void
    {
        // The master keys, in schema order (also the order baselineFor()'s match arms follow).
        self::assertSame([
            'dry_run', 'log_reasoning', 'finished_output', 'skip_processed', 'check_file_use', 'file_source', 'delay_seconds',
            'file_time_limit_seconds', 'run_time_limit_seconds', 'include_extensions', 'exclude_extensions', 'include_filenames',
            'exclude_filenames', 'include_paths', 'exclude_paths', 'required_title_tags',
            'excluded_title_tags', 'required_title_tag_mode', 'remove_temp_tracks', 'update_version_tag',
            'ask_connections_to_rescan', 'rename_in_media_manager', 'write_log_file',
        ], MasterOptions::keys());
    }

    public function testEverySchemaFieldDeclaresAKnownSection(): void
    {
        // The panel groups master fields into cards by `section`; a field with an
        // unknown section falls into the JS catch-all card, which is a rendering
        // safety net, not a home. Every field must name a section SECTIONS defines.
        foreach (MasterOptions::SCHEMA as $field) {
            self::assertArrayHasKey('section', $field, $field['key'] . ' has no section');
            self::assertArrayHasKey(
                $field['section'],
                MasterOptions::SECTIONS,
                $field['key'] . ' names unknown section ' . $field['section'],
            );
        }
    }

    public function testOnlyAutoAcceptSkipProcessedAndCheckFileUseStayOutOfTheFold(): void
    {
        // Run options shows these three and folds the rest. The run mode and the filters are
        // placed elsewhere in the panel, so neither folds. Finished Output shows only on a task
        // that can stage, where it decides whether the run installs anything at all.
        $unfolded = [];
        foreach (MasterOptions::SCHEMA as $field) {
            if (($field['folded'] ?? false) !== true && !in_array($field['section'], ['mode', 'filters'], true)) {
                $unfolded[] = $field['key'];
            }
            if (in_array($field['section'], ['mode', 'filters'], true)) {
                self::assertArrayNotHasKey('folded', $field, $field['key'] . ' is placed by its section and never folds');
            }
        }

        self::assertSame(['finished_output', 'skip_processed', 'check_file_use'], $unfolded);
    }

    /** The option deletes what a task extracted and touches no folder, so its name says files. */
    public function testCleanupIsNamedForTheTemporaryFilesItDeletes(): void
    {
        self::assertSame('Remove Temporary Tracks', array_column(MasterOptions::SCHEMA, 'label', 'key')['remove_temp_tracks']);
    }

    public function testEveryFilterNamesItsAddFilterMenuHeading(): void
    {
        foreach (MasterOptions::SCHEMA as $field) {
            if ($field['section'] === 'filters') {
                self::assertNotSame('', $field['heading'] ?? '', $field['key'] . ' has no heading');
            }
        }
    }

    public function testNoDescriptionCarriesMarkup(): void
    {
        // The panel escapes a description, so markup would print as text.
        foreach (MasterOptions::SCHEMA as $field) {
            self::assertStringNotContainsString('<', $field['description'], $field['key']);
        }
    }

    public function testSchemaForReturnsEverythingWhenNothingHidden(): void
    {
        $schema = MasterOptions::schemaFor([]);

        self::assertCount(count(MasterOptions::keys()), $schema);
    }

    public function testSchemaForDropsExactlyTheHiddenKeys(): void
    {
        $hidden = ['dry_run', 'write_log_file'];

        $visibleKeys = array_map(static fn(array $f): mixed => $f['key'], MasterOptions::schemaFor($hidden));

        self::assertNotContains('dry_run', $visibleKeys);
        self::assertNotContains('write_log_file', $visibleKeys);
        self::assertContains('log_reasoning', $visibleKeys);
        self::assertCount(count(MasterOptions::keys()) - 2, $visibleKeys);
    }

    public function testResolveDefaultsPrefersAttributeDefaultThenConfigBaseline(): void
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('isDryRun')->willReturn(true);
        $runOptions->method('getDelaySeconds')->willReturn(7);
        $runOptions->method('getIncludeExtensions')->willReturn(['mkv', 'mp4']);

        // The task overrides only 'log_reasoning'; everything else falls to the run's baseline.
        $resolved = MasterOptions::resolveDefaults(['log_reasoning' => true], $runOptions);

        self::assertTrue($resolved['log_reasoning'], 'attribute default wins');
        self::assertTrue($resolved['dry_run'], 'unset key reads the run baseline');
        self::assertSame(7, $resolved['delay_seconds']);
        self::assertSame(['mkv', 'mp4'], $resolved['include_extensions']);
    }

    public function testResolveDefaultsExcludesHiddenKeys(): void
    {
        $runOptions = self::createStub(RunOptions::class);

        $resolved = MasterOptions::resolveDefaults([], $runOptions, ['dry_run']);

        self::assertArrayNotHasKey('dry_run', $resolved);
        self::assertArrayHasKey('log_reasoning', $resolved);
    }

    /** The run panel reads every baseline option from the live run options. */
    public function testEveryBaselineOptionReachesThePanel(): void
    {
        $options = self::createStub(RunOptions::class);
        $values = [
            'dry_run' => ['isDryRun', true], 'log_reasoning' => ['isLogReasoning', false],
            'skip_processed' => ['isSkipProcessed', false],
            'check_file_use' => ['isCheckFileUse', true], 'file_source' => ['getFileSource', 'disk'], 'delay_seconds' => ['getDelaySeconds', 13],
            'file_time_limit_seconds' => ['getFileTimeLimitSeconds', 17],
            'run_time_limit_seconds' => ['getRunTimeLimitSeconds', 19],
            'include_extensions' => ['getIncludeExtensions', ['mkv']], 'exclude_extensions' => ['getExcludeExtensions', ['avi']],
            'include_filenames' => ['getIncludeFilenames', ['include']], 'exclude_filenames' => ['getExcludeFilenames', ['exclude']],
            'include_paths' => ['getIncludePaths', ['/include']], 'exclude_paths' => ['getExcludePaths', ['/exclude']],
            'required_title_tags' => ['getRequiredTitleTags', ['required']], 'excluded_title_tags' => ['getExcludedTitleTags', ['excluded']],
            'required_title_tag_mode' => ['getRequiredTitleTagMode', 'all'],
            'remove_temp_tracks' => ['isRemoveTempTracks', true], 'update_version_tag' => ['isUpdateVersionTag', false],
            'ask_connections_to_rescan' => ['isAskConnectionsToRescan', true], 'rename_in_media_manager' => ['isRenameInMediaManager', true],
            'finished_output' => ['getFinishedOutputValue', FinishedOutput::WaitWhenUnsure->value], 'write_log_file' => ['isWriteLogFile', false],
        ];
        $expected = [];
        foreach ($values as $key => [$getter, $value]) {
            $options->method($getter)->willReturn($value);
            $expected[$key] = $value instanceof FinishedOutput ? $value->value : $value;
        }
        $resolved = MasterOptions::resolveDefaults([], $options);
        self::assertCount(23, $resolved);
        foreach ($expected as $key => $value) {
            self::assertSame($value, $resolved[$key], $key);
        }
        self::assertSame(TaskOptionHistory::shown(MasterOptions::SCHEMA), MasterOptions::schemaFor([]), 'The panel reads the schema without what each option was before.');
        $visible = MasterOptions::schemaFor(['dry_run']);
        self::assertTrue(array_is_list($visible));
        self::assertNotContains('dry_run', array_column($visible, 'key'));
    }
}
