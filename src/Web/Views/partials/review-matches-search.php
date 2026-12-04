<?php

declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Web\Config\Icon;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\StatusTone;
use App\Web\Presenters\ViewEscape;

/**
 * Search Missing on a Missing view, which queues the provider's Missing pass over every
 * library. The answer draws the button again with a line saying what was queued, and the
 * view's counts follow when the scan ends.
 *
 * @param string $service The provider type the view lists, such as `themoviedb`.
 * @param string $label   The provider's display name, such as TMDB.
 * @param string $notice  What the press did, empty before a press.
 * @param bool   $failed  Whether the press failed.
 */

$service = Cast::toString($service ?? '');
$label = Cast::toString($label ?? '');
$notice = Cast::toString($notice ?? '');
?>
<div class="pm-missing-action" id="review-matches-search">
    <?php if ($notice !== ''): ?>
        <?= InlineStatus::html($notice, ($failed ?? false) === true ? StatusTone::Error : StatusTone::Success, small: true, attributes: ['role' => 'status']) ?>
    <?php endif; ?>
    <button type="button" class="btn btn--sm" hx-post="/ui/metadata-matches/search-missing" hx-vals="<?= ViewEscape::escape(Json::encodeValue(['service' => $service]) ?? '{}') ?>"
            hx-target="#review-matches-search" hx-swap="outerHTML" hx-disabled-elt="this"
            data-tooltip="<?= ViewEscape::escape('Fetches what ' . $label . ' lacks, and searches ' . $label . ' by name for titles with no ' . $label . ' ID from any source') ?>">
        <?= Icon::SearchMatch->html() ?> Search Missing
    </button>
</div>
