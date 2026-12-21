<?php

declare(strict_types=1);

/**
 * Writes the list of the data root's names, AppDataRoot::NAMES, into the Windows and the Linux
 * deletion scripts.
 *
 * Usage:
 *   php tools/data-root-names.php           write the table into delete-data-root.ps1 and delete-data-root.sh
 *   php tools/data-root-names.php --check   exit 1 when a script's table is not the list's
 *
 * Run it after a change to AppDataRoot::NAMES or LogOrigin::APPLICATION_NAMES, and commit the
 * scripts it writes. DataRootNamesTest fails until both scripts hold the list.
 */

require_once __DIR__ . '/data-root-names-core.php';

$tables = [
    DataRootNamesTable::SCRIPT => DataRootNamesTable::written(...),
    LinuxDataRootNamesTable::SCRIPT => LinuxDataRootNamesTable::written(...),
];
$arguments = is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : [];
$check = array_slice($arguments, 1) === ['--check'];
$status = 0;
foreach ($tables as $path => $write) {
    $name = basename($path);
    $script = (string) file_get_contents($path);
    $written = $write($script);
    if ($written === null) {
        fwrite(STDERR, "The marker lines of the table are missing from {$path}.\n");
        exit(1);
    }
    if ($check) {
        if ($written !== $script) {
            fwrite(STDERR, "The table in {$name} is not AppDataRoot::NAMES. Run php tools/data-root-names.php.\n");
            $status = 1;
        }
        continue;
    }
    file_put_contents($path, $written);
    echo $written === $script ? "The table in {$name} was already the list.\n" : "Wrote the table into {$name}.\n";
}
exit($status);
