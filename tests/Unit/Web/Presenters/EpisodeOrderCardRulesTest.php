<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Core\Utils\DateFormatter;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderScore;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\Web\Presenters\EpisodeOrderGroup;
use App\Web\Presenters\EpisodeOrderLine;
use App\Web\Presenters\EpisodeOrderPanelAction;
use App\Web\Presenters\EpisodeOrderReach;
use App\Web\Presenters\EpisodeOrderReviewRow;
use App\Web\Presenters\EpisodeOrderUser;
use App\Web\Presenters\EpisodeServerShows;
use Dom\Element;
use Dom\HTMLDocument;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The guard of the law of the Episode Matching card, which METADATA_PROVIDERS.md "The rules of an
 * Episode Matching card" states: a panel is about the clicked order only, so it never names another
 * order and never carries a button that sets or writes another order or the order a server already
 * shows, and it never repeats a count the season table or the warning above it shows. Set Episode
 * Order opens only to change an order, so no panel, cell, or line of a warning opens it on the order
 * a server already shows, and a server's count opens the dialog of the files it shows wrong instead.
 * A click on an order changes only that order's row and the panels below the table, so everything
 * else on the card is drawn the same whichever order the card is open on.
 *
 * It draws the panels of every order of many cards, with Tabularr, Sonarr, Plex, Jellyfin, and Emby
 * each on one order or another, servers that show files wrong, not matched, missing, and not known,
 * a copy of a file named for another episode, which every order counts to review and every server
 * counts as not known,
 * a Plex that has not listed TMDB's orders yet, a Sonarr that names files otherwise, a rename the task
 * would stop, and orders of TMDB and TheTVDB, and checks each panel and each drawn button against its
 * card. The counts are chosen apart from each other, so a count a panel says is one the table shows
 * only when the panel repeats it.
 */
final class EpisodeOrderCardRulesTest extends TestCase
{
    /** A date the panel of a TVDB order Plex uses names, which holds digits that count nothing. */
    private const string DATE = '~\b(?:January|February|March|April|May|June|July|August|September|October|November|December) \d{1,2}, \d{4}\b~';

    public function testNoPanelNamesAnotherOrderCarriesItsButtonOrRepeatsACountTheCardShows(): void
    {
        $dates = new DateFormatter();
        $checked = 0;
        $notKnownForACopy = 0;
        $seen = [];
        foreach (self::cards() as $label => $row) {
            $shown = self::countsShown($row);
            foreach (array_keys($row->lines) as $card) {
                foreach ($row->reaches($card, $dates) as $panel) {
                    $where = $panel->name . ' on ' . $row->lines[$card]->name() . ' of ' . $label;
                    $words = self::words($panel);
                    foreach ($row->lines as $index => $line) {
                        if ($index !== $card) {
                            self::assertStringNotContainsString($line->name(), $words, $where . ' names another order.');
                        }
                    }
                    self::assertTrue(self::actsOnTheCardsOrder($row, $card, $panel), $where . ' carries a button for another order or for the order it already shows: ' . ($panel->action->value ?? '') . ' ' . $panel->wish . $panel->url);
                    $seen[$panel->action->value ?? ''] = true;
                    $repeated = array_values(array_intersect(self::countsIn($words), $shown));
                    self::assertSame([], $repeated, $where . ' repeats a count the card shows: "' . $words . '"');
                    if (str_starts_with($label, 'copies') && $panel->state === EpisodeOrderReach::NOT_KNOWN) {
                        $notKnownForACopy++;
                    }
                    $checked++;
                }
            }
        }
        self::assertGreaterThan(500, $checked);
        self::assertGreaterThan(0, $notKnownForACopy, 'No panel of a card with a copy says Not known, so the guard never checks one.');
        foreach (EpisodeOrderPanelAction::cases() as $action) {
            self::assertArrayHasKey($action->value, $seen, 'No card of the guard offers ' . $action->value . ', so the guard never checks it.');
        }
    }

