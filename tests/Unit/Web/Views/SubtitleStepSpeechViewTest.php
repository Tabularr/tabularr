<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Web\Presenters\LongList;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The Sync to Audio panel of Edit Subtitles' step 2: the strip's rows a person clicks, How Sure,
 * the switch of The Video Shows, Keep Every Line, the controls of a line the check takes out,
 * and the waiting line while the audio is read.
 */
final class SubtitleStepSpeechViewTest extends TestCase
{
    /** The strip names the row of the lines before the sync as the switch does, and each row can be clicked and focused. */
    public function testTheStripRowsPairBeforeAndAfterTheSyncAndTakeClicks(): void
    {
        $html = self::render(self::panel());

        self::assertSame(['Speech', 'Before the Sync', 'After the Sync'], self::texts($html, '//span[contains(@class, "sm-speech-lane-name")]'));
        self::assertCount(3, self::nodes($html, '//*[@data-lane][@role="slider"][@tabindex="0"]'));
        self::assertSame(['Before the Sync', 'After the Sync'], self::texts($html, '//*[@data-action="subtitles.speech-view"]'));
        self::assertCount(1, self::nodes($html, '//*[@data-speech-cursor]'));
    }

    /** The Video Shows is a control of the video, so it hides with the video and keeps its choice for when the video comes back. */
    public function testTheVideoShowsHidesWithTheVideo(): void
    {
        $html = self::render(self::panel());

        self::assertCount(1, self::nodes($html, '//div[contains(@class, "sm-vl-video-only")][.//span[.="The Video Shows"]]'));
    }

    /** How Sure says a word, with the figure in its tooltip, in the facts and in each part. */
    public function testHowSureIsAWordWithItsFigureInTheTooltip(): void
    {
        $html = self::render(self::panel());

        self::assertSame(['How Sure'], self::texts($html, '//dl[contains(@class, "sm-speech-facts")]//dt[.="How Sure"]'));
        self::assertSame('The lines fit here 7.2 times better than anywhere else, and Tabularr needs 1.4 times.', (self::nodes($html, '//dt[.="How Sure"]/following-sibling::dd')[0] ?? null)?->getAttribute('data-tooltip'));
        self::assertSame(['How Sure'], self::texts($html, '//table[contains(@class, "sm-speech-parts")]//th/span[@data-tooltip]'));
        self::assertSame(['Fairly sure'], self::texts($html, '//table[contains(@class, "sm-speech-parts")]//td/span[@data-tooltip]'));
    }

    /** A line the check takes out offers Keep, says why when it has no place, and a kept line offers Take Out. */
    public function testALineTakenOutCanBeKeptAndTakenOutAgain(): void
    {
        $html = self::render(self::panel());

        self::assertSame(['Keep Every Line'], self::texts($html, '//label[contains(@class, "sm-speech-keep-every")]/span'));
        self::assertSame(['Keep'], self::texts($html, '//tr[td[1]="2"]//button[@data-action="subtitles.speech-keep"][@data-choice="keep"]'));
        self::assertSame(['Take Out'], self::texts($html, '//tr[td[1]="3"][contains(@class, "is-kept")]//button[@data-action="subtitles.speech-keep"][@data-choice=""]'));
        self::assertCount(1, self::nodes($html, '//tr[td[1]="4"]//span[contains(@data-tooltip, "has no place")]'));
        self::assertSame(['Keep'], self::texts($html, '//tr[td[1]="4"]//button[@data-choice="keep"][contains(@data-tooltip, "though the video lacks its scene")]'));
        self::assertSame(['Keep'], self::texts($html, '//tr[td[1]="5"]//button[@data-choice="keep"][contains(@data-tooltip, "at the start of the video, before the first line the sync keeps in place, because the sync would move it before the video starts")]'));
        $tooltips = array_map(static fn(\DOMElement $button): string => $button->getAttribute('data-tooltip'), self::nodes($html, '//button[@data-action="subtitles.speech-keep"]'));
        self::assertNotSame([], $tooltips);
        foreach ($tooltips as $tooltip) {
            self::assertStringEndsWith('.', $tooltip, 'Each Keep and Take Out tooltip is a sentence that ends with a full stop, as the step\'s other tooltips do.');
        }
    }

