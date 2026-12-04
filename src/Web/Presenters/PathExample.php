<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Config\Model\ClientFilesystem;

/**
 * The illustrative paths shown in Settings, Media Table, Client Path Translation.
 *
 * A path hard-coded into the copy is one deployment's real mount, so on a machine of the
 * other kind the control makes a false statement about the reader's system. An example
 * belongs in code that knows what shape a path on this machine has.
 *
 * The two sides are independent shapes, and conflating them is the mistake this feature
 * exists to avoid:
 *
 *  - The server side follows the machine running the app, which is the only thing the app
 *    observes directly, through `DIRECTORY_SEPARATOR`.
 *  - The client side follows the configured {@see ClientFilesystem}, because the browsing
 *    machine is not observable. See that enum's docblock.
 *
 * The values are fictional. An example drawn from the live config would be a real path,
 * and a reader cannot tell a real path offered as an illustration from one reported as
 * fact. These are recognizable placeholders, and every call site prefixes them with
 * "e.g.".
 */
final class PathExample
{
    /** A directory on the machine running the app. */
    public static function serverDirectory(string $hostSeparator = DIRECTORY_SEPARATOR): string
    {
        return $hostSeparator === '\\' ? 'D:\\Media' : '/mnt/media';
    }

    /** A media folder inside {@see serverDirectory()}, on the machine running the app. */
    public static function serverPath(string $hostSeparator = DIRECTORY_SEPARATOR): string
    {
        return self::serverPathTo('Movies', $hostSeparator);
    }

    /**
     * A named folder inside {@see serverDirectory()}, for a field whose example reads
     * better as the thing it is about, such as a library root as `…\Videos` or a
     * schedule's target as `…\TV`. Only the leaf differs, and the root still comes from
     * the machine running the app, which is the half that must not be hard-coded.
     */
    public static function serverPathTo(string $folder, string $hostSeparator = DIRECTORY_SEPARATOR): string
    {
        return self::serverDirectory($hostSeparator) . $hostSeparator . $folder;
    }

    /** The root a client machine reaches the media through (a mapped drive, or a mount point). */
    public static function clientRoot(ClientFilesystem $clientFilesystem): string
    {
        return $clientFilesystem === ClientFilesystem::Windows ? 'Z:' : '/mnt/media';
    }

    /** The same media folder as {@see serverPath()}, as the client machine addresses it. */
    public static function clientPath(ClientFilesystem $clientFilesystem): string
    {
        return $clientFilesystem->display(self::clientRoot($clientFilesystem) . '/Movies');
    }
}
