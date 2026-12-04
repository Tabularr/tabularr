<?php

declare(strict_types=1);

namespace PresetSite\View;

use PresetSite\Catalog\Facts;
use PresetSite\Catalog\Kind;

/**
 * What a page says of a preset that was drawn on the host, in words.
 */
final readonly class FactsView
{
    /** How tall the table of what a style marks grows before it scrolls. */
    private const int MARKS_HEIGHT = 560;

    /** How many files a preview shows before it scrolls. */
    private const int ROWS = 15;

    /** The height of a row as the preview's stylesheet draws it. */
    private const int ROW_HEIGHT = 36;

    /** The sentence names no more columns than these. */
    private const int NAMED = 8;

    /**
     * @param int $files How many files the previews' library holds.
     * @param Kind|null $kind The preset's kind, whose words a tag set's facts take.
     */
    public function __construct(
        private Facts $facts,
        private int $files,
        private ?Kind $kind = null,
    ) {}

    /** How many files a filter matches, or how many titles a tag set's rules tag, as a sentence, or empty for any other preset. */
    public function matchText(): string
    {
        if ($this->facts->matches === null) {
            return '';
        }

        return $this->kind === Kind::TagSet
            ? 'Its rules tag ' . number_format($this->facts->matches) . ($this->facts->matches === 1 ? ' invented title' : ' invented titles')
            : 'It matches ' . number_format($this->facts->matches) . ' of the ' . number_format($this->files) . ' files of the preview’s library';
    }

    /** The columns the preview shows empty, or the rules of a tag set that tag no title, as a sentence, or empty. */
    public function emptyText(): string
    {
        $more  = count($this->facts->empty) - self::NAMED;
        $names = array_slice($this->facts->empty, 0, self::NAMED);
        if ($more > 0) {
            $names[] = number_format($more) . ' more';
        }
        $last  = (string) array_pop($names);
        $named = $names === [] ? $last : implode(', ', $names) . (count($names) > 1 ? ',' : '') . " and {$last}";

        return match (true) {
            $last === ''               => '',
            $this->kind === Kind::TagSet => "No invented title fits {$named}, so the preview shows none for " . ($names === [] ? 'it.' : 'them.'),
            default                    => "The preview’s library holds nothing for {$named}, so nothing shows there.",
        };
    }

    /**
     * The height of a preview's frame, on a preset's page and on the Submit page alike. A tag set's is as tall as its
     * table of rules, however many it has, so none of them sits behind a scroll inside the frame. Any other preset's
     * shows the first files of the preview's library and scrolls.
     *
     * @param bool $isTagSet Whether the preset is a tag set.
     * @param int  $marks    How tall a tag set's table of rules is, in pixels.
     * @param int  $files    How many files the previews' library holds.
     */
    public static function frameHeight(bool $isTagSet, int $marks, int $files): int
    {
        return $isTagSet ? $marks + 2 : self::ROW_HEIGHT * (min(self::ROWS, $files) + 1) + 2;
    }

    public function marksHeight(): int
    {
        return min(self::MARKS_HEIGHT, $this->facts->marks) + 2;
    }
}
