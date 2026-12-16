<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Core\Utils\DateFormatter;
use App\Web\Presenters\EpisodeOrderPanelAction;
use App\Web\Presenters\EpisodeOrderReviewRow;
use Dom\Element;
use Dom\HTMLDocument;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;
use Tests\Support\Web\EpisodeOrderCards;

/**
 * The guard of the law of the Episode Matching card on the drawn card: every button of a panel sends
 * the clicked order alone, and a click on an order changes only that order's row and the panels below
 * the table, on every card of {@see EpisodeOrderCards::cards()} drawn open on each of its orders.
 *
 * It draws the card about 15,000 times, which takes about 30 seconds, so it is a class of its own,
 * apart from the fast classes `EpisodeOrderCardRulesTest` runs among. Each render keeps about 2.4 KB
 * in its process only where OPcache loads the compiled views into shared memory, as every process
 * the merge gate starts does, because with OPcache's file cache alone PHP keeps a copy of a view
 * for each time it is included, about 220 KB for each card, and the class then runs out of its
 * 1 GB. The gate measures a new class among the fast classes, so this class runs beside them too.
 */
final class EpisodeOrderCardDrawnTest extends TestCase
{
    /**
     * Every button and link of a panel on the drawn card opens, posts, or starts its work for the
     * clicked order alone, read from what the press sends: Set in Tabularr posts the card's order,
     * a Set opens Set Episode Order with the card's order for a server that does not show it, the
     * sentence a Set dialog's read fills asks for the card's order, each task and Refresh in Plex
     * stands only where its panel acts for the card's order, each site link opens the card's order,
     * and the card itself, whose `hx-vals` every press inherits, carries the clicked order. A control
     * the guard does not know fails, so a new button says here what it sends.
     */
    public function testEveryButtonOfAPanelSendsTheClickedOrderAlone(): void
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $dates = new DateFormatter();
        $pressed = [];
        foreach (EpisodeOrderCards::cards() as $label => $row) {
            foreach (array_keys($row->lines) as $card) {
                $line = $row->lines[$card];
                $where = $line->name() . ' of ' . $label;
                $document = self::drawn($renderer, $row, $row->cardOrderOf($card));
                $article = $document->querySelector('article');
                self::assertNotNull($article);
                self::assertSame($row->cardOrderOf($card), self::vals($article)['card_order'] ?? null, $where . ': every press inherits the card\'s order from its hx-vals.');
                $panels = $row->reaches($card, $dates);
                $drawn = $document->querySelectorAll('[data-card-panels] > li');
                self::assertCount(count($panels), $drawn, $where);
                foreach ($panels as $index => $panel) {
                    $box = $drawn->item($index);
                    self::assertNotNull($box);
                    foreach ($box->querySelectorAll('button, a, [hx-get], [hx-post]') as $control) {
                        $sends = self::sends($control);
                        $what = $panel->name . ' on ' . $where . ' has ' . $control->outerHTML;
                        self::assertTrue(EpisodeOrderCards::actsOnTheCardsOrder($row, $card, $panel), $what);
                        $wish = self::query($control->getAttribute('hx-get') ?? '')['wish'] ?? $control->getAttribute('data-set-order-wish') ?? '';
                        self::assertTrue(match ($sends) {
                            'use-order'      => (self::vals($control)['service'] ?? '') === $line->service && (self::vals($control)['order'] ?? '') === $line->value && $panel->action === EpisodeOrderPanelAction::UseOrder,
                            'set'            => $panel->action === EpisodeOrderPanelAction::SetInPlex && $wish === $panel->wish && $control->getAttribute('data-set-order-connection') === $panel->connection,
                            'would-show'     => $panel->action === EpisodeOrderPanelAction::SetInPlex && $wish === $panel->wish && (self::query($control->getAttribute('hx-get') ?? '')['connection'] ?? '') === $panel->connection,
                            'write-plexmatch' => $panel->action === EpisodeOrderPanelAction::WritePlexmatch && $panel->off === '',
                            'rename'         => $panel->action === EpisodeOrderPanelAction::Rename && $panel->off === '',
                            'fetch-orders'   => $panel->action === EpisodeOrderPanelAction::FetchOrders,
                            'refresh-in-plex' => $panel->action === EpisodeOrderPanelAction::RefreshInPlex && (self::vals($control)['connection'] ?? '') === $panel->connection,
                            'link'           => in_array($panel->action, [EpisodeOrderPanelAction::OpenInManager, EpisodeOrderPanelAction::CorrectOnSite], true) && $control->getAttribute('href') === $panel->url,
                            'off'            => $panel->off !== '',
                            default          => false,
                        }, $what . ', which sends ' . $sends . ' for another order than the one clicked, or which the guard does not know.');
                        $pressed[$sends] = true;
                    }
                }
            }
        }
        foreach (['use-order', 'set', 'would-show', 'write-plexmatch', 'rename', 'fetch-orders', 'refresh-in-plex', 'link', 'off'] as $sends) {
            self::assertArrayHasKey($sends, $pressed, 'No drawn card has a control that sends ' . $sends . ', so the guard never checks it.');
        }
    }

    /**
     * A click on an order changes only that order's row in the season table and the panels below the
     * table, so the card drawn closed and drawn open on each of its orders is the same everywhere
     * else: above the table the label, the title and its line, the callout, the warnings, Compare
     * Episodes and Choose Episodes, and the other rows of the table and what stands under it. The
     * clicked row differs only in its wash, its pressed state, and what a click on its name sends.
     */
    public function testAClickChangesOnlyThatOrdersRowAndThePanelsBelowTheTable(): void
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $compared = 0;
        $opens = [];
        foreach (EpisodeOrderCards::cards() as $label => $row) {
            $closed = self::withoutRowAndPanels(self::drawn($renderer, $row, ''), null);
            foreach (array_keys($row->lines) as $card) {
                $where = $row->lines[$card]->name() . ' of ' . $label;
                $document = self::drawn($renderer, $row, $row->cardOrderOf($card));
                // Compare Episodes and Choose Episodes open on no order, so neither names one, and the card's own order, which a press inherits, is no order of theirs.
                foreach ($document->querySelectorAll('[data-row-action="compare"], [data-row-action="choose"]') as $button) {
                    self::assertSame([], array_intersect_key(self::query($button->getAttribute('hx-get') ?? '') + self::vals($button), ['pick' => true, 'service' => true, 'order' => true]), $where . ': ' . $button->outerHTML);
                    $action = $button->getAttribute('data-row-action') ?? '';
                    $opens[$action] = ($opens[$action] ?? 0) + 1;
                }
                self::assertSame([], array_diff(array_keys(self::vals($document->querySelector('article') ?? $document->createElement('article'))), ['card_order', 'view_group']), $where . ': a press inherits nothing that names an order but the card\'s own.');
                $open = self::withoutRowAndPanels($document, $row->lines[$card]->name());
                self::assertSame($closed, $open, 'The card drawn open on ' . $where . ' differs from the closed card elsewhere than in the clicked row and the panels.');
                $compared++;
            }
        }
        self::assertGreaterThan(500, $compared);
        self::assertGreaterThan(1000, $opens['compare'] ?? 0);
        self::assertGreaterThan(1000, $opens['choose'] ?? 0, 'Choose Episodes is checked on the cards of series that files wait on.');
    }

    /** The card drawn open on `$cardOrder`, '' for a closed card, as a document. */
    private static function drawn(CheckedViewRenderer $renderer, EpisodeOrderReviewRow $row, string $cardOrder): HTMLDocument
    {
        $html = $renderer->render('partials/review-matches-order-card.php', ['row' => $row, 'cardOrder' => $cardOrder]);

        return HTMLDocument::createFromString('<!DOCTYPE html><html><body>' . $html . '</body></html>', LIBXML_NOERROR);
    }

    /**
     * The card with the panels and their heading taken out, the order it is open on taken out of its
     * `hx-vals`, and the clicked row put back to how a closed card draws it, after checking that the
     * one washed row is the row of `$clicked`, the clicked order's name, or that no row is washed.
     * The space between tags is joined, because a panel taken out leaves its indentation behind.
     */
    private static function withoutRowAndPanels(HTMLDocument $document, ?string $clicked): string
    {
        $article = $document->querySelector('article');
        self::assertNotNull($article);
        $article->removeAttribute('hx-vals');
        $panels = $document->querySelector('[data-card-panels]');
        self::assertSame($clicked !== null, $panels !== null, 'A card open on an order has its panels, and a closed card has none.');
        if ($panels !== null) {
            $heading = $panels->previousElementSibling;
            self::assertSame('What ' . $clicked . ' Would Do', $heading?->textContent);
            $heading->remove();
            $panels->remove();
        }
        $washed = $document->querySelectorAll('tr.is-card-order');
        self::assertCount($clicked === null ? 0 : 1, $washed);
        if ($clicked !== null) {
            $pick = $washed->item(0)?->querySelector('.pm-seasons__pick--card');
            self::assertStringContainsString($clicked, (string) $pick?->textContent, 'The washed row is the clicked order\'s.');
            // A click on the washed name closes the card, which its tooltip says.
            self::assertSame('Closes what ' . $clicked . ' would do', $pick?->getAttribute('data-tooltip'));
            $pick->setAttribute('data-tooltip', 'Shows what ' . $clicked . ' would do');
        }
        foreach ($document->querySelectorAll('tr') as $tr) {
            $tr->classList->remove('is-card-order');
            if ($tr->getAttribute('class') === '') {
                $tr->removeAttribute('class');
            }
        }
        foreach ($document->querySelectorAll('.pm-seasons__pick--card') as $pick) {
            $pick->setAttribute('aria-pressed', 'false');
            $pick->removeAttribute('hx-vals');
        }

        return (string) preg_replace('~>\s+<~', '><', $article->outerHTML);
    }

    /** What pressing a control of a panel sends, by the request it makes or the dialog it opens. */
    private static function sends(Element $control): string
    {
        $post = $control->getAttribute('hx-post') ?? '';
        $get = $control->getAttribute('hx-get') ?? '';

        return match (true) {
            $control->getAttribute('data-row-action') === 'use-order' && str_ends_with($post, '/episode-orders/use') => 'use-order',
            $control->getAttribute('data-action') === 'set-episode-order.open-dialog' && $post === '' && $get === '' => 'set',
            str_contains($get, '/set-episode-order/would-show?') => 'would-show',
            str_ends_with($post, '/episode-panels/write-plexmatch') => 'write-plexmatch',
            str_ends_with($post, '/episode-panels/rename') => 'rename',
            $control->getAttribute('data-row-action') === 'fetch-orders' && str_ends_with($post, '/episode-orders/fetch') => 'fetch-orders',
            $control->getAttribute('data-row-action') === 'refresh-in-plex' && str_ends_with($post, '/set-episode-order/refresh') => 'refresh-in-plex',
            $control->tagName === 'A' && $post === '' && $get === '' && $control->getAttribute('href') !== null => 'link',
            $control->getAttribute('aria-disabled') === 'true' && $post === '' && $get === '' && $control->getAttribute('data-action') === null => 'off',
            default => 'something the guard does not know',
        };
    }

    /** @return array<array-key, mixed> The JSON of an element's `hx-vals`. */
    private static function vals(Element $element): array
    {
        $vals = json_decode($element->getAttribute('hx-vals') ?? '{}', true);

        return is_array($vals) ? $vals : [];
    }

    /** @return array<array-key, string> The query of an address. */
    private static function query(string $url): array
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return array_map(static fn(mixed $value): string => is_string($value) ? $value : '', $query);
    }
}
