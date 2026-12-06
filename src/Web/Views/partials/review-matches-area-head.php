<?php

declare(strict_types=1);

use App\Web\Presenters\ReviewMatchesQuery;
use App\Web\Presenters\ViewEscape;

/**
 * The heading of an area of Metadata Matches: its name, one sentence on what it is for, and a
 * Suggested box of one sentence that says what to do first in the area while something waits
 * there. Hidden, which lists what a person hid in two areas, has a heading of its own and no
 * Suggested box.
 *
 * @var ReviewMatchesQuery $query
 * @var string $suggestionHtml The Suggested box's sentence as HTML, or '' when nothing waits in the area.
 */

?>
<header class="pm-area-head" data-page-head>
    <h1 class="pm-title"><?= ViewEscape::escape($query->heading()) ?></h1>
    <p class="pm-purpose"><?= $query->areaPurposeHtml() ?></p>
    <?php require __DIR__ . '/review-matches-suggestion.php'; ?>
</header>
