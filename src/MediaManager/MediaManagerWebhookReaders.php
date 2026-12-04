<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Connections\Registry\ConnectionPortRegistry;
use App\Connections\Registry\ConnectionTypes;

/**
 * The webhook reader of each media manager type.
 * @extends ConnectionPortRegistry<MediaManagerWebhookReader>
 */
final class MediaManagerWebhookReaders extends ConnectionPortRegistry
{
    /** @return list<string> served types in catalog order */
    public function types(): array
    {
        $types = [];
        foreach (ConnectionTypes::all() as $descriptor) {
            if ($this->forType($descriptor->type) !== null) {
                $types[] = $descriptor->type;
            }
        }
        return $types;
    }
}
