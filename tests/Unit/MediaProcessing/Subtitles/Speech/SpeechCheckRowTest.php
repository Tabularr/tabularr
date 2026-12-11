<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Speech;

use App\MediaProcessing\Subtitles\Speech\SpeechCheckKind;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckRow;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckSubject;
use PHPUnit\Framework\TestCase;

/**
 * A kept row gives back the subject its key was made from, so the subtitle file's size and
 * modified time read from the key are the file's, which a run compares with the file as it is
 * now, and not the video's, which the key holds last.
 */
final class SpeechCheckRowTest extends TestCase
{
    public function testAFileRowGivesBackTheFilesStampAndTheSameKey(): void
    {
        $subject = new SpeechCheckSubject(7, '1000:1700000000', 'en', '/media/A|B/program.en.srt', '2048:1700000100', newSubtitleId: 3);

        $row = SpeechCheckRow::fromRow(self::rowOf($subject));

        self::assertSame('2048:1700000100', $row->subject->fileStamp);
        self::assertSame($subject->key(), $row->subject->key());
        self::assertSame(SpeechCheckKind::Waiting, $row->check->kind());
    }

    public function testATrackRowHasNoFileStamp(): void
    {
        $subject = new SpeechCheckSubject(7, '1000:1700000000', 'en', null, '', 2, 'abc');

        $row = SpeechCheckRow::fromRow(self::rowOf($subject));

        self::assertSame('', $row->subject->fileStamp);
        self::assertSame($subject->key(), $row->subject->key());
    }

    /** @return array<string, mixed> */
    private static function rowOf(SpeechCheckSubject $subject): array
    {
        return [
            'subject_key' => $subject->key(),
            'media_file_id' => $subject->videoId,
            'video_stamp' => $subject->videoStamp,
            'subtitle_path' => $subject->filePath,
            'stream_order' => $subject->streamOrder,
            'unique_id' => $subject->uniqueId,
            'subtitle_language' => $subject->languageCode,
            'audio_stream' => null,
            'new_subtitle_id' => $subject->newSubtitleId,
            'asked_by_person' => 0,
            'asked_at' => '2026-12-01 10:00:00',
            'checked_at' => null,
            'result_json' => null,
            'video_path' => '/media/A|B/program.mkv',
        ];
    }
}
