<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Speech;

use App\MediaProcessing\Subtitles\Speech\SpeechCheckSubject;
use PHPUnit\Framework\TestCase;

/**
 * A check against the speech is kept by its subject's key, so a subtitle or a video that changed
 * is a new subject and is checked again rather than shown with what its old version held.
 */
final class SpeechCheckSubjectTest extends TestCase
{
    public function testAFileWhoseVideoChangedIsANewSubject(): void
    {
        $before = new SpeechCheckSubject(7, '1000:1700000000', 'es', '/m/a.es.srt', '40:1700000001');
        $after = new SpeechCheckSubject(7, '2000:1700000500', 'es', '/m/a.es.srt', '40:1700000001');

        self::assertNotSame($before->key(), $after->key());
    }

    public function testAFileThatChangedIsANewSubject(): void
    {
        $before = new SpeechCheckSubject(7, '1000:1700000000', 'es', '/m/a.es.srt', '40:1700000001');
        $after = new SpeechCheckSubject(7, '1000:1700000000', 'es', '/m/a.es.srt', '41:1700000300');

        self::assertNotSame($before->key(), $after->key());
    }

    public function testATrackOfAVideoThatChangedIsANewSubject(): void
    {
        $before = new SpeechCheckSubject(7, '1000:1700000000', 'en', null, '', 2, 'uid-1');
        $after = new SpeechCheckSubject(7, '2000:1700000500', 'en', null, '', 2, 'uid-1');

        self::assertNotSame($before->key(), $after->key());
    }

    public function testTheSameSubtitleOfTheSameVideoKeepsItsKey(): void
    {
        $subject = static fn(): SpeechCheckSubject => new SpeechCheckSubject(7, '1000:1700000000', 'es', '/m/a.es.srt', '40:1700000001', newSubtitleId: 3);

        self::assertSame($subject()->key(), $subject()->key());
    }
}
