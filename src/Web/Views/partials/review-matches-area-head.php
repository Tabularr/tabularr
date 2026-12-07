<?php

declare(strict_types=1);

use App\Web\Presenters\MatchesViewName;
use App\Web\Presenters\ReviewMatchesQuery;
use App\Web\Presenters\ViewEscape;

/**
 * The heading of an area of Metadata Matches: its name, one sentence on what it is for, the legend
 * of the terms its views are named by, closed until a person opens it, and a Suggested box of one
 * sentence that says what to do first in the area while something waits there. Hidden, which lists
 * what a person hid in two areas, has a heading of its own and no legend or Suggested box.
 *
 * @var ReviewMatchesQuery $query
 * @var string $suggestionHtml The Suggested box's sentence as HTML, or '' when nothing waits in the area.
 */

$legend = $query->isHidden() ? [] : MatchesViewName::legend($query->area());
?>
<header class="pm-area-head" data-page-head>
    <h1 class="pm-title"><?= ViewEscape::escape($query->heading()) ?></h1>
    <p class="pm-purpose"><?= $query->areaPurposeHtml() ?></p>
    <?php if ($legend !== []): ?>
        <details class="reference-disclosure">
            <summary>Show What Each View's Name Means</summary>
            <table class="data-table data-table--sm data-table--flush">
                <thead>
                <tr>
                    <th class="data-table__fit">Name</th>
                    <th>Meaning</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($legend as $entry): ?>
                    <tr>
                        <td class="data-table__fit"><b><?= ViewEscape::escape($entry['term']) ?></b></td>
                        <td><?= ViewEscape::escape($entry['meaning']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </details>
    <?php endif; ?>
    <?php require __DIR__ . '/review-matches-suggestion.php'; ?>
</header>
