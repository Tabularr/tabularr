<?php

declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;

/**
 * The warning above the Delete dialog's options when a file it deletes is a subtitle that Bazarr
 * downloaded, because deleting it in Tabularr alone leaves it wanted in Bazarr, and Delete and
 * Blacklist on the New Subtitles page is what keeps Bazarr from downloading it again.
 *
 * @param int $bazarrFiles How many of the dialog's files Bazarr downloaded.
 * @param int $fileCount   How many files the dialog deletes.
 */

$bazarrFiles = is_int($bazarrFiles ?? null) ? $bazarrFiles : 0;
$fileCount = is_int($fileCount ?? null) ? $fileCount : 1;
?>
<?= Callout::html(
    $bazarrFiles === 1 && $fileCount === 1
        ? 'Bazarr downloaded this subtitle. A subtitle you delete in Tabularr alone stays wanted in Bazarr, so Bazarr may download the same subtitle again at its next search. To stop that, close this dialog and use Delete and Blacklist on the subtitle’s row of the New Subtitles page, which has Bazarr delete it, blacklist it, and search for another.'
        : 'Bazarr downloaded ' . ($bazarrFiles === $fileCount ? 'these subtitles' : 'some of these subtitles') . '. A subtitle you delete in Tabularr alone stays wanted in Bazarr, so Bazarr may download the same subtitle again at its next search. To stop that, close this dialog and use Delete and Blacklist on each subtitle’s row of the New Subtitles page, which has Bazarr delete it, blacklist it, and search for another.',
    CalloutTone::Warning,
    Icon::StatusWarning,
    small: true,
    extra: 'ns-bazarr-note',
) ?>
