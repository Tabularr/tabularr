<?php

declare(strict_types=1);

namespace App\Connections\Registry;

/**
 * The words and the stored key of a media server connection's choice to have Tabularr set the
 * modified time of a title folder it moved or renamed, or asked Sonarr or Radarr to rename, which
 * only a type whose descriptor says {@see ConnectionTypeDescriptor::$setsFolderTimes} offers. It is
 * on unless a person turns it off, so a connection stores the key only while it is off.
 */
final class ConnectionFolderTimes
{
    /** The switch's name in the connection dialog. */
    public const string LABEL = 'Allow Setting Folder Times';

    /** The switch's description, which gives the reason. */
    public const string DESCRIPTION = 'Sets the modified time of a title folder that Tabularr moves or renames, or asks Sonarr or Radarr to rename, and of the folders inside it, because Plex reads the subtitle files beside the videos again only in a folder whose modified time changed.';

    /** The key in a connection's stored settings, and the name of the dialog's field. */
    public const string FIELD = 'folder_times';

    private function __construct() {}
}
