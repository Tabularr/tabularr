<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypes;

/** Maps a media kind to the media manager types whose library holds titles of that kind. */
final class MediaManagerTitleKinds
{
    /**
     * The media manager types whose descriptor's `libraryKind` is this kind, in catalog order.
     *
     * @return list<string>
     */
    public static function typesFor(MediaKind $kind): array
    {
        $types = [];
        foreach (ConnectionRole::MediaManager->types() as $type) {
            if (ConnectionTypes::find($type)?->libraryKind === $kind) {
                $types[] = $type;
            }
        }

        return $types;
    }
}
