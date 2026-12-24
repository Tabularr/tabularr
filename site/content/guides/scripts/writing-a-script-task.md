---
title: Write a script task
description: A script task is one PHP file you put in the tasks folder. Once you turn script tasks on and switch it on, it runs like any built-in task, from Run Task, a preset, a schedule, a trigger, or the API.
order: 2
where:
  - Settings → Script Tasks
covers:
  - examples/script-tasks/FindSampleFiles.php
  - src/Web/Views/pages/settings/script-tasks.php
  - src/Web/Views/partials/settings/script-tasks/script-task-list.php
  - web/assets/js/app/settings-script-tasks.js
  - src/Web/Views/partials/settings/script-tasks/off.php
  - src/Web/Presenters/ScriptTaskInstall.php
  - src/Tasks/Scripts/ScriptTaskMasterSwitch.php
  - src/Tasks/Scripts/ScriptTaskFileShape.php
  - src/Tasks/Scripts/ScriptTaskInspector.php
  - src/Tasks/Scripts/ScriptTaskKeyCheck.php
  - src/Tasks/Scripts/ScriptTaskState.php
  - src/Core/DataFolder/HandFilledFolder.php
  - deploy/docker/entrypoint.sh
  - page:Settings.ScriptTasks
help:
  - subject:writing-a-script-task#find-the-tasks-folder
---

> [!CAUTION]
> **A script task runs as Tabularr's own account.** It can read, change, or delete anything Tabularr can, its databases and settings included. Put only files you trust in the tasks folder.

## Turn on script tasks

Script tasks are off until you turn them on in `config.json` on the server. While they are off, Tabularr does not read the tasks folder, and no script file is checked, loaded, listed, or run. {page:Settings.ScriptTasks} says they are off and gives the steps that turn them on for your own install, each command with a button that copies it. No setting in Tabularr can turn them on, so someone who can only sign in cannot run code on the server this way.

Open `config.json` on the server, set `script_tasks_enabled` to `true` in `global_config`, and save it. Then restart Tabularr, which is what applies the change: choose *Restart* on {page:Settings.ScriptTasks}, or in the menu behind the power icon at the top right. Where no button is offered, stop Tabularr and start it the way you started it.

```json title="config.json"
{
  "global_config": {
    "script_tasks_enabled": true
  }
}
```

<!-- tabs -->
<!-- tab Linux -->

```console title="Linux"
$ sudoedit /var/lib/tabularr/config.json
```

Save with Ctrl+O and Enter, and leave with Ctrl+X. On Rocky 9, `sudoedit` opens `vi`, and on Arch Linux it looks for `vi`, which a new install lacks. There, install an editor with `sudo dnf install nano` or `sudo pacman -S nano`, and write `EDITOR=nano sudoedit` in place of `sudoedit`.

<!-- tab Windows -->

For a Windows service, run this in PowerShell opened as administrator. Tabularr Desktop runs under your own Windows account, so an ordinary PowerShell window is enough there.

```powershell title="Windows"
notepad C:\ProgramData\Tabularr\config.json
```

<!-- tab Mac -->

The file is in your own Library folder, so no administrator is needed. `open -e` opens it in TextEdit.

```console title="Mac"
$ open -e ~/Library/Application\ Support/Tabularr/config.json
```

<!-- tab Docker -->

The file is in the folder you mount at `/data`, which is `data` beside your compose file in [Install with Docker](../getting-started/install-with-docker.md). Run this from the folder that holds the compose file. Use `sudo nano` when `PUID` names another account than yours. With a volume at `/data` in place of a folder, follow the Docker Desktop steps, with any text editor.

```console title="Docker"
$ nano data/config.json
```

<!-- tab Docker Desktop -->

The file is inside the `tabularr-data` volume, so copy it out, edit it, and copy it back. Restart the container here rather than Tabularr, because only the container's own start gives the file back to Tabularr's account and makes it private again. The copy holds Tabularr's keys, so the last line deletes it.

```powershell title="Docker Desktop"
docker cp tabularr:/data/config.json config.json
notepad config.json
docker cp config.json tabularr:/data/config.json
docker restart tabularr
del config.json
```

<!-- tab Rootless Podman -->

The file is inside the `tabularr-data` volume, whose folder your account can open only through `podman unshare`.

```console title="Rootless Podman"
$ podman unshare nano "$(podman volume inspect tabularr-data --format '{{.Mountpoint}}')/config.json"
```

<!-- /tabs -->

To turn script tasks off again, set it back to `false` and restart. A script you switched on keeps its switch for when they come back. A run that was waiting fails within a minute of the restart and says why. On Windows the restart ends a run that was under way, and elsewhere *Restart* lets it finish.

## Find the tasks folder

The tasks folder is `tasks` inside Tabularr's data folder, and Tabularr creates it empty. With script tasks on, {page:Settings.ScriptTasks} shows its full path in the warning at the top of the page, with a button that copies it. In a container that is its path inside the container.

