<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use PHPUnit\Framework\TestCase;
use Site\Content\AppNames;
use Site\Content\TaskCatalog;
use Site\Markdown\TaskBlocks;
use Tests\Support\Site\WritesSiteContent;

/**
 * The blocks a task page places, which render the task catalog as Markdown before the page
 * is parsed.
 */
final class SiteTaskBlocksTest extends TestCase
{
    use WritesSiteContent;

    public function testSummaryAndNeedsSayWhatTheTaskChangesAndWhatItNeeds(): void
    {
        self::assertSame(
            "\nSplit changes each file where it stands. With *Finished Output* set to Always Wait, the new version waits in "
            . "[Staged Files](/manual/tasks/staged-files) until you accept it. Start it from [*Run Task*](/manual/tasks/run-task).\n",
            $this->expand('summary', 'aaaa0001'),
        );
        self::assertSame(
            "\nFind leaves the files in your libraries alone. You start it from the part of Tabularr it serves.\n",
            $this->expand('summary', 'aaaa0002'),
        );
        self::assertSame(
            "\n- Every file needs {setting:tools.ffmpeg_path}.\n"
            . "- Set up each tool on {page:Settings.Tools}.\n"
            . "- Afterward Tabularr reads each file the run wrote or changed with {setting:tools.mediainfo_path}, so the library shows it as it is now. Without MediaInfo the change still lands.\n"
            . "- It reads files with the extension `srt`, unless *Required Extensions* names others for a run.\n"
            . "- Pick a video it does not read itself, and it works on the files beside the video that share its name.\n"
            . "- With {setting:library_read_only} set to Read Only, it changes nothing.\n",
            $this->expand('needs', 'aaaa0001'),
        );
        self::assertSame(
            "\n- It needs no external tool.\n- It looks at every file you give it.\n",
            $this->expand('needs', 'aaaa0002'),
        );
    }

    /**
     * A tool a task runs for some files only is named with those files, so the list names every
     * tool a run can reach, and a list with any tool never says the task needs none.
     */
    public function testNeedsNamesEveryToolWithTheFilesThatNeedIt(): void
    {
        $data = self::withNeeds(self::catalog()->toArray(), 'aaaa0002', 'tools_for', [
            ['files' => 'An MKV', 'tools' => [['name' => 'mkvmerge', 'setting' => 'tools.mkvmerge_path'], ['name' => 'mkvextract', 'setting' => 'tools.mkvextract_path']]],
            ['files' => 'A WebVTT track in an MKV', 'tools' => [['name' => 'FFmpeg', 'setting' => 'tools.ffmpeg_path']]],
        ]);
        $needs = (new TaskBlocks(new TaskCatalog($data)))->expand('<!-- task:needs aaaa0002 -->')['markdown'];

        foreach (['An MKV', '{setting:tools.mkvmerge_path}', '{setting:tools.mkvextract_path}', 'A WebVTT track in an MKV', '{setting:tools.ffmpeg_path}', '{page:Settings.Tools}'] as $part) {
            self::assertStringContainsString($part, $needs);
        }
        self::assertStringNotContainsString('no external tool', $needs);
    }

    /**
     * Files named with a clause set off by a comma, such as "A file with no stored media
     * information, or one changed since it was read", close the clause with a second comma
     * before "needs", because without it the clause runs into the verb. A list of three, such
     * as "An MP4, M4V, or MOV", takes none.
     */
    public function testNeedsClosesAClauseOfTheFilesWithAComma(): void
    {
        $data = self::withNeeds(self::catalog()->toArray(), 'aaaa0002', 'tools_for', [
            ['files' => 'A file with no stored media information, or one changed since it was read', 'tools' => [['name' => 'MediaInfo', 'setting' => 'tools.mediainfo_path']]],
            ['files' => 'An MKV', 'tools' => [['name' => 'mkvmerge', 'setting' => 'tools.mkvmerge_path']]],
            ['files' => 'An MP4, M4V, or MOV', 'tools' => [['name' => 'FFmpeg', 'setting' => 'tools.ffmpeg_path']]],
        ]);
        $needs = (new TaskBlocks(new TaskCatalog($data)))->expand('<!-- task:needs aaaa0002 -->')['markdown'];

        self::assertStringContainsString('An MP4, M4V, or MOV needs {setting:tools.ffmpeg_path}.', $needs);
        self::assertStringContainsString('A file with no stored media information, or one changed since it was read, needs {setting:tools.mediainfo_path}.', $needs);
        self::assertStringContainsString('An MKV needs {setting:tools.mkvmerge_path}.', $needs);
    }

