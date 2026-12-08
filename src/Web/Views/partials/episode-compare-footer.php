<?php

declare(strict_types=1);

use App\Core\Utils\Json;
use App\Web\Presenters\EpisodeCompareFooter;
use App\Web\Presenters\EpisodeCompareServer;
use App\Web\Presenters\EpisodeOrderLine;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\OrderNamedText;
use App\Web\Presenters\Spinner;
use App\Web\Presenters\StatusTone;
use App\Web\Presenters\ViewEscape;

/**
 * The footer of Compare Episodes: Close, Set in Tabularr, and the button of each media server that
 * holds the series for the order compared, as the series' Episode Matching card offers it.
 *
 * Set in Tabularr draws the footer again with what it did and its Undo in the button's place, and
 * while Tabularr uses the order the button is disabled and says so. Set in Plex, Set in Jellyfin,
 * and Set in Emby open Set Episode Order in Media Servers on that server with the order chosen,
 * through `app/episode-compare`, in the layer Compare Episodes is in, and its Back comes back here.
 * Each takes the state of the card's panel for its server: busy while Tabularr sets the order
 * there, pressed where the server shows the series in the order already, and disabled where it
 * cannot be set, and its tooltip says which, with the card's reason. The marks in the order's box
 * show who uses the order, so the sentence beside the buttons keeps to what they cannot say: why
 * the last Set failed, and the card's warning before a ready Set. Only the first ready Set is
 * solid, because an action row has one solid button, and the others are secondary. Beside a body
 * drawn again for another order the footer replaces the one drawn before, out of band.
 *
 * @var int $titleId
 * @var array{title: string, service: string, provider: string, value: string, lines: list<EpisodeOrderLine>, usedInTabularr: bool, servers?: list<EpisodeCompareServer>} $compared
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
$footer = $compareLine === null ? null : EpisodeCompareFooter::of($compareLine, $compared['servers'] ?? [], $compared['usedInTabularr']);
$sentence = OrderNamedText::of($footerNotice !== '' ? $footerNotice : $footer?->serversText() ?? '');
$tone = match (true) {
    $footerNotice !== '' => $footerFailed ? StatusTone::Error : StatusTone::Success,
    $footer?->anyFailed() === true => StatusTone::Error,
    default => StatusTone::Neutral,
};
$orderVals = ['service' => $compared['service'], 'order' => $compared['value'], 'from' => 'compare'];
$back = '/partials/title/' . $titleId . '/episode-compare?' . http_build_query(['service' => $compared['service'], 'order' => $compared['value']], '', '&', PHP_QUERY_RFC3986);
?>
<div class="modal-footer" id="episode-compare-footer"<?= $footerOob ? ' hx-swap-oob="true"' : '' ?>>
    <?= InlineStatus::markupHtml($sentence->namedHtml(), $tone, attributes: ['id' => 'episode-compare-footer-status', 'role' => 'status', 'data-compare-footer-status' => true]) ?>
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
        <?php $solid = array_find($footer->servers, static fn(EpisodeCompareServer $server): bool => $server->canSet()); ?>
        <?php foreach ($footer->servers as $server): ?>
            <?php $label = ViewEscape::escape($server->panel->setLabel()); ?>
            <?php if ($server->isBusy()): ?>
                <button type="button" class="btn btn--secondary" disabled aria-busy="true" data-tooltip="<?= ViewEscape::escape($server->tooltip($footer->name)) ?>"><?= Spinner::html() ?><?= $label ?></button>
            <?php elseif ($server->isDone()): ?>
                <button type="button" class="btn btn--secondary" disabled aria-pressed="true" data-tooltip="<?= ViewEscape::escape($server->tooltip($footer->name)) ?>"><?= $label ?></button>
            <?php elseif (!$server->canSet()): ?>
                <button type="button" class="btn btn--secondary" disabled data-tooltip="<?= ViewEscape::escape($server->tooltip($footer->name)) ?>"><?= $label ?></button>
            <?php else: ?>
                <button type="button" class="btn <?= $server === $solid ? 'btn--primary' : 'btn--secondary' ?>" data-action="episode-compare.set-in-server" data-set-order-titles="<?= (int) $titleId ?>"
                        data-set-order-wish="<?= ViewEscape::escape($server->panel->wish) ?>" data-set-order-connection="<?= ViewEscape::escape($server->panel->connection) ?>"
                        data-compare-back="<?= ViewEscape::escape($back) ?>" data-tooltip="<?= ViewEscape::escape($server->tooltip($footer->name)) ?>"><?= $label ?></button>
            <?php endif; ?>
        <?php endforeach; ?>
    <?php endif; ?>
</div>
