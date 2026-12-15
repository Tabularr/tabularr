<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\CountFormatter;

/**
 * What the Rename in Sonarr dialog shows: each file it covers with the name Sonarr would give it,
 * or, where it lists none, why. A file whose name Sonarr keeps stays in the list, and only the files
 * Sonarr gives a new name are renamed.
 */
final readonly class RenameInSonarrPreview
{
    /** Sonarr did not answer, so the dialog cannot show the new names. */
    public const string NO_ANSWER = 'Sonarr did not answer, so Tabularr cannot show the new names.';

    /** Sonarr answered that it holds no such series, as after a person deleted it there since the last sync. */
    public const string NOT_HELD = 'Sonarr no longer holds this series, so it gives its files no new names.';

    /** No file of the series is named for another episode than Sonarr's any longer, as after a rename. */
    public const string NONE = 'No file of this series is named for another episode than the one Sonarr has it under.';

    /** What Open in Sonarr is for, its tooltip: the files hold the episodes their old names give. */
    public const string OPEN_IN_SONARR = 'Choose each file\'s episode in Sonarr when the old names are right';

    /** The sentence under the list, which says what Rename does. */
    public const string RENAMES = 'Rename has Sonarr give each file the file name of the episode Sonarr has it on, by Sonarr\'s own naming settings.';

    /** The sentence under the list while Sonarr renames no file at all, so none of them gets a new name. */
    public const string KEEPS_NAMES = 'Sonarr keeps these file names, because Rename Episodes is unchecked in its Media Management settings.';

    /**
     * @param list<RenameInSonarrRow> $rows
     * @param string $empty Why the list is empty, '' while it lists files.
     * @param bool $keepsNames Whether Sonarr renames no file, because its Rename Episodes setting is unchecked.
     */
    public function __construct(
        public array $rows,
        private string $empty = self::NONE,
        private bool $keepsNames = false,
    ) {}

    /** The sentence under the list: what Rename does, or why Sonarr renames none of the files. */
    public function underList(): string
    {
        return $this->keepsNames ? self::KEEPS_NAMES : self::RENAMES;
    }

    public static function none(): self
    {
        return new self([], self::NONE);
    }

    public static function notHeld(): self
    {
        return new self([], self::NOT_HELD);
    }

    public static function noAnswer(): self
    {
        return new self([], self::NO_ANSWER);
    }

    /** Why the dialog lists no file, '' while it lists some. */
    public function emptyText(): string
    {
        return $this->rows === [] ? $this->empty : '';
    }

    /** @return list<int> The files Sonarr gives a new name, which the Rename button sends. */
    public function renamedIds(): array
    {
        return array_values(array_map(static fn(RenameInSonarrRow $row): int => $row->fileId, array_filter($this->rows, static fn(RenameInSonarrRow $row): bool => $row->newName !== '')));
    }

    /** The Rename button's words, such as "Rename 12 Files", or '' when Sonarr would rename none. */
    public function buttonLabel(): string
    {
        $count = count($this->renamedIds());

        return $count === 0 ? '' : 'Rename ' . CountFormatter::withNoun($count, 'File', 'Files');
    }
}