    /** Run Task's unavailable state is named only for a task Run Task offers. */
    public function testAConnectionIsNamedAndRunTaskOnlyForATaskItOffers(): void
    {
        $data = self::catalog()->toArray();
        foreach (['aaaa0001', 'aaaa0002'] as $key) {
            $data = self::withNeeds($data, $key, 'required_connections', [['Radarr', 'Sonarr']]);
        }
        $blocks = new TaskBlocks(new TaskCatalog($data));

        self::assertStringContainsString('Radarr or Sonarr', $blocks->expand('<!-- task:needs aaaa0001 -->')['markdown']);
        self::assertStringContainsString('unavailable', $blocks->expand('<!-- task:needs aaaa0001 -->')['markdown']);
        self::assertStringContainsString('Radarr or Sonarr', $blocks->expand('<!-- task:needs aaaa0002 -->')['markdown']);
        self::assertStringNotContainsString('Run Task', $blocks->expand('<!-- task:needs aaaa0002 -->')['markdown']);
    }

    public function testSummaryNamesRunTasksLabelsAndSaysWhatEachMeans(): void
    {
        $data = self::catalog()->toArray();
        $data['tasks']['aaaa0001']['labels'] = [
            ['text' => 'Modifies', 'tone' => 'neutral', 'title' => 'Changes the files it is given and keeps a way back.'],
            ['text' => 'Lossy', 'tone' => 'warning', 'title' => 'Re-encodes audio or video.'],
            ['text' => 'Experimental', 'tone' => 'warning', 'title' => 'Its cut detection is new.'],
            ['text' => 'Deprecated', 'tone' => 'warning', 'title' => 'Nothing hands it back.'],
        ];
        $data['tasks']['aaaa0002']['labels'] = [['text' => 'Report only', 'tone' => 'muted', 'title' => 'Reads files and changes nothing.']];
        $blocks = new TaskBlocks(new TaskCatalog($data));

        self::assertSame(
            "\nSplit changes the files you give it and keeps a way back: the original goes to the trash, the run can be undone, or Restore in File History writes its edits back. "
            . 'It encodes audio or video again, which can lower the quality. It is experimental. Its cut detection is new. '
            . 'It is deprecated, which means that it still runs but that you should not start using it. Nothing hands it back. '
            . 'With *Finished Output* set to Always Wait, the new version waits in [Staged Files](/manual/tasks/staged-files) until you accept it. '
            . "Start it from [*Run Task*](/manual/tasks/run-task).\n",
            $blocks->expand('<!-- task:summary aaaa0001 -->')['markdown'],
        );
        self::assertSame(
            "\nFind only reads your files and reports what it finds. You start it from the part of Tabularr it serves.\n",
            $blocks->expand('<!-- task:summary aaaa0002 -->')['markdown'],
            'Each label is said in plain words, and its name never stands as a field.',
        );
    }

    /**
     * A system task that Run Task labels Tabularr's files works on Tabularr's own files, so its
     * page says that, where a system task that writes no file says only that it leaves the
     * libraries alone.
     */
    public function testASystemTaskOnTabularrsOwnFilesSaysSo(): void
    {
        $data = self::catalog()->toArray();
        $data['tasks']['aaaa0003']['label'] = 'Compress Update Backups';
        $data['tasks']['aaaa0003']['labels'] = [['text' => "Tabularr's files", 'tone' => 'neutral', 'title' => "Works on Tabularr's own files, such as its backups, and changes no media file."]];

        self::assertSame(
            "\nCompress Update Backups works on Tabularr's own files, such as its backups, and changes none of your media files. Start it from [*Run Task*](/manual/tasks/run-task).\n",
            (new TaskBlocks(new TaskCatalog($data)))->expand('<!-- task:summary aaaa0003 -->')['markdown'],
        );
        self::assertSame(
            "\nScan leaves the files in your libraries alone. Start it from [*Run Task*](/manual/tasks/run-task).\n",
            $this->expand('summary', 'aaaa0003'),
        );
    }

