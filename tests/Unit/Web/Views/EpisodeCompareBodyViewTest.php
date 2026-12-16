<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Core\Utils\Json;
use App\MetadataProvider\EpisodeMap\EpisodeMatchState;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderFit;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderScore;
use App\Web\Presenters\EpisodeCompareRow;
use App\Web\Presenters\EpisodeOrderLine;
use App\Web\Presenters\ViewEscape;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The rows of Compare Episodes and Choose Episodes: which columns they have and what marks a file's
 * list. The lists that choose stand in Choose Episodes alone, so the tests of a list render it there.
 */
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
     * A review at its own number is counted under Needs Review, which its row's state says too, and
     * the order's box names the order alone, because the card's table counts it.
     */
    public function testAReviewAtItsNumberIsCountedUnderNeedsReviewAndTheBoxNamesTheOrderAlone(): void
    {
        $line = new EpisodeOrderLine('themoviedb', 'TMDB', 'Aired', 'aired:', [1 => 2], new EpisodeOrderScore(2, 0, 0, 0, true, 1), true);
        $html = $this->render([
            $this->row(EpisodeMatchState::Sure, EpisodeOrderFit::Same),
            $this->row(EpisodeMatchState::Review, EpisodeOrderFit::Same),
        ], [$line]);

        self::assertSame(['TMDB Aired'], array_column($this->combo($html)['options'], 'label'), 'The card\'s table counts the order, so the box names it alone.');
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

        preg_match_all('~<div class="eo-choice" data-combo="[^"]*"\s+hx-post="/ui/title/1/episode-match" hx-trigger="change" hx-include="closest \.eo-answer" hx-target="\#episode-compare-body" hx-swap="innerHTML" hx-vals="([^"]*)"></div>~', $html, $lists);
        self::assertCount(3, $lists[1], 'The first list, the second episode\'s, and the one Add an Episode puts in place.');
        self::assertSame([7, 7, 7], array_map(static fn(string $vals): mixed => Json::decodeArrayOrEmpty(html_entity_decode($vals))['entry_id'] ?? null, $lists[1]));
        $choices = $this->choices($html);
        self::assertSame(['provider_ids[]', 'provider_ids[]', 'provider_ids[]'], array_column($choices, 'name'), 'Each list posts its episode as one of the file\'s provider_ids[].');
        self::assertSame(['What S01E01 is', 'Episode 2 of S01E01', 'Episode 3 of S01E01'], array_column($choices, 'ariaLabel'));
        self::assertSame(['41', '42', ''], array_column($choices, 'value'));
        self::assertSame([['auto', 'Automatic'], ['none', 'No Episode'], ['41', 'S01E01 Pilot']], array_map(static fn(array $option): array => [$option['value'], $option['label']], $choices[0]['options']));
        self::assertSame([['', 'Remove This Episode'], ['42', 'Not in This Order']], array_map(static fn(array $option): array => [$option['value'], $option['label']], $choices[1]['options']));
        self::assertSame([['', 'Choose an Episode']], array_map(static fn(array $option): array => [$option['value'], $option['label']], $choices[2]['options']));
        self::assertSame(1, substr_count($html, 'data-action="episode-compare.add"'));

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
     * Compare Episodes compares only (2026-12-12): each file's episode is text, and no
     * list, Change, Add an Episode, Clear My Choices, or hint about choices stands in it, also for a
     * file a person answered with two episodes, whose second shows on a line of its own.
     */
    public function testCompareEpisodesHoldsNothingThatChooses(): void
    {
        $answered = new EpisodeCompareRow(3, 'S01E03', 'Two Parts', '', 'S01E03', 'Part One', '', EpisodeMatchState::Person, [], EpisodeOrderFit::Same, [['value' => 'auto', 'label' => 'Automatic']], 'T3', [['value' => 'T4', 'label' => 'S01E04 Part Two']]);
        $none = new EpisodeCompareRow(4, 'S01E05', 'Lost', '', '', '', '', EpisodeMatchState::None, [], EpisodeOrderFit::Missing, [['value' => 'auto', 'label' => 'Automatic']], 'auto');
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/episode-compare-body.php', [
            'titleId'  => 1,
            'compared' => ['title' => 'Series', 'service' => 'themoviedb', 'provider' => 'TMDB', 'value' => 'aired:', 'lines' => [], 'rows' => [$this->row(EpisodeMatchState::Sure, EpisodeOrderFit::Same), $this->row(EpisodeMatchState::Review, EpisodeOrderFit::Review), $answered, $none], 'free' => [['value' => '43', 'label' => 'S01E03 Landfall']], 'held' => [], 'answered' => true],
        ]);

        self::assertSame([], $this->choices($html), 'No file has a list.');
        foreach (['episode-compare.change', 'episode-compare.add', 'Clear My Choices', 'eo-hint', 'eo-free', '/episode-match', 'An episode you choose here'] as $choosing) {
            self::assertStringNotContainsString($choosing, $html, $choosing);
        }
        self::assertStringContainsString('<span class="eo-sure-name">S01E03' . "\u{00A0}" . ViewEscape::name('Part One') . '</span>', $html);
        self::assertStringContainsString('<br><span class="eo-sure-name">' . ViewEscape::name('S01E04 Part Two') . '</span>', $html, 'A further episode a person chose shows on a line of its own.');
        self::assertStringContainsString('<span class="eo-sure-name">No episode</span>', $html);
        self::assertStringContainsString('Export Table as CSV', $html);
    }

    /**
     * Choose Episodes lists only the files the dialog that opened it named, and every list, the
     * order box, and Clear My Choices send those files again, so the list drawn after a choice holds
     * the same files. It has no export, which Compare Episodes keeps.
     */
    public function testChooseEpisodesListsTheFilesItWasOpenedOnAndKeepsThemAfterAChoice(): void
    {
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/episode-compare-body.php', [
            'titleId'  => 7,
            'choosing' => true,
            'entries'  => [12, 14],
            'compared' => ['title' => 'Series', 'service' => 'themoviedb', 'provider' => 'TMDB', 'value' => 'aired:', 'lines' => [], 'rows' => [
                new EpisodeCompareRow(11, 'S01E01', 'One', '', 'S01E01', 'One', '', EpisodeMatchState::Sure, [], EpisodeOrderFit::Same, [['value' => 'auto', 'label' => 'Automatic']], 'auto'),
                new EpisodeCompareRow(12, 'S01E02', 'Two', '', 'S01E02', 'Two', '', EpisodeMatchState::Review, [], EpisodeOrderFit::Review, [['value' => 'auto', 'label' => 'Automatic']], 'auto'),
                new EpisodeCompareRow(14, 'S01E04', 'Four', '', 'S01E04', 'Four', '', EpisodeMatchState::Person, [], EpisodeOrderFit::Same, [['value' => 'auto', 'label' => 'Automatic']], 'T4'),
            ], 'free' => [], 'held' => [], 'answered' => true],
        ]);

        self::assertStringNotContainsString('>S01E01<', $html, 'A file the dialog was not opened on is not listed.');
        self::assertSame(2, substr_count($html, '<tr data-fit='));
        self::assertSame(2, substr_count($html, 'class="eo-answer"'), 'Each file listed has its list.');
        self::assertStringContainsString('hx-get="/partials/title/7/choose-episodes?body=1&amp;entries=12%2C14"', $html);
        self::assertSame(4, substr_count($html, '&quot;entries&quot;:&quot;12,14&quot;'), 'Both lists, the further list Add an Episode gives, and Clear My Choices send the files again.');
        self::assertStringContainsString('Clear My Choices', $html);
        self::assertStringNotContainsString('Export Table as CSV', $html);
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

        self::assertSame('Automatic: #2 ' . "\u{2068}סרטים בעברית 4K\u{2069}", $this->choices($html)[0]['options'][0]['label']);
        self::assertStringContainsString(' title="S01E02 ' . "\u{2068}פרק שני 4K\u{2069}" . '"', $html);
    }

    /**
     * No list in Compare Episodes is one the browser draws: a file's lists are Tabularr's combo box,
     * which the order's episodes fill when one is opened, those another file holds under their own
     * heading.
     */
    public function testAFilesListsAreTabularrsComboBoxAndTheEpisodesWaitForTheFirstOneOpened(): void
    {
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/episode-compare-body.php', [
            'titleId'  => 1,
            'choosing' => true,
            'compared' => ['title' => 'Series', 'service' => 'themoviedb', 'provider' => 'TMDB', 'value' => 'aired:', 'lines' => [], 'rows' => [$this->row(EpisodeMatchState::Review, EpisodeOrderFit::Review)], 'free' => [['value' => '43', 'label' => 'S01E03 Landfall']], 'held' => [['value' => '41', 'label' => 'S01E01 Pilot (S01E01)']], 'answered' => false],
        ]);

        self::assertStringNotContainsString('<select', $html);
        self::assertStringNotContainsString('<option', $html);
        self::assertSame(['combobox--sm'], array_column($this->choices($html), 'className'));
        self::assertTrue($this->choices($html)[0]['searchable'], 'A list of the order\'s hundreds of episodes has a search box.');
        self::assertMatchesRegularExpression('~<div id="eo-free" hidden data-episodes="([^"]*)"></div>~', $html);
        preg_match('~<div id="eo-free" hidden data-episodes="([^"]*)"></div>~', $html, $free);
        self::assertSame(
            [['value' => '43', 'label' => 'S01E03 Landfall'], ['value' => '41', 'label' => 'S01E01 Pilot (S01E01)', 'group' => 'Held by Another File']],
            Json::decodeArrayOrEmpty(html_entity_decode($free[1] ?? '[]', ENT_QUOTES)),
        );
    }

    /**
     * Named Otherwise lists only the files whose own names give another episode title than Sonarr
     * does. A file Sonarr does not manage that is named for another episode than the one Sonarr has
     * at its number has a Play button before its number that opens it in the player, and its list
     * keeps the heading of each of the two episodes it can be. A file Sonarr agrees with has no Play
     * button.
     */
    public function testNamedOtherwiseListsTheFilesNamedOtherwiseThanSonarrEachWithItsTwoEpisodesAndPlay(): void
    {
        $named = new EpisodeCompareRow(2, 'S01E02', 'Bo Fight', '', 'S01E10', 'Bo Fight', '', EpisodeMatchState::Review, ['Name', 'Sonarr Differs'], EpisodeOrderFit::Review, [
            ['value' => 'auto', 'label' => 'Automatic'],
            ['value' => 'none', 'label' => 'No Episode'],
            ['value' => 'T10', 'label' => 'S01E10 Bo Fight', 'group' => "By the File's Name"],
            ['value' => 'T2', 'label' => 'S01E02 The Quicksand Girlfriend', 'group' => "By Sonarr's Episode"],
        ], 'auto', named: true, play: ['fileId' => 77, 'extension' => 'mkv', 'fileName' => 'Happy Endings (2011) - S01E02 - Bo Fight.mkv'], namedOtherwise: true);
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/episode-compare-body.php', [
            'titleId'  => 1,
            'fit'      => 'named',
            'choosing' => true,
            'compared' => ['title' => 'Series', 'service' => 'themoviedb', 'provider' => 'TMDB', 'value' => 'aired:', 'lines' => [], 'rows' => [$this->row(EpisodeMatchState::Sure, EpisodeOrderFit::Same), $named], 'free' => [], 'held' => [], 'answered' => false],
        ]);

        self::assertMatchesRegularExpression('~<button type="button" class="segmented-control__item" aria-pressed="true" data-action="episode-compare.filter" data-fit="named">Named Otherwise<span class="segmented-control__count">1</span></button>~', $html);
        self::assertMatchesRegularExpression('~<tr data-fit="same" hidden>~', $html, 'A file Sonarr agrees with is not under Named Otherwise.');
        self::assertMatchesRegularExpression('~<tr data-fit="review" data-named class="is-warning">~', $html);
        self::assertMatchesRegularExpression('~<td class="data-table__main eo-name"><span class="eo-playable"><button type="button" class="btn btn--xs btn--icon btn--ghost eo-play" data-action="preview.open" data-file-id="77" data-ext="mkv" data-label="Happy Endings \(2011\) - S01E02 - Bo Fight.mkv" data-tooltip="Play S01E02" aria-label="Play S01E02">.*?</button><span class="eo-clip" title="S01E02 Bo Fight" data-title-value>~', $html, 'The name keeps its whole text as its tooltip beside the Play button\'s own.');
        self::assertSame(1, substr_count($html, 'data-action="preview.open"'));
        preg_match_all('~<div class="eo-choice" data-combo="([^"]*)"~', $html, $combos);
        $options = Json::decodeArrayOrEmpty(html_entity_decode($combos[1][1] ?? '', ENT_QUOTES))['options'] ?? [];
        self::assertSame(["By the File's Name", "By Sonarr's Episode"], array_values(array_filter(array_map(static fn(mixed $option): ?string => is_array($option) && is_string($option['group'] ?? null) ? $option['group'] : null, is_array($options) ? $options : []))));
    }

    /**
     * A file Sonarr manages is on the episode Sonarr has it on, so Choose Episodes never lists it,
     * even where the dialog that opened it named it, while Compare Episodes lists it, under Named
     * Otherwise where its file name gives another title than Sonarr, with no Play button.
     */
    public function testChooseEpisodesLeavesOutAFileSonarrManagesWhichCompareEpisodesListsUnderNamedOtherwise(): void
    {
        $rows = [
            new EpisodeCompareRow(2, 'S01E02', 'The Quicksand Girlfriend', '', 'S01E02', 'The Quicksand Girlfriend', '', EpisodeMatchState::Sure, ['Name', 'Sonarr'], EpisodeOrderFit::Same, [['value' => 'auto', 'label' => 'Automatic']], 'auto', managed: true, namedOtherwise: true),
            new EpisodeCompareRow(3, 'S01E03', 'Bo Fight', '', 'S01E03', 'Bo Fight', '', EpisodeMatchState::Review, ['Name'], EpisodeOrderFit::Review, [['value' => 'auto', 'label' => 'Automatic']], 'auto'),
        ];
        $render = fn(bool $choosing): string => (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/episode-compare-body.php', [
            'titleId'  => 1,
            'choosing' => $choosing,
            'entries'  => [2, 3],
            'compared' => ['title' => 'Series', 'service' => 'thetvdb', 'provider' => 'TVDB', 'value' => 'aired:', 'lines' => [], 'rows' => $rows, 'free' => [], 'held' => [], 'answered' => false],
        ]);

        $choose = $render(true);
        self::assertStringNotContainsString('>S01E02<', $choose, 'Sonarr manages S01E02.');
        self::assertSame(1, substr_count($choose, '<tr data-fit='));
        self::assertStringNotContainsString('Named Otherwise', $choose);

        $compare = $render(false);
        self::assertSame(2, substr_count($compare, '<tr data-fit='));
        self::assertMatchesRegularExpression('~data-fit="named">Named Otherwise<span class="segmented-control__count">1</span></button>~', $compare);
        self::assertStringContainsString('<tr data-fit="same" data-named>', $compare);
        self::assertStringNotContainsString('data-action="preview.open"', $compare);
    }

    /**
     * A copy of an episode's file has a row of its own with a Copy tag before the title its file name gives, each
     * filter counts the rows it shows, so All counts the copy too, and in Choose Episodes only the
     * episode's own row has a list.
     */
    public function testACopyHasARowWithACopyTagAndEachFilterCountsTheRowsItShows(): void
    {
        $episode = new EpisodeCompareRow(3, 'S01E03', 'The Haunted Hostel', '', 'S01E03', 'The Haunted Hostel', '', EpisodeMatchState::Review, ['Name', 'Conflict'], EpisodeOrderFit::Review, [['value' => 'auto', 'label' => 'Automatic']], 'auto');
        $rows = [$episode, $episode->asCopy('Goedam (2020) - S01E03 - Red Shoes -LAB.mkv', true), $this->row(EpisodeMatchState::Sure, EpisodeOrderFit::Same)];

        $compare = $this->render($rows, choosing: false);
        self::assertMatchesRegularExpression('~data-fit="">All<span class="segmented-control__count">3</span>~', $compare);
        self::assertMatchesRegularExpression('~data-fit="review">Needs Review<span class="segmented-control__count">2</span>~', $compare);
        self::assertMatchesRegularExpression('~data-fit="named">Named Otherwise<span class="segmented-control__count">1</span>~', $compare);
        self::assertSame(2, substr_count($compare, '<tr data-fit="review"'));
        // Decision 681 1 B: the copy goes by the title its file name gives, as every other row does, and the cell's tooltip holds its whole file name.
        self::assertMatchesRegularExpression('~<tr data-fit="review" data-named class="is-warning">\s*<td class="data-table__main eo-name" title="Goedam \(2020\) - S01E03 - Red Shoes -LAB.mkv" data-title-value><span class="parts parts--cut eo-copy"><span><span class="eo-number">S01E03</span></span> <span><span class="badge[^"]*"[^>]*>Copy</span></span> <span><bdi>Red Shoes</bdi></span></span></td>~', $compare);
        self::assertSame(1, substr_count($compare, '>Copy</span>'));

        $choose = $this->render(array_slice($rows, 0, 2));
        self::assertCount(1, $this->choices($choose), 'Only the episode\'s own row chooses.');
        self::assertSame(2, substr_count($choose, '<tr data-fit='));
    }

    /**
     * The configuration of each of a file's combo boxes, in the order the page draws them.
     *
     * @return list<array{name: string, value: string, ariaLabel: string, className: string, searchable: bool, options: list<array{value: string, label: string}>}>
     */
    private function choices(string $html): array
    {
        preg_match_all('~<div class="eo-choice" data-combo="([^"]*)"~', $html, $matches);
        $choices = [];
        foreach ($matches[1] as $attribute) {
            $config = Json::decodeArrayOrEmpty(html_entity_decode($attribute, ENT_QUOTES));
            $text = static fn(array $from, string $key): string => is_string($from[$key] ?? null) ? $from[$key] : '';
            $options = [];
            foreach (is_array($config['options'] ?? null) ? $config['options'] : [] as $option) {
                $option = is_array($option) ? $option : [];
                $options[] = ['value' => $text($option, 'value'), 'label' => $text($option, 'label')];
            }
            $choices[] = ['name' => $text($config, 'name'), 'value' => $text($config, 'value'), 'ariaLabel' => $text($config, 'ariaLabel'), 'className' => $text($config, 'className'), 'searchable' => ($config['searchable'] ?? false) === true, 'options' => $options];
        }

        return $choices;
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
     * Compare Episodes changes no order, so the toolbar over the episodes holds no button that sets
     * one, and Export Table as CSV stays.
     */
    public function testTheToolbarHoldsNoButtonThatSetsAnOrder(): void
    {
        $html = $this->render([$this->row(EpisodeMatchState::Sure, EpisodeOrderFit::Same)], choosing: false);

        self::assertStringNotContainsString('set-episode-order.open-dialog', $html);
        self::assertStringNotContainsString('Set in ', $html);
        self::assertStringNotContainsString('episode-compare-footer', $html, 'A body drawn again carries no footer.');
        self::assertStringContainsString('Export Table as CSV', $html);
    }

    /**
     * The order's box lists each order by its name alone, with no counts, no Closest, and no marks
     * of who uses it, because the card's table shows those. Choosing an order asks for the body
     * again with that order.
     */
    public function testTheOrderBoxListsEachOrderByItsNameAlone(): void
    {
        $aired = new EpisodeOrderLine('themoviedb', 'TMDB', 'Aired', 'aired:', [1 => 2], new EpisodeOrderScore(2, 0, 0, 0, true, 0), true);
        $dvd = new EpisodeOrderLine('themoviedb', 'TMDB', 'DVD', 'dvd:d1', [1 => 2], new EpisodeOrderScore(1, 1, 0, 0, false, 0), false);
        $html = $this->render([], [$aired, $dvd], false);

        self::assertMatchesRegularExpression('~<div id="eo-order-pick" class="eo-order-pick" data-combo="[^"]+"\s+hx-get="/partials/title/1/episode-compare\?body=1" hx-trigger="change" hx-target="#episode-compare-body" hx-swap="innerHTML" hx-include="#eo-order-pick input\[name=\'pick\'\]"></div>~', $html);
        $combo = $this->combo($html);
        self::assertSame(['pick', 'themoviedb|aired:', 'combobox--sm', 'Episode Order'], [$combo['name'], $combo['value'], $combo['className'], $combo['ariaLabel']]);
        self::assertSame(['themoviedb|aired:', 'themoviedb|dvd:d1'], array_column($combo['options'], 'value'));
        self::assertSame(['TMDB Aired', 'TMDB DVD'], array_column($combo['options'], 'label'), 'An order is named and nothing more.');
        self::assertSame(['', ''], array_column($combo['options'], 'marksHtml'), 'No order carries the marks of who uses it.');
        self::assertStringNotContainsString('Closest', $html);
        self::assertStringNotContainsString('pm-users', $html);
    }

    /**
     * Compare Episodes starts blank: until a person chooses an order, the order's box is empty and
     * says to choose one, and no file, no filter, and no export shows, so nothing chooses an order
     * for the person.
     */
    public function testWithNoOrderChosenTheBoxIsEmptyAndNoFileOrFilterShows(): void
    {
        $aired = new EpisodeOrderLine('themoviedb', 'TMDB', 'Aired', 'aired:', [1 => 2], new EpisodeOrderScore(2, 0, 0, 0, true, 0), true);
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/episode-compare-body.php', [
            'titleId' => 1,
            'fit' => 'named',
            'compared' => ['title' => 'Series', 'service' => '', 'provider' => '', 'value' => '', 'lines' => [$aired], 'rows' => [], 'free' => [], 'held' => [], 'answered' => false],
        ]);

        $combo = $this->combo($html);
        self::assertSame('', $combo['value'], 'No order is chosen ahead.');
        self::assertSame(['themoviedb|aired:'], array_column($combo['options'], 'value'));
        self::assertStringContainsString('&quot;placeholder&quot;:&quot;Choose an Order&quot;', $html);
        foreach (['<table', 'segmented-control', 'aria-pressed="true"', 'Export Table as CSV', 'eo-hint', 'eo-free'] as $absent) {
            self::assertStringNotContainsString($absent, $html, 'Nothing but the box shows before an order is chosen: ' . $absent);
        }
    }

    /**
     * The configuration of the order's combo box, as the page reads it.
     *
     * @return array{name: string, value: string, className: string, ariaLabel: string, options: list<array{value: string, label: string, marksHtml: string}>}
     */
    private function combo(string $html): array
    {
        self::assertMatchesRegularExpression('~id="eo-order-pick" class="eo-order-pick" data-combo="([^"]*)"~', $html);
        preg_match('~id="eo-order-pick" class="eo-order-pick" data-combo="([^"]*)"~', $html, $match);
        $config = Json::decodeArrayOrEmpty(html_entity_decode($match[1] ?? '{}', ENT_QUOTES));
        $text = static fn(array $from, string $key): string => is_string($from[$key] ?? null) ? $from[$key] : '';
        $options = [];
        foreach (is_array($config['options'] ?? null) ? $config['options'] : [] as $option) {
            $option = is_array($option) ? $option : [];
            $options[] = ['value' => $text($option, 'value'), 'label' => $text($option, 'label'), 'marksHtml' => $text($option, 'marksHtml')];
        }

        return ['name' => $text($config, 'name'), 'value' => $text($config, 'value'), 'className' => $text($config, 'className'), 'ariaLabel' => $text($config, 'ariaLabel'), 'options' => $options];
    }

    /**
     * @param list<EpisodeCompareRow> $rows
     * @param list<EpisodeOrderLine> $lines
     */
    private function render(array $rows, array $lines = [], bool $choosing = true): string
    {
        return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/episode-compare-body.php', [
            'titleId' => 1,
            'choosing' => $choosing,
            'compared' => ['title' => 'Series', 'service' => 'themoviedb', 'provider' => 'TMDB', 'value' => 'aired:', 'lines' => $lines, 'rows' => $rows, 'free' => [], 'held' => [], 'answered' => false],
        ]);
    }
}
