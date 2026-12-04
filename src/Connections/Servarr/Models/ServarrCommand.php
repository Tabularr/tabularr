<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Models;

use App\Core\Utils\Cast;

/**
 * One Sonarr or Radarr command as `POST /command` and `GET /command/{id}` return it.
 *
 * Only the id, the name, the status and an `unsuccessful` result are read. A command Sonarr
 * merged into an identical running one carries that command's id, so two callers waiting on
 * it wait on the same id.
 */
final readonly class ServarrCommand
{
    public function __construct(
        public int                  $id,
        public string               $name,
        public ServarrCommandStatus $status,
        public bool                 $unsuccessful = false,
    ) {}

    /**
     * Builds the command from a decoded response body, or returns null when the body has no
     * positive id or a status this class does not know.
     *
     * @param array<mixed> $body
     */
    public static function fromResponse(array $body): ?self
    {
        $id = Cast::toInt($body['id'] ?? 0);
        $status = ServarrCommandStatus::tryFrom(strtolower(Cast::toString($body['status'] ?? '')));
        if ($id <= 0 || $status === null) {
            return null;
        }

        return new self(
            $id,
            Cast::toString($body['name'] ?? ''),
            $status,
            strtolower(Cast::toString($body['result'] ?? '')) === 'unsuccessful',
        );
    }
}