    public function testNeedsNamesAnExtensionGroupAndWhereItsExtensionsAreListed(): void
    {
        $data = self::catalog()->toArray();
        $data['tasks']['aaaa0002']['needs'] = ['required_tools' => [], 'file_types' => ['@video', 'mkv', '@disc']];

        self::assertSame(
            "\n- It needs no external tool.\n"
            . "- It reads files with the extension `mkv` or an extension of the groups `@video` or `@disc`. "
            . "*Extension Groups* on {page:Settings.Scanning} lists the extensions each group holds.\n",
            (new TaskBlocks(new TaskCatalog($data)))->expand('<!-- task:needs aaaa0002 -->')['markdown'],
        );
    }

    public function testOptionsListEachOptionWithItsDefaultAndRangeAndFoldTheRest(): void
    {
        self::assertSame(
            "\n| Option | Default | Does |\n|---|---|---|\n"
            . "| *Expected Intro Length* | 30 seconds | The cut is sought later. At least 0 seconds. |\n"
            . "| *Codec* | AC-3 | Which codec, with a \\| bar. |\n"
            . "| *Languages* | `en` and `und` | Which languages. |\n\n"
            . "[*Run Task*](/manual/tasks/run-task) folds these away, because most runs leave them alone.\n\n"
            . "| Option | Group | Default | Does |\n|---|---|---|---|\n"
            . "| *Share* | Black Detection | 0.98 | A share. From 0.5 to 1. |\n\n"
            . "[*Run Task*](/manual/tasks/run-task) does not show *Languages*, and a preset, a schedule, or the API can still set it.\n\n"
            . "A run needs at least one of *Expected Intro Length* or *Codec* set.\n",
            $this->expand('options', 'aaaa0001'),
        );
        self::assertSame("\nIt has no options of its own.\n", $this->expand('options', 'aaaa0002'));
    }

    /** A bound of one minute reads as one minute, as a bound of one second does. */
    public function testARangeOfOneMinuteSaysMinute(): void
    {
        $data = self::catalog()->toArray();
        $data['tasks']['aaaa0002']['options'] = [['key' => 'longest', 'label' => 'Longest Sample', 'type' => 'number', 'description' => 'A limit.', 'default' => 5, 'min' => 1, 'max' => 60, 'unit' => 'minutes']];

        self::assertStringContainsString(
            '| *Longest Sample* | 5 minutes | A limit. From 1 minute to 60 minutes. |',
            (new TaskBlocks(new TaskCatalog($data)))->expand('<!-- task:options aaaa0002 -->')['markdown'],
        );
    }

    /** A number whose 0 has a name of its own, such as No Limit, gives that name as its default, as Run Task does. */
    public function testAZeroDefaultReadsAsTheOptionsZeroLabel(): void
    {
        $data = self::catalog()->toArray();
        $data['tasks']['aaaa0002']['options'] = [
            ['key' => 'speed', 'label' => 'Read Speed Limit', 'type' => 'number', 'description' => 'A limit.', 'default' => 0, 'min' => 0, 'unit' => 'MB/s', 'zero_label' => 'No Limit'],
            ['key' => 'again', 'label' => 'Check Again After', 'type' => 'number', 'description' => 'A wait.', 'default' => 3, 'min' => 0, 'unit' => 'days', 'zero_label' => 'Every Run'],
        ];
        $markdown = (new TaskBlocks(new TaskCatalog($data)))->expand('<!-- task:options aaaa0002 -->')['markdown'];

        self::assertStringContainsString('| *Read Speed Limit* | No Limit | A limit. At least 0 MB/s. |', $markdown);
        self::assertStringContainsString('| *Check Again After* | 3 days | A wait. At least 0 days. |', $markdown);
    }

    public function testAnOptionsWarningFollowsItsDescriptionBehindTheWarningIcon(): void
    {
        $data = self::catalog()->toArray();
        $data['tasks']['aaaa0001']['options'] = [[
            'key' => 'hide', 'label' => 'Hide Files', 'type' => 'checkbox', 'default' => false,
            'description' => 'Names begin with a dot.', 'warning' => 'Scans leave [them] out.',
        ]];

        self::assertStringContainsString(
            "\n| Option | Default | Does |\n|---|---|---|\n| *Hide Files* | Off | Names begin with a dot. {warning}Scans leave \\[them\\] out. |\n",
            (new TaskBlocks(new TaskCatalog($data)))->expand('<!-- task:options aaaa0001 -->')['markdown'],
        );
    }

