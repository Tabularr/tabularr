<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Config\Registry\LibraryRegistry;
use App\Core\Utils\Cast;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;

/**
 * Names the catalog's season and episode groups after the libraries the Media page shows. The
 * catalog spells each shared name with both words, as "Season / Disc", and a table of series and
 * music keeps that. Libraries that hold music and no series read "Disc" and "Track", and any other
 * libraries read "Season" and "Episode", because no row of theirs is a disc or a track.
 */
final class LibraryVocabulary
{
    /** @var array<string, list<array<string, mixed>>>|null what {@see self::columns()} made, by the kinds of library there are */
    private static ?array $columnsMemo = null;

    /** The shared names, each beside its television name and its music name. */
    private const array NAMES = [
        'Seasons / Discs'   => ['Seasons', 'Discs'],
        'Episodes / Tracks' => ['Episodes', 'Tracks'],
        'Season / Disc'     => ['Season', 'Disc'],
        'Episode / Track'   => ['Episode', 'Track'],
    ];

    public function __construct(private readonly bool $hasMusic, private readonly bool $hasSeries = true) {}

    /** The names of the libraries the registry holds. */
    public static function of(LibraryRegistry $libraries): self
    {
        return new self($libraries->hasMusicLibraries(), $libraries->hasSeriesLibraries());
    }

    /** Returns the television wording of a shared catalog label. */
    public static function televisionLabel(string $label): string
    {
        return str_replace(array_keys(self::NAMES), array_column(self::NAMES, 0), $label);
    }

    /** Returns the music wording of a shared catalog label. */
    public static function musicLabel(string $label): string
    {
        return str_replace(array_keys(self::NAMES), array_column(self::NAMES, 1), $label);
    }

    /** Returns a shared label in the words of the libraries. */
    public function label(string $label): string
    {
        return match (true) {
            $this->hasMusic && $this->hasSeries => $label,
            $this->hasMusic                     => self::musicLabel($label),
            default                             => self::televisionLabel($label),
        };
    }

    /**
     * Adapts labels in a catalog copy while preserving keys and stored default names.
     * @param array<mixed> $catalog
     * @return array<mixed>
     */
    public function catalog(array $catalog): array
    {
        $sharedDefaults = [];
        foreach ($catalog as $key => $value) {
            if ($key === 'label' && is_string($value)) {
                $catalog[$key] = $this->label($value);
                if (self::televisionLabel($value) !== $value) {
                    $sharedDefaults = [$value, self::televisionLabel($value), self::musicLabel($value)];
                }
            } elseif (is_array($value)) {
                $catalog[$key] = $this->catalog($value);
            }
        }
        // A header saved under any of the three names, or under a column's former label, is a
        // default, so it follows the libraries rather than reading as a person's own label. A name
        // that a shipped column preset chose for the column is no default, so it keeps its words.
        if ($sharedDefaults !== []) {
            $former = Cast::toStringList($catalog['default_labels'] ?? []);
            $chosen = Cast::toStringList($catalog['preset_labels'] ?? []);
            $catalog['default_labels'] = array_values(array_diff(array_unique([...$former, ...$sharedDefaults]), $chosen));
        }

        return $catalog;
    }

    /**
     * Supplies column labels and group headings for table headers and builders.
     *
     * The columns are the catalog's own, which never change while a process lives, and the words
     * depend only on which kinds of library there are. A page asks several times, so each of the
     * three wordings is made once, as {@see MediaColumnReferenceCatalog::columns()} is.
     *
     * @return list<array<string, mixed>>
     */
    public function columns(): array
    {
        return self::$columnsMemo[($this->hasMusic ? 'music' : '') . ($this->hasSeries ? 'series' : '')] ??= $this->wordedColumns();
    }

    /** @return list<array<string, mixed>> */
    private function wordedColumns(): array
    {
        $columns = [];
        foreach (MediaColumnReferenceCatalog::columns() as $column) {
            $group = $column['group'];
            $column['group_label'] = is_string($group) ? $this->label(MediaColumnReferenceCatalog::groupLabel($group)) : '';
            /** @var array<string, mixed> $column */
            $column = $this->catalog($column);
            $columns[] = $column;
        }

        return $columns;
    }
}
