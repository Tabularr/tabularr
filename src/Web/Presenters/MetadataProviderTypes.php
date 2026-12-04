<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypes;

/**
 * The metadata provider types the builders offer a source family for, which layout.php renders
 * once as `window.mediaUiBootstrap.metadataProviders`. `app/source-options` reads it, so the
 * menus hold no copy of the types.
 */
final class MetadataProviderTypes
{
    /**
     * Every metadata provider type in catalog order, with its label and its logo key or null.
     *
     * @return list<array{type: string, label: string, logo: string|null}>
     */
    public static function forBrowser(): array
    {
        $types = [];
        foreach (ConnectionRole::MetadataProvider->types() as $type) {
            $descriptor = ConnectionTypes::find($type);
            $types[] = [
                'type' => $type,
                'label' => $descriptor->label ?? $type,
                'logo' => $descriptor?->logo,
            ];
        }

        return $types;
    }
}
