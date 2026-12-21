<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Sync;

use App\Core\Utils\CountFormatter;

/**
 * What one connection's sync did in a reconcile: the plan's counts and the assignments its new
 * links pulled, or the reason it stopped.
 */
final readonly class TagSyncConnectionOutcome
{
    /**
     * @param array{created: int, linked: int, skipped: int, review: int, renamed: int, remote_deleted: int, archived_in_use: int, titles: int}|null $counts
     *        null when the connection is Off, so no plan ran
     * @param bool $notRead true when the connection did not answer or the connection monitor holds
     *        it unavailable, which the run's message says together for every such connection
     */
    public function __construct(
        public int $connectionId,
        public string $name,
        public ?array $counts,
        public int $added,
        public ?string $error,
        public bool $notRead = false,
    ) {}

    public function failed(): bool
    {
        return $this->error !== null;
    }

    /**
     * Rows the sync changed or would change: tags created or linked, renames and remote
     * deletions. Review and skipped rows change nothing.
     */
    public function changed(): int
    {
        if ($this->counts === null) {
            return 0;
        }

        return $this->counts['created'] + $this->counts['linked'] + $this->counts['renamed'] + $this->counts['remote_deleted'];
    }

    /**
     * The outcome as the task's closing sentence names it, such as "Sonarr Main: 3 created", or
     * '' for a connection that was not read, which the sentence that opens the message names.
     */
    public function sentence(): string
    {
        if ($this->notRead) {
            return '';
        }
        if ($this->error !== null) {
            return $this->name . ' stopped: ' . rtrim($this->error, '.') . '.';
        }
        if ($this->counts === null) {
            return $this->name . ': read.';
        }

        $parts = [];
        foreach ([
            'created' => '%d created',
            'linked' => '%d linked by name',
            'review' => '%d for review',
            'skipped' => '%d skipped',
            'renamed' => '%d renamed',
            'remote_deleted' => '%d deleted there',
        ] as $key => $format) {
            if ($this->counts[$key] > 0) {
                $parts[] = sprintf($format, $this->counts[$key]);
            }
        }
        if ($this->counts['archived_in_use'] > 0) {
            $parts[] = TagSyncPlan::archivedInUseClause($this->counts['archived_in_use']);
        }
        if ($this->added > 0) {
            $parts[] = sprintf('%s pulled', CountFormatter::withNoun($this->added, 'assignment', 'assignments'));
        }

        return $this->name . ': ' . ($parts === [] ? 'nothing new' : implode(', ', $parts)) . '.';
    }
}
