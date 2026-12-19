<?php

declare(strict_types=1);

/**
 * The texts joined from pieces that write a name of the list as a plain word, each with the words
 * of the text that hold it and why, so UiNamesAreMarkedTest allows the name there. A joined text
 * that reads as one of the kinds `ui-name-plain-exceptions.php` describes, such as another app's
 * page or a field of a log line, is listed here, because the plain texts' test reads single
 * literals and would find no use for it.
 *
 * @return list<array{name: string|list<string>, sentence: string, why: string}>
 */
return [
    ['name' => 'Settings → Metadata', 'sentence' => 'in the Options section of Settings → Metadata in Radarr', 'why' => 'It is a page of Radarr, which Tabularr does not draw.'],
    ['name' => ['Format', 'Bitrate'], 'sentence' => 'Format: , CodecID: , Bitrate: ', 'why' => 'They are the fields of a debug log line, which name what MediaInfo read of a track.'],
    ['name' => 'Settings → Scanning', 'sentence' => 'compares none. Settings → Scanning defines the groups.', 'why' => 'It is the description of an option of a task that a script copies, which may not use NameMark, and Run Task draws the page in it as its link.'],
    ['name' => 'Libraries', 'sentence' => 'Get Latest from All Libraries', 'why' => 'It is the title of a task, which the task list draws as its name.'],
];