| Install | Tasks folder |
|---|---|
| Linux package | `/var/lib/tabularr/tasks` |
| Windows | `C:\ProgramData\Tabularr\tasks` |
| Docker | `tasks` in the folder you mount at `/data` |
| Docker Desktop | `/data/tasks` in the container |
| Rootless Podman | `/data/tasks` in the container |

The folder belongs to the account Tabularr runs as, as the rest of the data folder does. On Linux that is the `tabularr` account, so copy a file in as root and hand it to that account:

```console title="Linux package"
$ sudo install -o tabularr -g tabularr -m 0640 FindSampleFiles.php /var/lib/tabularr/tasks/
```

On Windows the folder takes the data folder's permissions, so copy a file in from an administrator's account. Docker and Docker Desktop copy a file in with `docker cp FindSampleFiles.php tabularr:/data/tasks/`, and rootless Podman with `podman cp FindSampleFiles.php tabularr:/data/tasks/`. The container gives the folder to the account it runs as at each start.

## Copy in the example

The example below is a finder named Find Sample Files. It lists the video files whose name marks them as a sample, such as `Film.2020.sample.mkv`, and whose size is under a limit you set. Save it as `FindSampleFiles.php` in the tasks folder. The file name and the class name must match.

Open {page:Settings.ScriptTasks}. The page checks every file it has not seen in a separate process, and the row reads *New* when the check passes. Tabularr also notices a new or changed file within a minute without the page open.

A file the check refuses reads *Failed*, with the reason on its row. A script that dies while loading shows PHP's own error and its line number, and a file Tabularr's account cannot read says so. Fix the file and save it, and the page checks it again. *Check Again* checks every file, changed or not.

## Switch it on

Turn on the row's switch. Tabularr asks once for each version of a file, because switching a script on is what lets its code run:

> The code in FindSampleFiles.php then runs as Tabularr's own account whenever Find Sample Files runs, and can read, change, or delete anything Tabularr can.

Choose *Switch On*. Find Sample Files now appears in *Run Task* under *Find*, with a *Script* badge, and runs like any other finder. Its one option, Sample Size Limit, is in the task's options with the rest. Each file it lists is marked *Sample*, and a run that finds none reads "No samples", which are the words `resultWords` gives for `match` and `none` in the code below.

## Edit a script

When a file changes after you switch it on, Tabularr switches it off before its next run, and the row reads *Changed*. Status raises a warning that names the file, and a run that was waiting fails with the reason. The row shows what changed in the task's declaration, if anything did.

Check the new version, then turn the switch on again. Tabularr asks again, because the code is new.

A file you move out of the folder reads *Missing*, and its runs keep their name in the task history. When the same file comes back unchanged, it takes back its state, so a script that was on is on again. *Remove* clears the record of a file that is gone for good.

## The example in full

```php title="FindSampleFiles.php"
<?php

declare(strict_types=1);

namespace Tabularr\ScriptTasks;

use App\Config\Config;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Contracts\Task;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\TaskRunOptions;

/**
 * Lists video files whose name marks them as a sample and whose size is under a limit.
 *
 * A release often carries a short clip named `sample` beside the film or the episode. This
 * finder reports each one, so the user can remove it. It is the example script task: copy it
 * into the data root's `tasks/` folder, then switch it on in Settings → Script Tasks.
 */
#[Task(
    key: '5d117bce',
    label: 'Find Sample Files',
    writesFiles: false,
    description: 'Lists video files whose name marks them as a sample and whose size is under the limit.',
    icon: 'fa-scissors',
    category: 'find',
    defaults: [
        'include_extensions' => ['@video'],
        'max_size_mb'  => self::DEFAULT_MAX_SIZE_MB,
    ],
    optionsSchema: [
        [
            'key'         => 'max_size_mb',
            'type'        => 'number',
            'label'       => 'Sample Size Limit',
            'description' => 'A file named as a sample is listed only when it is smaller than this.',
            'min'         => 1,
            'unit'        => 'MB',
        ],
    ],
    mutatesFiles: false,
    resultProfile: TaskResultProfile::Finder,
    resultWords: ['match' => 'Sample', 'none' => 'No samples'],
)]
final class FindSampleFiles extends AbstractBatchProcessor
{
    /** Larger than any sample clip, and smaller than a short episode. */
    public const int DEFAULT_MAX_SIZE_MB = 300;

    /** The word "sample" standing alone in a name, as in `Film.2020.sample` or `sample-film`. */
    private const string SAMPLE_PATTERN = '/(?<![a-z0-9])sample(?![a-z0-9])/i';

    public function __construct(
        Config $config,
        LoggerInterface $logger,
        ResultHandler $resultHandler,
        private readonly TaskRunOptions $taskRunOptions,
        private readonly ByteFormatter $byteFormatter,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        if (preg_match(self::SAMPLE_PATTERN, $taskRunFile->getFileName()) !== 1) {
            return ItemResult::unchanged(FileReport::summary('The name does not mark a sample'));
        }

        $limitMb = Cast::toInt($this->taskRunOptions->get('max_size_mb', self::DEFAULT_MAX_SIZE_MB), self::DEFAULT_MAX_SIZE_MB);
        $size = $taskRunFile->getFileSize();
        $sizeText = $this->byteFormatter->format($size);
        if ($size >= $limitMb * 1024 * 1024) {
            return ItemResult::unchanged(FileReport::summary('Named as a sample, but ' . $sizeText . ' is not under ' . $limitMb . ' MB'));
        }

        return Result::successWithObject(
            ProcessOutcome::matched()->withReport(FileReport::summary('A sample of ' . $sizeText)),
            'The file is a sample.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }
}
```

