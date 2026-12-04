<?php

declare(strict_types=1);

namespace App\Web\Confirm;

/** What removing the libraries the Bulk Delete Guard holds takes, as its dialog lists it. */
enum RemovedHeldLibraries implements Consequence
{
    case Settings;
    case TableRows;
    case MediaInfo;
    case ReleaseDetails;
    case AppData;

    public function text(): string
    {
        return match ($this) {
            self::Settings => 'The settings of those libraries, such as their media managers and media servers',
            self::TableRows => 'Their files from the Media Table',
            self::MediaInfo => RemovedLibraryData::MediaInfo->text(),
            self::ReleaseDetails => RemovedLibraryData::ReleaseDetails->text(),
            self::AppData => RemovedLibraryData::AppData->text(),
        };
    }

    public function writes(): array
    {
        return match ($this) {
            self::Settings => RemovedLibraryData::Settings->writes(),
            self::TableRows => RemovedLibraryData::TableRows->writes(),
            self::MediaInfo => RemovedLibraryData::MediaInfo->writes(),
            self::ReleaseDetails => RemovedLibraryData::ReleaseDetails->writes(),
            self::AppData => RemovedLibraryData::AppData->writes(),
        };
    }
}