    /** An option the page that starts the task fills in shows that as its default, rather than a value the option refuses. */
    public function testAnOptionThePageFillsInSaysSoAsItsDefault(): void
    {
        $data = self::catalog()->toArray();
        $data['tasks']['aaaa0001']['options'] = [[
            'key' => 'pair', 'label' => 'Pair to Join', 'type' => 'number', 'default' => 0,
            'description' => 'This pair becomes one.', 'min' => 1, 'filled_by_page' => true,
        ]];

        self::assertStringContainsString(
            '| *Pair to Join* | Filled in by the page | This pair becomes one. At least 1. |',
            (new TaskBlocks(new TaskCatalog($data)))->expand('<!-- task:options aaaa0001 -->')['markdown'],
        );
    }

    /**
     * The names an option lists are set as UI names in its description and warning, the longest
     * first, so a name inside a longer one is not marked twice, and a word that only begins like a
     * name stays plain.
     */
    public function testAnOptionsDescriptionMarksTheNamesItLists(): void
    {
        $data = self::catalog()->toArray();
        $data['tasks']['aaaa0001']['options'] = [[
            'key' => 'merge', 'label' => 'Merge Lines', 'type' => 'checkbox', 'default' => false,
            'description' => 'Joins lines when Merge Duplicates Only is off, as Merge Duplicates does, and Merged stays plain.',
            'warning' => 'Merge Duplicates [sic] may join lines.',
            'names' => ['Merge Duplicates Only', 'Merge Duplicates'],
        ]];

        self::assertStringContainsString(
            '| *Merge Lines* | Off | Joins lines when *Merge Duplicates Only* is off, as *Merge Duplicates* does, and Merged stays plain. {warning}*Merge Duplicates* \\[sic\\] may join lines. |',
            (new TaskBlocks(new TaskCatalog($data)))->expand('<!-- task:options aaaa0001 -->')['markdown'],
        );
    }

    public function testSkipsListTheEnginesReasonsAndASystemTaskHasNone(): void
    {
        self::assertSame(
            "\nA run passes over a file for these reasons before the task reads it, and the task monitor shows the reason beside the file.\n\n"
            . "| Reason | When |\n|---|---|\n| File not found | The file is gone. |\n| Hidden file | The name starts with a dot. |\n",
            $this->expand('skips', 'aaaa0001'),
        );
        self::assertStringContainsString('passes over none', $this->expand('skips', 'aaaa0003'));
    }

    /** A task's declared reasons follow the engine's, each placeholder shown as its name in words. */
    public function testSkipsListTheTasksOwnReasonsAfterTheEngines(): void
    {
        self::assertSame(
            "\nA run passes over a file for these reasons before the task reads it, and the task monitor shows the reason beside the file.\n\n"
            . "| Reason | When |\n|---|---|\n| File not found | The file is gone. |\n\n"
            . "The task itself leaves a file as it was for these reasons. A word in parentheses stands for the value the task monitor shows in its place.\n\n"
            . "| Reason | When |\n|---|---|\n"
            . "| Track (track number) is (language) | The track is in a language \\| the run leaves alone. |\n"
            . "| No \\*video\\* track | The file holds audio alone. |\n",
            $this->expand('skips', 'aaaa0002'),
        );
    }

    public function testOverridesNameWhereEachDefaultComesFromAndEveryPresetsChanges(): void
    {
        $markdown = $this->expand('overrides', 'aaaa0001');

        self::assertStringContainsString('this task\'s own default, {page:Settings.Tasks}, and the value Tabularr is built with.', $markdown);
        self::assertStringContainsString("| Run option | Default |\n|---|---|\n"
            . "| *Log Per-File Reasoning* | Built in |\n"
            . "| *Finished Output* | Always Wait, for this task |\n"
            . "| *Skip Files in Use* | The {setting:tasks.default_check_file_use} setting |\n", $markdown);
        self::assertStringNotContainsString('Required Extensions', $markdown, 'A filter is not a run option with a default.');
        self::assertStringContainsString('The [file filters](/manual/tasks/run-task#set-the-options) in [*Run Task*](/manual/tasks/run-task) apply too.', $markdown);
        self::assertStringContainsString('| *Quick* | Pads less. | *Expected Intro Length* 10 seconds, *Codec* AAC |', $markdown);
        self::assertStringContainsString('the [preset](/guides/tasks/task-presets) the run uses, then from this task\'s own default.', $this->expand('overrides', 'aaaa0003'));
    }

