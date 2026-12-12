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

    /** Every file the dialog covers is one a person decided holds another episode, which Sonarr has not moved yet. */
    public const string MOVE_FIRST = 'Sonarr still has the files you checked under other episodes, so there is nothing to rename yet. Move each file to its episode in Manage Episodes first.';

    /** No file of the series is named for another episode than Sonarr's any longer, as after a rename. */
    /** Sonarr answered that it holds no such series, as after a person deleted it there since the last sync. */
    public const string NOT_HELD = 'Sonarr no longer holds this series, so it gives its files no new names.';

    public const string NONE = 'No file of this series is named for another episode than the one Sonarr has it under.';

    /** The sentence under the list, which says why a person watches a file before renaming it. */
    public const string WATCH_FIRST = 'Rename only after watching a file and finding that Sonarr has it under the right episode, because the old names are the only sign that the files disagreed.';

    /**
     * @param list<RenameInSonarrRow> $rows
     * @param string $empty Why the list is empty, '' while it lists files.
     */
    public function __construct(
        public array $rows,
        private string $empty = self::MOVE_FIRST,
    ) {}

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