    /**
     * While Keep Every Line is on, a line of a scene the video lacks is kept and its row is marked,
     * with a tooltip that says it had no place in the video, and its Take Out sends Remove, because
     * the option would keep it otherwise.
     */
    public function testAKeptLineWithNoPlaceIsMarkedAndCanBeTakenOut(): void
    {
        $panel = self::panel();
        $rows = $panel['rows'];
        self::assertIsArray($rows);
        self::assertIsArray($rows[2]);
        $html = self::render([...$panel, 'keepEvery' => true, 'rows' => [$rows[0], [...$rows[2], 'n' => 4, 'keep' => 'placed']]]);

        self::assertCount(1, self::nodes($html, '//tr[td[1]="4"][contains(@class, "is-placed")][contains(@data-tooltip, "has no place between the lines around it. It is kept after the line before it")]'));
        self::assertSame(['Take Out'], self::texts($html, '//tr[td[1]="4"]//button[@data-action="subtitles.speech-keep"][@data-choice="remove"]'));
        self::assertSame('Takes this line out, because the video lacks its scene.', (self::nodes($html, '//tr[td[1]="4"]//button[@data-choice="remove"]')[0] ?? null)?->getAttribute('data-tooltip'));
    }

    /**
     * A refused answer moves no line, so its table writes the new times as unchanged rather than in
     * the color of a change, and an answer that moves lines keeps that color.
     */
    public function testARefusedAnswerShowsItsTimesAsUnchanged(): void
    {
        $panel = self::panel();
        $rows = [];
        foreach ([1, 2, 3] as $n) {
            $rows[] = ['keep' => '', 'n' => $n, 'startMs' => $n * 4_000, 'endMs' => $n * 4_000 + 2_000, 'start' => '00:00:0' . $n . ',000', 'end' => '00:00:0' . $n . ',500',
                'newStartMs' => $n * 4_000, 'newEndMs' => $n * 4_000 + 2_000, 'newStart' => '00:00:0' . $n . ',000', 'newEnd' => '00:00:0' . $n . ',500',
                'removed' => false, 'join' => false, 'lines' => ['Line ' . $n . '.'], 'class' => ''];
        }
        $refused = self::render([...$panel, 'kind' => 'unclear', 'found' => '', 'refusal' => 'Not synced, because the audio lines the subtitle up in parts that cross one another.', 'parts' => [], 'takenOut' => '', 'rows' => $rows]);

        self::assertCount(1, self::nodes($refused, '//table[contains(@class, "sm-speech-cues")][contains(@class, "is-unchanged")]'));
        self::assertCount(0, self::nodes(self::render($panel), '//table[contains(@class, "is-unchanged")]'));
    }

    /**
     * A check that waits may wait for other videos or for a library scan before its audio is read,
     * so the step first says that it waits for its turn, and carries the sentence the page shows in
     * its place once the read begins, with the place where the read's progress shows.
     */
    public function testTheWaitingStepSaysTheCheckWaitsForItsTurnAndCarriesTheReadingSentence(): void
    {
        $html = self::render([...self::panel(), 'state' => 'waiting', 'rows' => [], 'strip' => null, 'after' => null]);

        $wait = self::nodes($html, '//*[@data-step-pending]//*[@data-speech-wait-text]');
        self::assertCount(1, $wait);
        $text = $wait[0];
        self::assertSame('The check waits for its turn, because Tabularr reads the audio of one video at a time, never during a library scan, and only while there is enough memory for it.', trim($text->textContent));
        self::assertSame('Tabularr is reading the audio of the video, which can take a few minutes for a long video.', $text->getAttribute('data-speech-reading-text'));
        self::assertStringNotContainsString('Tabularr is checking the subtitle', $html);
        self::assertCount(1, self::nodes($html, '//*[@data-step-pending]//*[@data-speech-read-progress]'));
    }

    /** A table past the length the page draws whole is written as text, with every row and its controls. */
    public function testALongTableIsWrittenAsTextWithEveryRow(): void
    {
        $panel = self::panel();
        $first = $panel['rows'];
        self::assertIsArray($first);
        self::assertIsArray($first[0]);
        $row = $first[0];
        $rows = static fn(int $count): array => array_map(static fn(int $n): array => [...$row, 'n' => $n], range(1, $count));

        $short = self::render([...$panel, 'rows' => $rows(LongList::SYNC_ROWS)]);
        $long = self::render([...$panel, 'rows' => $rows(LongList::SYNC_ROWS + 1)]);

        self::assertStringNotContainsString('data-long-list', $short);
        self::assertCount(LongList::SYNC_ROWS, self::nodes($short, '//tbody/tr[contains(@class, "sm-sync-row")]'));
        self::assertStringContainsString('<script nonce="n" type="text/plain" data-long-list="' . LongList::SYNC_ROWS . '" data-text=".sm-sync-text"', $long);
        self::assertSame(LongList::SYNC_ROWS + 1, substr_count($long, '<tr class="sm-sync-row'));
        self::assertSame(LongList::SYNC_ROWS + 1, substr_count($long, ' data-size="7"'));
    }