    public function testABlockInAFenceStaysAsWrittenAndABadBlockIsAProblem(): void
    {
        $blocks = new TaskBlocks(self::catalog());
        $fenced = "```markdown\n<!-- task:options aaaa0001 -->\n```\n";

        self::assertSame(['markdown' => $fenced, 'problems' => [], 'keys' => []], $blocks->expand($fenced));
        self::assertSame([
            'places the block task:bogus, and the site has summary, needs, options, skips, overrides',
            'places task:options for "ffff9999", which no built-in task has',
        ], $blocks->expand("<!-- task:bogus aaaa0001 -->\n\n<!-- task:options ffff9999 -->\n")['problems']);
        self::assertSame(['aaaa0001'], $blocks->expand("<!-- task:needs aaaa0001 -->\n<!--task:skips aaaa0001-->\n")['keys']);
    }

    public function testThePageCheckRefusesABlockOfATaskThePageDoesNotCover(): void
    {
        $names = new AppNames([
            'tasks'    => ['aaaa0001' => ['label' => 'Split', 'description' => ''], 'aaaa0002' => ['label' => 'Find', 'description' => '']],
            'settings' => [
                'tools.ffmpeg_path'           => ['label' => 'FFmpeg', 'page' => 'Settings.Tools', 'description' => ''],
                'tools.mediainfo_path'        => ['label' => 'MediaInfo', 'page' => 'Settings.Tools', 'description' => ''],
                'library_read_only'           => ['label' => 'Library Access', 'page' => 'Settings.General', 'description' => ''],
                'tasks.default_check_file_use' => ['label' => 'Skip Files in Use', 'page' => 'Settings.Tasks', 'description' => ''],
            ],
            'pages'    => ['Settings.Tools' => ['label' => 'Settings → Media Tools'], 'Settings.Tasks' => ['label' => 'Settings → Tasks']],
        ]);
        $root = $this->writeSite([
            'manual/t/_group.md' => self::group('T', 1),
            'manual/t/split.md'  => self::page('Split', 1, "<!-- task:needs aaaa0001 -->\n\n<!-- task:needs aaaa0002 -->\n", "covers: [task:aaaa0001]\n"),
        ]);

        self::assertSame(
            ['manual/t/split.md places a block of task:aaaa0002, and its covers header does not name task:aaaa0002'],
            $this->contentChecker($root, $names, ['Required Extensions'], self::catalog())->check(),
        );
    }

    public function testTheCatalogListsChangedTasksAndEveryTaskWhenASharedPartChanges(): void
    {
        $before = self::catalog();
        $data   = $before->toArray();

        $data['tasks']['aaaa0002']['label'] = 'Find More';
        self::assertSame(['task:aaaa0002'], (new TaskCatalog($data))->changedIds($before));

        $data['skips']['hidden']['when'] = 'Changed.';
        self::assertSame(['task:aaaa0001', 'task:aaaa0002', 'task:aaaa0003'], (new TaskCatalog($data))->changedIds($before));

        // The run options are one map that every task reads by key, so the same options in
        // another order change no task, as a new task that declares one first would order them.
        $reordered = $before->toArray();
        $reordered['run_options'] = array_reverse($reordered['run_options'] ?? [], true);
        self::assertSame([], (new TaskCatalog($reordered))->changedIds($before));

        self::assertSame(['task:aaaa0001'], $before->idsOfClassFiles(['src/Split.php', 'src/Unrelated.php']));
    }

    private function expand(string $block, string $key): string
    {
        return (new TaskBlocks(self::catalog()))->expand('<!-- task:' . $block . ' ' . $key . ' -->')['markdown'];
    }

