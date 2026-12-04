<?php

declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Presenters\Callout;

/**
 * The Suggested line of an area of Metadata Matches, one sentence that says what to do first there,
 * or its empty place while nothing waits. The Matches list's refresh after a decision brings it
 * along, so its count follows the view's, and the empty place lets a line that no longer applies
 * go away. A hidden element takes no gap in the area's heading.
 *
 * @var string $suggestionHtml The sentence as HTML, with the view it counts as a link, or '' when nothing waits in the area.
 */
?>
<?php if ($suggestionHtml !== ''): ?>
    <?= Callout::html('<span class="pm-suggestion"><span class="pm-suggested-label">' . Icon::MatchesSuggested->html() . ' Suggested</span><span class="pm-suggestion__text">' . $suggestionHtml . '</span></span>', attributes: ['id' => 'review-matches-suggestion'], tag: 'p', bodyTag: '') ?>
<?php else: ?>
    <p id="review-matches-suggestion" hidden></p>
<?php endif; ?>
