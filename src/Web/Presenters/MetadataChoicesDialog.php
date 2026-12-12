<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Web\Config\SettingsDestination;

/**
 * The Metadata Choices dialog of one title or of a selection.
 *
 * A field with `shown` is no field a person sets: the Episode Order of one series, which shows the
 * order Tabularr numbers the series by, `name` with where it came from in `from`, or
 * {@see NO_ORDER} while `name` is '', beside Open in Episode Matching, which
 * opens `url` with `tooltip`, or with the sentence `why` in the button's place when no view of
 * Episode Matching lists the series. Both are '' when the place could not be read.
 *
 * @phpstan-type ChoiceField = array{part: string, label: string, description: string, options: list<array{value: string, label: string, group?: string}>, value: string, searchable: bool, segmented: bool, line: string, shown?: array{name: string, from: string, url: string, tooltip: string, why: string}}
 */
final readonly class MetadataChoicesDialog
{
    /** The value of a field that stays as each title of a selection has it. */
    public const string NO_CHANGE = 'keep';

    /** The value of a field that uses the default. */
    public const string NO_CHOICE = '';

    /** What the Episode Order of one series says while Tabularr has no order of it. */
    public const string NO_ORDER = 'Tabularr has no episode order of this series yet.';

    /**
     * @param list<int> $titleIds
     * @param string $caption The title's name and year, or how many titles.
     * @param list<ChoiceField> $fields
     * @param MetadataChoicesChanges $changes What the dialog says before a field is touched.
     */
    public function __construct(
        public array $titleIds,
        public string $caption,
        public array $fields,
        public MetadataChoicesChanges $changes,
    ) {}

    public function isSelection(): bool
    {
        return count($this->titleIds) > 1;
    }

    /**
     * The line at the bottom of the Metadata Choices dialog and of a library path's Metadata tab
     * that says where the defaults come from, so the line under each field names its default
     * without ending in the same page name each time.
     */
    public static function defaultsNoteHtml(): string
    {
        return 'Each default is set on ' . AppLink::html(SettingsDestination::Metadata) . ', unless the line under its field says where else it comes from.';
    }
}