## What a script may contain

The check reads the file before anything runs it, and refuses a file that breaks one of these rules, with the line it found.

- The file declares one class in the namespace `Tabularr\ScriptTasks`, named as the file is.
- The class extends `AbstractBatchProcessor` and carries `#[Task]`, the same attribute every built-in task carries.
- The file holds only the opening tag, `declare(strict_types=1)`, the namespace, `use` lines, and the class. A function, an `include`, a `require`, and an `eval` are refused.
- `#[Task]` holds plain values, constants, and class constants. A `new`, a call, or a closure there is refused, so reading it runs no code.
- Every class the file names is a PHP class or one of Tabularr's classes made for scripts. The check names any other class it finds.

The classes made for scripts cover what a task needs:

- The file being processed, its options, and its MediaInfo.
- The library it sits in, and what Sonarr or Radarr records about it.
- Running a tool such as ffmpeg under the task's time limit.
- Installing a new file beside the original.

FFmpeg and FFprobe read an input as a media or subtitle file only, so a script that reads a playlist or a list of files puts its format before it, as in `-f concat -i list.txt`. A script cannot stage its output for review, plan its changes in a dialog, or ship presets of its own.

Until Tabularr reaches 1.0, an update that raises the middle number of its version can change one of these classes, and its notes say so under Before You Update. A script that no longer fits reads *Failed* with the reason. [What an update keeps](../../manual/reference/updates-and-versions.md#what-an-update-keeps) has the rest.

> [!NOTE]
> **The check is not a sandbox.** It keeps a script to the shape above, and a script can still reach further by building a name while it runs. Switching a script on is the decision that lets it run, which is why Tabularr asks.

## Label what it does

*Run Task* shows a label beside each task's name, such as Report only or Modifies, and a script gets the *Script* label as well. [Labels](../../manual/tasks/run-task.md#labels) says what each one means. Tabularr picks the label from what `#[Task]` says about your script, so set these to match what it really does.

| In `#[Task]` | Use it when the script | Label |
|---|---|---|
| `writesFiles: false` | Only reads files | Report only |
| `writesFiles: false` and `changesConnectedApps: true` | Writes no file, and changes Sonarr, Radarr, Lidarr, or a media server | Connected apps |
| `mutatesFiles: false` | Writes new files beside the ones it reads and leaves those alone | Adds files |
| `renamesOnly: true` | Changes names and never contents | Renames |
| `keepsNoCopy: true` | Changes a file where it stands and keeps no copy in the trash, as `mkvpropedit` does | Irreversible |
| None of these | Changes files and keeps the originals in the trash | Modifies |

Set `movesFiles: true` as well when the script moves or deletes the files it is given. A run of it on a whole library then waits for the runs at work on files in that library, and they wait for it. `renamesOnly: true` says so already. Any other script that changes files runs on a whole library beside them.

Set `stagesOutput: true` when the script writes a new version of a file and installs it with `FileInstaller`. The script's *Run Options* then show *Finished Output*, and with it at *Always Wait* each new version waits in {page:Staged} until you accept it.

Three more add a label of their own: `lossy: true` for a script that re-encodes audio or video, `experimental: 'Why'` for one that is new or unproven, with your text as the label's tooltip, and `takesFilesOut: true` for one that can take files or folders out of the library, which shows the red *Removes Files*. With `removesFilesTitle: 'What goes'` beside it, the label's tooltip says in your words what goes and what takes its place.

## Give it a key of its own

`key` in `#[Task]` is the task's permanent identity, eight lowercase hexadecimal characters with at least one letter. Presets, schedules, triggers, and the API name the task by it. Before you write a new script, choose *New Task Key* on {page:Settings.ScriptTasks}, which prints a key no task on this install holds.

The check refuses a key or a task name that a built-in task or another file in the folder already has. If an update brings a built-in task with your script's key or name, the built-in task wins, and the row reads *Failed* with the task that holds it.
