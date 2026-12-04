<?php

declare(strict_types=1);

namespace App\MetadataProvider\Models;

/**
 * One person a metadata provider credits on a title, in the role vocabulary of
 * `media_title_people.role_kind` that the Plex sync writes: `actor`, `director`, `writer` or
 * `producer`.
 */
final readonly class MetadataProviderCredit
{
    /**
     * @param string $personId The person's id in the provider's own scheme.
     * @param string $character The character an actor plays, or ''.
     * @param string $photoPath The provider's path of the person's photo, or ''.
     */
    public function __construct(
        public string $personId,
        public string $name,
        public string $role,
        public string $character = '',
        public string $photoPath = '',
    ) {}
}
