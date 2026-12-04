<?php

declare(strict_types=1);

namespace App\Nfo\OtherWriters;

use App\Connections\Registry\ConnectionTypeCatalog;
use App\Core\Utils\ListWords;
use App\Core\Utils\SettingsPath;

/** Says which connected services write NFO files too, and how that is turned off. */
class NfoOtherWriterText
{
    public function __construct(
        private readonly NfoOtherWriterStatus $status,
        private readonly NfoOtherWriterScope $scope,
    ) {}

    /**
     * One line that names the services that write for the chosen files, asked now, or '' for none.
     *
     * @param list<int> $mediaFileIds
     * @param list<string> $folders
     */
    public function ofChosen(array $mediaFileIds, array $folders): string
    {
        $writing = array_values(array_filter($this->status->ask(), fn(NfoConnectionWriting $one): bool => $this->scope->covers($one, $mediaFileIds, $folders)));
        if ($writing === []) {
            return '';
        }

        return sprintf(
            "%s %s NFO files for these files too, and can replace Tabularr's, which then leaves them alone. Turn it off there first, or leave these files to %s.",
            ListWords::joined(array_map(self::named(...), $writing)),
            count($writing) === 1 ? 'writes' : 'write',
            count($writing) === 1 ? 'it' : 'them',
        );
    }

    /** What one service does, with where it is turned off. */
    public static function sentence(NfoConnectionWriting $writing): string
    {
        $type = ConnectionTypeCatalog::label($writing->connection->type);
        $libraries = $writing->libraries();
        if ($libraries === []) {
            return sprintf(
                "%s writes NFO files too, and can replace Tabularr's. Turn Kodi (XBMC) / Emby off in %s under " . SettingsPath::of('Settings', 'Metadata') . ", or leave its titles to %s.",
                self::name($writing),
                $type,
                $type,
            );
        }

        return sprintf(
            "%s saves NFO files in %s. Its file replaces Tabularr's, which then leaves it alone. Clear Nfo under Metadata savers of %s there.",
            self::name($writing),
            ListWords::joined($libraries),
            count($libraries) === 1 ? 'that library' : 'those libraries',
        );
    }

    public static function name(NfoConnectionWriting $writing): string
    {
        return $writing->connection->name !== '' ? $writing->connection->name : ConnectionTypeCatalog::label($writing->connection->type);
    }

    private static function named(NfoConnectionWriting $writing): string
    {
        $libraries = $writing->libraries();

        return self::name($writing) . ($libraries === [] ? '' : ' (' . ListWords::joined($libraries) . ')');
    }
}
