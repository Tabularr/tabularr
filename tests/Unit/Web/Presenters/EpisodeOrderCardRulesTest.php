<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Core\Utils\DateFormatter;
use App\Web\Presenters\EpisodeOrderPanelAction;
use App\Web\Presenters\EpisodeOrderReach;
use App\Web\Presenters\EpisodeOrderReviewRow;
use App\Web\Presenters\EpisodeOrderUser;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;
use Tests\Support\Web\EpisodeOrderCards;

/**
 * The guard of the law of the Episode Matching card, which METADATA_PROVIDERS.md "The rules of an
 * Episode Matching card" states: a panel is about the clicked order only, so it never names another
 * order and never carries a button that sets or writes another order or the order a server already
 * shows, and it never repeats a count the season table or the warning above it shows. Set Episode
 * Order opens only to change an order, so no panel, cell, or line of a warning opens it on the order
 * a server already shows, and a server's count opens the dialog of the files it shows wrong instead.
 * `EpisodeOrderCardDrawnTest` checks what each drawn button sends and that a click changes only the
 * clicked order's row and the panels below the table.
 *
 * It reads the panels of every order of the cards of {@see EpisodeOrderCards::cards()}, with
 * Tabularr, Sonarr, Plex, Jellyfin, and Emby each on one order or another, servers that show files
 * wrong, not matched, missing, and not known, a copy of a file named for another episode, which every
 * order counts to review and every server counts as not known, a Plex that has not listed TMDB's
 * orders yet, a Sonarr that names files otherwise, a rename the task would stop, and orders of TMDB
 * and TheTVDB, and checks each panel against its card. The counts are chosen apart from each other,
 * so a count a panel says is one the table shows only when the panel repeats it.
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
        foreach (EpisodeOrderCards::cards() as $label => $row) {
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
                    self::assertTrue(EpisodeOrderCards::actsOnTheCardsOrder($row, $card, $panel), $where . ' carries a button for another order or for the order it already shows: ' . ($panel->action->value ?? '') . ' ' . $panel->wish . $panel->url);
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
        foreach (EpisodeOrderCards::cards() as $label => $row) {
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

}