    /** @return array<string, mixed> */
    private static function panel(): array
    {
        $row = static fn(int $n, bool $removed, string $keep): array => [
            'keep' => $keep, 'n' => $n, 'startMs' => $n * 4_000, 'endMs' => $n * 4_000 + 2_000, 'start' => '00:00:0' . $n . ',000', 'end' => '00:00:0' . $n . ',500',
            'newStartMs' => $removed ? null : $n * 4_000 - 500, 'newEndMs' => $removed ? null : $n * 4_000 + 1_500,
            'newStart' => $removed ? '' : '00:00:0' . $n . ',500', 'newEnd' => $removed ? '' : '00:00:0' . $n . ',900',
            'removed' => $removed, 'join' => false, 'lines' => ['Line ' . $n . '.'], 'class' => '',
        ];

        return [
            'focus' => 'external:7:/m/a.en.srt', 'external' => true, 'videoName' => 'S01E05', 'name' => 'a.en.srt', 'position' => 1, 'total' => 1, 'previous' => '', 'next' => '',
            'state' => 'ready', 'reason' => '', 'mercureUrl' => 'https://hub.test/.well-known/mercure', 'playerKind' => 'text', 'videoId' => 7, 'kind' => 'parts',
            'found' => 'Moves 3 lines in 2 parts, from 0.5 seconds earlier to 0.5 seconds earlier.', 'refusal' => '',
            'facts' => [['label' => 'Spoken Lines', 'value' => '4 of 4'], ['label' => 'How Sure', 'value' => 'Sure', 'tooltip' => 'The lines fit here 7.2 times better than anywhere else, and Tabularr needs 1.4 times.']],
            'coversOnlyPart' => '', 'takenOut' => 'Lines 2 and 4 are taken out.',
            'strip' => ['lengthMs' => 20_000, 'speech' => [[1_000, 2_000]], 'now' => [[4_000, 6_000]], 'after' => [[3_500, 5_500]], 'joins' => []],
            'parts' => [['number' => 1, 'lines' => '1', 'at' => '', 'moves' => '0.5 seconds earlier', 'speed' => 'No Change', 'sure' => 'Fairly sure', 'sureReason' => 'This part fits here 2.6 times better than anywhere else.', 'seekMs' => 0]],
            'keepEvery' => false,
            'rows' => [$row(1, false, ''), $row(2, true, 'can_keep'), $row(3, false, 'kept'), $row(4, true, 'can_place'), $row(5, true, 'can_hold')],
            'source' => ['kind' => 'text', 'text' => ''], 'after' => ['kind' => 'text', 'text' => ''],
            'audioTracks' => [['value' => '0', 'label' => 'Chosen by Tabularr']], 'audioTrack' => '0', 'otherTrack' => null,
            'speeds' => 'No Change', 'speedOptions' => [['value' => 'pal', 'label' => 'Changes to and from 25 fps']], 'speedChoice' => 'pal',
            'options' => [], 'result' => null,
        ];
    }

    /** @param array<string, mixed> $panel */
    private static function render(array $panel): string
    {
        return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/_subtitle-step-speech.php', ['panel' => $panel, 'cspNonce' => 'n']);
    }

    /**
     * The elements a query finds, because every query here names elements.
     *
     * @return list<\DOMElement>
     */
    private static function nodes(string $html, string $query): array
    {
        $document = new \DOMDocument();
        @$document->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>');
        $found = (new \DOMXPath($document))->query($query);
        self::assertNotFalse($found, $query);
        $elements = [];
        foreach ($found as $node) {
            if ($node instanceof \DOMElement) {
                $elements[] = $node;
            }
        }

        return $elements;
    }

    /** @return list<string> */
    private static function texts(string $html, string $query): array
    {
        $texts = [];
        foreach (self::nodes($html, $query) as $node) {
            $texts[] = trim($node->textContent);
        }

        return $texts;
    }
}
