<?php

declare(strict_types=1);

namespace App\Config\Cli;

use App\Config\SettingsRegistry;
use App\Core\Utils\NameMark;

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
 * A task that declares a value of its own takes the stricter of that value and the setting, where
 * Always Wait is stricter than Wait When Unsure and that than Install, so no task is less strict
 * than the setting, and a value chosen for one run or kept in a preset wins over both.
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

    /** What the option does, as every task's Run Options say it. */
    public const string DESCRIPTION = 'What happens to a task\'s output once it passes verification. Install puts it in place of the original at once. Always Wait keeps it in Staged Files until you accept or reject it. Wait When Unsure installs it unless the task is unsure of it, by the measure its manual page gives, and then keeps it in Staged Files.';

    /**
     * What no value of the option holds back, because a copy of the whole video would wait for a
     * few kilobytes of change. The Run Options of the tasks that make such an edit, the row in
     * Safety, the manual, and the note beside Apply in Edit Tracks and Edit Subtitles all say it in
     * these words.
     */
    public const string WRITTEN_AT_ONCE = 'Edits that change only the titles, languages, or flags of an MKV are written into the file right away.';

    /** The way back from {@see WRITTEN_AT_ONCE}, which File History keeps for the newest edit of a file. */
    public const string UNDO_AT_ONCE = NameMark::OPEN . 'File History' . NameMark::CLOSE . ' can restore the old ones.';

    /** The description in the Run Options of a task that edits an MKV where it stands. */
    public const string DESCRIPTION_WITH_MKV_EDITS = self::DESCRIPTION . ' ' . self::WRITTEN_AT_ONCE . ' ' . self::UNDO_AT_ONCE;

    /**
     * The choices the Run Task panel offers, in order, each with the label {@see label()} gives.
     * The setting offers the same values under the names of
     * {@see \App\Web\Presenters\SafetyChoices::finishedOutput()}, where Install is Automatic.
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

    /** This value or the setting's, whichever holds more outputs back. */
    public function stricterOf(self $setting): self
    {
        return $setting->strictness() > $this->strictness() ? $setting : $this;
    }

    /**
     * The defaults a task declares as they hold under the setting: a Finished Output value of the
     * task's own gives way to a stricter setting, and every other default stays as declared.
     *
     * Every reader of a task's declared defaults that shows or applies this option takes them
     * through here, so the panel, the run, and the notes of the dialogs agree.
     *
     * @template TKey of array-key
     * @param array<TKey, mixed> $declared The task's `#[Task(defaults: …)]`.
     * @param string $settingValue The stored value of {@see SETTING}.
     * @return array<TKey, mixed>
     */
    public static function underSetting(array $declared, string $settingValue): array
    {
        $setting = self::fromStored($settingValue) ?? self::registered();
        foreach ($declared as $key => $value) {
            if ($key === self::OPTION) {
                $declared[$key] = self::fromStored($value)?->stricterOf($setting)->value ?? $value;
            }
        }

        return $declared;
    }

    /**
     * The value a run of the task has when nobody chose one: the task's own value or the setting,
     * whichever is stricter, or the setting for a task that declares none.
     *
     * @param array<array-key, mixed> $declared The task's `#[Task(defaults: …)]`.
     */
    public static function defaultOf(array $declared, string $settingValue): self
    {
        return self::fromStored(self::underSetting($declared, $settingValue)[self::OPTION] ?? null)
            ?? self::fromStored($settingValue)
            ?? self::registered();
    }

    /**
     * The options of a run or a preset without a Finished Output that equals `$default`, the value
     * the task had by default when they were set. Run Task sends every value it shows, so such a
     * value says that nobody chose another, and left out it follows the setting, also when the
     * setting changes before the preset runs.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public static function withoutDefault(array $options, self $default): array
    {
        if (self::fromStored($options[self::OPTION] ?? null) === $default) {
            unset($options[self::OPTION]);
        }

        return $options;
    }

    private function strictness(): int
    {
        return match ($this) {
            self::Install => 0,
            self::WaitWhenUnsure => 1,
            self::AlwaysWait => 2,
        };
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
