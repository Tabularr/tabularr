<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Core\Utils\Json;
use App\MetadataProvider\EpisodeMap\EpisodeMatchState;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderFit;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderScore;
use App\Web\Presenters\EpisodeCompareRow;
use App\Web\Presenters\EpisodeOrderLine;
use App\Web\Presenters\EpisodeOrderUser;
use App\Web\Presenters\ViewEscape;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/** The rows of Compare Episodes: which columns they have and what marks a file's list. */
final class EpisodeCompareBodyViewTest extends TestCase
{
    public function testAColumnNoRowFillsIsLeftOut(): void
    {
        $bare = $this->render([$this->row(EpisodeMatchState::None, EpisodeOrderFit::Missing)]);
        self::assertSame(['File', 'TMDB', 'State'], $this->heads($bare));
        self::assertSame(3, substr_count($bare, '<td '));

        $full = $this->render([
            $this->row(EpisodeMatchState::None, EpisodeOrderFit::Missing),
            $this->row(EpisodeMatchState::Sure, EpisodeOrderFit::Same, '2024-01-01', '2024-01-02', ['Name']),
        ]);
        self::assertSame(['File', 'Aired', 'TMDB', 'Aired', 'State', 'Proofs'], $this->heads($full));
        self::assertSame(12, substr_count($full, '<td '));
        self::assertSame(3, substr_count($full, 'data-table__blank'), 'A stacked row leaves out what it has no value for.');
    }

