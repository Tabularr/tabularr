<?php

declare(strict_types=1);

/**
 * The echoes that `NamesInSentencesAreIsolatedTest` reads as a name in a sentence or a shown path
 * and that are neither, or that wait for a change of their own, each with its view, the value as
 * the view writes it, and why.
 *
 * @return list<array{view: string, value: string, why: string}>
 */
return [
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
        'view' => 'partials/review-matches-content.php',
        'value' => '$pair->titlePath',
        'why' => 'Metadata Matches was being changed by another branch when the helper came, so its paths wait for their own change, which the private OPEN_PICKS row LIVE-UPDATES-AND-NAMES 1 tracks.',
    ],
    [
        'view' => 'partials/review-matches-content.php',
        'value' => '$pair->newTitlePath',
        'why' => 'Metadata Matches was being changed by another branch when the helper came, so its paths wait for their own change, which the private OPEN_PICKS row LIVE-UPDATES-AND-NAMES 1 tracks.',
    ],
];
