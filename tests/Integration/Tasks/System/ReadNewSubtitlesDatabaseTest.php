<?php

declare(strict_types=1);

namespace Tests\Integration\Tasks\System;

use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleAlertKind;
use App\MediaProcessing\Subtitles\Checks\SubtitleContentHash;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparison;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparisonService;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckSetting;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Jobs\ActiveLibraryScans;
use App\Tasks\System\ReadNewSubtitlesSystemTask;
use App\Web\Controllers\NewSubtitlesController;
use App\Web\Http\Request;
use Tests\Support\Subtitles\DialogueInLanguages;
use Tests\Support\Subtitles\FixedSubtitleComparisons;
use Tests\Support\SystemTaskLines;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Web\ControllerDatabaseTest;

/**
 * Read New Subtitles over a migrated library: it reads every row whose alerts are not known, so
 * the page draws each row's alerts with no read of its own after it, it reads a row again only
 * when the row is listed again, and it reads nothing while a library scan runs.
 *
 * The episode has two subtitle files beside its video, an English one and one whose text is
 * Spanish while its name says English, and both wait on the page.
 */
final class ReadNewSubtitlesDatabaseTest extends ControllerDatabaseTest
{
    private const int ENGLISH = 1;
    private const int MISLABELED = 2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db->exec('UPDATE mediainfo_general_tracks SET duration = 1500 WHERE media_file_id = 1');
        $texts = [
            self::ENGLISH => [4, 'episode.en.srt', DialogueInLanguages::srt(DialogueInLanguages::ENGLISH)],
            self::MISLABELED => [5, 'episode.forced.en.srt', DialogueInLanguages::srt(DialogueInLanguages::SPANISH)],
        ];
        foreach ($texts as $id => [$file, $name, $text]) {
            $this->seedFile($file, 1, $this->libraryPath . '/Example/' . $name);
            file_put_contents($this->libraryPath . '/Example/' . $name, $text);
            $this->insert('media_new_subtitles', [
                'id' => $id, 'media_item_id' => 10, 'media_file_id' => $file, 'subtitle_hash' => SubtitleContentHash::ofBytes($text),
                'source_kind' => 'scan', 'reason_kind' => 'new', 'listed_at' => '2026-12-07 10:00:00', 'language' => 'EN',
            ]);
        }
        $this->db->exec('UPDATE media_files SET library_id = 1');
        // No check against the audio is asked for by itself, because these rows are about what
        // the read of the text finds, so each row the audio has not checked is Audio Not Checked.
        $this->config->setDatabaseSettings(['new_subtitles.languages' => 'en', SpeechCheckSetting::KEY => SpeechCheckSetting::WhenAsked->value]);
        $this->replaceService(SubtitleComparisonService::class, new FixedSubtitleComparisons(SubtitleComparison::noReference(time())));
    }

    /**
     * Before the run, the page draws both rows as not read yet and asks for them after it draws.
     * After it, the page draws the English row's Audio not checked, because When Asked has checked
     * nothing against the audio, and the Spanish row's language alert with nothing left to ask
     * for, so no request follows the drawing.
     */
    public function testThePageDrawsEachRowsAlertsWithNoReadAfterItOnceTheJobHasRun(): void
    {
        $before = $this->page();
        self::assertSame(2, substr_count($before, ' data-unread'), 'Both rows wait for a read before the run.');

        $message = $this->runTheTask();

        self::assertSame('2 new subtitles read.', $message);
        $after = $this->page();
        self::assertStringNotContainsString('data-unread', $after, 'No row asks for a read after the page draws.');
        self::assertStringNotContainsString('class="ns-ok"', $this->rowOf(self::ENGLISH, $after));
        self::assertStringContainsString('Audio not checked', $this->rowOf(self::ENGLISH, $after));
        self::assertStringContainsString('Reads as Spanish', $this->rowOf(self::MISLABELED, $after));
        self::assertSame(
            [self::ENGLISH => [NewSubtitleAlertKind::AudioNotChecked], self::MISLABELED => [NewSubtitleAlertKind::ReadsAsAnotherLanguage, NewSubtitleAlertKind::AudioNotChecked]],
            $this->keptKinds(),
        );
    }

    /** A second run finds every row read, and a row listed again is read again. */
    public function testARowIsReadOnceUntilItIsListedAgain(): void
    {
        $this->runTheTask();

        self::assertSame('No changes needed.', $this->runTheTask());

        $this->db->exec("UPDATE media_new_subtitles SET listed_at = '2026-12-07 11:00:00', reason_kind = 'video_changed' WHERE id = " . self::ENGLISH);
        self::assertSame('1 new subtitle read.', $this->runTheTask());
        self::assertSame([NewSubtitleAlertKind::AudioNotChecked, NewSubtitleAlertKind::VideoChanged], $this->keptKinds()[self::ENGLISH]);
    }

    /**
     * An update that reads languages better raises the version of the rules, so a language kept under
     * the old ones is read again, and a row a person ignored is read again too and stays ignored.
     */
    public function testAnUpdateOfTheRulesReadsEveryRowAgainAndAnIgnoredRowStaysIgnored(): void
    {
        $this->runTheTask();
        $this->db->exec("UPDATE media_new_subtitles SET ignored_at = '2026-12-08 09:00:00' WHERE id = " . self::MISLABELED);
        $this->db->exec("UPDATE runtime.cache_new_subtitle_alerts SET rules_key = '17:old', alert_kinds = 0");
        $this->db->exec("UPDATE runtime.cache_subtitle_content_facts SET rules_key = '17:old', language = 'NL', language_confidence = 1.0");

        self::assertSame('2 new subtitles read.', $this->runTheTask());

        self::assertSame(['EN', 'ES'], $this->keptLanguages());
        self::assertContains(NewSubtitleAlertKind::ReadsAsAnotherLanguage, $this->keptKinds()[self::MISLABELED]);
        self::assertSame('2026-12-08 09:00:00', $this->db->querySingle('SELECT ignored_at FROM media_new_subtitles WHERE id = ' . self::MISLABELED));
    }

    /** A VobSub file on a drive that is away is named by the run that could not open it, which makes no claim that every subtitle was read. */
    public function testAVobSubFileThatCannotBeOpenedIsNamedByTheRun(): void
    {
        $this->seedFile(6, 1, $this->libraryPath . '/Example/away.en.idx');
        $this->insert('media_new_subtitles', [
            'id' => 60, 'media_item_id' => 10, 'media_file_id' => 6, 'subtitle_hash' => 'away', 'source_kind' => 'scan', 'reason_kind' => 'new',
            'listed_at' => '2026-12-07 10:00:00', 'checked_at' => '2026-12-07 10:00:00', 'language' => 'EN', 'owes_languages' => 1,
        ]);
        $unread = 'Tabularr could not open 1 VobSub file for its languages, so the page shows the language in the file name.';

        self::assertSame($unread . ' 3 new subtitles read.', $this->runTheTask());
        self::assertSame($unread . ' No changes needed.', $this->runTheTask());

        file_put_contents($this->libraryPath . '/Example/away.en.idx', "id: en, index: 0\ntimestamp: 00:00:01:000, filepos: 0\nid: fr, index: 1\ntimestamp: 00:00:01:000, filepos: 0\n");
        self::assertSame('Tabularr named the languages of 1 VobSub subtitle.', $this->runTheTask());
        self::assertSame('EN,FR', $this->db->querySingle('SELECT language FROM media_new_subtitles WHERE id = 60'));
        self::assertSame('No changes needed.', $this->runTheTask());
    }

    /** A library scan that runs or waits keeps the run from reading, and the rows wait for the next run. */
    public function testARunReadsNothingWhileALibraryScanRuns(): void
    {
        $scans = $this->createStub(ActiveLibraryScans::class);
        $scans->method('any')->willReturn(Result::successWithBool(true));
        $this->replaceService(ActiveLibraryScans::class, $scans);

        self::assertSame('Paused for a library scan. The next run goes on after the scan.', $this->runTheTask());
        self::assertSame([], $this->keptKinds());
    }

    /** The page's own read keeps the kinds too, so a row it read is not read again by the run. */
    public function testThePagesOwnReadKeepsTheKinds(): void
    {
        $this->service(NewSubtitlesController::class)->facts(new Request('POST', '/ui/new-subtitles/facts', body: ['ids' => [(string) self::ENGLISH]]));

        self::assertSame([self::ENGLISH => [NewSubtitleAlertKind::AudioNotChecked]], $this->keptKinds());
        self::assertSame('1 new subtitle read.', $this->runTheTask());
    }

    /**
     * While For Every New Subtitle asks for a check against the audio by itself, the English row's
     * check waits after the run, so the row says that it waits, shows no green check, and is not
     * under No Alerts until the check ends, because the check may still find a change. The Alerts
     * filter finds it under Audio Not Checked.
     */
    public function testARowWhoseCheckAgainstTheAudioWaitsShowsNoGreenCheck(): void
    {
        $this->config->setDatabaseSettings(['new_subtitles.languages' => 'en', SpeechCheckSetting::KEY => SpeechCheckSetting::EveryNewSubtitle->value]);

        $this->runTheTask();

        $row = $this->rowOf(self::ENGLISH, $this->page());
        self::assertStringContainsString('Checking against the audio', $row);
        self::assertStringNotContainsString('class="ns-ok"', $row);
        self::assertSame([NewSubtitleAlertKind::AudioNotChecked], $this->keptKinds()[self::ENGLISH]);
    }

    /** The run's closing sentence. */
    private function runTheTask(): string
    {
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('isCancelRequested')->willReturn(false);
        $result = $this->service(ReadNewSubtitlesSystemTask::class)->execute(new TaskExecutionContext(1, TaskKeys::of(ReadNewSubtitlesSystemTask::class), [], [], null), $reporter);
        SystemTaskLines::assertLeavesTheCountToTheBar($result);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);

        return $result->getMessage();
    }

    private function page(): string
    {
        return $this->service(NewSubtitlesController::class)->content(new Request('GET', '/partials/new-subtitles', ['status' => 'waiting']))->getBody();
    }

    /** @return array<int, list<NewSubtitleAlertKind>> */
    private function keptKinds(): array
    {
        $kinds = [];
        $rows = $this->db->query('SELECT new_subtitle_id, alert_kinds FROM runtime.cache_new_subtitle_alerts ORDER BY new_subtitle_id');
        self::assertNotFalse($rows);
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $kinds[RowCast::int($row['new_subtitle_id'])] = NewSubtitleAlertKind::fromMask(RowCast::int($row['alert_kinds']));
        }

        return $kinds;
    }

    /** @return list<string> the languages kept for the texts, in the order of their codes */
    private function keptLanguages(): array
    {
        $languages = [];
        $rows = $this->db->query('SELECT DISTINCT language FROM runtime.cache_subtitle_content_facts ORDER BY language');
        while ($rows !== false && ($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $languages[] = RowCast::string($row['language']);
        }

        return $languages;
    }

    /** The markup of one row in a response. */
    private function rowOf(int $id, string $html): string
    {
        self::assertSame(1, preg_match('/<div class="ns-row[^"]*" id="new-subtitle-' . $id . '".*?(?=<div class="ns-row|$)/s', $html, $match), 'The response draws row ' . $id . '.');

        return $match[0] ?? '';
    }
}
