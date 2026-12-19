<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;
use App\Core\Utils\TitleCase;
use App\Tasks\Execution\Models\TaskResultWording;

/**
 * What a finished dry run offers as Run for Real on the files it found: the run over `$count`
 * files, or seasons or titles in a run that reports by one, or the button held back with the
 * reason, because every row is unchecked or because the task history cleared the dry run's list.
 * {@see DryRunFoundFiles::offerFor()} decides it, and a dry run that found nothing to change and
 * nothing it could not judge has no offer, so its footer shows Run for Real alone.
 */
final readonly class FoundFilesOffer
{
    private function __construct(
        /** The files, or seasons or titles, the run takes, 0 while it is held back. */
        public int $count,
        /** Whether every row is unchecked. */
        public bool $noneChecked = false,
        /** The days after which the task history cleared the dry run's list, or 0 when it is kept. */
        public int $clearedDays = 0,
    ) {}

    public static function ready(int $count): self
    {
        return new self(max(1, $count));
    }

    public static function noneChecked(): self
    {
        return new self(0, noneChecked: true);
    }

    public static function cleared(int $days): self
    {
        return new self(0, clearedDays: max(1, $days));
    }

    /** Whether the button runs, rather than saying why it does not. */
    public function runs(): bool
    {
        return !$this->noneChecked && $this->clearedDays === 0;
    }

    /** The button's label, as "Run for Real on 5 Files", or "Run for Real on Found Files" once the list is cleared. */
    public function label(TaskResultWording $wording): string
    {
        return TitleCase::apply('Run for Real on ' . ($this->clearedDays > 0 ? 'found ' . $wording->itemNoun(2) : $wording->items($this->count)));
    }

    /** Why the button does not run, for its tooltip, or '' when it runs. */
    public function refusal(TaskResultWording $wording): string
    {
        if ($this->clearedDays > 0) {
            return "Tabularr cleared this dry run's list of " . $wording->itemNoun(2) . ' ' . CountFormatter::withNoun($this->clearedDays, 'day', 'days')
                . ' after it finished, as set on ' . NameMark::of(SettingsPath::Tasks->value) . ', so it no longer knows every ' . $wording->itemNoun(1) . ' the dry run found.';
        }

        return $this->noneChecked
            ? 'No ' . $wording->itemNoun(1) . NameMark::fromStars(' is checked. Check one under *Would Change* to run it for real.')
            : '';
    }

    /** The question the button asks before it runs, which says which files, or folders, seasons, or titles, it takes. */
    public function question(TaskResultWording $wording, int $dryRunId): string
    {
        return 'The task runs for real on the ' . $wording->items($this->count) . ' that dry run #' . $dryRunId
            . ' would change, failed on, or put off, and checks each one again first, so one that changed since then is handled as it is now. No other ' . $wording->itemNoun(1) . ' is read.';
    }
}
