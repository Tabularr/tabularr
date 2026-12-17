<?php

declare(strict_types=1);

namespace App\Tasks\Execution\Models;

use App\Config\SettingsRegistry;

/**
 * The Finished Output run option of a task that declares `stagesOutput`: what happens to an
 * output once it passes verification.
 *
 * Install puts it in place of the original at once. Always Wait keeps it in Staged Files until a
 * person accepts or rejects it. Wait When Unsure installs it unless the task finds it unsure by
 * the task's own measure, which the task's manual page gives, such as a split whose cut nothing
 * confirms, and then keeps it in Staged Files with a sentence that says why. A task with no
 * measure of its own installs every output under Wait When Unsure.
 *
 * A task may hold an output for a look under every value, as a split does when a subtitle cannot
 * be cut at its parts. The setting `tasks.default_finished_output` is Install, because a staged
 * video takes its disk space twice until it is accepted and a scheduled run that waits installs
 * nothing until a person comes back. See docs/TASK_ENGINE.md "Staged output".
 */
enum FinishedOutput: string
{
    case AlwaysWait = 'always-wait';
    case WaitWhenUnsure = 'wait-when-unsure';
    case Install = 'install';

    /** The run option's key, which the setting, presets, schedules, and the command line name. */
    public const string OPTION = 'finished_output';

    /** The setting that gives every task its value unless the task declares its own. */
    public const string SETTING = 'tasks.default_finished_output';


    /**
     * The choices the Run Task panel and Settings, Tasks offer, in order, each with the label
     * {@see label()} gives.
     *
     * @var list<array{value: string, label: string}>
     */
    public const array CHOICES = [
        ['value' => 'always-wait', 'label' => 'Always Wait'],
        ['value' => 'wait-when-unsure', 'label' => 'Wait When Unsure'],
        ['value' => 'install', 'label' => 'Install'],
    ];

    /**
     * The value of a run that names none, which is the setting's registered default, so the
     * registry stays the one owner of it.
     */
    public static function registered(): self
    {
        return self::fromStored(SettingsRegistry::defaultFor(self::SETTING)) ?? self::Install;
    }

    /** The value `$value` names, or null for a value no choice has. */
    public static function fromStored(mixed $value): ?self
    {
        return is_string($value) ? self::tryFrom(strtolower(trim($value))) : null;
    }

    public function label(): string
    {
        return match ($this) {
            self::AlwaysWait => 'Always Wait',
            self::WaitWhenUnsure => 'Wait When Unsure',
            self::Install => 'Install',
        };
    }
}
