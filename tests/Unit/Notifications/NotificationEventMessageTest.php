<?php

declare(strict_types=1);

namespace Tests\Unit\Notifications;

use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;
use App\Notifications\NotificationEvent;
use App\Notifications\NotificationEventType;
use App\Notifications\NotificationScanCounts;
use App\Tasks\Batch\Results\MediaMutationKind;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every event type leaves with a sentence for a person, including when the raise site passes
 * a blank Events page sentence, so a chat target never posts an empty message.
 */
final class NotificationEventMessageTest extends TestCase
{
    /** @return array<string, array{0: NotificationEvent, 1: string}> type => event raised with blank inputs, its sentence */
    public static function events(): array
    {
        $counts = new NotificationScanCounts(0, 0, 0, 0, 0, 0, 0, 0);

        return [
            'task.finished'    => [NotificationEvent::taskFinished(7, 'Remux', '  '), "'Remux' finished."],
            'task.failed'      => [NotificationEvent::taskFailed(7, 'Remux'), "'Remux' failed."],
            'file.changed'     => [NotificationEvent::fileChanged('renamed', 7, '3bb18fdb', 'Remux', 'old.mkv', 1, [2]), "'Remux' renamed old.mkv."],
            'title.added'      => [NotificationEvent::titleAdded(1, 'Pioneer One', ''), 'Added Pioneer One.'],
            'scan.finished'    => [NotificationEvent::scanFinished(8, 'Library Scan', [1], $counts), "'Library Scan' finished."],
            'health.alert'     => [NotificationEvent::healthAlert(new HealthIssue('tool.ffmpeg', HealthSeverity::Error, 'FFmpeg is missing', 'Install FFmpeg.')), SettingsPath::Status->value . ' lists an issue: FFmpeg is missing.'],
            'episode.mismatch' => [NotificationEvent::episodeMismatch('01KB0000000000000000000000', 'Plex', 2, 1, 2, ['Lanternfish S02E01', 'Lanternfish S02E02', 'Harbor Lights S01E03']), 'Plex shows the wrong episode for 2 files and no episode for 1 file: Lanternfish S02E01, Lanternfish S02E02, Harbor Lights S01E03.'],
            'update.available' => [NotificationEvent::updateAvailable('0.1.0.9177-beta', '0.1.0.9205-beta', 'beta', null), 'Tabularr 0.1.0.9205-beta is available. This install runs 0.1.0.9177-beta.'],
            'test'             => [NotificationEvent::test(3, 'Home Automation'), 'This is a test notification from Tabularr for Home Automation.'],
        ];
    }

    #[DataProvider('events')]
    public function testEveryTypeCarriesANonEmptySentence(NotificationEvent $event, string $sentence): void
    {
        self::assertNotSame('', trim($event->message));
        self::assertSame($sentence, $event->message);
        self::assertDoesNotMatchRegularExpression('/\bSettings, [A-Z]/', $event->message, 'A sentence a person reads names a page as Settings → Page.');
    }

    /**
     * A target reads the sentence as plain text, so a name the Events page sentence marks reaches
     * it as its words alone.
     */
    public function testASentenceThatMarksANameIsSentAsItsWordsAlone(): void
    {
        $event = NotificationEvent::taskFinished(7, 'Remux', NameMark::fromStars('1 file waits in *Staged Files*.'));

        self::assertSame('1 file waits in Staged Files.', $event->message);
    }

    /** The provider above covers every type, so a new type cannot leave without a sentence. */
    public function testTheCasesCoverEveryType(): void
    {
        self::assertSame(
            array_map(static fn(NotificationEventType $type): string => $type->value, NotificationEventType::cases()),
            array_keys(self::events()),
        );
        foreach (self::events() as $value => [$event]) {
            self::assertSame($value, $event->type->value);
        }
    }

    /** The Events page's own sentence wins over the fallback when the raise site has one. */
    public function testATaskEndKeepsTheEventsPageSentence(): void
    {
        self::assertSame('Completed: 2 checked, 1 changed.', NotificationEvent::taskFinished(7, 'Remux', ' Completed: 2 checked, 1 changed. ')->message);
    }

    /**
     * A change names the file as it is after the run, and a rename names it before too. An
     * added sidecar names itself, not the file it sits beside.
     */
    public function testAChangeNamesTheFileAfterTheRun(): void
    {
        self::assertSame("'Remux' renamed a.mkv to b.mkv.", NotificationEvent::fileChanged('renamed', 7, '3bb18fdb', 'Remux', 'b.mkv', 1, [2], null, 'a.mkv')->message);
        self::assertSame("'Remux' renamed b.mkv.", NotificationEvent::fileChanged('renamed', 7, '3bb18fdb', 'Remux', 'b.mkv', 1, [2], null, 'b.mkv')->message, 'A rename that kept the name names it once.');
        self::assertSame("'Remux' moved b.mkv.", NotificationEvent::fileChanged('moved', 7, '3bb18fdb', 'Remux', 'b.mkv', 1, [2], null, 'a.mkv')->message, 'Only a rename names the file before.');
        self::assertSame("'Extract Subtitles' added a.en.srt.", NotificationEvent::fileChanged('sidecar_added', 7, '3bb18fdb', 'Extract Subtitles', 'a.en.srt', null, [5])->message);
    }

    /** Every change kind has its own verb, and none falls through to the generic one. */
    public function testEveryChangeKindHasItsOwnSentence(): void
    {
        foreach (MediaMutationKind::cases() as $kind) {
            $message = NotificationEvent::fileChanged($kind->value, 7, '3bb18fdb', 'Remux', 'old.mkv', 1, [])->message;
            self::assertStringNotContainsString(' changed ', $message, $kind->value);
            self::assertStringEndsWith('.', $message);
        }
        self::assertSame("'Remux' changed old.mkv.", NotificationEvent::fileChanged('unknown', 7, '3bb18fdb', 'Remux', 'old.mkv', 1, [])->message);
    }
}
