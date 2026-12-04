<?php

declare(strict_types=1);

namespace App\Core\Database;

/** One database path, what {@see DatabaseFileInspector} found there, and SQLite's own words. */
final readonly class DatabaseFileInspection
{
    public function __construct(
        public string            $path,
        public DatabaseFileState $state,
        /** SQLite's message or the file system's reason, or '' when there is nothing to add. */
        public string            $detail = '',
        /** The `user_version` of a usable database, or null when it was not read. */
        public ?int              $schemaVersion = null,
    ) {}

    /** The state, the path and the detail as one line for a log or a CLI refusal. */
    public function summary(): string
    {
        $line = $this->state->describe() . ': ' . $this->path . '.';

        return $this->detail === '' ? $line : $line . ' SQLite says: ' . $this->detail . '.';
    }
}
