<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * The Metadata fields of the path dialog, opened from its Metadata row.
 *
 * @phpstan-import-type ChoiceField from MetadataChoicesDialog
 */
final readonly class LibraryPathMetadataPanel
{
    /**
     * @param list<ChoiceField> $fields
     * @param array<string, string> $keys The config.json key each field is posted as, by part.
     * @param bool|null $readsNfo Whether the path reads its NFO files, or null where its media type has none.
     * @param MetadataChoicesChanges $changes What a save would change, with no line where that is nothing.
     * @param bool $several Whether the fields are those of several selected paths.
     * @param string|null $nfoDiffers What NFO Files says when the selected paths do not all read their
     *        NFO files or all leave them, or null when they agree.
     */
    public function __construct(
        public array $fields,
        public array $keys,
        public ?bool $readsNfo,
        public MetadataChoicesChanges $changes,
        public bool $several = false,
        public ?string $nfoDiffers = null,
    ) {}
}
