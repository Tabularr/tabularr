<?php

declare(strict_types=1);

/**
 * Writes the list of the data root's names, AppDataRoot::NAMES, into the Windows deletion script.
 *
 * Usage:
 *   php tools/data-root-names.php           write the table into delete-data-root.ps1
 *   php tools/data-root-names.php --check   exit 1 when the script's table is not the list's
 *
 * Run it after a change to AppDataRoot::NAMES or LogOrigin::APPLICATION_NAMES, and commit the
 * script it writes. WindowsDataDeletionTest fails until the script holds the list.
 */

require_once __DIR__ . '/data-root-names-core.php';

$script = (string) file_get_contents(DataRootNamesTable::SCRIPT);
$written = DataRootNamesTable::written($script);
if ($written === null) {
    fwrite(STDERR, 'The marker lines of the table are missing from ' . DataRootNamesTable::SCRIPT . ".\n");
    exit(1);
}
if (array_slice($argv, 1) === ['--check']) {
    if ($written !== $script) {
        fwrite(STDERR, "The table in delete-data-root.ps1 is not AppDataRoot::NAMES. Run php tools/data-root-names.php.\n");
        exit(1);
    }
    exit(0);
}
file_put_contents(DataRootNamesTable::SCRIPT, $written);
echo $written === $script ? "The table was already the list.\n" : "Wrote the table into delete-data-root.ps1.\n";
