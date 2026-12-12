<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeRename;

/** Why a whole series keeps its names. */
final readonly class SeriesRenameStop
{
    /**
     * @param ?EpisodeRenameState $state The state of the files that stop it, or null where no file does.
     * @param string $reason What stops it where no file does.
     * @param string $who The media manager that names its files, where one does or may.
     * @param bool $unanswered Whether `$who` did not answer whether it still manages the series.
     */
    private function __construct(public ?EpisodeRenameState $state, public string $reason = '', public string $who = '', public bool $unanswered = false) {}

    /** Files in this state stop it. */
    public static function files(EpisodeRenameState $state): self
    {
        return new self($state);
    }

    /** A media manager names its files and would name them back. */
    public static function namedBy(string $manager): self
    {
        return new self(null, '', $manager);
    }

    /** The media manager that serves the series' folder did not answer whether it manages the series, so its files may be named back. */
    public static function unansweredBy(string $manager): self
    {
        return new self(null, '', $manager, true);
    }

    /** The order is not there to rename to, as the reason says. */
    public static function withoutOrder(string $reason): self
    {
        return new self(null, $reason);
    }
}
