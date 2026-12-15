<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Speech;

use App\MediaProcessing\Subtitles\Speech\SpeechCheck;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckWords;
use App\MediaProcessing\Subtitles\Speech\SpeechProfileRefusal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The words for the videos whose audio Read Audio for Subtitle Checks did not read. */
final class SpeechCheckWordsTest extends TestCase
{
    /** @return iterable<string, array{list<SpeechProfileRefusal|null>, string}> */
    public static function refusals(): iterable
    {
        yield 'nothing refused' => [[], ''];
        yield 'one only dubbed' => [[SpeechProfileRefusal::OnlyDubs], 'Tabularr could not read the audio of 1 video whose audio is only dubbed.'];
        yield 'one without audio' => [[SpeechProfileRefusal::NoAudio], 'Tabularr could not read the audio of 1 video that has no audio track.'];
        yield 'two without audio' => [[SpeechProfileRefusal::NoAudio, SpeechProfileRefusal::NoAudio], 'Tabularr could not read the audio of 2 videos that have no audio track.'];
        yield 'only commentaries' => [[SpeechProfileRefusal::OnlyNarration], 'Tabularr could not read the audio of 1 video whose audio is only commentaries or descriptions.'];
        yield 'one not found' => [[SpeechProfileRefusal::FileMissing], 'Tabularr could not read the audio of 1 video whose file was not found.'];
        yield 'two changed' => [[SpeechProfileRefusal::FileChanged, SpeechProfileRefusal::FileChanged], 'Tabularr could not read the audio of 2 videos whose files changed since the last library scan.'];
        // A read that failed gives no reason a person can act on, so no example stands for it.
        yield 'a failed read alone names no reason' => [[SpeechProfileRefusal::ReadFailed, null], 'Tabularr could not read the audio of 2 videos.'];
        yield 'each kind is counted' => [
            [SpeechProfileRefusal::ReadFailed, SpeechProfileRefusal::FileMissing, SpeechProfileRefusal::OnlyDubs, SpeechProfileRefusal::FileMissing, null],
            'Tabularr could not read the audio of 5 videos: 1 whose audio is only dubbed, 2 whose files were not found, and 2 for another reason.',
        ];
    }

    /** @param list<SpeechProfileRefusal|null> $refusals */
    #[DataProvider('refusals')]
    public function testTheVideosNotReadAreCountedByTheirReason(array $refusals, string $sentence): void
    {
        self::assertSame($sentence, SpeechCheckWords::videosNotRead($refusals));
    }

    /** The alert's tooltip and the Sync to Audio step say why for every refusal, a missing file included. */
    public function testEveryRefusalHasAReason(): void
    {
        foreach (SpeechProfileRefusal::cases() as $refusal) {
            self::assertNotSame('', SpeechCheckWords::reason(SpeechCheck::profileRefused($refusal, '2026-12-09 10:00:00')));
        }
        self::assertSame('the video\'s file was not found', SpeechCheckWords::reason(SpeechCheck::profileRefused(SpeechProfileRefusal::FileMissing, '2026-12-09 10:00:00')));
    }
}