    /**
     * Set Episode Order opens only to change an order: no panel of any order, no cell of the season
     * table, and no server's line in the warning above it opens the dialog on the order a server
     * already shows, and each server's count of files it shows wrong, not matched, missing, or not known opens
     * the dialog of the files that server shows wrong.
     */
    public function testNothingOnACardOpensSetEpisodeOrderOnTheOrderAServerAlreadyShows(): void
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $shownWrong = 0;
        foreach (self::cards() as $label => $row) {
            if (!str_starts_with($label, 'wrong') || $row->managedBy === 'Sonarr') {
                continue;
            }
            foreach ([null, ...array_keys($row->lines)] as $card) {
                $html = $renderer->render('partials/review-matches-order-card.php', ['row' => $row, 'cardOrder' => $card === null ? '' : $row->cardOrderOf($card)]);
                $where = ($card === null ? 'the closed card' : $row->lines[$card]->name()) . ' of ' . $label;
                self::assertStringNotContainsString('data-set-order-wish="now"', $html, $where . ' opens Set Episode Order on the order a server shows now.');
                preg_match_all('~<button[^>]*data-action="set-episode-order\.open-dialog"[^>]*>~', $html, $opens);
                foreach ($opens[0] as $button) {
                    preg_match('~data-set-order-connection="([^"]*)"~', $button, $connection);
                    $server = array_find($row->usedBy, static fn(EpisodeOrderUser $user): bool => $user->kind !== '' && $user->connectionKey === ($connection[1] ?? ''));
                    self::assertNotNull($card, $where . ' opens Set Episode Order with no order chosen: ' . $button);
                    self::assertNotSame($card, $server?->line, $where . ' opens Set Episode Order on the order ' . ($server->name ?? 'a server') . ' already shows: ' . $button);
                }
                $shownWrong += substr_count($html, '/server-shows-wrong?connection=');
            }
        }
        self::assertGreaterThan(100, $shownWrong, 'A count of a server that shows files wrong opens the dialog of those files.');
    }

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
        foreach (self::cards() as $label => $row) {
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
                        self::assertTrue(self::actsOnTheCardsOrder($row, $card, $panel), $what);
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
        foreach (self::cards() as $label => $row) {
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

    /**
     * Whether the panel's button acts for the card's order alone, asked of every action by name with
     * no default, so a new action fails here until it says why it acts for the card's order. Set in
     * Tabularr stands only where Tabularr does not number the series by the card's order yet. A Set
     * opens on the card's own order for a server that does not show it yet. Write .plexmatch Files is
     * written only where every Plex server shows the card's order. The rename and Open in Sonarr stand
     * only under the order Tabularr or Sonarr numbers the series by. Open on TMDB or TVDB opens the
     * card's order on its site. Fetch Other Orders stands only on an order Tabularr has not counted
     * yet, and Refresh in Plex only on a TMDB order of a Plex server that has not listed TMDB's
     * orders and does not show the card's order. A panel with no action carries no button.
     */
    private static function actsOnTheCardsOrder(EpisodeOrderReviewRow $row, int $card, EpisodeOrderReach $panel): bool
    {
        $line = $row->lines[$card];
        $server = array_find($row->usedBy, static fn(EpisodeOrderUser $user): bool => $user->kind !== '' && $user->connectionKey !== '' && $user->connectionKey === $panel->connection);
        $tabularr = array_find($row->usedBy, static fn(EpisodeOrderUser $user): bool => $user->logo === EpisodeOrderUser::TABULARR);
        $manager = array_find($row->usedBy, static fn(EpisodeOrderUser $user): bool => $user->kind === '' && $user->logo !== EpisodeOrderUser::TABULARR);
        $plex = array_filter($row->usedBy, static fn(EpisodeOrderUser $user): bool => $user->kind === EpisodeOrderUser::SHOW_ORDER);
        $notShown = $server !== null && ($server->line !== $card || $server->state === EpisodeOrderUser::FAILED);

        return match ($panel->action) {
            null                                    => true,
            EpisodeOrderPanelAction::UseOrder       => $panel->place === EpisodeOrderReach::TABULARR && ($tabularr?->line !== $card || $tabularr->state === EpisodeOrderUser::FAILED),
            EpisodeOrderPanelAction::SetInPlex      => $notShown && $panel->wish !== ''
                && in_array($panel->wish, array_filter([$line->plexWish($row->isTvdb($line) ? ExternalIdScheme::Tvdb : ExternalIdScheme::Tmdb), $server->wishes[$card] ?? '']), true),
            EpisodeOrderPanelAction::WritePlexmatch => $panel->off !== '' || ($plex !== [] && array_all($plex, static fn(EpisodeOrderUser $user): bool => $user->line === $card)),
            EpisodeOrderPanelAction::CorrectOnSite  => $panel->url === self::siteOf($row, $card),
            EpisodeOrderPanelAction::Rename         => $panel->off !== '' || $tabularr?->line === $card,
            EpisodeOrderPanelAction::FetchOrders    => $line->score === null,
            EpisodeOrderPanelAction::OpenInManager  => $manager?->line === $card && $panel->url === $manager->url,
            EpisodeOrderPanelAction::RefreshInPlex  => $server?->kind === EpisodeOrderUser::SHOW_ORDER && !$server->listsRead && $notShown && !$row->isTvdb($line),
        };
    }

    /** The page on its provider's site where the card's order is corrected. */
    private static function siteOf(EpisodeOrderReviewRow $row, int $card): string
    {
        $line = $row->lines[$card];
        $group = explode(':', $line->value, 2)[1] ?? '';
        $series = 'https://www.themoviedb.org/tv/' . rawurlencode($row->tmdbId);

        return match (true) {
            $row->isTvdb($line)                                => $row->tvdbUrl,
            $line->value === EpisodeOrderReviewRow::TMDB_AIRED => $series . '/seasons',
            $group !== ''                                      => $series . '/episode_group/' . rawurlencode($group),
            default                                            => $row->episodeGroupsUrl(),
        };
    }

    /**
     * Every count the card shows, as the season table's cells, their tooltips, and the warning above
     * the table give them: each order's files at their number and its total, the files on disk, each
     * server's counts, and the files named otherwise than Sonarr has them.
     *
     * @return list<string>
     */
    private static function countsShown(EpisodeOrderReviewRow $row): array
    {
        $texts = [];
        foreach ($row->seasonTable()['rows'] as $line) {
            $texts[] = $line['fit'];
            foreach ([$line['plexShows'], ...$line['displayShows']] as $cell) {
                array_push($texts, ...($cell['values'] ?? []));
            }
        }
        foreach ($row->servers as $server) {
            $texts[] = $server->sentence();
        }
        $texts[] = $row->toRename > 0 ? (string) $row->toRename : '';

        return array_values(array_unique(self::countsIn(implode(' ', $texts))));
    }

    /** @return list<string> */
    private static function countsIn(string $text): array
    {
        preg_match_all('~\d[\d,]*~', (string) preg_replace(self::DATE, '', $text), $found);

        return array_map(static fn(string $count): string => str_replace(',', '', $count), $found[0]);
    }

    /** Every word a panel shows or says on hover. */
    private static function words(EpisodeOrderReach $panel): string
    {
        return str_replace("\u{a0}", ' ', implode(' ', [$panel->why, $panel->warn, $panel->off, $panel->instruction, $panel->stateWords(), $panel->linkLabel]));
    }

    /**
     * Cards of one series with each app on one order or another.
     *
     * @return iterable<string, EpisodeOrderReviewRow>
     */
    private static function cards(): iterable
    {
        $lines = [
            new EpisodeOrderLine('themoviedb', 'TMDB', 'DVD', 'dvd:5eb730', [1 => 30], new EpisodeOrderScore(30, 0, 0, 0, null), false, best: true),
            new EpisodeOrderLine('themoviedb', 'TMDB', 'Aired', 'aired:', [1 => 30], new EpisodeOrderScore(23, 4, 2, 1, null), false),
            new EpisodeOrderLine('thetvdb', 'TVDB', 'Aired', 'aired:', [1 => 30], new EpisodeOrderScore(19, 7, 0, 4, null), true),
            new EpisodeOrderLine('thetvdb', 'TVDB', 'DVD', 'dvd:', [1 => 29], new EpisodeOrderScore(29, 0, 0, 1, null), true),
            new EpisodeOrderLine('themoviedb', 'TMDB', 'Absolute', 'absolute:', [1 => 30], null, false),
        ];
        // A copy of one episode's file named for another episode sends that episode to review on every
        // order, and each media server counts the copy as not known, as a series with copies shows them.
        $copyLines = [
            new EpisodeOrderLine('themoviedb', 'TMDB', 'DVD', 'dvd:5eb730', [1 => 30], new EpisodeOrderScore(29, 0, 1, 0, null), false, best: true),
            new EpisodeOrderLine('themoviedb', 'TMDB', 'Aired', 'aired:', [1 => 30], new EpisodeOrderScore(22, 4, 3, 1, null), false),
            new EpisodeOrderLine('thetvdb', 'TVDB', 'Aired', 'aired:', [1 => 30], new EpisodeOrderScore(18, 7, 1, 4, null), true),
            new EpisodeOrderLine('thetvdb', 'TVDB', 'DVD', 'dvd:', [1 => 29], new EpisodeOrderScore(28, 0, 1, 1, null), true),
            new EpisodeOrderLine('themoviedb', 'TMDB', 'Absolute', 'absolute:', [1 => 30], null, false),
        ];
        $wishes = [0 => 'order:dvd', 1 => 'order:aired', 4 => 'order:absolute'];
        $servers = [
            'right'   => [new EpisodeServerShows(2, 'Plex Main', 'plex', 30, 0, 0, true, 'Plex'), new EpisodeServerShows(7, 'Den', 'jellyfin', 30, 0, 0, false, 'Jellyfin'), new EpisodeServerShows(8, 'Attic', 'emby', 30, 0, 0, false, 'Emby')],
            'wrong'   => [new EpisodeServerShows(2, 'Plex Main', 'plex', 30, 6, 3, true, 'Plex', notHeld: 5), new EpisodeServerShows(7, 'Den', 'jellyfin', 30, 0, 0, false, 'Jellyfin', unknown: 11), new EpisodeServerShows(8, 'Attic', 'emby', 30, 13, 0, false, 'Emby', specials: 17)],
            'unread'  => [],
            'copies'  => [new EpisodeServerShows(2, 'Plex Main', 'plex', 31, 0, 0, true, 'Plex', unknown: 1), new EpisodeServerShows(7, 'Den', 'jellyfin', 31, 0, 0, false, 'Jellyfin', unknown: 1), new EpisodeServerShows(8, 'Attic', 'emby', 31, 0, 0, false, 'Emby', unknown: 1)],
        ];
        foreach ($servers as $shows => $held) {
            foreach ([0, 1, 2, 4] as $tabularr) {
                foreach ([0, 1, 2, 3, null] as $plex) {
                    foreach ([0, 1, 3] as $display) {
                        foreach ([0, 12] as $toRename) {
                            $users = [
                                new EpisodeOrderUser(EpisodeOrderUser::TABULARR, 'Tabularr', 'Tabularr numbers this series by it.', $tabularr),
                                new EpisodeOrderUser('sonarr', 'Sonarr', 'Sonarr numbers the files.', 2, typeLabel: 'Sonarr', url: 'http://sonarr.local/series/dark', opens: 'Sonarr', connectionName: 'Sonarr 4K'),
                                (new EpisodeOrderUser('plex', 'Plex Main', 'Plex Main shows this series.', $plex))->asServer(EpisodeOrderUser::SHOW_ORDER, 2, 'Plex', [0, 1, 2, 3, 4], $shows !== 'unread', connectionKey: 'plex_main'),
                                (new EpisodeOrderUser('jellyfin', 'Den', 'Den shows this series.', $display))->asServer(EpisodeOrderUser::DISPLAY_ORDER, 7, 'Jellyfin', [0, 1, 4], true, wishes: $wishes, connectionKey: 'jellyfin_den'),
                                (new EpisodeOrderUser('emby', 'Attic', 'Attic shows this series.', $display))->asServer(EpisodeOrderUser::DISPLAY_ORDER, 8, 'Emby', [0, 1, 4], true, wishes: $wishes, connectionKey: 'emby_attic'),
                            ];
                            foreach (['', 'Sonarr', 'stop'] as $managedBy) {
                                yield "{$shows}, Tabularr {$tabularr}, Plex " . ($plex ?? 'on no listed order') . ", Jellyfin and Emby {$display}, {$toRename} named otherwise, managed by '{$managedBy}'" => new EpisodeOrderReviewRow(
                                    1,
                                    'Dark',
                                    2017,
                                    '/tv/Dark',
                                    'ended',
                                    EpisodeOrderGroup::Needs,
                                    [1 => 30],
                                    $shows === 'copies' ? $copyLines : $lines,
                                    '',
                                    '',
                                    '',
                                    true,
                                    tmdbService: 'themoviedb',
                                    tmdbId: '1396',
                                    servers: $held,
                                    managedBy: $managedBy === 'stop' ? '' : $managedBy,
                                    tvdbUrl: 'https://thetvdb.com/series/dark',
                                    tvdbId: '121361',
                                    usedBy: $users,
                                    toRename: $managedBy === 'Sonarr' ? $toRename : 0,
                                    renameStop: $managedBy === 'stop' ? 'Two files would both be S01E09 in this order.' : '',
                                    toChoose: $managedBy === '' ? [5, 6] : [],
                                );
                            }
                        }
                    }
                }
            }
        }
    }
}
