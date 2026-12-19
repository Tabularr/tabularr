<?php

declare(strict_types=1);

namespace App\Tasks\Scripts;

use App\Config\Config;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;

/**
 * Whether this install runs script tasks at all, from `script_tasks_enabled` in config.json.
 *
 * It is off by default. Off, no process reads the tasks folder, checks or loads a file, or runs
 * a script, whatever each file's own switch says, and each row keeps its state for when it comes
 * back on. Only a person who can edit config.json changes it, because
 * {@see \App\Config\Writing\ConfigJsonStore} keeps the key as the file has it. It is non-final so
 * a test stubs {@see isOn()}.
 */
class ScriptTaskMasterSwitch
{
    /** The refusal of a script task while the switch is off, with its label for the placeholder. */
    public const string OFF = '%s is a script task, and script tasks are off. ' . NameMark::OPEN . SettingsPath::ScriptTasks->value . NameMark::CLOSE . ' says how to turn them on.';

    /** The refusal of a request that needs script tasks while the switch is off. */
    public const string OFF_REQUEST = 'Script tasks are off. ' . NameMark::OPEN . SettingsPath::ScriptTasks->value . NameMark::CLOSE . ' says how to turn them on.';

    /** The refusal of an upload of a program while the switch is off, with the file name for the placeholder. */
    public const string OFF_PROGRAM_UPLOAD = '%s is a program, and programs are not uploaded while script tasks are off. ' . NameMark::OPEN . SettingsPath::ScriptTasks->value . NameMark::CLOSE . ' says how to turn them on.';

    public function __construct(private readonly Config $config) {}

    public function isOn(): bool
    {
        return $this->config->fileSettingBool('script_tasks_enabled');
    }
}
