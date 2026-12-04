<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Config\Model\MediaKind;
use App\Config\Model\MetadataSource;
use App\Connections\Registry\ConnectionTypes;
use App\MediaManager\MediaManagerTitleKinds;
use App\Nfo\Source\NfoOwnRow;

/** A metadata source's name for one kind of title. Sonarr, Radarr, and Lidarr are one source, and a title is in one of them. */
final class MetadataSourceName
{
    public static function of(string $source, ?MediaKind $kind): string
    {
        $known = MetadataSource::tryFrom($source);
        if ($known === null) {
            return $source === NfoOwnRow::SOURCE ? "Tabularr's NFO File" : '';
        }
        $managers = $source === MetadataSource::SERVARR && $kind !== null ? MediaManagerTitleKinds::typesFor($kind) : [];

        return count($managers) === 1 ? ConnectionTypes::find($managers[0])->label ?? $known->label() : $known->label();
    }
}
