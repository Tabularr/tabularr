<?php

declare(strict_types=1);

namespace App\Core\Lifecycle;

/**
 * The sentence that tells a Windows service install how to let its account into a local
 * folder that refuses it, or delete files in one that takes new files and refuses their delete.
 *
 * The service runs as its own Windows account, NetworkService on a new install, which a folder
 * under a user profile does not let in. Setup grants that account Modify on each local folder
 * the settings name, so running Setup again is the whole fix for a folder named after the
 * install. Every place that reports a refused folder adds this sentence, or the fix alone from
 * {@see repairStep()} where a Health message keeps to what a person does, so they all give the
 * same fix.
 *
 * It applies to a drive-letter path on the Service shape only. A share decides for itself who
 * opens it, and Setup grants nothing there, so a UNC path keeps the caller's own advice.
 *
 * @see docs/NETWORK_STORAGE.md "The account a new service runs as"
 */
final class ServiceFolderAdvice
{
    private function __construct() {}

    /** Whether a refusal of `$path` is the service's account being kept out of a local folder. */
    public static function applies(string $path, ?InstallShape $shape): bool
    {
        return $shape === InstallShape::Service && preg_match('~^[A-Za-z]:[\\\\/]~', trim($path)) === 1;
    }

    /**
     * The advice for the refused folders, or '' when none of them is a local folder on the
     * Service shape. `$refusesDelete` says that the folders took new files and refused their
     * delete, which means they do let the account in, so the advice names the delete instead.
     *
     * @param list<string> $paths
     */
    public static function forPaths(array $paths, ?InstallShape $shape, bool $refusesDelete = false): string
    {
        $local = array_values(array_filter($paths, static fn(string $path): bool => self::applies($path, $shape)));
        if ($local === []) {
            return '';
        }

        return sprintf(
            'The Windows service runs under its own Windows account, and %s not let that account %s.'
            . ' Run Setup again and choose Reinstall (repair), which gives the service\'s account access'
            . ' to every local folder the settings name.',
            count($local) === 1 ? 'this folder does' : 'these folders do',
            $refusesDelete ? 'delete files' : 'in',
        );
    }

    /**
     * The fix alone, as a clause a Health message ends or joins to another way out, for the rows
     * that keep to what a person does. It applies where {@see forPaths()} does and returns ''
     * elsewhere.
     *
     * @param list<string> $paths
     */
    public static function repairStep(array $paths, ?InstallShape $shape, bool $refusesDelete = false): string
    {
        if (array_filter($paths, static fn(string $path): bool => self::applies($path, $shape)) === []) {
            return '';
        }

        return 'Run Setup again and choose Reinstall (repair) to let the Windows service '
            . ($refusesDelete ? 'delete files there' : 'write there');
    }

    /** The advice for one refused folder, or '' when it does not apply. */
    public static function forPath(string $path, ?InstallShape $shape, bool $refusesDelete = false): string
    {
        return self::forPaths([$path], $shape, $refusesDelete);
    }
}
