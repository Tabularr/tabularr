<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Core\Utils\ByteFormatter;
use App\Core\Utils\PathNormalizer;
use App\Library\Cleanup\TrashPathProvider;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\OutputCues;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Staging\StagedFile;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\Staging\StagedOutput;
use App\Tasks\Staging\StagedOutputRepository;
use App\Tasks\Staging\WaitingRowsSummary;
use App\Tasks\User\Convert\ConvertToMkv;
use App\Tasks\User\Convert\ConvertToMp4;
use App\Tasks\User\Manage\SplitMultiEpisodeFile;
use App\Tasks\User\Subtitles\AddSrtFilesFromImageBasedSubtitles;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use App\Web\Presenters\StagedFilesPresenter;
use App\Web\Presenters\StagedFilesQuery;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The Staged files page renders every row with the same four controls, plays an output by
 * row id and index, and says so rather than 404ing when nothing waits.
 */
final class StagedFilesViewTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use \Tests\Support\Staging\WaitingRowsTable;

    public function testNothingWaitingSaysSo(): void
    {
        $html = $this->render([]);

        self::assertStringContainsString('No files are waiting for approval.', $html);
        self::assertStringNotContainsString('sf-list', $html);
    }

    public function testASplitRowCarriesItsControlsAndPlaysByRowAndIndex(): void
    {
        $season = $this->createTemporaryDirectory('staged-view') . '/Season 01';
        mkdir($season . '/.tmp', 0777, true);
        file_put_contents($season . '/.tmp/p1.mkv', 'part one');
        file_put_contents($season . '/.tmp/p2.mkv', 'part two');
        $html = $this->render([new StagedOutput(
            id: 7,
            jobId: 12,
            taskKey: TaskKeys::of(SplitMultiEpisodeFile::class),
            mediaFileId: 40,
            sourcePath: $season . '/Show S01E01-E02.mkv',
            sourceSize: 2000,
            sourceMtime: 1,
            files: [
                new StagedFile($season . '/.tmp/p1.mkv', $season . '/Show S01E01.mkv', StagedFileRole::Part, OutputKind::AddIndependent, 0.0, 1351.0),
                new StagedFile($season . '/.tmp/p2.mkv', $season . '/Show S01E02.mkv', StagedFileRole::Part, OutputKind::AddIndependent, 1351.0, 1349.0),
                new StagedFile($season . '/Show S01E01-E02.mkv', '/trash/Show S01E01-E02.mkv', StagedFileRole::Archive, OutputKind::Trash),
            ],
            bytes: 1990,
            stagedAt: '2026-09-24 10:00:00',
        )]);

        foreach (['data-panel="outputs"', 'data-panel="changes"', 'data-action="staged.accept"', 'data-action="staged.reject"'] as $control) {
            self::assertStringContainsString($control, $html);
        }
        self::assertStringContainsString('Part 1 (S01E01)', $html);
        self::assertStringContainsString('Cut at 22:31.0', $html);
        self::assertStringContainsString('data-id="7" data-index="0" data-offset="1341"', $html, 'Last 10 s starts 10 seconds before the cut');
        self::assertStringContainsString('data-id="7" data-index="1" data-offset="0"', $html);
        // The Copy the full path button alone carries where a file waits.
        self::assertStringNotContainsString('/.tmp/', str_replace('\\', '/', (string) preg_replace('/data-copy-text="[^"]*"/', '', $html)), 'a temp path is never shown on the page');
        self::assertStringContainsString('data-copy-text="' . PathNormalizer::forDisplay($season . '/.tmp/p1.mkv') . '"', $html);
        self::assertStringContainsString('aria-disabled="true"', $html, 'an unprobed row dims Changes rather than dropping it');
    }

    /**
     * A play button reads the play icon and the name of what it plays, and its tooltip and
     * aria-label say it with the file's name. A later part's own button plays from its cut, so it has no second one.
     */
    public function testEveryPlayButtonNamesWhatItPlays(): void
    {
        $season = $this->createTemporaryDirectory('staged-play') . '/Season 01';
        mkdir($season . '/.tmp', 0777, true);
        foreach (['p1', 'p2', 'one'] as $temp) {
            file_put_contents($season . '/.tmp/' . $temp . '.mkv', $temp);
        }
        $html = $this->render([
            new StagedOutput(
                id: 7,
                jobId: 12,
                taskKey: TaskKeys::of(SplitMultiEpisodeFile::class),
                mediaFileId: 40,
                sourcePath: $season . '/Show S01E01-E02.mkv',
                sourceSize: 2000,
                sourceMtime: 1,
                files: [
                    new StagedFile($season . '/.tmp/p1.mkv', $season . '/Show S01E01.mkv', StagedFileRole::Part, OutputKind::AddIndependent, 0.0, 1351.0),
                    new StagedFile($season . '/.tmp/p2.mkv', $season . '/Show S01E02.mkv', StagedFileRole::Part, OutputKind::AddIndependent, 1351.0, 1349.0),
                ],
                bytes: 1990,
                stagedAt: '2026-09-24 10:00:00',
            ),
            new StagedOutput(
                id: 8,
                jobId: 12,
                taskKey: TaskKeys::of(ConvertToMkv::class),
                mediaFileId: 41,
                sourcePath: $season . '/Show S01E03.mp4',
                sourceSize: 2000,
                sourceMtime: 1,
                files: [new StagedFile($season . '/.tmp/one.mkv', $season . '/Show S01E03.mkv', StagedFileRole::Replacement)],
                bytes: 1990,
                stagedAt: '2026-09-24 10:00:00',
            ),
        ]);

        $named = static fn(string $tip, string $label): string => '~data-tooltip="' . preg_quote($tip, '~') . '" aria-label="' . preg_quote($tip, '~') . '">\s*<i[^>]*></i> ' . preg_quote($label, '~') . '\s*</button>~';
        self::assertMatchesRegularExpression($named('Play the original, Show S01E01-E02.mkv', 'Original'), $html);
        self::assertMatchesRegularExpression($named('Play the original, Show S01E03.mp4', 'Original'), $html);
        self::assertMatchesRegularExpression($named('Play part 1, Show S01E01.mkv', 'Part 1'), $html);
        self::assertMatchesRegularExpression($named('Play the last 10 s of part 1 before the cut, Show S01E01.mkv', 'Last 10 s'), $html);
        self::assertStringNotContainsString('Last 30 s', $html);
        self::assertMatchesRegularExpression($named('Play part 2 from the cut that starts it, Show S01E02.mkv', 'Part 2'), $html);
        self::assertStringNotContainsString('Play from cut', $html);
        self::assertMatchesRegularExpression($named('Play the output, Show S01E03.mkv', 'Output'), $html);
        self::assertStringNotContainsString('Play the Original', $html);
        self::assertDoesNotMatchRegularExpression('~</i> Play\s*</button>~', $html, 'No play button reads a bare Play.');
    }

    /**
     * A split's Outputs list each part's own subtitle pieces under that part: one beside the part
     * by its file name, and one in the part's own folder in Subs by that path from the part's
     * folder. A subtitle no part gets goes to the trash whole, and a sentence says so. A split
     * whose original had no subtitle file shows no subtitle line.
     */
    public function testASplitListsEachPartsSubtitlesUnderThePart(): void
    {
        $season = $this->createTemporaryDirectory('staged-subs') . '/Season 01';
        mkdir($season . '/.tmp', 0777, true);
        foreach (['p1.mkv', 'p2.mkv', 's1.srt', 's2.srt', 'v1.sup', 'v2.sup'] as $temp) {
            file_put_contents($season . '/.tmp/' . $temp, $temp);
        }
        $html = $this->render([$this->split($season, 7, [
            new StagedFile($season . '/.tmp/s1.srt', $season . '/Show S01E01.en.srt', StagedFileRole::PartSidecar, OutputKind::AddIndependent, fromPath: $season . '/Show S01E01-E02.en.srt'),
            new StagedFile($season . '/.tmp/s2.srt', $season . '/Show S01E02.en.srt', StagedFileRole::PartSidecar, OutputKind::AddIndependent, fromPath: $season . '/Show S01E01-E02.en.srt'),
            new StagedFile($season . '/.tmp/v1.sup', $season . '/Subs/Show S01E01/3_English.sup', StagedFileRole::PartSidecar, OutputKind::AddIndependent, fromPath: $season . '/Subs/Show S01E01-E02/3_English.sup'),
            new StagedFile($season . '/.tmp/v2.sup', $season . '/Subs/Show S01E02/3_English.sup', StagedFileRole::PartSidecar, OutputKind::AddIndependent, fromPath: $season . '/Subs/Show S01E01-E02/3_English.sup'),
            new StagedFile($season . '/Show S01E01-E02.en.srt', '/trash/Show S01E01-E02.en.srt', StagedFileRole::Archive, OutputKind::TrashConsumed),
            new StagedFile($season . '/Subs/Show S01E01-E02/3_English.sup', '/trash/3_English.sup', StagedFileRole::Archive, OutputKind::TrashConsumed),
            new StagedFile($season . '/Show S01E01-E02.de.sub', '/trash/Show S01E01-E02.de.sub', StagedFileRole::Archive, OutputKind::TrashConsumed),
            new StagedFile($season . '/Show S01E01-E02.nfo', '/trash/Show S01E01-E02.nfo', StagedFileRole::Archive, OutputKind::TrashConsumed),
        ])]);

        $outputs = $this->panel($html, 'outputs');
        $names = [];
        preg_match_all('~<div class="sf-out-row( sf-out-row--subtitle)?">\s*(?:<span class="sf-out-subtitle"><i[^>]*></i>)?<span class="copy-slot">(?:<i[^>]*></i>)?<span class="sf-out-name"[^>]*>(?:<bdi>)?([^<]+)~', $outputs, $rows, PREG_SET_ORDER);
        foreach ($rows as $row) {
            $names[] = ($row[1] !== '' ? '  ' : '') . html_entity_decode($row[2]);
        }
        self::assertSame([
            'Show S01E01.mkv',
            '  Show S01E01.en.srt',
            '  Subs/Show S01E01/3_English.sup',
            'Show S01E02.mkv',
            '  Show S01E02.en.srt',
            '  Subs/Show S01E02/3_English.sup',
        ], array_map(static fn(string $name): string => str_replace('\\', '/', $name), $names), 'each part is followed by its own subtitles, and no subtitle is a row of its own');
        self::assertStringContainsString('Show S01E01-E02.de.sub', $outputs);
        self::assertMatchesRegularExpression('~Show S01E01-E02\.de\.sub(?:</bdi>)? cannot be cut at the parts, so it goes to the trash with the original\.~', $outputs);
        self::assertSame(1, substr_count($outputs, 'goes to the trash with the original'), 'a subtitle cut for the parts and the NFO file get no sentence');
        self::assertStringContainsString('aria-label="Copy the full path where Show S01E01.en.srt waits now"', $outputs);

        $bare = $this->panel($this->render([$this->split($season, 8, [])]), 'outputs');
        self::assertStringNotContainsString('sf-out-row--subtitle', $bare, 'a split with no subtitle file shows no subtitle line');
        self::assertStringNotContainsString('goes to the trash with the original', $bare);
    }

    /**
     * A staged split of "Show S01E01-E02.mkv" into two parts, with `$subtitles` between the
     * parts and the original's archive entry, as the task stages them.
     *
     * @param list<StagedFile> $subtitles
     */
    private function split(string $season, int $id, array $subtitles, ?string $reviewReason = null): StagedOutput
    {
        return new StagedOutput(
            id: $id,
            jobId: 12,
            taskKey: TaskKeys::of(SplitMultiEpisodeFile::class),
            mediaFileId: 40 + $id,
            sourcePath: $season . '/Show S01E01-E02.mkv',
            sourceSize: 2000,
            sourceMtime: 1,
            files: [
                new StagedFile($season . '/.tmp/p1.mkv', $season . '/Show S01E01.mkv', StagedFileRole::Part, OutputKind::AddIndependent, 0.0, 1351.0),
                new StagedFile($season . '/.tmp/p2.mkv', $season . '/Show S01E02.mkv', StagedFileRole::Part, OutputKind::AddIndependent, 1351.0, 1349.0),
                ...$subtitles,
                new StagedFile($season . '/Show S01E01-E02.mkv', '/trash/Show S01E01-E02.mkv', StagedFileRole::Archive, OutputKind::Trash),
            ],
            bytes: 1990,
            stagedAt: '2026-09-24 10:00:00',
            reviewReason: $reviewReason,
        );
    }

    /**
     * The Needs a look line of the row already names a subtitle that cannot be cut, so
     * the sentence after the parts leaves that file out. A file the line does not name, such as
     * one whose file name only ends the same way as a named one, or a line about something else,
     * keeps its sentence.
     */
    public function testTheTrashSentenceLeavesOutASubtitleTheNeedsALookLineNames(): void
    {
        $season = $this->createTemporaryDirectory('staged-uncut') . '/Season 01';
        mkdir($season . '/.tmp', 0777, true);
        foreach (['p1.mkv', 'p2.mkv'] as $temp) {
            file_put_contents($season . '/.tmp/' . $temp, $temp);
        }
        $trashed = [
            new StagedFile($season . '/Show S01E01-E02.de.sub', '/trash/Show S01E01-E02.de.sub', StagedFileRole::Archive, OutputKind::TrashConsumed),
            new StagedFile($season . '/Show S01E01-E02.fr.sub', '/trash/Show S01E01-E02.fr.sub', StagedFileRole::Archive, OutputKind::TrashConsumed),
        ];
        $sentence = static fn(string $name): string => '~' . preg_quote($name, '~') . '(?:</bdi>)? cannot be cut at the parts, so it goes to the trash with the original\.~';

        $row = $this->render([$this->split($season, 9, $trashed, 'The subtitle files Show S01E01-E02.de.sub and Show S01E01-E02.fr.sub cannot be cut at the parts, because they are not in a format whose times Tabularr can move, so they go to the trash with the original and no part gets them.')]);
        self::assertStringContainsString('class="sf-warnline"', $row);
        $named = $this->panel($row, 'outputs');
        self::assertSame(0, substr_count($named, 'so it goes to the trash with the original.'), 'the Needs a look line names both files, so no sentence says it again');

        $one = $this->panel($this->render([$this->split($season, 10, $trashed, 'The subtitle file Extra Show S01E01-E02.de.sub cannot be cut at the parts, because it holds no times Tabularr can read, so it goes to the trash with the original and no part gets it.')]), 'outputs');
        self::assertMatchesRegularExpression($sentence('Show S01E01-E02.de.sub'), $one, 'a file name that only ends like the named one is not named');
        self::assertMatchesRegularExpression($sentence('Show S01E01-E02.fr.sub'), $one);

        $other = $this->panel($this->render([$this->split($season, 11, $trashed, 'No black screen or chapter mark near 22:31, so the file is not split')]), 'outputs');
        self::assertSame(2, substr_count($other, 'so it goes to the trash with the original.'), 'a line about something else leaves both sentences');
    }

    /** The markup of a row's panel, from its opening to the next panel or row. */
    private function panel(string $html, string $name): string
    {
        $start = strpos($html, '<div class="sf-fold" data-panel="' . $name . '"');
        self::assertNotFalse($start, 'the row has its ' . $name . ' panel');
        $end = strpos($html, '<div class="sf-fold"', $start + 1);

        return substr($html, $start, $end === false ? null : $end - $start);
    }

    /**
     * The original of a split whose stopped install sent it to the trash plays the copy in the
     * trash, by the staged row and the index of the entry that names it, and says so, because
     * its library path holds nothing until Accept or Reject.
     */
    public function testTheOriginalInTheTrashPlaysFromTheTrash(): void
    {
        $root = $this->createTemporaryDirectory('staged-original-trash');
        $season = $root . '/Season 01';
        mkdir($season . '/.tmp', 0777, true);
        mkdir($root . '/trash');
        file_put_contents($root . '/trash/Show S01E01-E02.mkv', 'original');
        $html = $this->render([new StagedOutput(
            id: 7,
            jobId: 12,
            taskKey: TaskKeys::of(SplitMultiEpisodeFile::class),
            mediaFileId: 40,
            sourcePath: $season . '/Show S01E01-E02.mkv',
            sourceSize: 2000,
            sourceMtime: 1,
            files: [
                new StagedFile($season . '/.tmp/p1.mkv', $season . '/Show S01E01.mkv', StagedFileRole::Part, OutputKind::AddIndependent, 0.0, 1351.0),
                new StagedFile($season . '/.tmp/p2.mkv', $season . '/Show S01E02.mkv', StagedFileRole::Part, OutputKind::AddIndependent, 1351.0, 1349.0),
                new StagedFile($season . '/Show S01E01-E02.mkv', $root . '/trash/Show S01E01-E02.mkv', StagedFileRole::Archive, OutputKind::Trash),
            ],
            bytes: 1990,
            stagedAt: '2026-09-24 10:00:00',
        )]);

        $tip = 'Play the original from the trash, Show S01E01-E02.mkv';
        self::assertMatchesRegularExpression('~data-action="preview\.open-staged" data-staged-id="7" data-index="2"[^>]*data-tooltip="' . preg_quote($tip, '~') . '"~', $html);
        self::assertStringNotContainsString('data-action="preview.open" data-file-id="40"', $html, 'The library row of the original holds nothing to play.');
    }

    /** An output's name ends in a copy button that copies its whole path, and a temp path is never offered. */
    public function testAnOutputNameCopiesItsWholePath(): void
    {
        $season = $this->createTemporaryDirectory('staged-copy') . '/Season 01';
        mkdir($season . '/.tmp', 0777, true);
        file_put_contents($season . '/.tmp/one.mkv', 'one');
        $html = $this->render([new StagedOutput(
            id: 8,
            jobId: 12,
            taskKey: TaskKeys::of(ConvertToMkv::class),
            mediaFileId: 41,
            sourcePath: $season . '/Show S01E03.mp4',
            sourceSize: 2000,
            sourceMtime: 1,
            files: [new StagedFile($season . '/.tmp/one.mkv', $season . '/Show S01E03.mkv', StagedFileRole::Replacement)],
            bytes: 1990,
            stagedAt: '2026-09-24 10:00:00',
        )]);

        // The output waits in the hidden .tmp folder, so the copy button copies that path, and its
        // tooltip names the path Accept installs it at, where nothing is yet.
        $waiting = htmlspecialchars(PathNormalizer::forDisplay($season . '/.tmp/one.mkv'), ENT_QUOTES);
        $final = htmlspecialchars(PathNormalizer::forDisplay($season . '/Show S01E03.mkv'), ENT_QUOTES);
        self::assertMatchesRegularExpression(
            '~<span class="copy-slot"><span class="sf-out-name" title="Show S01E03\.mkv" data-title-value><bdi>Show S01E03\.mkv</bdi></span><button type="button" class="copy-slot__button" data-action="clipboard\.copy"\s+'
            . 'data-copy-text="' . preg_quote($waiting, '~') . '" data-tooltip="Copy the full path where the file waits now\. Accept installs it at ' . preg_quote($final, '~') . '\." aria-label="Copy the full path where Show S01E03\.mkv waits now">~',
            $html,
        );
    }

    /** An output that is gone from where it waited has only the path Accept would install it at. */
    public function testAMissingOutputCopiesThePathAcceptInstallsItAt(): void
    {
        $season = $this->createTemporaryDirectory('staged-copy-missing') . '/Season 01';
        $html = $this->render([new StagedOutput(
            8,
            12,
            TaskKeys::of(ConvertToMkv::class),
            41,
            $season . '/Show S01E03.mp4',
            2000,
            1,
            [new StagedFile($season . '/.tmp/gone.mkv', $season . '/Show S01E03.mkv', StagedFileRole::Replacement)],
            1990,
            '2026-09-24 10:00:00',
        )]);

        $final = htmlspecialchars(PathNormalizer::forDisplay($season . '/Show S01E03.mkv'), ENT_QUOTES);
        self::assertStringContainsString('data-copy-text="' . $final . '" data-tooltip="Copy the full path" aria-label="Copy the full path of Show S01E03.mkv"', $html);
        self::assertStringNotContainsString('.tmp', $html);
    }

    /**
     * A subtitle file that a picture subtitle track was read into waits as one output of its own,
     * and opens itself in the Edit step, so its button sits in its own row and is named for the
     * panel it opens, while a task that runs again from the original keeps its button in the
     * header of Outputs.
     */
    public function testAPictureSubtitleSrtOpensInEditCuesFromItsOwnRow(): void
    {
        $season = $this->createTemporaryDirectory('staged-edit-cues') . '/Season 01';
        mkdir($season . '/.tmp', 0777, true);
        file_put_contents($season . '/.tmp/Show S01E03.1a2b3c4d.srt', "1\n00:00:01,000 --> 00:00:02,000\nHi\n");
        file_put_contents($season . '/.tmp/Show S01E03.9f8e7d6c.srt', "1\n00:00:01,000 --> 00:00:02,000\nHola\n");
        $html = $this->render([new StagedOutput(8, 12, TaskKeys::of(AddSrtFilesFromImageBasedSubtitles::class), 41, $season . '/Show S01E03.mkv', 2000, 1, [
            new StagedFile($season . '/.tmp/Show S01E03.1a2b3c4d.srt', $season . '/Show S01E03.en.srt', StagedFileRole::Beside, OutputKind::AddIndependent),
            new StagedFile($season . '/.tmp/Show S01E03.9f8e7d6c.srt', $season . '/Show S01E03.es.srt', StagedFileRole::Beside, OutputKind::AddIndependent),
        ], 40, '2026-09-24 10:00:00')], registry: new TaskRegistry());

        self::assertStringNotContainsString('Open in Edit Subtitles', $html);
        self::assertSame(2, substr_count($html, '> Edit Cues</button>'));
        self::assertMatchesRegularExpression(
            '~<span class="sf-out-play">\s*<button type="button" class="btn btn--sm" data-action="staged\.adjust" data-id="8" data-kind="open-editor" data-editor="edit-subtitles" data-file="1"\s+'
            . 'data-tooltip="Edit the cues of Show S01E03\.es\.srt in Edit Subtitles" aria-label="Edit the cues of Show S01E03\.es\.srt in Edit Subtitles">~',
            $html,
        );
        // Check Spelling stands beside it, and opens the same file on the Spelling step.
        self::assertSame(2, substr_count($html, '> Check Spelling</button>'));
        self::assertMatchesRegularExpression(
            '~Edit Cues</button>\s*<button type="button" class="btn btn--sm" data-action="staged\.adjust" data-id="8" data-kind="open-editor" data-editor="edit-subtitles" data-step="spelling" data-file="1"\s+'
            . 'data-tooltip="Read the text of Show S01E03\.es\.srt under the images it was read from"~',
            $html,
        );
    }

    /**
     * A task that gives every file the same reason for a look, as the image-based subtitle tasks
     * say Tesseract can misread a cue, shows it as the tooltip of Needs a look rather than a line
     * under every row. The row says only what is missing, one line per track with cues left out,
     * and the Outputs table counts each subtitle's cues and carries the same note.
     */
    public function testAnImageBasedRowSaysOnlyWhatIsMissingAndItsOutputsCountTheCues(): void
    {
        $season = $this->createTemporaryDirectory('staged-ocr-row') . '/Season 01';
        mkdir($season . '/.tmp', 0777, true);
        file_put_contents($season . '/.tmp/Show S01E03.1a2b3c4d.srt', "1\n00:00:01,000 --> 00:00:02,000\nHi\n");
        file_put_contents($season . '/.tmp/Show S01E03.9f8e7d6c.srt', "1\n00:00:01,000 --> 00:00:02,000\nHola\n");
        $report = FileReport::summary('Read 2 image-based subtitle tracks as text')
            ->withDetail(FileReportDetail::text('Track 4 [ES]: 1 cue left out, Tesseract read no text in it.'))
            ->withOutputCues([new OutputCues('Show S01E03.en.srt', 1157), new OutputCues('Show S01E03.es.srt', 980, '1 cue left out, Tesseract read no text in it.')]);
        $html = $this->render([new StagedOutput(8, 12, TaskKeys::of(AddSrtFilesFromImageBasedSubtitles::class), 41, $season . '/Show S01E03.mkv', 2000, 1, [
            new StagedFile($season . '/.tmp/Show S01E03.1a2b3c4d.srt', $season . '/Show S01E03.en.srt', StagedFileRole::Beside, OutputKind::AddIndependent),
            new StagedFile($season . '/.tmp/Show S01E03.9f8e7d6c.srt', $season . '/Show S01E03.es.srt', StagedFileRole::Beside, OutputKind::AddIndependent),
        ], 40, '2026-09-24 10:00:00', $report, AddSrtFilesFromImageBasedSubtitles::WAITS)], registry: new TaskRegistry());

        self::assertStringNotContainsString('sf-warnline', $html, 'a reason the same for every row is no line under the row');
        self::assertStringContainsString('data-tooltip="Tesseract can misread a cue of an image-based subtitle, so the SRT file waits for you to check it in Edit Subtitles."', $html);
        self::assertStringContainsString('data-needs-look', $html);
        self::assertStringContainsString('<span>Track 4 [ES]: 1 cue left out, Tesseract read no text in it.</span>', $html);
        $outputs = $this->panel($html, 'outputs');
        self::assertMatchesRegularExpression('~<span>File</span><span>Cues</span>~', $outputs);
        self::assertMatchesRegularExpression('~Show S01E03\.en\.srt.*?</span>\s*<span>1,157</span>~s', $outputs);
        self::assertStringContainsString('Show S01E03.es.srt</bdi>: 1 cue left out, Tesseract read no text in it.', $outputs);
    }

    public function testARowThatOnlyAddsFilesReadsAsAddedWithNoShareOrBar(): void
    {
        $season = $this->createTemporaryDirectory('staged-added') . '/Season 01';
        mkdir($season . '/.tmp', 0777, true);
        file_put_contents($season . '/.tmp/Show S01E04.1a2b3c4d.srt', "1\n00:00:01,000 --> 00:00:02,000\nHi\n");
        $html = $this->render([new StagedOutput(8, 12, TaskKeys::of(AddSrtFilesFromImageBasedSubtitles::class), 41, $season . '/Show S01E04.mkv', 3_580_000_000, 1, [
            new StagedFile($season . '/.tmp/Show S01E04.1a2b3c4d.srt', $season . '/Show S01E04.en.srt', StagedFileRole::Beside, OutputKind::AddIndependent),
        ], 71_014, '2026-09-24 10:00:00')], registry: new TaskRegistry());

        self::assertMatchesRegularExpression(
            '~<div role="cell" class="sf-size sf-size--added" data-tooltip="Accept adds this new file beside its original, which stays where it is\.">\s*'
            . '<span class="sf-size-line"><b>\+69\.35 KB</b></span>\s*<span class="sf-size-diff">Added</span>\s*</div>~',
            $html,
        );
        self::assertStringNotContainsString('sf-size-bar', $html, 'a row with no original has no bar against one');
        self::assertStringNotContainsString('3.58 GB', $html);
        self::assertStringContainsString('data-tooltip="Install the new file beside its original"', $html);
        self::assertStringContainsString('When a task adds a new file, such as an SRT file for a video,', $html);
    }

    /**
     * The totals at the top count the rows that replace a file in Originals, Outputs, and Change,
     * and the files rows add beside their originals in Added, each shown only when a row has it.
     */
    public function testTheTotalsShowAddedFilesApartFromTheFilesThatReplace(): void
    {
        $season = $this->createTemporaryDirectory('staged-totals') . '/Season 01';
        mkdir($season . '/.tmp', 0777, true);
        $added = new StagedOutput(8, 12, TaskKeys::of(AddSrtFilesFromImageBasedSubtitles::class), 41, $season . '/Show S01E04.mkv', 3_580_000_000, 1, [
            new StagedFile($season . '/.tmp/Show S01E04.1a2b3c4d.srt', $season . '/Show S01E04.en.srt', StagedFileRole::Beside, OutputKind::AddIndependent),
        ], 4983, '2026-09-24 10:00:00');
        $replaced = new StagedOutput(9, 12, TaskKeys::of(CleanSubtitleFiles::class), 42, $season . '/Show S01E05.en.srt', 40, 1, [
            new StagedFile($season . '/.tmp/Show S01E05.en.1a2b3c4d.srt', $season . '/Show S01E05.en.srt', StagedFileRole::InPlace),
        ], 1661, '2026-09-24 10:00:00');
        $stat = static fn(string $html, string $name): bool => preg_match('~<dt>' . $name . '</dt>~', $html) === 1;

        $onlyAdded = $this->render([$added], registry: new TaskRegistry());
        self::assertSame([false, false, false, true], [$stat($onlyAdded, 'Originals'), $stat($onlyAdded, 'Outputs'), $stat($onlyAdded, 'Change'), $stat($onlyAdded, 'Added')]);
        self::assertStringContainsString('<dt>Added</dt><dd>+4.87 KB</dd>', $onlyAdded);

        $onlyReplaced = $this->render([$replaced], registry: new TaskRegistry());
        self::assertSame([true, true, true, false], [$stat($onlyReplaced, 'Originals'), $stat($onlyReplaced, 'Outputs'), $stat($onlyReplaced, 'Change'), $stat($onlyReplaced, 'Added')]);

        $both = $this->render([$added, $replaced], registry: new TaskRegistry());
        self::assertStringContainsString('<dt>Originals</dt><dd>40 B</dd>', $both);
        self::assertStringContainsString('<dt>Outputs</dt><dd>1.62 KB</dd>', $both);
        self::assertStringContainsString('<dt>Added</dt><dd>+4.87 KB</dd>', $both);
    }

    public function testACleanedSubtitleKeepsOpenInEditSubtitlesInTheHeaderOfOutputs(): void
    {
        $folder = $this->createTemporaryDirectory('staged-clean');
        mkdir($folder . '/.tmp', 0777, true);
        file_put_contents($folder . '/.tmp/a.1a2b3c4d.srt', 'x');
        $html = $this->render([new StagedOutput(
            8,
            12,
            TaskKeys::of(CleanSubtitleFiles::class),
            41,
            $folder . '/a.en.srt',
            2000,
            1,
            [new StagedFile($folder . '/.tmp/a.1a2b3c4d.srt', $folder . '/a.en.srt', StagedFileRole::InPlace)],
            1990,
            '2026-09-24 10:00:00',
        )], registry: new TaskRegistry());

        self::assertMatchesRegularExpression('~<h4 class="sf-fold-head">.*Open in Edit Subtitles.*</h4>~s', $html);
        self::assertStringNotContainsString('Edit Cues', $html);
    }

    public function testARowThatNeedsALookShowsItsReasonAndThePillFiltersIt(): void
    {
        $html = $this->render([new StagedOutput(
            id: 8,
            jobId: 12,
            taskKey: TaskKeys::of(SplitMultiEpisodeFile::class),
            mediaFileId: 40,
            sourcePath: '/tv/Show S01E01-E02.mkv',
            sourceSize: 2000,
            sourceMtime: 1,
            files: [],
            bytes: 1990,
            stagedAt: '2026-09-24 10:00:00',
            reviewReason: 'No black screen near 22:31, so the cut is at the chapter mark at 22:40. Play from the cut to check where episode 2 starts.',
        )]);

        self::assertMatchesRegularExpression('~data-task="@needs-look"[^>]*>\s*<i[^>]*></i> Needs a look <b class="chip__count">1</b>~', $html);
        self::assertStringContainsString('data-needs-look', $html);
        self::assertMatchesRegularExpression('~<span role="cell" class="sf-file">(?:(?!<div role="cell").)*<span class="sf-warnline"><i[^>]*></i> <span>No black screen near 22:31, so the cut is at the chapter mark at 22:40.~s', $html);
        self::assertStringNotContainsString('No black screen', $this->panel($html, 'outputs'), 'the row above the panel gives the reason, so the panel does not say it again');
    }

    /**
     * The sentence the task monitor shows below a split, such as why its cut is where it is, shows
     * on the Staged Files row too, beside the file name rather than in a closed panel, so a person
     * can tell which split to check before opening anything.
     */
    public function testARowShowsTheReportsSentenceBesideItsName(): void
    {
        $note = 'No black screen or chapter mark near 22:30, so the cut is at the exact half.';
        $html = $this->render([new StagedOutput(
            id: 8,
            jobId: 12,
            taskKey: TaskKeys::of(SplitMultiEpisodeFile::class),
            mediaFileId: 40,
            sourcePath: '/tv/Show S01E01-E02.mkv',
            sourceSize: 2000,
            sourceMtime: 1,
            files: [],
            bytes: 1990,
            stagedAt: '2026-09-24 10:00:00',
            report: FileReport::summary('Split into 2 parts, waiting in Staged Files')->withDetail(FileReportDetail::text($note)),
        )]);

        self::assertMatchesRegularExpression('~<span role="cell" class="sf-file">(?:(?!</span>\s*<div role="cell").)*<span class="sf-noteline"><i[^>]*></i> <span>' . preg_quote($note, '~') . '</span></span>~s', $html);
        self::assertStringNotContainsString('data-needs-look', $html);
    }

    public function testNoRowNeedsALookSoThereIsNoPill(): void
    {
        $html = $this->render([new StagedOutput(
            id: 9,
            jobId: 12,
            taskKey: TaskKeys::of(ConvertToMkv::class),
            mediaFileId: 41,
            sourcePath: '/tv/Show S01E03.mp4',
            sourceSize: 2000,
            sourceMtime: 1,
            files: [],
            bytes: 1990,
            stagedAt: '2026-09-24 10:00:00',
        )]);

        self::assertStringNotContainsString('Needs a look', $html);
        self::assertStringNotContainsString('sf-warnline', $html);
    }

    /**
     * A row an Accept run covers renders as being accepted, and takes no second decision
     * after a refresh, while its preview panels stay open to it.
     */
    public function testARowBeingAcceptedTakesNoSecondDecision(): void
    {
        $row = static fn(int $id): StagedOutput => new StagedOutput(
            id: $id,
            jobId: 12,
            taskKey: TaskKeys::of(ConvertToMkv::class),
            mediaFileId: 40 + $id,
            sourcePath: '/tv/Show S01E0' . $id . '.mp4',
            sourceSize: 2000,
            sourceMtime: 1,
            files: [],
            bytes: 1990,
            stagedAt: '2026-09-24 10:00:00',
        );

        $html = $this->render([$row(1), $row(2)], [1 => true]);

        self::assertMatchesRegularExpression('~<div class="sf-item(?: sf-item--lead)? is-accepting" data-staged-row data-id="1"~', $html);
        self::assertMatchesRegularExpression('~<div class="sf-item(?: sf-item--lead)?" data-staged-row data-id="2"~', $html);
        self::assertSame(1, preg_match_all('~data-action="staged\.accept"[^>]*\sdisabled>~', $html));
        self::assertSame(1, preg_match_all('~data-action="staged\.reject"[^>]*\sdisabled>~', $html));
        self::assertSame(1, preg_match_all('~data-action-change="staged\.select"[^>]*\sdisabled>~', $html));
        self::assertSame(0, preg_match_all('~data-action="staged\.toggle-panel"[^>]*\sdisabled[\s>]~', $html));
    }

    /**
     * Every Reject is red, whether its output goes to the trash or is deleted, so the page's lead
     * tells the two apart by the question Reject asks, not by a color.
     */
    public function testRejectIsRedWhetherTheOutputGoesToTheTrashOrIsDeleted(): void
    {
        $row = static fn(int $id, string $folder): StagedOutput => new StagedOutput(
            id: $id,
            jobId: 12,
            taskKey: TaskKeys::of(ConvertToMkv::class),
            mediaFileId: 40 + $id,
            sourcePath: $folder . '/Show S01E0' . $id . '.mp4',
            sourceSize: 2000,
            sourceMtime: 1,
            files: [new StagedFile($folder . '/.tmp/a' . $id . '.mkv', $folder . '/Show S01E0' . $id . '.mkv', StagedFileRole::Replacement)],
            bytes: 1990,
            stagedAt: '2026-09-24 10:00:00',
        );

        $html = $this->render([$row(1, '/tv'), $row(2, '/gone')]);

        self::assertMatchesRegularExpression('~<div class="sf-item(?: sf-item--lead)?" data-staged-row data-id="1"[^>]* data-trashed[\s>]~', $html);
        self::assertDoesNotMatchRegularExpression('~data-id="2"[^>]* data-trashed[\s>]~', $html);
        self::assertMatchesRegularExpression('~class="btn btn--sm btn--icon btn--danger sf-reject"[^>]*aria-label="Reject Show S01E01\.mp4"~', $html);
        self::assertMatchesRegularExpression('~class="btn btn--sm btn--icon btn--danger sf-reject"[^>]*aria-label="Reject Show S01E02\.mp4"~', $html);
        self::assertStringNotContainsString('a red', $html);
        self::assertStringContainsString('or deletes the output when no trash folder is set or the trash folder cannot be used, and its question says which before anything happens.', $html);
    }

    /**
     * The server renders the filter it applied, so the next fetch carries it: the hidden
     * inputs, the pressed pill, the run label and the search value, and a pager that fetches
     * a page with the same filter.
     */
    public function testTheAppliedFilterAndThePagerRender(): void
    {
        $rows = array_map(static fn(int $id): StagedOutput => new StagedOutput(
            id: $id,
            jobId: 12,
            taskKey: $id === 3 ? TaskKeys::of(ConvertToMkv::class) : TaskKeys::of(ConvertToMp4::class),
            mediaFileId: 40 + $id,
            sourcePath: '/tv/Show/Show S01E0' . $id . '.mkv',
            sourceSize: 2000,
            sourceMtime: 1,
            files: [],
            bytes: 1990,
            stagedAt: '2026-09-24 10:00:00',
        ), [1, 2, 3]);

        $html = $this->render($rows, [], new StagedFilesQuery(task: TaskKeys::of(ConvertToMp4::class), job: 12, search: 'show', page: 1, pageSize: 25));

        self::assertStringContainsString('<input type="hidden" name="task" value="' . TaskKeys::of(ConvertToMp4::class) . '" data-staged-param>', $html);
        self::assertStringContainsString('<input type="hidden" name="job" value="12" data-staged-param>', $html);
        self::assertStringContainsString('<input type="hidden" name="page" value="1" data-staged-param>', $html);
        self::assertMatchesRegularExpression('~class="chip is-on" aria-pressed="true" data-action="staged\.filter-task" data-task="' . TaskKeys::of(ConvertToMp4::class) . '"~', $html);
        self::assertStringContainsString('<span data-runs-label>' . TaskKeys::of(ConvertToMp4::class) . ' (Task #12)</span>', $html);
        self::assertMatchesRegularExpression('~name="q" value="show"[^>]*data-staged-param hx-preserve~', $html);
        self::assertSame(2, substr_count($html, 'data-staged-row'));
        self::assertStringContainsString('1–2 of 2 files', $html);
        self::assertStringContainsString('id="staged-files-pagination"', $html);
    }

    /**
     * A run that stages a file refreshes the page while the person works on it, so the page is a
     * live region that is patched in place, and each row carries an id that pairs it with its new
     * markup. A row a run stages arrives as a new row, and the rows already shown keep their open
     * panels rather than being drawn again under another row's content.
     */
    public function testALiveRefreshPatchesTheRowsInPlaceAndPairsEachRowByItsId(): void
    {
        $rows = array_map(static fn(int $id): StagedOutput => new StagedOutput(
            id: $id,
            jobId: 12,
            taskKey: TaskKeys::of(ConvertToMp4::class),
            mediaFileId: 40 + $id,
            sourcePath: '/tv/Show/Show S01E0' . $id . '.mkv',
            sourceSize: 2000,
            sourceMtime: 1,
            files: [],
            bytes: 1990,
            stagedAt: '2026-09-24 10:00:00',
        ), [7, 9]);

        $html = $this->render($rows, view: 'pages/staged/index.php');

        self::assertMatchesRegularExpression('~<div class="sf-page" id="staged-files" data-staged-page[^>]*\sdata-live-morph>~', $html);
        self::assertMatchesRegularExpression('~data-staged-row data-id="7" id="staged-row-7"~', $html);
        self::assertMatchesRegularExpression('~data-staged-row data-id="9" id="staged-row-9"~', $html);
    }

    /**
     * A row reads from the file: the checkbox, the file with its task, its run, and its tags under
     * the name, the size, the date, and the actions, and the headings stand in that order.
     */
    public function testARowReadsFromTheFileWithItsTaskUnderTheName(): void
    {
        $html = $this->render([new StagedOutput(
            id: 9,
            jobId: 12,
            taskKey: TaskKeys::of(ConvertToMkv::class),
            mediaFileId: 41,
            sourcePath: '/tv/Show/Show S01E03.mp4',
            sourceSize: 2000,
            sourceMtime: 1,
            files: [new StagedFile('/tv/Show/.tmp/a.mkv', '/tv/Show/Show S01E03.mkv', StagedFileRole::Replacement)],
            bytes: 1000,
            stagedAt: '2026-09-24 10:00:00',
            reviewReason: 'Check it.',
        )]);

        $row = substr($html, (int) strpos($html, '<div class="sf-row" role="row">'));
        $row = substr($row, 0, (int) strpos($row, '<div class="sf-fold"'));
        preg_match_all('~role="cell" class="([^"]+)"~', $row, $cells);
        self::assertSame(['sf-check-cell', 'sf-file', 'sf-size sf-size--smaller', 'sf-date', 'sf-actions'], $cells[1]);
        self::assertMatchesRegularExpression('~class="sf-name"[^>]*>.*class="sf-meta".*class="sf-task-name">[^<]+</span>.*class="sf-run-link"[^>]*>Task #12</a>.*class="sf-tags".*Needs a look.*class="sf-warnline"~s', $row);
        self::assertStringContainsString('<span role="cell" class="sf-date">2026-09-24 10:00:00</span>', $row);

        $head = substr($html, (int) strpos($html, 'sf-list-head" role="row"'));
        $head = substr($head, 0, (int) strpos($head, '<div class="sf-item'));
        preg_match_all('~data-sort="([a-z]+)"~', $head, $sorts);
        self::assertSame(['file', 'percent', 'size', 'date'], $sorts[1], 'each heading stands over what it sorts');
        self::assertStringNotContainsString('Task and', $head);
        self::assertSame(5, substr_count($head, 'role="columnheader"'));
    }

    /** The bar and the percentage show where the size changed, and the two sizes and the difference always. */
    public function testTheBarAndThePercentageShowOnlyWhereTheSizeChanged(): void
    {
        $row = static fn(int $bytes): StagedOutput => new StagedOutput(
            id: 9,
            jobId: 12,
            taskKey: TaskKeys::of(ConvertToMkv::class),
            mediaFileId: 41,
            sourcePath: '/tv/Show/Show S01E03.mp4',
            sourceSize: 100_000_000,
            sourceMtime: 1,
            files: [new StagedFile('/tv/Show/.tmp/a.mkv', '/tv/Show/Show S01E03.mkv', StagedFileRole::Replacement)],
            bytes: $bytes,
            stagedAt: '2026-09-24 10:00:00',
        );

        $same = $this->render([$row(100_300_000)]);
        self::assertStringContainsString('<b>95.37 MB</b>', $same);
        self::assertStringContainsString('<b>95.65 MB</b>', $same);
        self::assertStringContainsString('class="sf-size-diff">+293 KB</span>', $same);
        self::assertStringNotContainsString('sf-size-percent', $same);
        self::assertStringNotContainsString('sf-size-bar', $same);

        $smaller = $this->render([$row(60_000_000)]);
        self::assertStringContainsString('class="sf-size-percent">60%</strong>', $smaller);
        self::assertStringContainsString('sf-size-bar', $smaller);
        self::assertStringNotContainsString('sf-size-over', $smaller);
        self::assertStringContainsString('sf-size-over', $this->render([$row(120_000_000)]));
    }

    /** A page whose only row is being installed by its run counts nothing as waiting and still lists the row. */
    public function testARowBeingInstalledIsListedWhenNothingElseWaits(): void
    {
        $html = $this->render([new StagedOutput(
            id: 9,
            jobId: 12,
            taskKey: TaskKeys::of(SplitMultiEpisodeFile::class),
            mediaFileId: 41,
            sourcePath: '/tv/Show/Show S01E03-E04.mkv',
            sourceSize: 2000,
            sourceMtime: 1,
            files: [],
            bytes: 1990,
            stagedAt: '2026-09-24 10:00:00',
            reviewReason: StagedOutputRepository::INSTALL_UNFINISHED,
        )], installing: [9 => true]);

        self::assertMatchesRegularExpression('~id="staged-group-installing"[^>]*><span role="cell" aria-colspan="5">Being installed now</span></div>\s*<div class="sf-item sf-item--lead is-accepting" data-staged-row data-id="9"~', $html);
        self::assertStringContainsString('No files are waiting for approval.', $html, 'The list of the rows that wait is empty, as All 0 says.');
        self::assertStringNotContainsString('staged-group-waiting', $html);
        self::assertStringNotContainsString('staged-files-pagination', $html, 'The pager counts the rows that wait, and there are none.');
        self::assertStringContainsString('Installing', $html);
        self::assertMatchesRegularExpression('~All <b class="chip__count">0</b>~', $html);
        self::assertStringNotContainsString('<dt>Waiting</dt>', $html);
        self::assertStringNotContainsString('sf-warnline', $html, 'the reason says the run stopped, which is not true while it installs');
    }

    /** The rows that wait follow the rows being installed under a heading of their own, and every number counts the rows under that heading. */
    public function testTheRowsThatWaitStandApartFromTheOneBeingInstalled(): void
    {
        $row = static fn(int $id, ?string $reason = null): StagedOutput => new StagedOutput(
            id: $id,
            jobId: 12,
            taskKey: TaskKeys::of(SplitMultiEpisodeFile::class),
            mediaFileId: 40 + $id,
            sourcePath: '/tv/Show/Show S01E0' . $id . '.mkv',
            sourceSize: 2000,
            sourceMtime: 1,
            files: [],
            bytes: 1990,
            stagedAt: '2026-09-24 10:00:0' . $id,
            reviewReason: $reason,
        );
        $rows = [$row(1), $row(2, StagedOutputRepository::INSTALL_UNFINISHED), $row(3)];

        $html = $this->render($rows, installing: [2 => true]);
        preg_match_all('~<div class="sf-group(?: sf-group--lead)?" id="([a-z-]+)"|data-staged-row data-id="(\d+)"~', $html, $found, PREG_SET_ORDER);
        self::assertSame(
            ['staged-group-installing', '2', 'staged-group-waiting', '3', '1'],
            array_map(static fn(array $match): string => $match[2] ?? $match[1] ?? '', $found),
        );
        self::assertMatchesRegularExpression('~All <b class="chip__count">2</b>~', $html);
        self::assertStringContainsString('of 2 files', $html);

        $searched = $this->render($rows, query: new StagedFilesQuery(search: 's01e02'), installing: [2 => true]);
        self::assertStringContainsString('No other staged file matches this filter.', $searched);
        self::assertStringNotContainsString('sf-group', $this->render($rows), 'With nothing being installed the list needs no headings.');
    }

    /**
     * The first row under the header and under each heading is drawn without the divider above
     * it by a class the server puts on it, never by a sibling combinator, because Chrome restyles
     * every later row of the list when a row comes or goes before them under such a rule, which
     * took 96 ms of 500 rows for each row a fast run added.
     */
    public function testTheFirstRowUnderEachHeadingIsMarkedByTheServerAndNoRuleReadsARowsNeighbor(): void
    {
        $row = static fn(int $id): StagedOutput => new StagedOutput(
            id: $id,
            jobId: 12,
            taskKey: TaskKeys::of(SplitMultiEpisodeFile::class),
            mediaFileId: 40 + $id,
            sourcePath: '/tv/Show/Show S01E0' . $id . '.mkv',
            sourceSize: 2000,
            sourceMtime: 1,
            files: [],
            bytes: 1990,
            stagedAt: '2026-09-24 10:00:0' . $id,
        );
        $rows = [$row(1), $row(2), $row(3)];
        $leads = static function (string $html): array {
            preg_match_all('~<div class="(sf-item|sf-group)( sf-(?:item|group)--lead)?[^"]*"[^>]*(?:id="staged-(?:row|group)-([a-z0-9-]+)")~', $html, $found, PREG_SET_ORDER);

            return array_map(static fn(array $match): string => $match[3] . (($match[2] ?? '') !== '' ? ' lead' : ''), $found);
        };

        self::assertSame(['3 lead', '2', '1'], $leads($this->render($rows)));
        self::assertSame(['installing lead', '2 lead', 'waiting', '3 lead', '1'], $leads($this->render($rows, installing: [2 => true])));

        $css = (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/css/app/staged-files.css');
        $selectors = preg_replace('~/\*.*?\*/|\{[^{}]*\}~s', '', $css) ?? '';
        self::assertDoesNotMatchRegularExpression('~[+\~]\s*\.sf-(?:item|group)\b~', $selectors, 'No rule chooses a row or a heading by the element before it.');
        self::assertMatchesRegularExpression('~\.sf-item--lead,\s*\.sf-group--lead \{[^}]*border-top: 0;~', $css);
    }

    /** The folder is the file name's tooltip rather than a line of its own. */
    public function testTheFileNameCarriesItsPathAsATooltip(): void
    {
        $html = $this->render([new StagedOutput(
            id: 9,
            jobId: 12,
            taskKey: TaskKeys::of(ConvertToMkv::class),
            mediaFileId: 41,
            sourcePath: '/tv/Show/Show S01E03.mp4',
            sourceSize: 2000,
            sourceMtime: 1,
            files: [],
            bytes: 1990,
            stagedAt: '2026-09-24 10:00:00',
        )]);

        self::assertStringContainsString('<span class="sf-name" data-tooltip="' . htmlspecialchars(PathNormalizer::forDisplay('/tv/Show/Show S01E03.mp4'), ENT_QUOTES) . '"><bdi>Show S01E03.mp4</bdi></span>', $html);
        self::assertStringNotContainsString('sf-path', $html);
    }

    /**
     * The sort rides in hidden inputs like the filter, each header button asks for its next
     * direction, and only a sort away from the default draws an arrow.
     */
    public function testTheHeadersSortAndShowAnArrowOnlyAwayFromTheDefault(): void
    {
        $row = new StagedOutput(
            id: 9,
            jobId: 12,
            taskKey: TaskKeys::of(ConvertToMkv::class),
            mediaFileId: 41,
            sourcePath: '/tv/Show S01E03.mp4',
            sourceSize: 2000,
            sourceMtime: 1,
            files: [],
            bytes: 1990,
            stagedAt: '2026-09-24 10:00:00',
        );

        $default = $this->render([$row]);
        self::assertStringContainsString('<input type="hidden" name="sort" value="date" data-staged-param>', $default);
        self::assertStringContainsString('<input type="hidden" name="dir" value="desc" data-staged-param>', $default);
        self::assertStringContainsString('data-action="staged.sort" data-sort="date" data-dir="asc"', $default);
        self::assertStringContainsString('data-action="staged.sort" data-sort="size" data-dir="desc"', $default);
        self::assertStringNotContainsString('is-sorted-', $default);
        self::assertStringContainsString('aria-sort="descending"', $default);

        $byFile = $this->render([$row], [], new StagedFilesQuery(sort: 'file'));
        self::assertStringContainsString('class="sf-sort is-sorted-asc" data-action="staged.sort" data-sort="file" data-dir="desc"', $byFile);
        self::assertSame(1, substr_count($byFile, 'is-sorted-'));
    }

    public function testTheBulkBarIsTheSharedOne(): void
    {
        $html = $this->render([new StagedOutput(
            id: 9,
            jobId: 12,
            taskKey: TaskKeys::of(ConvertToMkv::class),
            mediaFileId: 41,
            sourcePath: '/tv/Show S01E03.mp4',
            sourceSize: 2000,
            sourceMtime: 1,
            files: [],
            bytes: 1990,
            stagedAt: '2026-09-24 10:00:00',
        )]);

        self::assertStringContainsString('<div class="bulk-bar" data-staged-bulk hidden>', $html);
    }

    public function testAFilterThatMatchesNothingSaysSo(): void
    {
        $html = $this->render([new StagedOutput(
            id: 9,
            jobId: 12,
            taskKey: TaskKeys::of(ConvertToMkv::class),
            mediaFileId: 41,
            sourcePath: '/tv/Show S01E03.mp4',
            sourceSize: 2000,
            sourceMtime: 1,
            files: [],
            bytes: 1990,
            stagedAt: '2026-09-24 10:00:00',
        )], [], new StagedFilesQuery(search: 'nothing'));

        self::assertStringContainsString('No staged file matches this filter.', $html);
        self::assertStringNotContainsString('data-staged-row', $html);
        self::assertStringNotContainsString('staged-files-pagination', $html);
    }

    /**
     * @param list<StagedOutput> $rows
     * @param array<int, true> $beingAccepted
     * @param array<int, true> $installing
     */
    private function render(array $rows, array $beingAccepted = [], StagedFilesQuery $query = new StagedFilesQuery(), string $view = 'partials/staged-files-content.php', ?TaskRegistry $registry = null, array $installing = []): string
    {
        if ($registry === null) {
            $registry = self::createStub(TaskRegistry::class);
            $registry->method('get')->willReturn(null);
        }
        $trash = self::createStub(TrashPathProvider::class);
        $folders = [$this->createTemporaryDirectory('staged-trash-a'), $this->createTemporaryDirectory('staged-trash-b')];
        $trash->method('decidingFolder')->willReturnCallback(static fn(string $path): string => $folders[str_starts_with($path, '/gone/') ? 0 : 1]);
        $trash->method('unavailableReason')->willReturnCallback(static fn(string $path): string => str_starts_with($path, '/gone/') ? 'The folder /gone is not reachable.' : '');
        $table = self::tableHolding($rows);
        $summary = $table->waitingSummary($installing)->getValue();
        $page = $table->waitingPage($query->filter(), $query->sort->order(), $query->descending, $query->page, $query->pageSize, $installing)->getValue();
        self::assertInstanceOf(WaitingRowsSummary::class, $summary);
        self::assertIsArray($page);
        /** @var array{total: int, page: int, rows: list<StagedOutput>, installing: list<StagedOutput>} $page */
        $staged = (new StagedFilesPresenter($registry, new ByteFormatter(), \Tests\Support\Files\ProbeGuardFactory::probesEverything(), $trash))->present($summary, $page, [], $beingAccepted, $query, $installing);

        return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render($view, ['staged' => $staged]);
    }

    /**
     * The totals above the list, Waiting, Originals, Outputs, and Change, each stay on one line,
     * and the sentence beside them gives way, because a total that wraps reads as two values. A
     * whole total goes to a second line only when the sentence has no more room to give.
     */
    public function testNoTotalBreaksInTwo(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/css/app/staged-files.css');

        self::assertMatchesRegularExpression('~
\.sf-head > div \{[^}]*flex: 1 1 0;~s', $css, 'The sentence gives way to the totals.');
        self::assertMatchesRegularExpression('~
\.sf-stat \{[^}]*white-space: nowrap;~s', $css, 'A total and its label stay on one line.');
    }

    /**
     * Every cell of a row starts on the first line, whatever the row's height and however narrow
     * the window is. Each text of that line is as tall as `--sf-first-line`, the checkbox stands in
     * a box of that height, and the buttons, which are taller, start above it by half of what they
     * are taller. Below 960 px the sizes, the date, and the buttons stand on a second line, which
     * is as tall as the buttons, so there they need no lift.
     */
    public function testEveryCellOfARowStartsOnItsFirstLineAtEachWidth(): void
    {
        [$wide, $narrow] = self::stylesAtBothWidths();
        foreach ([
            ['.sf-row', 'align-items: start'], ['.sf-row', '--sf-first-line: 1.25rem'],
            ['.sf-check-cell', 'height: var(--sf-first-line)'], ['.sf-check-cell', 'align-items: center'],
            ['.sf-name', 'line-height: var(--sf-first-line)'], ['.sf-size-line', 'line-height: var(--sf-first-line)'],
            ['.sf-date', 'line-height: var(--sf-first-line)'],
            ['.sf-actions', 'margin-top: calc((var(--sf-first-line) - var(--ctl-height-sm)) / 2)'],
        ] as [$selector, $declaration]) {
            self::assertStringContainsString($declaration . ';', self::styleRule($wide, $selector), $selector);
        }
        foreach ([
            ['.sf-row', '"check file file file"'], ['.sf-row', '".     size date actions"'],
            ['.sf-check-cell', 'grid-area: check;'], ['.sf-file', 'grid-area: file;'], ['.sf-size', 'grid-area: size;'],
            ['.sf-size', 'align-self: center;'], ['.sf-date', 'grid-area: date;'], ['.sf-date', 'align-self: center;'],
            ['.sf-actions', 'grid-area: actions;'], ['.sf-actions', 'margin-top: 0;'],
        ] as [$selector, $declaration]) {
            self::assertStringContainsString($declaration, self::styleRule($narrow, $selector), $selector . ' below 960 px');
        }
    }

    /**
     * A long text stays inside its column and can be read whole: a reason and a note, and a task's
     * name with no space in it, break where the line ends, the tags wrap, the file's column gives
     * way before the others, and a chip is never wider than the page.
     */
    public function testALongTextStaysInsideItsColumn(): void
    {
        [$wide] = self::stylesAtBothWidths();
        foreach ([
            [".sf-noteline > span,\n.sf-warnline > span", 'min-width: 0;'], [".sf-noteline > span,\n.sf-warnline > span", 'overflow-wrap: anywhere;'],
            ['.sf-task-name', 'min-width: 0;'], ['.sf-task-name', 'overflow-wrap: anywhere;'],
            ['.sf-meta', 'flex-wrap: wrap;'], ['.sf-tags', 'flex-wrap: wrap;'], ['.sf-filters > .chip', 'max-width: 100%;'],
            ['.sf-pill-name', 'text-overflow: ellipsis;'], ['.sf-totals', 'flex-wrap: wrap;'],
            ['.sf-list', 'grid-template-columns: calc(var(--space-10) + 28px) minmax(0, 1fr) minmax(170px, max-content) minmax(100px, max-content) auto;'],
        ] as [$selector, $declaration]) {
            self::assertStringContainsString($declaration, self::styleRule($wide, $selector), $selector);
        }
        $name = str_repeat('EncodeEveryFilm', 8);
        $registry = self::createStub(TaskRegistry::class);
        $registry->method('get')->willReturn(null);
        $html = $this->render([new StagedOutput(1, 12, $name, 41, '/tv/a.mkv', 2000, 1, [], 1000, '2026-12-20 10:00:00')], registry: $registry);
        self::assertMatchesRegularExpression('~<button [^>]*data-task="' . $name . '"[^>]*title[^>]*' . $name . '[^>]*>~', $html, 'The title of a chip gives the name its end is cut from.');
    }

    /** The size heading holds two sorts under one `aria-sort`, so the button that is applied says so. */
    public function testAScreenReaderHearsWhichSortOfTheSizeHeadingIsAppliedAndWhichFileAcceptInstalls(): void
    {
        $rows = [new StagedOutput(1, 12, 'remux', 41, '/tv/a.mkv', 2000, 1, [], 1000, '2026-12-20 10:00:00')];
        foreach (['size' => ['Size, sorted', '%, sorted'], 'percent' => ['%, sorted', 'Size, sorted']] as $sort => [$said, $silent]) {
            $html = $this->render($rows, [], new StagedFilesQuery(sort: $sort));
            self::assertStringContainsString('aria-label="' . $said . '"', $html);
            self::assertStringNotContainsString('aria-label="' . $silent . '"', $html);
        }
        $html = $this->render($rows);
        self::assertStringNotContainsString(', sorted"', $html, 'The heading of the date alone says its own order.');
        self::assertStringContainsString('data-row-action="accept" aria-label="Accept a.mkv"', $html);
    }

    /** @return array{string, string} The page's styles at every width, and those below 960 px alone. */
    private static function stylesAtBothWidths(): array
    {
        $css = str_replace("\r\n", "\n", (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/css/app/staged-files.css'));
        self::assertSame(1, preg_match('~\n@media \(width < 960px\) \{\n(.*?)\n\}\n~s', $css, $narrow), 'The stacked layout starts below 960 px.');

        return [(string) strstr($css, "\n@media", true), (string) preg_replace('~^ {4}~m', '', "\n" . ($narrow[1] ?? ''))];
    }

    /** The declarations of the rule whose selector list is exactly `$selector`. */
    private static function styleRule(string $css, string $selector): string
    {
        $found = preg_match('~(?:^|\n)' . preg_quote($selector, '~') . ' \{\n(.*?)\n\}~s', $css, $rule);
        self::assertSame(1, $found, $selector . ' has a rule.');

        return $rule[1] ?? '';
    }
}
