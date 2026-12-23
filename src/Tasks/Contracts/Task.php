<?php

declare(strict_types=1);

namespace App\Tasks\Contracts;

use App\Core\ScriptTaskApi;
use App\Tasks\Batch\Models\ReportUnit;
use App\Tasks\Execution\Models\TaskResultProfile;

#[\Attribute(\Attribute::TARGET_CLASS)]
#[ScriptTaskApi('The attribute is the task\'s registration.')]
class Task
{
    public function __construct(
        // key: the task's permanent identity, in the shape TaskDefinition::KEY_PATTERN
        // states. `php tools/new-task-key.php` mints it, and nobody edits it after.
        // TaskKeysLockTest holds every registered key to `tools/task-keys.json`. See
        // docs/TASK_ENGINE.md "Task identity".
        public readonly string            $key,
        public readonly string            $label,
        // writesFiles: whether this task can create, change, move or delete a file that is
        // not inside an app directory, whatever the file-concurrency classification says.
        // It is what the "Library Access: Read Only" setting gates, through
        // App\Core\Files\WritePolicy. See docs/LIBRARY_ACCESS.md "The declaration".
        //
        // mutatesFiles cannot carry this meaning. That flag is the per-file concurrency
        // classification, and it is false for Copy Files, Extract Subtitles and Create
        // MediaInfo Files, all three of which write beside the user's media.
        //
        // It has no default and sits here, third, rather than beside mutatesFiles, because
        // a required parameter declared after an optional one is deprecated. A task that
        // omits it does not launch, which is the point: the answer belongs to whoever wrote
        // the task. TaskWritesFilesInventoryTest reports the omission by name first.
        public readonly bool              $writesFiles,
        public readonly string            $description = '',
        public readonly string            $icon = 'fa-bolt',
        public readonly string            $category = 'general',
        public readonly bool              $supportsMultiSelect = true,
        /** @var array<int|string, mixed> */
        public readonly array             $defaults = [],
        /** @var array<int|string, mixed> */
        public readonly array             $optionsSchema = [],
        public readonly bool              $canRunParallel = true,
        public readonly bool              $allowDuplicateWhileRunning = false,
        public readonly int               $parallelLimit = 2,
        public readonly string            $scope = 'user',
        // offersUndo: whether the task monitor offers Undo on a run of this task, as it does on
        // a rename that records its move list, so the task's label does not call it
        // irreversible. Restore in File History is no Undo of a run. Only a built-in task has
        // an undo, and the script check refuses a script that declares one.
        public readonly bool              $offersUndo = false,
        // mutatesFiles: the file-safety classification for per-file concurrency. True,
        // the fail-closed default, means the task edits or renames the original file in
        // place, and two such tasks must never process the same file at the same time,
        // because they would clobber each other's output, nor one a folder while the other
        // works on a file in it. False means the task is
        // file-safe: it only reads the file, or produces new and sidecar files without
        // touching the original, as extract-subtitles, the finders and the analyzers do.
        // Only a mutating task participates in per-file exclusivity, so a file-safe task
        // pays no scheduling cost.
        public readonly bool              $mutatesFiles = true,
        /** @var array<int, array{key:string,label:string,type:string,scope:string}> */
        public readonly array             $resultColumns = [],
        /** @var list<array{column?: string, result?: string, sort?: 'asc'|'desc'}> */
        public readonly array             $resultLayout = [],
        // resolvesSidecars: opt-in derived-file resolution. When true, a file target
        // this task's include_extensions would reject, such as a video path handed to a
        // subtitle task, is expanded into its adjacent basename-stem sidecar files, so
        // include_extensions then selects them. It is off by default, because most tasks
        // operate on the file they were given. TaskTargetExpander applies it
        // identically for every trigger, called from BatchTaskAdapter where the CLI, the
        // web UI and the webhook converge.
        public readonly bool              $resolvesSidecars = false,
        // resolvesStaleTargets: when true, the default, a missing file target is
        // re-resolved by StaleTargetResolver to the current live file for the same
        // durable identity before processing. A webhook-chain task whose file an earlier
        // task already renamed then processes the renamed file instead of failing on
        // "file not found". A task that must never operate on a substituted file sets
        // this false. A directory and an existing file are never re-resolved either way.
        public readonly bool              $resolvesStaleTargets = true,
        // planClass: the FQCN of the `final readonly` plan DTO carrying this task's
        // structured, per-file instruction set. A plan is a third input kind alongside
        // targets and options. The DTO exposes a validating
        // `public static fromArray(array $raw): Result<self>`. Null means the task takes
        // no plan. TaskHandler validates it once at launch, and an invalid plan never
        // creates a job.
        /** @var class-string|null */
        public readonly ?string           $planClass = null,
        // requiresPlan: when true, the task cannot launch without a plan and is hidden
        // from the Task Picker, which cannot author one. The file-op tasks move, copy and
        // rename set this. A plan-optional task such as edit-tracks, which the picker can
        // also launch with a preset, leaves it false.
        public readonly bool              $requiresPlan = false,
        // showInTaskPicker: whether the Run Task modal can fully and safely author this
        // task's launch. Scope is irrelevant, so a user task and a system task may both
        // appear. Set it false when the task belongs to a dedicated workflow or to
        // unattended operations such as maintenance and pruning. requiresPlan remains a
        // hard exclusion even when this flag is left true.
        public readonly bool              $showInTaskPicker = true,
        // resultProfile: how this task's results are worded on the dashboard, the
        // monitor and the history. It is declared, never inferred from counters or from
        // mutatesFiles. The default Mutation profile, wording "processed" and "modified",
        // fits most user tasks. A finder sets Finder, wording "checked" and its resultWords.
        // A task whose change lands on Servarr or sidecar records sets Metadata and a
        // changeVerb. A strictly read-only inspector sets Inspection. A task that writes
        // anything must not claim Inspection, which is how an accomplished run comes to
        // read as "1 file processed". TaskDefinition forces a system-scoped task to the
        // System profile whatever this value says. See docs/TASK_OUTCOMES.md "Result
        // profiles and words".
        public readonly TaskResultProfile $resultProfile = TaskResultProfile::Mutation,
        // changeVerb: an optional past participle for an accomplished change, as in
        // "3 files copied" or "3 of 10 files tagged". Empty, the default, resolves per
        // profile: Mutation to "modified" and Metadata to "updated". A Finder declares
        // resultWords instead. Set it when the generic word would mislead, because a copy
        // is not a modification. The verb fits "N files {verb}" and "would be {verb}".
        public readonly string            $changeVerb = '',
        // processedVerb: an optional past participle for examined but not accomplished,
        // as in "10 files processed" or "42,000 of 366,000 processed". Empty, the
        // default, is "checked" on a Finder and "processed" on every other profile. The
        // accomplishment verb does not belong here: a running copy that said "copied"
        // would claim files it has not copied yet.
        public readonly string            $processedVerb = '',
        // sharedOptions: whether the shared Run Options panel appears in this task's
        // Run Task panel, covering dry run, the include and exclude filters,
        // delay and timeout. See MasterOptions::SCHEMA. It is on by default, because
        // those knobs mean the same thing for every batch task and a user would rather
        // see an option they do not need than discover a baked-in literal they cannot
        // reach. Set it false only where they are meaningless, as on the plan-driven file
        // ops move, copy and rename, whose input is a validated plan rather than a filter
        // sweep.
        public readonly bool              $sharedOptions = true,
        // hiddenSharedOptions: drop individual master keys for this task, such as
        // `rename` on a finder that never renames. Use it sparingly, because a hidden
        // option still takes its default and only stops being offered. Prefer hiding one
        // key here to switching the whole section off.
        /** @var list<string> */
        public readonly array             $hiddenSharedOptions = [],
        // acceptedSharedOptions: master keys a task honors even though the master section
        // itself is off. The plan-driven file ops need this. The filter knobs are
        // meaningless against a validated plan, hence `sharedOptions: false`, but "skip
        // files another program is still writing" is not: moving or rewriting a file
        // mid-write is the accident it prevents, and the user needs a per-run way to
        // proceed anyway.
        //
        // They are listed here rather than in `optionsSchema` because MasterOptions still
        // owns these keys. The task states no default for them, so the value resolves
        // through the normal chain of engine baseline, `tasks.default_*`, preset and
        // per-run. Declaring one in `defaults` would land at tier 3 and outrank the
        // user's own /settings/tasks value.
        //
        // It is ignored when `masterOptions` is true, because every master key is
        // accepted then.
        /** @var list<string> */
        public readonly array             $acceptedSharedOptions = [],
        // requiredTools: external binaries this task cannot do its job without, checked
        // once at launch by TaskToolPreflight, so a missing one refuses immediately instead of
        // failing per file. It is declared rather than inferred, because only the task
        // knows whether it reaches ffmpeg on every file, on some, or not at all.
        //
        // Empty, the default, means not declared rather than needs nothing. Such a task
        // still has CommandRunner's own pre-flight refusing each command by name, so an
        // omission costs a worse message rather than a wrong refusal, which is the safe
        // direction for a list a human maintains.
        //
        // Only declare a tool the task needs unconditionally. A task that shells out for
        // some inputs only leaves it out, or it would refuse the inputs it could have
        // handled.
        /** @var list<\App\Core\Process\ExternalTool> */
        public readonly array             $requiredTools = [],
        // acceptsOutsideLibraryPaths: whether this task may be launched against a path that
        // is not inside a library root. False, the default, and TaskHandler refuses such a
        // launch before a job exists, for every trigger: the browser, the external API, the
        // webhook and the CLI all arrive there.
        //
        // The default is the fail-closed one because a task's targets are library files. A
        // request naming `C:\Windows\System32` is either a mistake or somebody using the
        // task engine as a way to reach the rest of the host, and neither is worth serving.
        //
        // Two tasks mean it. ImportFiles brings a file in from outside, and its destination
        // check runs the other way, refusing a destination that is NOT in a library. See its
        // docblock. AddToMediaManager adds back the titles of a removed library, whose files
        // sit outside every root, and it opens no file.
        public readonly bool              $acceptsOutsideLibraryPaths = false,
        // stagesOutput: whether this task produces a new file that replaces or splits the
        // original, or explicitly stages a rewritten file at its original path. It can
        // hold that output for Accept or Reject instead of installing it. Only such a task
        // shows the `finished_output` master option. See docs/TASK_ENGINE.md "Staged output".
        public readonly bool              $stagesOutput = false,
        /** @var array{message: string, type: 'info'|'warning'|'danger'}|null */
        public readonly ?array             $notice = null,
        // requiresOneOf: options of which at least one must be set before a launch.
        // A task with empty defaults declares the options that make it change a file.
        /** @var list<string> */
        public readonly array              $requiresOneOf = [],
        // resultWords: a Finder task's names for its rows, keyed `match`, `related` and
        // `not_match`, as in ['match' => 'Untracked', 'not_match' => 'Tracked']. Each is a
        // cell label in sentence case, and the match word also reads in "12 untracked of
        // 3,600 checked", so a Finder declares no changeVerb. A run that found nothing reads
        // "None untracked", which needs the match word to be an adjective, so a Finder whose
        // match word is a noun, such as Skips, also declares `none`, as 'No skips'. An omitted
        // word is the default Found, Related, Not a match, or "None" and the match word. Such
        // a Finder also declares the singular and plural it counts in, `noun` and `nouns`, as
        // 'skip' and 'skips', so its count reads "1 skip" rather than "1 skips". A task that
        // reports by season or title names its unit in `noun` and `nouns`, as 'title folder' and
        // 'title folders', so its run counts its units in that noun. A task whose rows are no files
        // names them in `row` and `rows`, as 'folder' and 'folders', so the task monitor counts and
        // offers to run them as folders. See TaskResultWording.
        /** @var array<string, string> */
        public readonly array              $resultWords = [],
        // leavesDiscTreesWhole: whether this task rewrites or renames a file in place, so a
        // file inside a film's BDMV or VIDEO_TS folder is skipped before the task sees it.
        // A disc's clips and navigation files only play as one tree, and a rewritten clip
        // breaks it. Move, copy, trash and Delete Title take the tree whole and leave this
        // false, as do the tasks that only read. TaskDiscTreeInventoryTest holds every
        // mutating task to one side. See docs/TASK_ENGINE.md "Adding a new task".
        public readonly bool               $leavesDiscTreesWhole = false,
        // outputIsProcessed: whether the file this task puts in the place of the one it took
        // counts as processed by it. The library gives a replaced file a new row, and Skip
        // Processed Files knows a file by its row, so without this a second run takes the
        // first run's output. A task declares it when it has no reason of its own to leave
        // a file alone, as Remux has none, because a task that reads what a file needs finds
        // nothing left to do in its own output. A run with Skip Processed Files off takes
        // the file again.
        public readonly bool               $outputIsProcessed = false,
        // builtInPresets: presets this task ships, listed first in every preset menu and
        // read-only there. The key is stable in kebab case and names the preset in the
        // database, so a rename of its name keeps every schedule and trigger bound to it.
        // The name is unique among this task's presets, ignoring case, and the options pass
        // TaskPresetOptionsValidator, which BuiltInPresetContractTest checks for every task.
        // TaskPresetBuiltInSync writes them on boot. A preset may list under `replaces` the
        // keys of built-ins that left the code, and then every schedule and trigger that named
        // one of them names it instead. See docs/TASK_ENGINE.md "Task presets".
        /** @var list<array{key: string, name: string, description: string, options: array<string, mixed>, replaces?: list<string>}> */
        public readonly array              $builtInPresets = [],
        // evaluatesFilters: whether the task tests the run's `--filters` conditions itself, so
        // the engine passes every file to it rather than skipping the ones that fail. Only
        // Find declares it, because its whole job is that test and its reasons say so.
        public readonly bool               $evaluatesFilters = false,
        // The six declarations below feed the task's labels in Run Task, worked out by
        // TaskDefinition::effect(). TaskEffectInventoryTest holds every user task's result.
        // See docs/TASK_ENGINE.md "Task labels".
        //
        // lossy: whether the task re-encodes audio or video for some or all files, which can
        // lower their quality. A stream copy is not lossy.
        public readonly bool               $lossy = false,
        // keepsNoCopy: whether the task can change an original where it stands without moving
        // a copy to the trash, as an mkvpropedit header edit does. A replacement through
        // FileInstaller trashes the original, so it does not count.
        public readonly bool               $keepsNoCopy = false,
        // fileHistoryRestores: whether Restore in File History writes a run's in-place edits
        // back, because the task records the track properties each edit changed, as Edit
        // Tracks and Remove Words from Track Titles do through TrackPropertyRecorder. A task that keeps no
        // copy and declares it still has a way back, so its label is not Irreversible. Only a
        // built-in task records them, and the script check refuses a script that declares it.
        public readonly bool               $fileHistoryRestores = false,
        // renamesOnly: whether the task changes file or folder names and never their contents.
        public readonly bool               $renamesOnly = false,
        // changesConnectedApps: whether a task that writes no file changes Sonarr, Radarr or a
        // media server, as tagging, a language update or a rescan request does.
        public readonly bool               $changesConnectedApps = false,
        // deletesWrittenFiles: whether the task deletes files that Tabularr wrote beside the
        // videos, as Remove .plexmatch Files deletes the .plexmatch files Tabularr wrote, and
        // leaves the videos and every other file as they are. Run Task labels it Removes files.
        // It is not removesFiles, which takes the files the task is given out of the library.
        public readonly bool               $deletesWrittenFiles = false,
        // experimental: why the task is experimental, shown as the tooltip of its Experimental
        // label. Empty, the default, means it is not.
        public readonly string             $experimental = '',
        // deprecated: why the task is deprecated, shown as the tooltip of its Deprecated label.
        // A deprecated task still runs for those who use it, and its label says not to start
        // using it. Empty, the default, means it is not.
        public readonly string             $deprecated = '',
        // resultTasks: the classes of tasks this task's results view offers for the rows a
        // user picks, as Find Renamed Title Folders offers Rename Title Folders to Match Media Manager. Each opens the
        // task's options for the selection, so nothing runs without a further click.
        /** @var list<class-string> */
        public readonly array              $resultTasks = [],
        // requiredConnections: the connection roles this task cannot do its job without, as
        // [ConnectionRole::MediaManager]. Run Task labels the task with the connected service's
        // name, and with none connected the task is unavailable and every launch door refuses
        // it, through TaskConnectionPreflight. A task that only uses a connection when an
        // option asks for it declares none. Tools every install ships get no label.
        /** @var list<\App\Connections\Registry\ConnectionRole> */
        public readonly array              $requiredConnections = [],
        // anyRequiredConnection: one connection of any role in requiredConnections is enough,
        // as for a task that asks whichever connections cover a title.
        public readonly bool               $anyRequiredConnection = false,
        // sharedOptionDescriptions: what a master option does in this task, by key, where the
        // shared description would say more than the run does.
        /** @var array<string, string> */
        public readonly array              $sharedOptionDescriptions = [],
        // connectionKinds: the media kinds whose media managers serve this task, as
        // [MediaKind::Series] for a task only Sonarr answers. Empty means any media manager.
        // A media server is never narrowed by kind.
        /** @var list<\App\Config\Model\MediaKind> */
        public readonly array              $connectionKinds = [],
        // resultListsRemovedFiles: the results view lists every file the run settled, those
        // gone from the library included, rather than the live files it matched. It is for a
        // report read from the library's history, as List Library File History is, and a removed row
        // is drawn struck through.
        public readonly bool               $resultListsRemovedFiles = false,
        // removesFiles: whether the task takes the files it is given out of the library and puts
        // nothing made from them in their place, as Move to Trash does. A task that replaces a
        // file with a new version of it leaves this false, although the old version goes to the
        // trash. The Block Move to Trash safety policy refuses a task that declares it.
        public readonly bool               $removesFiles = false,
        // removesOnlyWhatItFinds: whether a task that declares removesFiles takes out only the files
        // among those it is given that it finds to be of its kind, as Remove Release Leftover Files
        // takes a release's leftovers and leaves every episode and movie. A run over a whole library
        // is then what the task is for, so its launch is not refused for naming a folder that holds a
        // library, while the Block Move to Trash safety policy still refuses it.
        public readonly bool               $removesOnlyWhatItFinds = false,
        // movesFiles: whether the task renames, moves, or deletes the files it is given, as Move
        // Files, Import Files, and a split or a join do. `renamesOnly` and `removesFiles` say so
        // already, so a task with either leaves this false. A task that puts a new version of a
        // file in its place, such as a conversion or a track edit, does not move it. A run of a
        // task that moves files on a whole library takes turns with every run in that library,
        // and any other run on a library works beside them. TaskMovesFilesInventoryTest names
        // each task's answer. See docs/TASK_ENGINE.md "Which runs take turns on a path".
        public readonly bool               $movesFiles = false,
        // neverGoesAhead: whether a run of the task never starts ahead of an earlier run that
        // waits on the same files. A waiting run gives up its turn once a run it waits for has
        // been at work for ten minutes, so that a new import does not wait for hours. A task
        // whose runs each take long and may overlap, such as a conversion, declares this,
        // because a line of its runs would otherwise keep the waiting run from ever starting.
        // TaskNeverGoesAheadInventoryTest names the built-in tasks that declare it. See
        // docs/TASK_ENGINE.md "Which runs take turns on a path".
        public readonly bool               $neverGoesAhead = false,
        // targetNotices: whether App\Web\Services\TaskTargetNotices has something to say of the
        // chosen files before the run, such as a title a media manager would name back. The Run
        // Task panel asks for it above the options.
        public readonly bool               $targetNotices = false,
        // toolsFor: the external binaries the task runs for some files only, each list keyed by
        // the files that need it, such as 'An MKV' => [ExternalTool::MkvMerge]. A key completes
        // the sentence "<files> needs mkvmerge", so the manual's needs list names every tool a
        // run can reach and for which files. A tool every file needs belongs in requiredTools,
        // which also refuses the launch, and never here.
        /** @var array<string, list<\App\Core\Process\ExternalTool>> */
        public readonly array              $toolsFor = [],
        // models: the models the task reads with, which a person installs on
        // Settings → Media Tools, such as Tesseract's English model. Run Task names one that is not installed on
        // the task's row with the button that installs it, and the task's manual page lists them.
        // A model only some files need still belongs here, because the row says so before a run,
        // while a run whose every file needs a missing one stops at its start through
        // ChecksFileNeedsInterface.
        /** @var list<TaskModel> */
        public readonly array              $models = [],
        // schedulable: whether a person's own schedule may run this task, or the reason it may
        // not. Every built-in task answers, and TaskRegistry refuses to build one that leaves
        // it null, because a guessed answer either offers a task that changes files again on
        // every run or hides one a person needs. TaskScheduleInventoryTest names each task's
        // answer. A script that gives none runs on a schedule, because Tabularr cannot judge a
        // person's own script. See docs/TASK_ENGINE.md "Scheduling a task".
        public readonly ?Schedulable       $schedulable = null,
        // triggerable: whether a trigger may start this task, or the reason it may not. Every
        // built-in task another app may start answers, and TaskRegistry refuses to build one
        // that leaves it null, or one that answers while no other app can start it.
        // TaskTriggerInventoryTest names each task's answer. A script that gives none may be
        // started by a trigger. See docs/TASK_ENGINE.md "Starting a task from a trigger".
        public readonly ?Triggerable       $triggerable = null,
        // reportUnit: what one row of the task's report stands for. File, the default, gives each
        // file its row. Season and Title give each season or title one row, which counts the mix of
        // its files' outcomes and opens to list them, because the task's work and its verdict
        // cover the whole season or title, as a folder rename covers its title. It follows the
        // task's name, never a run's choice, so a run raises a smaller batch mode to the unit. The
        // `noun` and `nouns` of resultWords name the unit in counts, as 'title folder'. See
        // docs/TASK_OUTCOMES.md "Report units".
        public readonly ReportUnit         $reportUnit = ReportUnit::File,
        // stagedAdjustment: the adjustment the task's output offers while it waits in Staged
        // Files, as a kind with parameters and no code of its own, such as the Timeline of a
        // split's cuts, or a list of adjustments of different kinds, one button each, as Join
        // Video Parts offers Choose Parts and Trim at the Joins. Every task that declares
        // stagesOutput declares one, None included, and StagedAdjustmentDeclarationTest fails a
        // task that leaves it out, so no task builds an adjustment of its own beside the shared
        // kinds. See docs/TASK_ENGINE.md "Adjusting a staged output".
        /** @var StagedAdjustment|list<StagedAdjustment>|null */
        public readonly StagedAdjustment|array|null $stagedAdjustment = null,
        // sharedOptionEarlierDefaults: each default this task had for a master option, by key, in
        // the shape of an option's `earlier_defaults`, as `['include_extensions' => [['version' =>
        // 1, 'value' => ['srt'], 'saved' => TaskOptionHistory::FOLLOW]]]`. It is for a task that
        // changed its own default of a master option in `defaults`, because the master option
        // itself kept its default, so the change is the task's to declare. See TaskOptionHistory.
        /** @var array<string, list<array{version: int, value: mixed, saved: string}>> */
        public readonly array              $sharedOptionEarlierDefaults = [],
        // removesTracks: whether a run can leave a video without some of the tracks it had, as a
        // track removal does, or a conversion that puts the track it makes in the place of the
        // track it read. Run Task adds the Removes Tracks label beside the effect. See
        // docs/TASK_ENGINE.md "Task labels".
        public readonly bool               $removesTracks = false,
        // takesFilesOut: whether a run can take a file or a folder out of the library and put
        // nothing in its place under its name, beyond the files it is given, which removesFiles
        // speaks for: a file it sends to the trash as an OutputKind Trash, TrashConsumed, or
        // TrashJoined output, an original that its new version replaces under another name, or an
        // empty folder it removes. Run Task adds the Removes Files label to a task that declares
        // either, and TaskRemovalLabelsInventoryTest holds every task whose code names one of
        // those outputs to it. See docs/TASK_ENGINE.md "Task labels".
        public readonly bool               $takesFilesOut = false,
        // searchTerms: words a person may search for the task by that its name and description do
        // not hold, such as OCR for a task that reads image-based subtitles. Nobody sees them.
        // Run Task's search, the task choices of schedules, triggers, and presets, and the
        // website's search match them as they match the name. TaskSearchTermsTest fails a term
        // the name or the description already holds.
        /** @var list<string> */
        public readonly array              $searchTerms = [],
        // reviewReasonForEveryFile: whether the reason a run gives for holding a file for a look is
        // the same for every file, as the tasks that read image-based subtitles say that Tesseract
        // can misread a cue, rather than a reason about the file itself, such as a split's cut
        // times. Staged Files shows such a reason as the tooltip of the file's Needs a look chip,
        // and a reason about the file as a line under its row. See docs/TASK_ENGINE.md "Staged output".
        public readonly bool               $reviewReasonForEveryFile = false,
        // replacesTracksWith: what a task that declares removesTracks puts in the place of the tracks
        // it takes out, as a conversion to SRT puts SRT tracks or SRT files where its subtitle tracks
        // were. Run Task labels such a task Replaces Tracks, with the case's own tooltip, rather than
        // Removes Tracks. Null, the default, means the tracks go with nothing in their place.
        public readonly ?TrackReplacement  $replacesTracksWith = null,
        // removesFilesTitle: the tooltip of the Removes Files label of a task that declares removesFiles
        // or takesFilesOut. It says what the run takes out of the library, what takes its place where
        // something does, where the original goes, and the option it depends on where there is one.
        // TaskRemovalLabelsInventoryTest fails a built-in task that shows the label without it. A
        // script may leave it empty, and its label then shows TaskLabels::REMOVES_FILES_TITLE.
        public readonly string             $removesFilesTitle = '',
    ) {}
}
