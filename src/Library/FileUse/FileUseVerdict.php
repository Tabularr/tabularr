<?php

declare(strict_types=1);

namespace App\Library\FileUse;

/**
 * One probe's answer about one file: the state, plus enough provenance to write a log line
 * that says why a file was skipped rather than only that it was.
 *
 * It is a plain value object of scalars and an enum, so the no-new-of-injectable rule allows
 * constructing it directly.
 */
final readonly class FileUseVerdict
{
    private function __construct(
        public FileUseState $state,
        /** Which probe produced this verdict, for log provenance. */
        public string       $source,
        /** The justification, phrased for a task log line. */
        public string       $reason,
        public FileUseCause $cause = FileUseCause::Other,
        /** The connection type that holds the file, set only with a cause that carries one. */
        public ?string $connectionType = null,
        /**
         * What the program that holds the file does with it, as the words that follow its name in
         * a sentence such as "Tdarr has staged to replace", or empty when the probe does not say.
         */
        public string $action = '',
    ) {}

    public static function free(string $source): self
    {
        return new self(FileUseState::Free, $source, '');
    }

    public static function inUse(string $source, string $reason, FileUseCause $cause = FileUseCause::Other, ?string $connectionType = null, string $action = ''): self
    {
        return new self(
            FileUseState::InUse,
            $source,
            $reason,
            $cause,
            connectionType: $cause->carriesConnectionType() ? $connectionType : null,
            action: $action,
        );
    }

    public static function unknown(string $source, string $reason): self
    {
        return new self(FileUseState::Unknown, $source, $reason);
    }

    public function isInUse(): bool
    {
        return $this->state === FileUseState::InUse;
    }

    public function isUnknown(): bool
    {
        return $this->state === FileUseState::Unknown;
    }

    /** The reason and its source, as in "modified 4s ago (mtime)", for a one-line log. */
    public function describe(): string
    {
        if ($this->reason === '') {
            return $this->source;
        }
        return stripos($this->reason, $this->source) !== false
            ? $this->reason
            : $this->reason . ' (' . $this->source . ')';
    }
}
