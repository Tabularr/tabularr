<?php

declare(strict_types=1);

namespace App\Web\Repositories;

use App\Core\Utils\RowCast;

/**
 * One actor credit in the title's billing order. `$photoProvider` is the type of the metadata
 * provider whose photo stands in for a person no other source has a photo of, or ''.
 */
final readonly class TitleCastMember
{
    public function __construct(
        public int $personId,
        public string $name,
        public string $characterName,
        public bool $hasPhoto,
        public string $photoProvider = '',
        public string $photoVersion = '',
    ) {}

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $photoProvider = RowCast::string($row['photo_provider'] ?? null);
        $origin = RowCast::string($row['photo_origin'] ?? null);

        return new self(
            RowCast::int($row['person_id'] ?? null),
            RowCast::string($row['name'] ?? null),
            RowCast::string($row['character_name'] ?? null),
            RowCast::int($row['has_photo'] ?? null) === 1 || $photoProvider !== '',
            $photoProvider,
            $origin === '' ? '' : PersonPhotoRepository::photoVersion($origin),
        );
    }
}