    public function testTheNoteStandsWithTheStateAndAListTheFileNeedsHasTheRoom(): void
    {
        $html = $this->render([
            $this->row(EpisodeMatchState::Sure, EpisodeOrderFit::Same),
            $this->row(EpisodeMatchState::Review, EpisodeOrderFit::Review),
        ]);

        // The chip and the note are a line of parts, which stand --space-6 apart on one line, so
        // the note never touches the chip and the row keeps its height.
        self::assertMatchesRegularExpression('~<td class="data-table__end"><span class="parts eo-state"><span><span class="badge[^"]*">Review</span></span> <span><span class="eo-note">Needs Review</span></span></span></td>~', $html);
        self::assertSame(1, substr_count($html, 'eo-note'));
        self::assertMatchesRegularExpression('~\.eo-state \{\s*flex-wrap: nowrap;~', (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/css/app/episode-orders.css'));
        self::assertSame(1, substr_count($html, 'eo-episode--choice'), 'A sure match shows its episode instead.');
    }

    /**
     * A review at its own number is at the same episode number, as the order's card counts it, and
     * the sentence names it to review, which its row's state says too, under Needs Review.
     */
    public function testTheHeaderCountsAReviewAtItsNumberAndNamesItToReview(): void
    {
        $line = new EpisodeOrderLine('themoviedb', 'TMDB', 'Aired', 'aired:', [1 => 2], new EpisodeOrderScore(2, 0, 0, 0, true, 1), true);
        $html = $this->render([
            $this->row(EpisodeMatchState::Sure, EpisodeOrderFit::Same),
            $this->row(EpisodeMatchState::Review, EpisodeOrderFit::Same),
        ], [$line]);

        self::assertStringContainsString('>TMDB Aired: All 2 at the same episode number, 1 to review</option>', $html);
        self::assertMatchesRegularExpression('~data-fit="review">Needs Review<span class="segmented-control__count">1</span>~', $html);
        self::assertSame(1, substr_count($html, '<tr data-fit="review"'));
        self::assertSame(0, substr_count($html, 'eo-note'), 'The state already says Review.');
    }

    /**
     * A file a person answered with two episodes has a list for each, both of which send the
     * file's whole answer, and Add an Episode for a third. An automatic match has one list and no
     * Add an Episode, and neither has an answer of No Episode.
     */
    public function testAnAnswerOfTwoEpisodesHasAListForEachAndAddAnEpisode(): void
    {
        $two = new EpisodeCompareRow(
            7,
            'S01E01',
            'Pilot',
            '',
            'S01E01, S01E02',
            'Pilot / Part Two',
            '',
            EpisodeMatchState::Person,
            [],
            EpisodeOrderFit::Same,
            [['value' => 'auto', 'label' => 'Automatic'], ['value' => 'none', 'label' => 'No Episode'], ['value' => '41', 'label' => 'S01E01 Pilot']],
            '41',
            [['value' => '42', 'label' => 'Not in This Order']],
        );
        $html = $this->render([$two]);

        preg_match_all('~<select class="control control--sm eo-choice" name="provider_ids\[\]"[^>]*hx-include="closest \.eo-answer"[^>]*hx-vals="([^"]*)"~', $html, $lists);
        self::assertCount(3, $lists[1], 'The first list, the second episode\'s, and the one Add an Episode puts in place.');
        self::assertSame([7, 7, 7], array_map(static fn(string $vals): mixed => Json::decodeArrayOrEmpty(html_entity_decode($vals))['entry_id'] ?? null, $lists[1]));
        self::assertMatchesRegularExpression('~<option value="41" selected>S01E01 Pilot</option>~', $html);
        self::assertMatchesRegularExpression('~<option value="">Remove This Episode</option>\s*<option value="42" selected>Not in This Order</option>~', $html);
        self::assertSame(1, substr_count($html, 'data-action="episode-compare.add"'));
        self::assertStringContainsString('aria-label="Episode 3 of S01E01"', $html);

        foreach ([$this->row(EpisodeMatchState::Review, EpisodeOrderFit::Review), new EpisodeCompareRow(7, 'S01E01', 'Pilot', '', '', '', '', EpisodeMatchState::Person, [], EpisodeOrderFit::Missing, [], 'none')] as $row) {
            self::assertSame(0, substr_count($this->render([$row]), 'data-action="episode-compare.add"'));
        }
    }

    /**
     * A file's name and its proofs each stay on one line that ends in an ellipsis, so a long name
     * never makes a row two lines tall, and the tooltip of each holds the whole text.
     */
    public function testAFileNameAndTheProofsStayOnOneLineWithTheWholeTextInTheirTooltip(): void
    {
        $name = 'The One with a Very Long Name [Bluray-1080p][AAC 2.0][EN+JA][x265]-GROUP & Co.mkv';
        $html = $this->render([new EpisodeCompareRow(1, 'S01E01', $name, '', '', '', '', EpisodeMatchState::Sure, ['Name', 'Air Date', 'Runtime'], EpisodeOrderFit::Same, [['value' => 'auto', 'label' => 'Automatic']], 'auto')]);
        $whole = htmlspecialchars('S01E01 ' . $name, ENT_QUOTES);

        self::assertStringContainsString('<td class="data-table__main eo-name" title="' . $whole . '" data-title-value><span class="eo-clip"><span class="eo-number">S01E01</span> ' . ViewEscape::name($name) . '</span></td>', $html);
        self::assertStringContainsString('<td class="data-table__muted eo-proofs" data-label="Proofs" title="Name, Air Date, Runtime" data-title-value><span class="eo-clip">Name, Air Date, Runtime</span></td>', $html);

        $bare = $this->render([$this->row(EpisodeMatchState::Sure, EpisodeOrderFit::Same), $this->row(EpisodeMatchState::Sure, EpisodeOrderFit::Same, proofs: ['Name'])]);
        self::assertSame(1, substr_count($bare, 'eo-proofs" data-label="Proofs" title='), 'A row with no proofs has nothing to clip and no tooltip.');

        $css = (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/css/app/episode-orders.css');
        self::assertMatchesRegularExpression('~\.eo-clip \{[^}]*overflow: hidden;[^}]*text-overflow: ellipsis;[^}]*white-space: nowrap;~s', $css);
    }

    /**
     * The provider's episode name is a name like every other the page shows, so it is isolated, and
     * a long word with no spaces breaks inside its column instead of widening it, so Change, the
     * dates, the state, and the proofs stay in view.
     */
    public function testTheProvidersEpisodeNameIsIsolatedAndBreaksInsideItsColumn(): void
    {
        $long = str_repeat('Episode', 42) . 'אחרון';
        $html = $this->render([new EpisodeCompareRow(1, 'S01E01', 'Pilot', '', 'S04E07', $long, '', EpisodeMatchState::Sure, [], EpisodeOrderFit::Same, [['value' => 'auto', 'label' => 'Automatic']], 'auto')]);

        self::assertStringContainsString('<span class="eo-sure-name">S04E07' . "\u{00A0}" . ViewEscape::name($long) . '</span>', $html, 'A no-break space keeps the number on the first line of a long name.');

        $css = (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/css/app/episode-orders.css');
        self::assertMatchesRegularExpression('~\n\.eo-sure-name \{[^}]*min-width: 0;[^}]*overflow-wrap: anywhere;~s', $css);
    }

    /**
     * The Automatic choice of a file's list and the tooltip of its name write a name into text, where
     * no element can isolate it, so a name that reads right to left is isolated by marks and "4K" stays
     * at its end.
     */
    public function testTheAutomaticChoiceAndTheFileTooltipKeepTheDirectionOfAName(): void
    {
        $html = $this->render([new EpisodeCompareRow(1, 'S01E02', 'פרק שני 4K', '', '#2', 'סרטים בעברית 4K', '', EpisodeMatchState::Sure, [], EpisodeOrderFit::Same, [['value' => 'auto', 'label' => 'Automatic'], ['value' => 'none', 'label' => 'No Episode']], 'auto')]);

        self::assertStringContainsString('>Automatic: #2 ' . "\u{2068}סרטים בעברית 4K\u{2069}" . '</option>', $html);
        self::assertStringContainsString(' title="S01E02 ' . "\u{2068}פרק שני 4K\u{2069}" . '"', $html);
    }

    /** @return list<string> */
    private function heads(string $html): array
    {
        preg_match_all('~<th>(.*?)</th>~', $html, $matches);

        return $matches[1];
    }

    /** @param list<string> $proofs */
    private function row(EpisodeMatchState $state, EpisodeOrderFit $fit, string $date = '', string $orderDate = '', array $proofs = []): EpisodeCompareRow
    {
        return new EpisodeCompareRow(1, 'S01E01', 'Pilot', $date, '', '', $orderDate, $state, $proofs, $fit, [['value' => 'auto', 'label' => 'Automatic']], 'auto');
    }

    /**
     * A media server's Set stands in the dialog's footer, after Set in Tabularr, so the toolbar over
     * the episodes holds no button that opens Set Episode Order in Media Servers.
     */
    public function testTheToolbarLeavesSetInPlexToTheFooter(): void
    {
        $html = $this->render([]);

        self::assertStringNotContainsString('set-episode-order.open-dialog', $html);
        self::assertStringNotContainsString('Set in Plex…', $html);
        self::assertStringContainsString('Export Table as CSV', $html);
    }

    /**
     * The order's box carries the marks of the apps that use the order chosen, as the card's Used By
     * column shows them, at its right end, so the footer need not say who uses it. Each mark is named
     * by its tooltip, and the box is described by them.
     */
    public function testTheOrderBoxCarriesTheMarksOfTheAppsThatUseTheOrder(): void
    {
        $users = [
            new EpisodeOrderUser(EpisodeOrderUser::TABULARR, 'Tabularr', 'Tabularr numbers this series by TMDB Aired.', 0),
            new EpisodeOrderUser('jellyfin', 'Den', 'Den shows this series in TMDB Aired.', 0),
        ];
        $html = $this->render([], [], $users);

        self::assertMatchesRegularExpression('~<div class="eo-order-pick eo-order-pick--two">\s*<select class="control control--sm eo-order" name="pick" aria-label="Episode Order" aria-describedby="eo-order-users"~', $html);
        self::assertMatchesRegularExpression('~<span class="eo-order-pick__users" id="eo-order-users" data-action="episode-compare\.open-order"><span class="pm-users">\s*<span class="pm-users__app" data-tooltip="Tabularr numbers this series by TMDB Aired\."><span class="pm-users__logo pm-users__logo--tabularr" role="img" aria-label="Tabularr numbers this series by TMDB Aired\.">~', $html);
        self::assertStringContainsString('aria-label="Den shows this series in TMDB Aired."', $html);
    }

    /** An order no app uses gives its box no marks. */
    public function testAnOrderNoAppUsesHasABoxWithoutMarks(): void
    {
        $html = $this->render([]);

        self::assertStringNotContainsString('eo-order-pick__users', $html);
        self::assertStringNotContainsString('aria-describedby="eo-order-users"', $html);
    }

    /**
     * @param list<EpisodeCompareRow> $rows
     * @param list<EpisodeOrderLine> $lines
     * @param list<EpisodeOrderUser> $usedBy
     */
    private function render(array $rows, array $lines = [], array $usedBy = []): string
    {
        return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/episode-compare-body.php', [
            'titleId' => 1,
            'compared' => ['title' => 'Series', 'service' => 'themoviedb', 'provider' => 'TMDB', 'value' => 'aired:', 'lines' => $lines, 'rows' => $rows, 'free' => [], 'held' => [], 'answered' => false, 'servers' => [], 'usedBy' => $usedBy],
        ]);
    }
}
