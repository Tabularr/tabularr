<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Library\TitleTags\Models\TitleTag;

/** One tag as the tag editor shows it: the tag, its links, and where its titles come from. */
final readonly class TagEditorTag
{
    public TitleTag $tag;

    /**
     * @param array<string, mixed> $row the `tags` row
     * @param list<TagViewLink> $links each link, with the titles it assigned here
     */
    private function __construct(
        array $row,
        public array $links,
        public int $titleCount,
        public int $manualTitleCount,
        public int $ruleTitleCount,
    ) {
        $this->tag = TitleTag::fromRow($row);
    }

    /**
     * @param array<string, mixed> $row
     * @param list<TagViewLink> $links
     */
    public static function fromRow(array $row, array $links, int $titleCount, int $manualTitleCount, int $ruleTitleCount): self
    {
        return new self($row, $links, $titleCount, $manualTitleCount, $ruleTitleCount);
    }

    /** Whether a link of this tag pushes to its app, so unlinking it can also clear the app. */
    public static function pushes(TagViewLink $link): bool
    {
        return in_array($link->direction, ['outbound', 'bidirectional'], true);
    }
}
