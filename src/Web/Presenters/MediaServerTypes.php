<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypes;

/**
 * The media server types the browser offers its media server menu rows for, which layout.php
 * renders once as `window.mediaUiBootstrap.mediaServers`. `app/service-icons` reads it, so the
 * menus hold no copy of the types.
 */
final class MediaServerTypes
{
    /**
     * Every media server type in catalog order, with its label, its logo key or null, and
     * whether its walk resumes from an incremental baseline, which its Get Latest action
     * confirms before it re-reads every item.
     *
     * @return list<array{type: string, label: string, logo: string|null, incrementalWalk: bool}>
     */
    public static function forBrowser(): array
    {
        $types = [];
        foreach (ConnectionRole::MediaServer->types() as $type) {
            $descriptor = ConnectionTypes::find($type);
            $types[] = [
                'type' => $type,
                'label' => $descriptor->label ?? $type,
                'logo' => $descriptor?->logo,
                'incrementalWalk' => $descriptor->incrementalWalk ?? false,
            ];
        }

        return $types;
    }
}
