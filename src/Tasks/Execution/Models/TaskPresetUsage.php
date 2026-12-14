<?php

declare(strict_types=1);

namespace App\Tasks\Execution\Models;

use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;

/**
 * The schedules and triggers that use one task preset, by name.
 *
 * A preset in use cannot be deleted, because each of them would lose the options it runs
 * with. The refusal names every one, so the user knows what to change first.
 */
final readonly class TaskPresetUsage
{
    /**
     * @param list<string> $schedules schedule names, sorted ignoring case
     * @param list<string> $triggers trigger names, sorted ignoring case
     */
    public function __construct(
        public array $schedules = [],
        public array $triggers = [],
    ) {}

    public function isInUse(): bool
    {
        return $this->schedules !== [] || $this->triggers !== [];
    }

    /** The refusal a delete of a preset in use answers with. */
    public function refusal(string $presetName): string
    {
        return sprintf(
            '"%s" is used by %s. Choose another preset in %s first.',
            $presetName,
            ListWords::joined($this->phrases()),
            count($this->schedules) + count($this->triggers) === 1 ? 'it' : 'them',
        );
    }

    /**
     * The schedules then the triggers as phrases, such as "the schedule "Nightly"" or
     * "the triggers "A" and "B"".
     *
     * @return list<string>
     */
    private function phrases(): array
    {
        $phrases = [];
        foreach ([['schedule', 'schedules', $this->schedules], ['trigger', 'triggers', $this->triggers]] as [$singular, $plural, $names]) {
            if ($names === []) {
                continue;
            }
            $quoted = array_map(static fn(string $name): string => '"' . $name . '"', $names);
            $phrases[] = 'the ' . CountFormatter::noun(count($quoted), $singular, $plural) . ' ' . ListWords::joined($quoted);
        }

        return $phrases;
    }
}