    private static function catalog(): TaskCatalog
    {
        return new TaskCatalog([
            'run_options' => [
                'log_reasoning'  => ['label' => 'Log Per-File Reasoning', 'type' => 'checkbox', 'section' => 'processing', 'folded' => true, 'unit' => '', 'setting' => ''],
                'finished_output' => ['label' => 'Finished Output', 'type' => 'select', 'section' => 'processing', 'folded' => false, 'unit' => '', 'setting' => 'tasks.default_finished_output', 'choices' => [['value' => 'always-wait', 'label' => 'Always Wait'], ['value' => 'wait-when-unsure', 'label' => 'Wait When Unsure'], ['value' => 'install', 'label' => 'Install']]],
                'check_file_use' => ['label' => 'Skip Files in Use', 'type' => 'checkbox', 'section' => 'selection', 'folded' => false, 'unit' => '', 'setting' => 'tasks.default_check_file_use'],
                'include_extensions'   => ['label' => 'Required Extensions', 'type' => 'tag-input', 'section' => 'filters', 'folded' => false, 'unit' => '', 'setting' => ''],
                'dry_run'        => ['label' => 'Dry Run', 'type' => 'checkbox', 'section' => 'mode', 'folded' => false, 'unit' => '', 'setting' => ''],
            ],
            'skips' => [
                'not-found' => ['reason' => 'File not found', 'when' => 'The file is gone.'],
                'hidden'    => ['reason' => 'Hidden file', 'when' => 'The name starts with a dot.'],
            ],
            'tasks' => [
                'aaaa0001' => [
                    'label'      => 'Split',
                    'scope'      => 'user',
                    'class_file' => 'src/Split.php',
                    'launch'     => ['picker' => true, 'requires_plan' => false],
                    'changes'    => ['writes_files' => true, 'mutates_files' => true, 'stages_output' => true, 'resolves_sidecars' => true],
                    'needs'      => ['required_tools' => [['name' => 'FFmpeg', 'setting' => 'tools.ffmpeg_path']], 'file_types' => ['srt']],
                    'options'    => [
                        ['key' => 'intro_padding_seconds', 'label' => 'Expected Intro Length', 'type' => 'number', 'description' => 'The cut is sought later.', 'default' => 30, 'min' => 0, 'unit' => 'seconds'],
                        ['key' => 'codec', 'label' => 'Codec', 'type' => 'select', 'description' => 'Which codec, with a | bar.', 'default' => 'ac3', 'choices' => [['value' => 'aac', 'label' => 'AAC'], ['value' => 'ac3', 'label' => 'AC-3']]],
                        ['key' => 'languages', 'label' => 'Languages', 'type' => 'tag-input', 'description' => 'Which languages.', 'default' => ['en', 'und'], 'in_picker' => false],
                        ['key' => 'share', 'label' => 'Share', 'type' => 'number', 'description' => 'A share.', 'default' => 0.98, 'min' => 0.5, 'max' => 1, 'heading' => 'Black Detection', 'folded' => true],
                    ],
                    'run_options'     => ['dry_run', 'log_reasoning', 'finished_output', 'check_file_use', 'include_extensions'],
                    'run_defaults'    => ['finished_output' => 'always-wait'],
                    'presets'         => [['key' => 'quick', 'name' => 'Quick', 'description' => 'Pads less.', 'changes' => ['intro_padding_seconds' => 10, 'codec' => 'aac']]],
                    'requires_one_of' => ['intro_padding_seconds', 'codec'],
                    'skips'           => ['not-found', 'hidden'],
                ],
                'aaaa0002' => [
                    'label'      => 'Find',
                    'scope'      => 'user',
                    'class_file' => 'src/Find.php',
                    'launch'     => ['picker' => false, 'requires_plan' => false],
                    'changes'    => ['writes_files' => false, 'mutates_files' => false, 'stages_output' => false],
                    'needs'      => ['required_tools' => [], 'file_types' => []],
                    'options'    => [],
                    'skips'      => ['not-found'],
                    'own_skips'  => [
                        ['reason' => 'Track {trackNumber} is {language}', 'when' => 'The track is in a language | the run leaves alone.'],
                        ['reason' => 'No *video* track', 'when' => 'The file holds audio alone.'],
                    ],
                ],
                'aaaa0003' => [
                    'label'      => 'Scan',
                    'scope'      => 'system',
                    'class_file' => 'src/Scan.php',
                    'launch'     => ['picker' => true, 'requires_plan' => false],
                    'changes'    => ['writes_files' => false],
                    'needs'      => ['required_tools' => [], 'file_types' => []],
                    'options'    => [],
                    'skips'      => [],
                ],
            ],
        ]);
    }

    /**
     * The catalog data with one entry of a task's needs replaced.
     *
     * @param array{run_options?: array<string, array<string, mixed>>, skips?: array<string, array<string, string>>, tasks?: array<string, array<string, mixed>>} $data
     * @return array{run_options?: array<string, array<string, mixed>>, skips?: array<string, array<string, string>>, tasks?: array<string, array<string, mixed>>}
     */
    private static function withNeeds(array $data, string $key, string $field, mixed $value): array
    {
        $tasks = $data['tasks'] ?? [];
        $task = $tasks[$key] ?? [];
        $needs = is_array($task['needs'] ?? null) ? $task['needs'] : [];
        $needs[$field] = $value;
        $task['needs'] = $needs;
        $tasks[$key] = $task;
        $data['tasks'] = $tasks;

        return $data;
    }
}
