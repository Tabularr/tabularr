<?php

declare(strict_types=1);

namespace App\Tasks\User\Rename;

use App\Core\Utils\CountFormatter;
use App\Library\FileUse\FileUseVerdict;

/**
 * One title folder's rename by the Naming Formats: what it needs, its new name, the season
 * folders that change with it, and, once it moved, where it is.
 *
 * `$detail` holds the sentence a state other than a plain one needs, such as the folder that
 * already stands at the new name, `$manager` the media manager of a managed title, and
 * `$keepReason` the {@see \App\MediaManager\TitleFolders\MediaTitleFolderChoice} reason of a name an
 * option of the run changed, or '' when none did.
 */
final class TitleFolderTemplatePlan
{
    /** The file of the title found in use, with the check's answer, when the state is InUse. */
    public ?string $inUsePath = null;

    public ?FileUseVerdict $inUseVerdict = null;

    /** Whether the folder moved in a real run. */
    public bool $moved = false;

    /**
     * @param list<array{old: string, new: string}> $seasons Each season folder that changes, by its
     *        path below the old title folder and its new name.
     */
    public function __construct(
        public readonly string $titlePath,
        public TitleFolderTemplateState $state,
        public readonly ?string $newName = null,
        public readonly array $seasons = [],
        public readonly string $detail = '',
        public readonly string $manager = '',
        public readonly string $keepReason = '',
    ) {}

    /** A plan in which the folder keeps its name for `$state`. */
    public static function keeps(string $titlePath, TitleFolderTemplateState $state, string $detail = '', string $manager = ''): self
    {
        return new self($titlePath, $state, detail: $detail, manager: $manager);
    }

    /** The path the title folder has, or has once it moves, which is its own path when it keeps its name. */
    public function newTitlePath(): string
    {
        return $this->newName === null || $this->newName === basename($this->titlePath)
            ? $this->titlePath
            : dirname($this->titlePath) . '/' . $this->newName;
    }

    /** Whether the title folder itself gets a new name, not only a season folder. */
    public function renamesTitleFolder(): bool
    {
        return $this->newTitlePath() !== $this->titlePath;
    }

    /** What the rename does, as "Renamed the title folder to X and 2 season folders". */
    public function summary(bool $dryRun): string
    {
        $parts = [];
        if ($this->renamesTitleFolder()) {
            $parts[] = 'the title folder to ' . $this->newName;
        }
        if ($this->seasons !== []) {
            $parts[] = CountFormatter::withNoun(count($this->seasons), 'season folder', 'season folders');
        }

        return ($dryRun ? 'Would rename ' : 'Renamed ') . implode(' and ', $parts);
    }
}
