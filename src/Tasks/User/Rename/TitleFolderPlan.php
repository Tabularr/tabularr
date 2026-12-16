<?php

declare(strict_types=1);

namespace App\Tasks\User\Rename;

use App\Tasks\Batch\Results\ProcessOutcome;

/**
 * What the Shorten the Title Folder option of Shorten Long Paths for Windows decided for one title
 * in one run: the folder's shorter name, and whether Sonarr or Radarr moved it, or why it keeps its
 * name.
 *
 * A title is planned once per run, at the first file of it that cannot fit with its own name cut
 * to its floors, by the most any video of the title needs. `helped` holds the on-disk key of each
 * video of the title the shorter folder lets fit, and `fitted` the names of the files of this run
 * among them that then fit, which the run's closing sentence counts.
 */
final class TitleFolderPlan
{
    /** The folder is still to be moved, or in a dry run would be. */
    public const string PLANNED = 'planned';

    /** Sonarr or Radarr moved the folder, and this host sees it at its new path. */
    public const string MOVED = 'moved';

    /** The folder keeps its name, and {@see $reason} says why. */
    public const string KEPT = 'kept';

    /** @var list<string> */
    public array $fitted = [];

    /**
     * The outcome of each file of the title that needs the shorter folder, while a file in the
     * folder is in use or in work, or null when nothing keeps the folder waiting. A retry then
     * takes all of them.
     */
    public ?ProcessOutcome $waits = null;

    /** Whether the media manager was asked, or in a dry run asked whether it holds the title. */
    public bool $asked = false;

    /**
     * @param array<string, true> $helped
     */
    public function __construct(
        public readonly string $titlePath,
        public string $state,
        public readonly ?string $newName = null,
        public readonly string $manager = '',
        public string $reason = '',
        public readonly array $helped = [],
        public string $newTitlePath = '',
    ) {}

    /** A plan that keeps the folder's name for `$reason`, a clause after "because". */
    public static function kept(string $titlePath, string $reason, string $manager = ''): self
    {
        return new self($titlePath, self::KEPT, manager: $manager, reason: self::clause($reason));
    }

    public function oldName(): string
    {
        return basename($this->titlePath);
    }

    /** Whether the folder moved, or in a dry run would move. */
    public function changes(): bool
    {
        return $this->state !== self::KEPT && $this->newName !== null;
    }

    /** The plan with the folder kept for `$reason`, after a request that did not move it. */
    public function keptBecause(string $reason): self
    {
        $this->state = self::KEPT;
        $this->reason = self::clause($reason);

        return $this;
    }

    /**
     * The reason without the period that ends it, because each sentence that shows a reason puts
     * its own period after it, and a reason that quotes a media manager's message ends with the
     * message's. Three dots that end a cut name stay.
     */
    private static function clause(string $reason): string
    {
        return preg_replace('/(?<!\.)\.\z/', '', $reason) ?? $reason;
    }
}
