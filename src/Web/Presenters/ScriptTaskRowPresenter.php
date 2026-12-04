<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\ListWords;
use App\Tasks\Scripts\ScriptTask;
use App\Tasks\Scripts\ScriptTaskState;

/**
 * The rows of Settings → Script Tasks, one per file the tasks folder holds or has held.
 *
 * A row describes the declaration the user approved, or else the latest check's. A file whose
 * fingerprint has no answer yet shows as being checked, because the page started that check.
 * A Changed row lists what changed: the fingerprint, and the `#[Task]` arguments the new check
 * answered differently, which the view words around the attribute's name.
 *
 * @phpstan-type ScriptTaskRowView array{fileName: string, label: string, key: string, description: string, state: string, tone: StateDotTone, error: string, note: string, quiet: bool, checking: bool, on: bool, canSwitch: bool, needsConfirm: bool, sha256: string, changes: list<string>, changedArguments: string, removable: bool}
 */
final class ScriptTaskRowPresenter
{
    /** How many characters of a fingerprint a row shows. */
    private const int SHORT_FINGERPRINT = 12;

    /**
     * @param list<ScriptTask>          $rows         Every `script_tasks` row.
     * @param array<string, string|null> $fingerprints Each `.php` file the folder holds now, with its fingerprint or null when it cannot be read.
     * @return list<ScriptTaskRowView>
     */
    public static function rows(array $rows, array $fingerprints): array
    {
        $views = [];
        $seen = [];
        foreach ($rows as $row) {
            $seen[$row->fileName] = true;
            $checking = array_key_exists($row->fileName, $fingerprints) && !$row->answers($fingerprints[$row->fileName]);
            $views[] = self::row($row, $checking);
        }
        foreach ($fingerprints as $fileName => $fingerprint) {
            if (!isset($seen[$fileName])) {
                $views[] = self::unchecked($fileName);
            }
        }
        usort($views, static fn(array $a, array $b): int => strcmp($a['fileName'], $b['fileName']));

        return $views;
    }

    /** The state's name as the State column shows it. */
    public static function stateLabel(ScriptTaskState $state): string
    {
        return match ($state) {
            ScriptTaskState::New => 'New',
            ScriptTaskState::On => 'On',
            ScriptTaskState::Off => 'Off',
            ScriptTaskState::Changed => 'Changed',
            ScriptTaskState::Failed => 'Failed',
            ScriptTaskState::Missing => 'Missing',
        };
    }

    /** The state dot of each state: live when it runs, warning when it needs the user. */
    public static function stateTone(ScriptTaskState $state): StateDotTone
    {
        return match ($state) {
            ScriptTaskState::On => StateDotTone::Live,
            ScriptTaskState::New => StateDotTone::Info,
            ScriptTaskState::Changed, ScriptTaskState::Failed => StateDotTone::Warning,
            ScriptTaskState::Off, ScriptTaskState::Missing => StateDotTone::Muted,
        };
    }

    /** @return ScriptTaskRowView */
    private static function row(ScriptTask $row, bool $checking): array
    {
        $shown = self::taskArguments($row->approvedDefinition ?? $row->probeDefinition);
        $accepted = $row->probeError === null && $row->probeSha256 !== null && $row->probeDefinition !== null;

        return [
            'fileName'     => $row->fileName,
            'label'        => self::text($shown['label'] ?? null),
            'key'          => $row->taskKey ?? '',
            'description'  => self::text($shown['description'] ?? null),
            'state'        => self::stateLabel($row->state),
            'tone'         => self::stateTone($row->state),
            'error'        => $row->probeError ?? '',
            'note'         => $checking ? '' : self::note($row->state),
            'quiet'        => self::isQuiet($row, $checking),
            'checking'     => $checking,
            'on'           => $row->state === ScriptTaskState::On,
            'canSwitch'    => $row->state === ScriptTaskState::On || ($accepted && !$checking && $row->state !== ScriptTaskState::Missing && $row->state !== ScriptTaskState::Failed),
            'needsConfirm' => $row->probeSha256 !== $row->approvedSha256,
            'sha256'       => $row->probeSha256 ?? '',
            'changes'      => $row->state === ScriptTaskState::Changed ? self::changes($row) : [],
            'changedArguments' => $row->state === ScriptTaskState::Changed ? self::changedArguments($row) : '',
            'removable'    => $row->state === ScriptTaskState::Missing && !$checking,
        ];
    }

    /** @return ScriptTaskRowView */
    private static function unchecked(string $fileName): array
    {
        return [
            'fileName'     => $fileName,
            'label'        => '',
            'key'          => '',
            'description'  => '',
            'state'        => 'New',
            'tone'         => StateDotTone::Info,
            'error'        => '',
            'note'         => '',
            'quiet'        => true,
            'checking'     => true,
            'on'           => false,
            'canSwitch'    => false,
            'needsConfirm' => true,
            'sha256'       => '',
            'changes'      => [],
            'changedArguments' => '',
            'removable'    => false,
        ];
    }

    /** What a state asks of the user or says of the file, under its name, or ''. */
    private static function note(ScriptTaskState $state): string
    {
        return match ($state) {
            ScriptTaskState::New => 'Waits for you to switch it on.',
            ScriptTaskState::Missing => 'The file is gone from the tasks folder.',
            default => '',
        };
    }

    /**
     * Whether a row fades, which says it does not run and asks nothing of the user. A New row
     * waits for its switch, and a row with a problem reports it.
     */
    private static function isQuiet(ScriptTask $row, bool $checking): bool
    {
        return match ($row->state) {
            ScriptTaskState::On => false,
            ScriptTaskState::New => $checking,
            ScriptTaskState::Changed => false,
            ScriptTaskState::Failed => $checking,
            ScriptTaskState::Off, ScriptTaskState::Missing => $checking || ($row->probeError ?? '') === '',
        };
    }

    /**
     * How a Changed row's fingerprint moved since the user switched it on.
     *
     * @return list<string>
     */
    private static function changes(ScriptTask $row): array
    {
        return $row->probeSha256 === $row->approvedSha256
            ? []
            : ['Fingerprint ' . self::short($row->approvedSha256) . ' when switched on, now ' . self::short($row->probeSha256) . '.'];
    }

    /**
     * The `#[Task]` arguments the new check of a Changed row answered differently from the
     * approved declaration, worded as a list, or '' when none differs.
     */
    private static function changedArguments(ScriptTask $row): string
    {
        if ($row->probeError !== null || $row->probeDefinition === null) {
            return '';
        }
        $approved = self::taskArguments($row->approvedDefinition);
        $probed = self::taskArguments($row->probeDefinition);
        $differ = [];
        foreach (array_unique([...array_keys($approved), ...array_keys($probed)]) as $name) {
            if (($approved[$name] ?? null) !== ($probed[$name] ?? null)) {
                $differ[] = (string) $name;
            }
        }

        return $differ === [] ? '' : ListWords::joined($differ);
    }

    /**
     * The `#[Task]` arguments of a stored declaration.
     *
     * @param array<mixed>|null $declaration
     * @return array<array-key, mixed>
     */
    private static function taskArguments(?array $declaration): array
    {
        $task = $declaration['task'] ?? null;

        return is_array($task) ? $task : [];
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    private static function short(?string $sha256): string
    {
        return $sha256 === null ? 'unknown' : substr($sha256, 0, self::SHORT_FINGERPRINT);
    }
}
