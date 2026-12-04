<?php

declare(strict_types=1);

namespace Site\Changelog;

/**
 * One shown entry of the changelog: its kind, its area, its title and its rendered body.
 *
 * @phpstan-type EntryArray array{kind: string, category: ?string, title: string, titleHtml: string, bodyHtml: string, anchor: string}
 */
final readonly class ChangelogEntry
{
    /**
     * @param string $kind The kind section it sits in, such as `Added` or `Fixed`.
     * @param ?string $category The category of its bold lead, or null for a bullet with none.
     * @param string $title The title as plain text, which a highlight names.
     * @param string $anchor The id of the entry on its version's full list, unique in that version.
     */
    public function __construct(
        public string $kind,
        public ?string $category,
        public string $title,
        public string $titleHtml,
        public string $bodyHtml,
        public string $anchor,
    ) {}

    /**
     * @param EntryArray $data
     */
    public static function fromArray(array $data): self
    {
        return new self($data['kind'], $data['category'], $data['title'], $data['titleHtml'], $data['bodyHtml'], $data['anchor']);
    }
}
