<?php

declare(strict_types=1);

/**
 * The echoes that `NamesAndPathsAreIsolatedTest` reads as a shown name or a shown path
 * and that are neither, or that wait for a change of their own, each with its view, the value as
 * the view writes it, and why.
 *
 * @return list<array{view: string, value: string, why: string}>
 */
return [
    [
        'view' => 'partials/task-monitor-state.php',
        'value' => '$stateTitle',
        'why' => 'The title is the state of the run, such as Queued or Task failed, and names nothing a person named.',
    ],
    [
        'view' => 'partials/_subtitle-step-files.php',
        'value' => "\$line['name']",
        'why' => 'A file name that waits for a change of its own, because the subtitle step draws it only for a file Tabularr can open, which a review whose library files this computer cannot open could not look at.',
    ],
    [
        'view' => 'partials/track-preset-builder/_result-file.php',
        'value' => "\$sampleFile['name']",
        'why' => 'A file name that waits for a change of its own, because the builder draws it only for a sample file Tabularr can open, which a review whose library files this computer cannot open could not look at.',
    ],
    [
        'view' => 'partials/settings/tags/pane-tags.php',
        'value' => '$row->archiveConnectionName',
        'why' => 'A connection name that waits for a change of its own, because it shows only for a tag a connection deleted, which the review had none of to look at.',
    ],
    [
        'view' => 'partials/settings/tags/review-link-dialog.php',
        'value' => "\$row === null ? 'Link to a tag here' : 'Link ' . \$row->remoteName",
        'why' => 'A tag name that waits for a change of its own, because it shows only for a tag that waits for a link, which the review had none of to look at.',
    ],
    [
        'view' => 'partials/track-preset-builder/_setting-forced.php',
        'value' => "ListWords::joined(\$forcedWords, 'or')",
        'why' => 'The words are the ones Tabularr reads in a track title, such as Forced, and name nothing a person named.',
    ],
    [
        'view' => 'partials/track-preset-builder/_setting-sdh.php',
        'value' => "ListWords::joined(\$sdhWords, 'or')",
        'why' => 'The words are the ones Tabularr reads in a track title, such as SDH, and name nothing a person named.',
    ],
    [
        'view' => 'partials/events-table.php',
        'value' => '$entry->sourceTag',
        'why' => 'The value is the tag of the process that wrote the event, such as web or worker, which Tabularr sets and which names nothing a person named.',
    ],
    [
        'view' => 'pages/developer/matcher-calibration.php',
        'value' => '$listed->titles',
        'why' => 'The value is a count of titles.',
    ],
    [
        'view' => 'pages/restore-offer.php',
        'value' => '$files',
        'why' => 'The value is the start of a sentence Tabularr writes, such as "The database was".',
    ],
    [
        'view' => 'pages/settings/connections.php',
        'value' => '$subtitle',
        'why' => 'The value is a sentence of counts by role, such as "3 connections: 2 media managers and 1 media server", which names nothing a person named.',
    ],
    [
        'view' => 'pages/settings/status.php',
        'value' => '$subtitle',
        'why' => 'The value lists the versions Tabularr runs on and the name of the operating system, which name nothing a person named.',
    ],
    [
        'view' => 'partials/opening-rules-settings.php',
        'value' => '$files',
        'why' => 'The value is a sentence Tabularr writes about the files a rule covers.',
    ],
    [
        'view' => 'partials/import-report-modal.php',
        'value' => '$outcome->tags',
        'why' => 'The value is the title tag importer\'s sentence about what it imported.',
    ],
];
