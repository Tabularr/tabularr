<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\ListWords;
use App\Library\Merge\MetadataSourceCounts;

/**
 * The heading of the column that shows what Tabularr knows of a title in a comparison with a
 * provider's record, which names where those values came from, as Episode Matching names where its
 * order came from: "In Tabularr (from Sonarr)". It names the source that gave the most of the
 * title's details in its last merge, as `media_title_details.metadata_sources_json` counts them,
 * and its tooltip names the others. A title merged before Tabularr counted its sources keeps the
 * plain heading. The seasons, the runtime, and the languages are read from the files, so the
 * heading of their row names the files in its tooltip, {@see FROM_FILES}, because each cell's own
 * tooltip holds its whole value.
 */
final readonly class InTabularrHeading
{
    /** The tooltip of a value Tabularr reads from the title's files rather than takes from a source. */
    public const string FROM_FILES = 'Tabularr reads this from your files.';

    /** The rows whose value Tabularr reads from the files. */
    private const array FILE_ROWS = ['Seasons', 'Runtime', 'Language'];

    private function __construct(public string $text, public string $tooltip) {}

    /** @param array<string, int> $sources How many details each source gave, the most first. */
    public static function of(array $sources): self
    {
        $keys = array_keys($sources);
        if ($keys === []) {
            return new self('In Tabularr', '');
        }
        $first = MetadataSourceCounts::name((string) $keys[0]);
        $parts = [];
        foreach ($sources as $key => $count) {
            $parts[] = $parts === []
                ? MetadataSourceCounts::name((string) $key) . ' gave ' . $count . ' of this title\'s details'
                : MetadataSourceCounts::name((string) $key) . ' ' . $count;
        }

        return new self('In Tabularr (from ' . $first . ')', ListWords::joined($parts) . '. The seasons, the runtime, and the languages come from your files.');
    }

    /** The heading cell of a row, whose tooltip names the files for a value Tabularr reads from them. */
    public static function rowHeading(string $row): string
    {
        return '<th scope="row"' . (in_array($row, self::FILE_ROWS, true) ? ' data-tooltip="' . ViewEscape::escape(self::FROM_FILES) . '"' : '') . '>' . ViewEscape::escape($row) . '</th>';
    }

    /** The heading cell, which escapes its text and its tooltip. */
    public function headingHtml(): string
    {
        return '<th scope="col"' . ($this->tooltip === '' ? '' : ' data-tooltip="' . ViewEscape::escape($this->tooltip) . '"') . '>' . ViewEscape::escape($this->text) . '</th>';
    }
}
