<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Backup\SetAsideFiles;
use App\Config\Config;
use App\Config\Registry\LibraryRegistry;
use App\Core\Lifecycle\DesktopServer;
use App\Tasks\Scripts\ScriptTaskMasterSwitch;
use App\Web\Models\SettingsSearchEntry;

/**
 * Says which entries of the settings search this install draws, so that a result never opens a
 * page that shows nothing of what the result named.
 *
 * {@see SettingsSearchIndex} reads the view sources, which hold every row a page can draw. A
 * page leaves some of them out for a whole install: the Reachable From row outside a Desktop
 * Server, the Work Folders section while no work folder exists and none can be made, the
 * Set-Aside Files section of Settings → Backups while no file is set aside, and the list of Script
 * Tasks or the steps that turn them on, whichever the switch in config.json does not ask for. Each rule here repeats the condition the page draws by, and
 * `SettingsSearchWalkTest` renders the pages to hold the two together.
 *
 * A row a page draws only in some states stays in the search when its section is on the page
 * in every state, as Current Password is, because the section that opens says what brings the
 * row.
 */
class SettingsSearchScope
{
    public function __construct(
        private readonly Config $config,
        private readonly LibraryRegistry $libraryRegistry,
        private readonly ScriptTaskMasterSwitch $scriptTasks,
        private readonly SetAsideFiles $setAsideFiles,
    ) {}

    /** Whether the page of `$entry` draws what the entry names on this install. */
    public function draws(SettingsSearchEntry $entry): bool
    {
        return match ($entry->page . ' ' . $entry->key) {
            'libraries work-folders' => $this->config->fileSettingBool('tasks_outside_libraries') || $this->libraryRegistry->getWorkFolders() !== [],
            'security server.listen' => DesktopServer::runsHere(),
            'backups set-aside' => $this->setAsideFiles->all() !== [],
            'script-tasks turn-on' => !$this->scriptTasks->isOn(),
            'script-tasks script-tasks', 'script-tasks script_tasks.check_again', 'script-tasks script_tasks.new_key' => $this->scriptTasks->isOn(),
            default => true,
        };
    }
}
