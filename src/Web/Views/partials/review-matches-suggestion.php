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
 * The overview draws its own Suggested line with it too, without the id, because the Matches list's
 * refresh on the overview brings the whole overview along rather than the line.
 *
 * @var string $suggestionHtml The sentence and the button that opens the view it names, as HTML, or '' when nothing waits in the area.
 * @var bool|null $suggestionOfArea False on the overview, where the line has no id.
 */
$suggestionAttributes = ($suggestionOfArea ?? true) ? ['id' => 'review-matches-suggestion'] : [];
?>
<?php if ($suggestionHtml !== ''): ?>
    <?= Callout::html('<span class="pm-suggestion"><span class="pm-suggested-label">' . Icon::MatchesSuggested->html() . ' Suggested</span>' . $suggestionHtml . '</span>', attributes: $suggestionAttributes, tag: 'p', bodyTag: '') ?>
<?php else: ?>
    <p id="review-matches-suggestion" hidden></p>
<?php endif; ?>
