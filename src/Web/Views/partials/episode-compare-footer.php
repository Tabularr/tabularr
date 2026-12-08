<?php

declare(strict_types=1);

use App\Core\Utils\DateFormatter;
use App\Core\Utils\Json;
use App\Web\Presenters\EpisodeCompareFooter;
use App\Web\Presenters\EpisodeOrderLine;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\OrderNamedText;
use App\Web\Presenters\StatusTone;
use App\Web\Presenters\ViewEscape;

/**
 * The footer of Compare Episodes: Close, Set in Tabularr, and Set in Plex for the order compared.
 *
 * Set in Tabularr draws the footer again with what it did and its Undo in the button's place, and
 * while Tabularr uses the order the button is disabled and says so. Set in Plex asks Plex what the
 * change does through `app/episode-compare`, sets the order at once when Plex shows nothing Compare
 * Episodes cannot, and otherwise opens Set Episode Order in Media Servers on that order. Where Plex cannot be
 * set to the order the button is disabled, and the sentence beside it says why and names another way.
 * The sentence also says when Tabularr last read the series' order from Plex, and an order Plex
 * showed the series in then leaves the button pressable, because Set in Plex reads Plex again.
 * Beside a body drawn again for another order the footer replaces the one drawn before, out of band.
 *
 * @var int $titleId
 * @var array{title: string, service: string, provider: string, value: string, lines: list<EpisodeOrderLine>, setInPlex: bool, usedInTabularr: bool, wish: string, plexReadAt?: string|null} $compared
 * @var DateFormatter|null $dateFormatter
 * @var bool $footerOob Whether the footer replaces the one drawn before.
 * @var string $footerNotice What Set in Tabularr or its Undo did, or ''.
 * @var bool $footerFailed Whether that failed.
 * @var array<string, string>|null $footerUndo What the Undo of a Set in Tabularr posts, or null.
 */
$footerOob = (bool) ($footerOob ?? false);
$footerNotice = (string) ($footerNotice ?? '');
$footerFailed = (bool) ($footerFailed ?? false);
$footerUndo = $footerUndo ?? null;
$compareLine = array_find($compared['lines'], static fn(EpisodeOrderLine $line): bool => $line->service === $compared['service'] && $line->value === $compared['value']);
$plexReadAt = ($dateFormatter ?? null) instanceof DateFormatter ? $dateFormatter->dateAndTime($compared['plexReadAt'] ?? null) : null;
$footer = $compareLine === null ? null : EpisodeCompareFooter::of($compareLine, $compared['setInPlex'], $compared['wish'], $plexReadAt === null ? '' : 'on ' . $plexReadAt['date'] . ' at ' . $plexReadAt['time'], $compared['usedInTabularr']);
$sentence = $footerNotice !== '' ? OrderNamedText::of($footerNotice) : OrderNamedText::joined($footer?->usedInTabularr === true ? $footer->tabularrText() : '', $footer?->plexSentenceText() ?? '');
$orderVals = ['service' => $compared['service'], 'order' => $compared['value'], 'from' => 'compare'];
?>
<div class="modal-footer" id="episode-compare-footer"<?= $footerOob ? ' hx-swap-oob="true"' : '' ?>>
    <?= InlineStatus::markupHtml($sentence->namedHtml(), $footerNotice === '' ? StatusTone::Neutral : ($footerFailed ? StatusTone::Error : StatusTone::Success), attributes: ['id' => 'episode-compare-footer-status', 'role' => 'status', 'data-compare-footer-status' => true]) ?>
    <button type="button" class="btn btn--ghost" data-action="modal.remove">Close</button>
    <?php if ($footer !== null): ?>
        <?php if ($footerUndo !== null): ?>
            <button type="button" class="btn btn--ghost" data-row-action="undo-use" hx-post="/ui/title/<?= (int) $titleId ?>/episode-orders/undo-use"
                    hx-vals="<?= ViewEscape::escape(Json::encodeValue($footerUndo + ['from' => 'compare', 'compare_service' => $compared['service'], 'compare_order' => $compared['value']]) ?? '{}') ?>"
                    hx-target="#episode-compare-footer" hx-swap="outerHTML" data-tooltip="Hands this series back to the episode order Tabularr used before">Undo</button>
        <?php elseif ($footer->usedInTabularr): ?>
            <button type="button" class="btn btn--ghost" disabled aria-pressed="true" data-tooltip="<?= ViewEscape::escape($footer->tabularrTooltip()) ?>">Set in Tabularr</button>
        <?php else: ?>
            <button type="button" class="btn btn--ghost" data-row-action="use-order" hx-post="/ui/title/<?= (int) $titleId ?>/episode-orders/use"
                    hx-vals="<?= ViewEscape::escape(Json::encodeValue($orderVals) ?? '{}') ?>"
                    hx-target="#episode-compare-footer" hx-swap="outerHTML" data-tooltip="<?= ViewEscape::escape($footer->tabularrTooltip()) ?>">Set in Tabularr</button>
        <?php endif; ?>
        <?php if ($footer->showsSetInPlex()): ?>
            <?php // Set in Plex is the row's one solid button, off with the reason in the line beside it when Plex cannot be set to the order.?>
            <?php $back = '/partials/title/' . $titleId . '/episode-compare?' . http_build_query(['service' => $compared['service'], 'order' => $compared['value']], '', '&', PHP_QUERY_RFC3986); ?>
            <button type="button" class="btn btn--primary"<?= $footer->canSetInPlex()
                ? ' data-action="episode-compare.set-in-plex" data-compare-title="' . (int) $titleId . '" data-compare-wish="' . ViewEscape::escape($footer->wish) . '"'
                    . ' data-compare-name="' . ViewEscape::escape($footer->name) . '" data-compare-back="' . ViewEscape::escape($back) . '"'
                    . ' data-tooltip="' . ViewEscape::escape('Sets ' . $footer->name . ' on the series in Plex') . '"'
                : ' disabled aria-describedby="episode-compare-footer-status"' ?>>Set in Plex</button>
        <?php endif; ?>
    <?php endif; ?>
</div>
